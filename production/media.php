<?php
declare(strict_types=1);

if (!defined('STORE')) {
    http_response_code(404);
    exit;
}

const MEDIA_INDEX = STORE . 'image-library.json';
const MEDIA_LIMIT = 5242880;
const MEDIA_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

function mediaCatalog(): array {
    return is_file(MEDIA_INDEX)
        ? json_decode(file_get_contents(MEDIA_INDEX), true, 16, JSON_THROW_ON_ERROR)
        : [];
}

function validMediaId($id): bool {
    return is_string($id) && preg_match('/\A(?:original|[a-f0-9]{32})\z/D', $id) === 1;
}

function mediaPath(string $id): string {
    return STORE . 'image-' . $id . '.bin';
}

function mediaInfo(string $path): ?array {
    $image = @getimagesize($path);
    if ($image === false || !isset(MEDIA_TYPES[$image['mime']]) ||
        $image[0] < 1 || $image[1] < 1 || $image[0] > 12000 || $image[1] > 12000 || $image[0] * $image[1] > 40000000) {
        return null;
    }
    // Check the determined file type independently of dimensions and the supplied extension.
    if ((new finfo(FILEINFO_MIME_TYPE))->file($path) !== $image['mime']) return null;
    return ['width' => $image[0], 'height' => $image[1], 'mime' => $image['mime'], 'size' => filesize($path)];
}

function originalArtwork(array $catalog): array {
    if (isset($catalog['original'])) return $catalog;
    // Import the old embedded artwork before the homepage can be replaced.
    $source = readHomepage();
    if (preg_match('~<main>\s*<img\b[^>]*\bsrc="data:image/(?:jpeg|png|webp|gif);base64,([^"]+)"~', $source, $match) !== 1) return $catalog;
    $bytes = base64_decode($match[1], true);
    if ($bytes === false || file_put_contents(mediaPath('original'), $bytes) !== strlen($bytes)) {
        throw new RuntimeException('The original artwork could not be imported.');
    }
    chmod(mediaPath('original'), 0600);
    $info = mediaInfo(mediaPath('original'));
    if ($info === null) throw new RuntimeException('The original artwork could not be identified.');
    $catalog['original'] = ['id' => 'original', 'name' => 'Original homepage artwork.' . MEDIA_TYPES[$info['mime']]] + $info;
    writeJson(MEDIA_INDEX, $catalog);
    return $catalog;
}

function uploadLimit(): int {
    $limits = [MEDIA_LIMIT];
    foreach (['upload_max_filesize', 'post_max_size'] as $option) {
        $setting = strtolower(trim((string) ini_get($option)));
        $units = ['k' => 1024, 'm' => 1048576, 'g' => 1073741824];
        $bytes = (int) $setting * ($units[substr($setting, -1)] ?? 1);
        if ($bytes > 0) $limits[] = $bytes - ($option === 'post_max_size' ? 4096 : 0);
    }
    return max(0, min($limits));
}

function mediaResponse(array $catalog): array {
    return ['images' => array_reverse(array_values($catalog)), 'maxBytes' => uploadLimit()];
}

function saveMediaUpload(): array {
    $upload = $_FILES['image'] ?? null;
    if (!is_array($upload) || !isset($upload['error']) || $upload['error'] !== UPLOAD_ERR_OK ||
        !is_uploaded_file($upload['tmp_name'] ?? '') || $upload['size'] > uploadLimit()) {
        return [400, ['error' => 'Choose an image within the displayed upload limit.']];
    }
    $info = mediaInfo($upload['tmp_name']);
    if ($info === null) {
        return [400, ['error' => 'Choose a JPEG, PNG, WebP or GIF image no larger than 40 megapixels or 12,000 pixels on a side.']];
    }
    return withLock('media.lock', function () use ($upload, $info) {
        $catalog = originalArtwork(mediaCatalog());
        if (count($catalog) >= 250 || array_sum(array_column($catalog, 'size')) + $info['size'] > 134217728) {
            return [409, ['error' => 'The image library has reached its storage limit.']];
        }
        $id = bin2hex(random_bytes(16));
        $stem = pathinfo(str_replace('\\', '/', $upload['name']), PATHINFO_FILENAME);
        $stem = trim(preg_replace('/[^a-zA-Z0-9_-]+/', ' ', substr($stem, 0, 110)));
        $name = ($stem !== '' ? $stem : 'Image') . '.' . MEDIA_TYPES[$info['mime']];
        $path = mediaPath($id);
        if (!move_uploaded_file($upload['tmp_name'], $path)) {
            throw new RuntimeException('The image could not be saved.');
        }
        try {
            chmod($path, 0600);
            $catalog[$id] = ['id' => $id, 'name' => $name] + $info;
            writeJson(MEDIA_INDEX, $catalog);
        } catch (Throwable $error) {
            unlink($path);
            throw $error;
        }
        return [201, mediaResponse($catalog) + ['uploaded' => $id]];
    });
}

function mediaUrl(string $id, bool $published = false): string {
    return WORKSPACE . '?action=' . ($published ? 'published-image' : 'library-image') . '&id=' . $id;
}

function serveMedia($id, bool $published, bool $download): void {
    if (!validMediaId($id)) jsonResponse(['error' => 'Image not found.'], 404);
    $entry = mediaCatalog()[$id] ?? null;
    if ($entry === null || !is_file(mediaPath($id)) ||
        ($published && strpos(readHomepage(), 'src="' . escape(mediaUrl($id, true)) . '"') === false)) {
        jsonResponse(['error' => 'Image not found.'], 404);
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    header('Content-Type: ' . $entry['mime']);
    header('Content-Length: ' . $entry['size']);
    if ($published) {
        header('Cache-Control: public, max-age=300');
        header_remove('X-Robots-Tag');
    }
    if ($download) header('Content-Disposition: attachment; filename="' . $entry['name'] . '"');
    readfile(mediaPath($id));
    exit;
}
