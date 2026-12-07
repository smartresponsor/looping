<?php

declare(strict_types=1);

/** Normalize a Console MCP conversation-history JSON receipt without browser access. */
$input = stream_get_contents(STDIN);
$receipt = json_decode($input, true);
if (!is_array($receipt) || json_last_error() !== JSON_ERROR_NONE) {
    fwrite(STDERR, "Invalid JSON receipt\n");
    exit(2);
}

$status = (string) ($receipt['status'] ?? 'UNKNOWN');
$rateLimited = (int) ($receipt['http_status'] ?? 0) === 429;
$items = [];
$conversations = $receipt['conversations'] ?? [];
if (isset($receipt['pages']) && is_array($receipt['pages'])) {
    $conversations = [];
    $lastPage = null;
    foreach ($receipt['pages'] as $page) {
        if (!is_array($page) || ($page['ok'] ?? false) !== true || !is_array($page['conversations'] ?? null)) {
            fwrite(STDERR, "Invalid history page\n");
            exit(2);
        }
        foreach ($page['conversations'] as $entry) {
            $conversations[] = $entry;
        }
        $lastPage = $page;
    }
    if ($lastPage !== null) {
        $receipt['ok'] = ($receipt['ok'] ?? false) === true;
        $receipt['has_more'] = $lastPage['has_more'] ?? false;
        $receipt['next_cursor'] = $lastPage['next_cursor'] ?? null;
        $receipt['truncated'] = $lastPage['truncated'] ?? false;
        // A missing authoritative total must not be inferred from returned pages.
    }
}
if (!is_array($conversations)) {
    fwrite(STDERR, "Invalid conversations collection\n");
    exit(2);
}
foreach ($conversations as $entry) {
    if (!is_array($entry)) {
        continue;
    }
    $id = (string) ($entry['id'] ?? $entry['conversation_id'] ?? '');
    if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $id)) {
        continue;
    }
    $items[$id] = [
        'id' => $id,
        'title' => (string) ($entry['title'] ?? ''),
        'create_time' => $entry['create_time'] ?? null,
        'update_time' => $entry['update_time'] ?? null,
        'url' => 'https://chatgpt.com/c/' . $id,
    ];
}

echo json_encode([
    'ok' => ($receipt['ok'] ?? false) === true,
    'status' => $rateLimited ? 'rate_limited' : $status,
    'reported_count' => $receipt['conversation_count'] ?? null,
    'returned_count' => count($items),
    'recent_window' => ($receipt['_recent_window_requested'] ?? false) === true && ($receipt['ok'] ?? false) === true && count($items) > 0 && count($items) <= 20,
    'complete' => ($receipt['ok'] ?? false) === true
        && ($receipt['conversation_count'] ?? null) !== null
        && count($items) >= (int) $receipt['conversation_count']
        && ($receipt['has_more'] ?? false) !== true
        && ($receipt['next_cursor'] ?? null) === null
        && ($receipt['truncated'] ?? false) !== true,
    'conversations' => array_values($items),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
