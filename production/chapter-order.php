<?php
declare(strict_types=1);

if (!defined('STORE')) {
    http_response_code(404);
    exit;
}

function reorderChapters(array $rows, $requested): ?array {
    if (!is_array($requested) || array_values($requested) !== $requested) {
        return null;
    }
    $chapters = [];
    $slots = [];
    for ($i = 0, $length = count($rows); $i < $length;) {
        if ($rows[$i]['type'] !== 'chapter') {
            $slots[] = ['row' => $rows[$i++]];
            continue;
        }
        $section = $rows[$i]['section'];
        $block = [$rows[$i++]];
        while ($i < $length && $rows[$i]['section'] === $section &&
            in_array($rows[$i]['type'], ['title', 'detail'], true)) {
            $block[] = $rows[$i++];
        }
        $chapters[$block[0]['id']] = $block;
        $slots[] = ['section' => $section];
    }

    $known = array_keys($chapters);
    if (count($requested) !== count($known)) {
        return null;
    }
    $seen = [];
    foreach ($requested as $id) {
        if (!is_string($id) || !isset($chapters[$id]) || isset($seen[$id])) {
            return null;
        }
        $seen[$id] = true;
    }

    $result = [];
    $position = 0;
    foreach ($slots as $slot) {
        if (isset($slot['row'])) {
            $result[] = $slot['row'];
            continue;
        }
        $block = $chapters[$requested[$position]];
        $number = ++$position;
        $title = $block[0]['text'];
        $prefix = '/^\s*chapter\s*\d+/iu';
        $block[0]['text'] = preg_match($prefix, $title)
            ? preg_replace($prefix, 'Chapter ' . $number, $title, 1)
            : 'Chapter ' . $number . (trim($title) === '' ? '' : '. ' . $title);
        foreach ($block as $row) {
            $row['section'] = $slot['section'];
            $result[] = $row;
        }
    }
    return $result;
}
