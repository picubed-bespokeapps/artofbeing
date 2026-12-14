<?php
declare(strict_types=1);

ini_set('display_errors', '0');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");

const STORE = __DIR__ . '/.workspace-private/';
const DOCUMENT = STORE . 'schedule.json';
const WORKSPACE = '/production/';
require_once __DIR__ . '/chapter-order.php';
require_once __DIR__ . '/schedule-store.php';
require_once __DIR__ . '/website.php';
require_once __DIR__ . '/media.php';

function escape(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function versionedAsset(string $name): string {
    return $name . '?v=' . substr(hash_file('sha256', __DIR__ . '/' . $name), 0, 12);
}

function jsonResponse(array $payload, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload, JSON_THROW_ON_ERROR);
    exit;
}

function withLock(string $name, callable $operation) {
    $handle = fopen(STORE . $name, 'c');
    if ($handle === false) {
        throw new RuntimeException('Could not open the workspace lock.');
    }
    try {
        if (!flock($handle, LOCK_EX)) {
            throw new RuntimeException('Could not lock the workspace.');
        }
        return $operation();
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function writeJson(string $path, array $data): void {
    $temp = tempnam(STORE, 'write-');
    if ($temp === false) {
        throw new RuntimeException('Could not create a workspace file.');
    }
    try {
        $body = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (file_put_contents($temp, $body) !== strlen($body) || !rename($temp, $path)) {
            throw new RuntimeException('Could not save the workspace file.');
        }
    } finally {
        if (is_file($temp)) {
            unlink($temp);
        }
    }
}

function authenticate(string $pin): string {
    return withLock('login.lock', function () use ($pin) {
        $file = STORE . 'login-attempts.json';
        $history = is_file($file) ? json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR) : [];
        $now = time();
        $ip = hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '');
        $history = array_values(array_filter($history, static function ($entry) use ($now) {
            return $entry['time'] > $now - 900;
        }));
        $fromIp = count(array_filter($history, static function ($entry) use ($ip) {
            return $entry['ip'] === $ip;
        }));
        if ($fromIp >= 5 || count($history) >= 25) {
            return 'Too many attempts. Please try again in 15 minutes.';
        }
        if (preg_match('/^[0-9]{3}$/D', $pin) && password_verify($pin, legacySchedule()['pin_hash'])) {
            return '';
        }
        $history[] = ['ip' => $ip, 'time' => $now];
        writeJson($file, $history);
        return 'That PIN didn’t match.';
    });
}

function publicDocument(array $document): array {
    return ['revision' => $document['revision'], 'rows' => $document['rows']];
}

if (($_GET['action'] ?? '') === 'published-image') {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') jsonResponse(['error' => 'Method unavailable.'], 405);
    try {
        serveMedia($_GET['id'] ?? null, true, false);
    } catch (Throwable $error) {
        jsonResponse(['error' => 'Image unavailable.'], 503);
    }
}

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('aob_production');
session_set_cookie_params([
    'lifetime' => 0, 'path' => WORKSPACE, 'secure' => true,
    'httponly' => true, 'samesite' => 'Strict',
]);
if (!session_start()) jsonResponse(['error' => 'The workspace session is temporarily unavailable.'], 503);
if (isset($_SESSION['access_time']) && $_SESSION['access_time'] < time() - 43200) {
    unset($_SESSION['access_time']);
}
$authorized = isset($_SESSION['access_time']);
$_SESSION['csrf'] = $_SESSION['csrf'] ?? bin2hex(random_bytes(32));
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';
$view = $_GET['view'] ?? '';
$timeline = $view === 'timeline';
$website = $view === 'website';
$schedule = $view === 'schedule';
$dashboard = !$schedule && !$timeline && !$website;
$tools = [
    'schedule' => ['Production schedule', 'Edit the schedule and download a fillable PDF.'],
    'timeline' => ['Timeline', 'Follow the film’s structure and reorder chapters.'],
    'website' => ['Website CMS', 'Edit the homepage, preview a draft and publish updates.'],
];
$destination = WORKSPACE . ($dashboard ? '' : '?view=' . $view);
$error = '';

