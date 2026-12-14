<?php
declare(strict_types=1);

if (!defined('STORE')) {
    http_response_code(404);
    exit;
}

const WORKSPACE_DATABASE = STORE . 'production.sqlite3';

function legacySchedule(): array {
    $contents = file_get_contents(DOCUMENT);
    if ($contents === false) {
        throw new RuntimeException('Schedule unavailable.');
    }
    return json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
}

function scheduleDatabase(): ?PDO {
    static $database = null;
    if ($database !== null) return $database;

    if (!class_exists(PDO::class) || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        if (is_file(WORKSPACE_DATABASE)) {
            throw new RuntimeException('The workspace database driver is unavailable.');
        }
        return null;
    }

    $permissions = umask(0077);
    try {
        $connection = new PDO('sqlite:' . WORKSPACE_DATABASE, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        // A single revision covers all schedule fields, including the chapter order.
        $connection->exec('CREATE TABLE IF NOT EXISTS production_schedule (
            id INTEGER PRIMARY KEY CHECK (id = 1),
            revision INTEGER NOT NULL,
            rows_json TEXT NOT NULL
        )');
        $database = $connection;
        return $database;
    } finally {
        umask($permissions);
    }
}

// Call these functions while holding schedule.lock, including on initial migration.
function getDocument(): array {
    $database = scheduleDatabase();
    if ($database === null) return legacySchedule();

    $record = $database->query('SELECT revision, rows_json FROM production_schedule WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    if ($record !== false) {
        return [
            'revision' => (int) $record['revision'],
            'rows' => json_decode($record['rows_json'], true, 32, JSON_THROW_ON_ERROR),
        ];
    }

    $legacy = legacySchedule();
    $insert = $database->prepare('INSERT INTO production_schedule (id, revision, rows_json) VALUES (1, ?, ?)');
    $insert->execute([$legacy['revision'], json_encode($legacy['rows'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
    return ['revision' => $legacy['revision'], 'rows' => $legacy['rows']];
}

function saveDocument(array $document): void {
    $database = scheduleDatabase();
    if ($database === null) {
        writeJson(DOCUMENT, $document);
        return;
    }
    $update = $database->prepare('UPDATE production_schedule SET revision = ?, rows_json = ? WHERE id = 1 AND revision = ?');
    $revision = $document['revision'];
    $update->execute([$revision, json_encode($document['rows'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $revision - 1]);
    if ($update->rowCount() !== 1) {
        throw new RuntimeException('The saved schedule revision changed.');
    }
}
