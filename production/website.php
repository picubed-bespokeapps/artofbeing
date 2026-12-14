<?php
declare(strict_types=1);

if (!defined('STORE')) {
    http_response_code(404);
    exit;
}

const HOMEPAGE = __DIR__ . '/../index.html';
const SITE_DRAFT = STORE . 'website-draft.json';
const SITE_BACKUP = STORE . 'homepage-backup.json';
const SECTION_PATTERN = '~<!-- cms-sections:start -->.*?<!-- cms-sections:end -->~s';
const PUBLIC_SECTIONS = '~<section class="cms-section">\s*<h2>(.*?)</h2>\s*<p>(.*?)</p>\s*</section>~s';

function readHomepage(): string {
    $source = file_get_contents(HOMEPAGE, false, null, 0, 2000001);
    if ($source === false || strlen($source) > 2000000) {
        throw new RuntimeException('Homepage source unavailable.');
    }
    return $source;
}

function decodeHomepageText(string $text): string {
    return html_entity_decode(trim(strip_tags($text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function parseHomepage(string $source): array {
    if (!preg_match('~<title>(.*?)</title>~s', $source, $title) ||
        !preg_match('~<main>\s*<img\b([^>]+)>\s*<h1>(.*?)</h1>\s*<p>(.*?)</p>(.*?)</main>~s', $source, $hero) ||
        !preg_match('~\balt="([^"]*)"~', $hero[1], $alt) ||
        (trim($hero[4]) !== '' && !preg_match(SECTION_PATTERN, $hero[4]))) {
        throw new RuntimeException('The homepage layout has changed outside this editor.');
    }
    preg_match_all(PUBLIC_SECTIONS, $hero[4], $matches, PREG_SET_ORDER);
    $sections = [];
    foreach ($matches as $match) {
        $sections[] = ['heading' => decodeHomepageText($match[1]), 'body' => decodeHomepageText($match[2])];
    }
    return [
        'title' => decodeHomepageText($title[1]), 'headline' => decodeHomepageText($hero[2]),
        'credit' => decodeHomepageText($hero[3]), 'imageAlt' => decodeHomepageText($alt[1]), 'sections' => $sections,
    ];
}

function validateHomepageData($input): ?array {
    if (!is_array($input)) return null;
    $page = [];
    foreach (['title' => 240, 'headline' => 700, 'credit' => 700, 'imageAlt' => 400] as $key => $limit) {
        $value = $input[$key] ?? null;
        if (!is_string($value) || strlen($value) > $limit || !preg_match('//u', $value)) return null;
        $page[$key] = trim($value);
    }
    if ($page['title'] === '' || $page['headline'] === '') return null;

    $sections = $input['sections'] ?? null;
    if (!is_array($sections) || array_values($sections) !== $sections || count($sections) > 24) return null;
    $page['sections'] = [];
    foreach ($sections as $section) {
        $heading = $section['heading'] ?? null;
        $body = $section['body'] ?? null;
        if (!is_string($heading) || !is_string($body) || strlen($heading) > 300 || strlen($body) > 8000 ||
            !preg_match('//u', $heading . $body) || trim($heading) === '') return null;
        $page['sections'][] = ['heading' => trim($heading), 'body' => trim($body)];
    }
    return $page;
}

function renderHomepage(string $source, array $page): string {
    parseHomepage($source);
    $document = preg_replace_callback('~<title>.*?</title>~s', static function () use ($page) {
        return '<title>' . escape($page['title']) . '</title>';
    }, $source, 1);
    $document = preg_replace_callback('~<meta name="description" content="[^"]*">~s', static function () use ($page) {
        return '<meta name="description" content="' . escape(trim($page['headline'] . ' ' . $page['credit'])) . '">';
    }, $document, 1);

    $sections = "\n<!-- cms-sections:start -->\n";
    foreach ($page['sections'] as $section) {
        $sections .= '  <section class="cms-section"><h2>' . escape($section['heading']) . '</h2><p>' .
            escape($section['body']) . "</p></section>\n";
    }
    $sections .= "<!-- cms-sections:end -->\n";

    $document = preg_replace_callback('~(<main>\s*<img\b[^>]+>)\s*<h1>.*?</h1>\s*<p>.*?</p>.*?</main>~s', static function ($match) use ($page, $sections) {
        $image = preg_replace_callback('~\balt="[^"]*"~', static function () use ($page) {
            return 'alt="' . escape($page['imageAlt']) . '"';
        }, $match[1], 1);
        return $image . "\n  <h1>" . escape($page['headline']) . "</h1>\n  <p>" . escape($page['credit']) . "</p>\n" . $sections . '</main>';
    }, $document, 1);

    if (strpos($document, '/* cms-section-layout */') === false) {
        $document = preg_replace('~</style>~', "  /* cms-section-layout */\n  .cms-section { width: min(100%, 680px); margin: .7rem auto 0; text-align: left; overflow-wrap: anywhere; }\n  .cms-section h2 { font-weight: normal; }\n  .cms-section p { white-space: pre-wrap; }\n</style>", $document, 1);
    }
    return $document;
}

function websiteState(string $source): array {
    $published = parseHomepage($source);
    $hash = hash('sha256', $source);
    $draft = is_file(SITE_DRAFT) ? json_decode(file_get_contents(SITE_DRAFT), true, 32, JSON_THROW_ON_ERROR) : [
        'revision' => 0, 'base' => $hash, 'page' => $published,
    ];
    return [$draft, $published, $hash];
}

function publicWebsiteState(array $draft, array $published, string $hash): array {
    return ['revision' => $draft['revision'], 'page' => $draft['page'], 'published' => $draft['page'] === $published,
        'externalChange' => !hash_equals($draft['base'], $hash), 'canPublish' => is_writable(dirname(HOMEPAGE)) && !is_link(HOMEPAGE)];
}

function publishHomepage(string $source, string $output): void {
    if (is_link(HOMEPAGE)) throw new RuntimeException('The homepage is linked to another location.');
    $temp = tempnam(dirname(HOMEPAGE), '.homepage-');
    if ($temp === false || dirname($temp) !== realpath(dirname(HOMEPAGE))) {
        if ($temp !== false) unlink($temp);
        throw new RuntimeException('The homepage folder is not writable.');
    }
    try {
        if (file_put_contents($temp, $output) !== strlen($output) || !chmod($temp, 0644)) {
            throw new RuntimeException('The new homepage could not be written.');
        }
        writeJson(SITE_BACKUP, ['html' => $source, 'backedUpAt' => gmdate('c')]);
        if (!rename($temp, HOMEPAGE)) throw new RuntimeException('The homepage could not be replaced.');
    } finally {
        if (is_file($temp)) unlink($temp);
    }
}

function saveWebsite(array $request): array {
    return withLock('website.lock', function () use ($request) {
        $source = readHomepage();
        [$draft, $published, $hash] = websiteState($source);
        if (($request['revision'] ?? null) !== $draft['revision']) {
            return [409, ['error' => 'Someone else saved a newer draft. Copy your edits before reloading.']];
        }
        $mode = $request['mode'] ?? '';
        if ($mode === 'reset') {
            $draft = ['revision' => $draft['revision'] + 1, 'page' => $published, 'base' => $hash];
        } else {
            $page = validateHomepageData($request['page'] ?? null);
            if ($page === null || !in_array($mode, ['draft', 'publish'], true)) {
                return [400, ['error' => 'Enter a page title and headline, and a heading for each section. Check the field limits.']];
            }
            $draft['revision']++;
            $draft['page'] = $page;
            if ($mode === 'publish') {
                if (!hash_equals($draft['base'], $hash)) {
                    return [409, ['error' => 'The live homepage changed outside the editor. Review the published page before starting a new draft.']];
                }
                if ($page !== $published) {
                    $output = renderHomepage($source, $page);
                    publishHomepage($source, $output);
                    $published = $page;
                    $hash = hash('sha256', $output);
                }
                $draft['base'] = $hash;
            }
        }
        writeJson(SITE_DRAFT, $draft);
        return [200, publicWebsiteState($draft, $published, $hash)];
    });
}