try {
    if (in_array($action, ['schedule', 'website', 'website-preview', 'image-library', 'library-image'], true)) {
        if (!$authorized) {
            jsonResponse(['error' => 'Enter the PIN again to access the workspace.'], 401);
        }
        if ($method === 'GET') {
            if ($action === 'library-image') serveMedia($_GET['id'] ?? null, false, ($_GET['download'] ?? '') === '1');
            if ($action === 'image-library') jsonResponse(withLock('media.lock', function () {
                return mediaResponse(originalArtwork(mediaCatalog()));
            }));
            if ($action === 'schedule') {
                $document = withLock('schedule.lock', 'getDocument');
                header('X-Schedule-Storage: ' . (scheduleDatabase() === null ? 'file' : 'sqlite'));
                jsonResponse(publicDocument($document));
            }
            $source = readHomepage();
            [$draft, $published, $hash] = websiteState($source);
            if ($action === 'website') jsonResponse(publicWebsiteState($draft, $published, $hash));
            header('Content-Type: text/html; charset=UTF-8');
            header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'none'; sandbox allow-same-origin");
            echo renderHomepage($source, $draft['page'], true);
            exit;
        }
        if ($method !== 'POST' || in_array($action, ['website-preview', 'library-image'], true)) jsonResponse(['error' => 'Method unavailable.'], 405);
        if (!hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
            jsonResponse(['error' => 'Reload the page before saving.'], 403);
        }
        if ($action === 'image-library') {
            [$code, $body] = saveMediaUpload();
            jsonResponse($body, $code);
        }
        $raw = file_get_contents('php://input', false, null, 0, 262145);
        if ($raw === false || strlen($raw) > 262144) jsonResponse(['error' => 'The submission is too large.'], 413);
        try {
            $request = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            jsonResponse(['error' => 'The submitted data could not be read.'], 400);
        }
        if (!is_array($request)) jsonResponse(['error' => 'The submitted data is invalid.'], 400);
        if ($action === 'website') {
            [$code, $body] = saveWebsite($request);
            jsonResponse($body, $code);
        }
        $reply = withLock('schedule.lock', function () use ($request) {
            $doc = getDocument();
            if (($request['revision'] ?? null) !== $doc['revision']) {
                return [409, ['error' => 'Someone else saved changes first. Download a copy of your draft before reloading.']];
            }
            if (array_key_exists('chapterOrder', $request)) {
                $reordered = reorderChapters($doc['rows'], $request['chapterOrder']);
                if ($reordered === null) return [400, ['error' => 'The chapter order did not match the saved schedule.']];
                $doc['rows'] = $reordered;
                $doc['revision'] += 1;
                saveDocument($doc);
                return [200, publicDocument($doc)];
            }
            $values = $request['values'] ?? null;
            if (!is_array($values) || array_keys($values) !== array_column($doc['rows'], 'id')) {
                return [400, ['error' => 'The schedule fields did not match.']];
            }
            foreach ($doc['rows'] as &$row) {
                $value = $values[$row['id']];
                if (!is_string($value) || !preg_match('//u', $value) || strlen($value) > 6000) {
                    return [400, ['error' => 'One field is too long or contains invalid text.']];
                }
                $row['text'] = str_replace(["\r\n", "\r"], "\n", $value);
            }
            unset($row);
            $doc['revision'] += 1;
            saveDocument($doc);
            return [200, publicDocument($doc)];
        });
        jsonResponse($reply[1], $reply[0]);
    }

    if ($method === 'POST') {
        $formToken = $_POST['csrf'] ?? '';
        if (!is_string($formToken) || !hash_equals($_SESSION['csrf'], $formToken)) {
            http_response_code(403);
            $error = 'Reload this page and try again.';
        } elseif ($authorized && ($_POST['mode'] ?? '') === 'logout') {
            $_SESSION = [];
            session_destroy();
            setcookie(session_name(), '', ['expires' => 1, 'path' => WORKSPACE, 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
            header('Location: ' . WORKSPACE, true, 303);
            exit;
        } elseif (!$authorized) {
            $pin = $_POST['pin'] ?? '';
            $error = authenticate(is_string($pin) ? $pin : '');
            if ($error === '') {
                session_regenerate_id(true);
                $_SESSION['access_time'] = time();
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
                header('Location: ' . $destination, true, 303);
                exit;
            }
            http_response_code(401);
        }
    }
} catch (Throwable $e) {
    if ($action !== '') {
        jsonResponse(['error' => 'The requested workspace data is temporarily unavailable.'], 503);
    }
    http_response_code(503);
    $error = 'The workspace is temporarily unavailable.';
}
?>
<!doctype html>
<html lang="en-AU">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= escape($_SESSION['csrf']) ?>">
<title><?= escape($authorized && !$dashboard ? $tools[$view][0] : 'Production team dashboard') ?> · The Art of Being</title>
<link rel="stylesheet" href="<?= escape(versionedAsset('styles.css')) ?>">
<?php if ($authorized && $dashboard): ?>
<link rel="stylesheet" href="<?= escape(versionedAsset('team-dashboard.css')) ?>">
<?php endif; ?>
<?php if ($authorized && $website): ?>
<script src="<?= escape(versionedAsset('website.js')) ?>" defer></script>
<?php elseif ($authorized && $timeline): ?>
<script src="timeline.js" defer></script>
<?php elseif ($authorized && $schedule): ?>
<script src="pdf-lib.min.js" defer></script>
<script src="fontkit.umd.min.js" defer></script>
<script src="editor.js" defer></script>
<?php endif; ?>
</head>
<body>
<header class="masthead">
  <a class="brand" href="/production/"<?= $authorized ? ' aria-label="The Art of Being production dashboard"' : '' ?>>
    <img class="brand-mark" src="film-mark.webp" width="49" height="27" alt="">
    <span>The Art of Being</span>
  </a>
  <?php if ($authorized): ?>
  <form method="post" action="/production/">
    <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
    <input type="hidden" name="mode" value="logout">
    <button class="secondary" type="submit">Sign out</button>
  </form>
  <?php endif; ?>
</header>
<?php if (!$authorized): ?>
<main class="gate">
  <h1>Production workspace</h1>
  <form method="post" action="<?= escape($destination) ?>">
    <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
    <label for="pin">Enter your PIN</label>
    <input id="pin" name="pin" type="password" inputmode="numeric" autocomplete="current-password" required maxlength="3" pattern="[0-9]{3}">
    <?php if ($error): ?><p class="error" role="alert"><?= escape($error) ?></p><?php endif; ?>
    <button class="primary" type="submit">Open workspace</button>
  </form>
</main>
<?php elseif ($dashboard): ?>
<main class="team-home">
  <section class="team-hero" aria-labelledby="dashboard-title">
    <div class="team-intro">
      <p>Welcome, team</p>
      <h1 id="dashboard-title">Production team dashboard</h1>
      <span class="hero-rule" aria-hidden="true"></span>
    </div>
    <div class="film-art">
      <img src="film-artwork.webp" width="640" height="616" alt="Film artwork featuring a globe encircled by people, a filmstrip, and two dolphins">
    </div>
  </section>
  <nav class="team-tools" aria-label="Production tools">
    <?php foreach ($tools as $key => [$label, $description]): ?>
    <a class="tool-card" href="?view=<?= escape($key) ?>">
      <span class="tool-icon tool-icon--<?= escape($key) ?>" aria-hidden="true"></span>
      <h2><?= escape($label) ?></h2>
      <p><?= escape($description) ?></p>
      <span class="tool-arrow" aria-hidden="true">→</span>
    </a>
    <?php endforeach; ?>
  </nav>
</main>
<?php else: ?>
<main class="dashboard">
  <aside class="sidebar">
    <nav aria-label="Production navigation">
      <a href="/production/">Team dashboard</a>
      <?php foreach ($tools as $key => [$label, $description]): ?>
      <a href="?view=<?= escape($key) ?>"<?= $view === $key ? ' aria-current="page"' : '' ?>><?= escape($label) ?></a>
      <?php endforeach; ?>
    </nav>
    <nav id="sections" aria-label="Schedule sections"></nav>
  </aside>
  <?php if ($website): ?>
  <article class="document" id="website">
    <div class="toolbar"><h1>Edit homepage</h1><p id="website-status" role="status">Loading homepage…</p></div>
    <button id="open-image-library" type="button" class="secondary media-open">Image library</button>
    <dialog id="image-library" aria-labelledby="image-library-title">
      <header class="media-header"><h2 id="image-library-title">Image library</h2>
        <button id="close-image-library" type="button" class="secondary">Close</button>
      </header>
      <form id="image-upload" class="media-upload">
        <label>Upload an image <input name="image" type="file" accept="image/jpeg,image/png,image/webp,image/gif" required></label>
        <button type="submit" class="primary">Upload image</button>
      </form>
      <p id="image-library-status" role="status"></p>
      <div id="media-grid" class="media-grid"></div>
    </dialog>
    <form id="website-form" hidden>
      <fieldset class="website-fields">
        <legend>Homepage</legend>
        <label>Page title<input name="title" required maxlength="240"></label>
        <label>Headline<textarea name="headline" rows="2" required maxlength="700"></textarea></label>
        <label>Film credit<textarea name="credit" rows="2" maxlength="700"></textarea></label>
        <label>Artwork description<input name="imageAlt" maxlength="400"></label>
        <div id="hero-image-fields"></div>
      </fieldset>
      <div id="website-sections"></div>
      <button id="add-section" type="button" class="secondary">Add section</button>
      <div class="website-actions">
        <button id="save-website" type="submit" class="secondary">Save draft</button>
        <a class="button-link" href="?action=website-preview" target="_blank" rel="noopener">Preview saved draft</a>
        <button id="publish-website" type="button" class="primary">Publish homepage</button>
        <a class="button-link" href="/" target="_blank" rel="noopener">View live homepage</a>
      </div>
      <button id="reset-website" type="button" class="secondary" hidden>Start again from live homepage</button>
    </form>
  </article>
  <?php elseif ($timeline): ?>
  <article class="document" id="timeline">
    <div class="toolbar">
      <h1>Production timeline</h1>
      <div class="actions">
        <button id="save-order" class="primary" disabled>Save changes</button>
        <button id="discard-order" class="secondary" disabled>Discard moves</button>
      </div>
      <p id="timeline-status" role="status" aria-live="polite">Loading timeline…</p>
    </div>
    <div id="timeline-content"></div>
  </article>
  <?php else: ?>
  <article class="document" id="schedule">
    <div class="toolbar">
      <h1>Production schedule</h1>
      <div class="actions">
        <button id="download" class="secondary" disabled>Download PDF</button>
        <button id="save" class="primary" disabled>Save changes</button>
      </div>
      <p id="status" role="status" aria-live="polite">Loading schedule…</p>
    </div>
    <div id="schedule-content"></div>
  </article>
  <?php endif; ?>
</main>
<?php endif; ?>
</body>
</html>
