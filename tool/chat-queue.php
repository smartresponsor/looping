<?php
declare(strict_types=1);

// Durable queue of requested chat runs. This does not execute browser actions.
if ($argc < 3) {
    fwrite(STDERR, "Usage: php tool/chat-queue.php <state.json> <list|enqueue|cancel> [chat-uuid] [iterations] [request-key]\n");
    exit(2);
}
[$script, $path, $action] = array_slice($argv, 0, 3);
$lockPath = $path . '.lock';
$lock = fopen($lockPath, 'c');
if ($lock === false || !flock($lock, LOCK_EX)) {
    fwrite(STDERR, "Unable to lock queue\n");
    exit(1);
}
try {
    $state = ['version' => 1, 'jobs' => []];
    if (is_file($path)) {
        $state = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($state) || ($state['version'] ?? null) !== 1 || !is_array($state['jobs'] ?? null)) {
            throw new RuntimeException('Invalid queue state');
        }
    }
    $changed = false;
    if ($action === 'enqueue' || $action === 'go') {
        if ($argc !== 6 && $argc !== 7) {
            throw new InvalidArgumentException('enqueue requires chat-uuid iterations request-key [component]');
        }
        $chat = $argv[3];
        $iterations = filter_var($argv[4], FILTER_VALIDATE_INT);
        $key = $argv[5];
        $component = $argc === 7 ? $argv[6] : null;
        if ($component !== null && !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,119}$/', $component)) {
            throw new InvalidArgumentException('Invalid component');
        }
        if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i', $chat)
            || $iterations === false || $iterations < 1 || $iterations > 100
            || !preg_match('/^[A-Za-z0-9_.:-]{1,128}$/', $key)) {
            throw new InvalidArgumentException('Invalid chat, iterations, or request key');
        }
        foreach ($state['jobs'] as $job) {
            if ($job['key'] === $key) {
                if ($job['chat'] !== $chat || $job['iterations'] !== $iterations || ($job['component'] ?? null) !== $component) {
                    throw new RuntimeException('Idempotency key conflict');
                }
                echo json_encode(['created' => false, 'job' => $job, 'ui' => $action === 'go' ? ['reset_iterations' => 0, 'selected' => false] : null], JSON_THROW_ON_ERROR), PHP_EOL;
                exit(0);
            }
        }
        $job = ['id' => bin2hex(random_bytes(16)), 'key' => $key, 'chat' => strtolower($chat),
            'iterations' => $iterations, 'component' => $component, 'status' => 'pending', 'created_at' => gmdate('c')];
        $state['jobs'][] = $job;
        $changed = true;
        $result = ['created' => true, 'job' => $job, 'ui' => $action === 'go' ? ['reset_iterations' => 0, 'selected' => false] : null];
    } elseif ($action === 'go-all') {
        if ($argc !== 5 || !preg_match('/^[A-Za-z0-9_.:-]{1,100}$/', $argv[4])) {
            throw new InvalidArgumentException('go-all requires selection-file and batch-key');
        }
        $rows = json_decode((string) file_get_contents($argv[3]), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($rows) || !array_is_list($rows) || count($rows) < 1 || count($rows) > 500) {
            throw new InvalidArgumentException('Expected 1..500 selected rows');
        }
        $selection = [];
        foreach ($rows as $row) {
            $id = strtolower((string) ($row['id'] ?? ''));
            $budget = filter_var($row['iterations'] ?? null, FILTER_VALIDATE_INT);
            $component = $row['component'] ?? null;
            if (($row['selected'] ?? null) !== true
                || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/', $id)
                || $budget === false || $budget < 1 || $budget > 100 || isset($selection[$id])
                || ($component !== null && (!is_string($component) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,119}$/', $component)))) {
                throw new InvalidArgumentException('Invalid or duplicate selected row');
            }
            $selection[$id] = ['iterations' => $budget, 'component' => $component];
        }
        $batchKey = $argv[4];
        $result = ['jobs' => [], 'ui' => []];
        // Validate the entire batch before modifying any job.
        foreach ($selection as $id => $entry) {
            $budget = $entry['iterations'];
            $component = $entry['component'];
            $key = $batchKey . ':' . $id;
            $existing = null;
            foreach ($state['jobs'] as $job) {
                if ($job['key'] === $key) {
                    $existing = $job;
                    break;
                }
            }
            if ($existing !== null && ($existing['chat'] !== $id || $existing['iterations'] !== $budget || ($existing['component'] ?? null) !== $component)) {
                throw new RuntimeException('Batch idempotency conflict');
            }
            $result['jobs'][] = ['chat' => $id, 'created' => $existing === null, 'job' => $existing];
            $result['ui'][$id] = ['reset_iterations' => 0, 'selected' => false];
        }
        foreach ($result['jobs'] as &$entry) {
            if (!$entry['created']) {
                continue;
            }
            $id = $entry['chat'];
            $job = ['id' => bin2hex(random_bytes(16)), 'key' => $batchKey . ':' . $id,
                'chat' => $id, 'iterations' => $selection[$id]['iterations'], 'component' => $selection[$id]['component'], 'status' => 'pending',
                'created_at' => gmdate('c')];
            $state['jobs'][] = $job;
            $entry['job'] = $job;
            $changed = true;
        }
        unset($entry);
    } elseif ($action === 'claim-job') {
        if ($argc !== 5 || !preg_match('/^[A-Za-z0-9_.:-]{1,128}$/', $argv[3]) || !preg_match('/^[a-f0-9]{32}$/i', $argv[4])) {
            throw new InvalidArgumentException('claim-job requires worker-id and job-id');
        }
        $result = ['claimed' => false, 'job' => null];
        foreach ($state['jobs'] as &$job) {
            if (($job['id'] ?? null) !== $argv[4] || ($job['status'] ?? null) !== 'pending'
                || !is_string($job['component'] ?? null)
                || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,119}$/', $job['component'])) {
                continue;
            }
            $job['status'] = 'running';
            $job['worker'] = $argv[3];
            $job['claimed_at'] = gmdate('c');
            $changed = true;
            $result = ['claimed' => true, 'job' => $job];
            break;
        }
        unset($job);
    } elseif ($action === 'claim-ready') {
        if ($argc !== 4 || !preg_match('/^[A-Za-z0-9_.:-]{1,128}$/', $argv[3])) {
            throw new InvalidArgumentException('claim-ready requires worker-id');
        }
        $result = ['claimed' => false, 'job' => null];
        foreach ($state['jobs'] as &$job) {
            if ($job['status'] !== 'pending' || !is_string($job['component'] ?? null)
                || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,119}$/', $job['component'])) {
                continue;
            }
            $job['status'] = 'running';
            $job['worker'] = $argv[3];
            $job['claimed_at'] = gmdate('c');
            $changed = true;
            $result = ['claimed' => true, 'job' => $job];
            break;
        }
        unset($job);
    } elseif ($action === 'claim') {
        if ($argc !== 4 || !preg_match('/^[A-Za-z0-9_.:-]{1,128}$/', $argv[3])) {
            throw new InvalidArgumentException('claim requires worker-id');
        }
        $result = ['claimed' => false, 'job' => null];
        foreach ($state['jobs'] as &$job) {
            if ($job['status'] !== 'pending') {
                continue;
            }
            $job['status'] = 'running';
            $job['worker'] = $argv[3];
            $job['claimed_at'] = gmdate('c');
            $changed = true;
            $result = ['claimed' => true, 'job' => $job];
            break;
        }
        unset($job);
    } elseif ($action === 'complete') {
        if ($argc !== 6 || !in_array($argv[5], ['succeeded', 'failed', 'blocked'], true)) {
            throw new InvalidArgumentException('complete requires job-id worker-id succeeded|failed');
        }
        $result = ['completed' => false];
        foreach ($state['jobs'] as &$job) {
            if ($job['id'] === $argv[3] && $job['status'] === 'running'
                && ($job['worker'] ?? null) === $argv[4]) {
                $job['status'] = $argv[5];
                $job['completed_at'] = gmdate('c');
                $changed = true;
                $result = ['completed' => true, 'job' => $job];
                break;
            }
        }
        unset($job);
    } elseif ($action === 'recover') {
        if ($argc !== 4 || !ctype_digit($argv[3]) || (int) $argv[3] < 60 || (int) $argv[3] > 86400) {
            throw new InvalidArgumentException('recover requires stale-seconds (60..86400)');
        }
        $cutoff = time() - (int) $argv[3];
        $recovered = [];
        foreach ($state['jobs'] as &$job) {
            if ($job['status'] !== 'running') {
                continue;
            }
            $claimed = strtotime((string) ($job['claimed_at'] ?? ''));
            if ($claimed === false || $claimed > $cutoff) {
                continue;
            }
            // Never replay a potentially executed browser action automatically.
            $job['status'] = 'needs_review';
            $job['recovery_reason'] = 'worker_timeout_execution_unknown';
            $job['recovered_at'] = gmdate('c');
            $recovered[] = $job['id'];
            $changed = true;
        }
        unset($job);
        $result = ['recovered' => $recovered, 'count' => count($recovered)];
    } elseif ($action === 'cancel') {
        if ($argc !== 4) {
            throw new InvalidArgumentException('cancel requires job-id');
        }
        $found = false;
        foreach ($state['jobs'] as &$job) {
            if ($job['id'] === $argv[3] && $job['status'] === 'pending') {
                $job['status'] = 'cancelled';
                $changed = true;
                $found = true;
                break;
            }
        }
        unset($job);
        $result = ['cancelled' => $found];
    } elseif ($action === 'list' && $argc === 3) {
        $result = $state;
    } else {
        throw new InvalidArgumentException('Unknown queue action or arguments');
    }
    if ($changed) {
        $tmp = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
        try {
            if (file_put_contents($tmp, json_encode($state, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)) === false) {
                throw new RuntimeException('Unable to write queue');
            }
            if (!rename($tmp, $path)) {
                throw new RuntimeException('Unable to replace queue');
            }
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(2);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
