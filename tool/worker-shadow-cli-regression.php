<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$run = static function (array $args, string $state = '') use ($root): array {
    $process = proc_open([PHP_BINARY, $root . '/bin/console', ...$args],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot run worker shadow command.');
    }
    fwrite($pipes[0], $state);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $out, $err];
};
$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$command = 'chatgpt-loop:worker-shadow';
[$code, $out] = $run([$command, '--help']);
$check($code === 0 && str_contains($out, $command), 'Help failed');

$bindingId = '11111111-1111-4111-8111-111111111111';
$sessionRef = '22222222-2222-4222-8222-222222222222';
$handoff = [
    'schema' => 'cmcp.worker-shadow-handoff/v1',
    'task' => [
        'task_ref' => 'task-546',
        'binding_id' => $bindingId,
        'session_ref' => $sessionRef,
        'turn_ref' => '44444444-4444-4444-8444-444444444444',
    ],
    'worker' => [
        'bindingId' => $bindingId,
        'sessionRef' => $sessionRef,
        'streamGeneration' => '33333333-3333-4333-8333-333333333333',
        'disposition' => 'observed',
        'reason' => null,
        'cursor' => 'cursor-2',
        'process' => 'alive',
        'session' => 'bound',
        'turn' => 'settled',
        'turnRef' => '44444444-4444-4444-8444-444444444444',
        'rebindRequired' => false,
        'evidence' => [
            ['evidenceRef' => '55555555-5555-4555-8555-000000000001', 'kind' => 'turn.started', 'sequence' => 1],
            ['evidenceRef' => '55555555-5555-4555-8555-000000000002', 'kind' => 'turn.settled', 'sequence' => 2, 'turnRef' => '44444444-4444-4444-8444-444444444444'],
        ],
    ],
    'budget' => ['max_polls' => 4, 'page_limit' => 32, 'polls_used' => 1],
];
[$code, $out, $err] = $run([$command], json_encode($handoff, JSON_THROW_ON_ERROR));
$payload = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
$check($code === 0 && $err === '' && $payload['ok'] === true, 'Shadow handoff failed');
$check($payload['shadowState'] === 'settled_candidate', 'Settlement must stay a candidate');
$check($payload['taskCompletion'] === 'not_decided_by_worker_observation', 'Completion authority leaked');
$check($payload['authoritative'] === false && $payload['automaticDispatch'] === false
    && $payload['productionActivation'] === false, 'Shadow authority changed');

// Fail-closed handoff is a valid shadow outcome, not a CLI failure.
$gapped = $handoff;
$gapped['worker'] = array_merge($handoff['worker'], [
    'disposition' => 'fail_closed', 'reason' => 'gap', 'cursor' => null,
    'turn' => 'unknown', 'turnRef' => null, 'evidence' => [],
]);
[$code, $out] = $run([$command], json_encode($gapped, JSON_THROW_ON_ERROR));
$payload = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
$check($code === 0 && $payload['shadowState'] === 'fail_closed'
    && $payload['nextAction'] === 'refresh_then_poll_from_window_start', 'Gap recovery failed');

foreach ([
    '[]',
    '{',
    str_repeat(' ', 1048577),
    json_encode(['schema' => 'other/v9', 'task' => [], 'worker' => []], JSON_THROW_ON_ERROR),
    json_encode(['task' => []], JSON_THROW_ON_ERROR),
] as $state) {
    [$code, $out] = $run([$command], $state);
    $payload = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
    $check($code === 1 && $payload['ok'] === false
        && $payload['status'] === 'WORKER_SHADOW_HANDOFF_INVALID', 'Invalid handoff accepted');
}
fwrite(STDOUT, "LOOPING_WORKER_SHADOW_CLI_PASS\n");
