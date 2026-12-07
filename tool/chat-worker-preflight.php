<?php
declare(strict_types=1);
// Fail-closed worker admission gate. This does not claim jobs or submit browser prompts.
if ($argc !== 4) {
    fwrite(STDERR, "Usage: php worker-preflight.php <queue.json> <history.json> <chat-id>\n");
    exit(2);
}
[, $queuePath, $historyPath, $chatId] = $argv;
try {
    $queue = json_decode((string) file_get_contents($queuePath), true, 512, JSON_THROW_ON_ERROR);
    $history = json_decode((string) file_get_contents($historyPath), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($queue['jobs'] ?? null) || !is_array($history['conversations'] ?? null)) {
        throw new RuntimeException('Invalid queue or history');
    }
    $known = false;
    foreach ($history['conversations'] as $chat) {
        if (($chat['id'] ?? null) === $chatId) {
            $known = true;
            break;
        }
    }
    if (!$known) {
        throw new RuntimeException('Chat not found in verified history snapshot');
    }
    $eligible = [];
    foreach ($queue['jobs'] as $job) {
        if (($job['chat'] ?? null) === $chatId && ($job['status'] ?? null) === 'pending') {
            $iterations = $job['iterations'] ?? null;
            if (!is_int($iterations) || $iterations < 1 || $iterations > 100) {
                throw new RuntimeException('Invalid iteration budget');
            }
            $eligible[] = ['id' => $job['id'], 'chat' => $chatId, 'iterations' => $iterations];
        }
    }
    if (count($eligible) !== 1) {
        throw new RuntimeException('Expected exactly one pending job for selected chat');
    }
    echo json_encode(['ok' => true, 'status' => 'PREFLIGHT_READY', 'job' => $eligible[0],
        'browser_submission' => false, 'requires_session_binding' => true], JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    echo json_encode(['ok' => false, 'status' => 'PREFLIGHT_BLOCKED', 'reason' => $error->getMessage(),
        'browser_submission' => false], JSON_THROW_ON_ERROR), PHP_EOL;
    exit(1);
}
