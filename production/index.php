<?php
declare(strict_types=1);

header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");

const STORE = __DIR__ . '/.workspace-private/';
const DOCUMENT = STORE . 'schedule.json';
const WORKSPACE = '/production/';

function escape(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function jsonResponse(array $payload, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload, JSON_THROW_ON_ERROR);
    exit;
}

function getDocument(): array {
    $contents = file_get_contents(DOCUMENT);
    if ($contents === false) {
        throw new RuntimeException('Schedule unavailable.');
    }
    return json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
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
        if (preg_match('/^[0-9]{3}$/D', $pin) && password_verify($pin, getDocument()['pin_hash'])) {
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

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('aob_production');
session_set_cookie_params([
    'lifetime' => 0, 'path' => WORKSPACE, 'secure' => true,
    'httponly' => true, 'samesite' => 'Strict',
]);
session_start();
if (isset($_SESSION['access_time']) && $_SESSION['access_time'] < time() - 43200) {
    unset($_SESSION['access_time']);
}
$authorized = isset($_SESSION['access_time']);
$_SESSION['csrf'] = $_SESSION['csrf'] ?? bin2hex(random_bytes(32));
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';
$timeline = ($_GET['view'] ?? '') === 'timeline';
$error = '';

try {
    if ($action === 'schedule') {
        if (!$authorized) {
            jsonResponse(['error' => 'Enter the PIN again to access the schedule.'], 401);
        }
        if ($method === 'GET') {
            jsonResponse(publicDocument(getDocument()));
        }
        if ($method !== 'POST') {
            jsonResponse(['error' => 'Method unavailable.'], 405);
        }
        if (!hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
            jsonResponse(['error' => 'Reload the page before saving.'], 403);
        }
        $raw = file_get_contents('php://input', false, null, 0, 262145);
        if ($raw === false || strlen($raw) > 262144) {
            jsonResponse(['error' => 'The submitted schedule is too large.'], 413);
        }
        try {
            $request = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            jsonResponse(['error' => 'The schedule data could not be read.'], 400);
        }
        $reply = withLock('schedule.lock', function () use ($request) {
            $doc = getDocument();
            if (($request['revision'] ?? null) !== $doc['revision']) {
                return [409, ['error' => 'Someone else saved changes first. Download a copy of your draft before reloading.']];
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
            writeJson(DOCUMENT, $doc);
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
                header('Location: ' . WORKSPACE . ($timeline ? '?view=timeline' : ''), true, 303);
                exit;
            }
            http_response_code(401);
        }
    }
} catch (Throwable $e) {
    if ($action === 'schedule') {
        jsonResponse(['error' => 'The schedule is temporarily unavailable.'], 503);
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
<title>Production workspace · The Art of Being</title>
<link rel="stylesheet" href="styles.css">
<?php if ($authorized && $timeline): ?>
<script src="timeline.js" defer></script>
<?php elseif ($authorized): ?>
<script src="pdf-lib.min.js" defer></script>
<script src="fontkit.umd.min.js" defer></script>
<script src="editor.js" defer></script>
<?php endif; ?>
</head>
<body>
<header class="masthead">
  <a class="brand" href="/production/">The Art of Being</a>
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
  <form method="post" action="<?= $timeline ? '/production/?view=timeline' : '/production/' ?>">
    <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
    <label for="pin">Enter your PIN</label>
    <input id="pin" name="pin" type="password" inputmode="numeric" autocomplete="current-password" required maxlength="3" pattern="[0-9]{3}">
    <?php if ($error): ?><p class="error" role="alert"><?= escape($error) ?></p><?php endif; ?>
    <button class="primary" type="submit">Open workspace</button>
  </form>
</main>
<?php else: ?>
<main class="dashboard">
  <aside class="sidebar">
    <nav aria-label="Production navigation">
      <h2>Docs</h2>
      <a href="/production/#schedule"<?= $timeline ? '' : ' aria-current="page"' ?>>Production schedule</a>
      <a href="/production/?view=timeline"<?= $timeline ? ' aria-current="page"' : '' ?>>Timeline</a>
    </nav>
    <nav id="sections" aria-label="Schedule sections"></nav>
  </aside>
  <?php if ($timeline): ?>
  <article class="document" id="timeline">
    <div class="toolbar">
      <h1>Production timeline</h1>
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
