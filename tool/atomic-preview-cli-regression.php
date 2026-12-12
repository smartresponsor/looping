<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$run = static function (array $args, string $state = '') use ($root): array {
    $process = proc_open([PHP_BINARY, $root . '/bin/console', ...$args],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot run atomic preview.');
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
$command = 'chatgpt-loop:atomic-preview';
[$code, $out] = $run([$command, '--help']);
$check($code === 0 && str_contains($out, $command), 'Help failed');
$base = ['ports' => [9224], 'targetId' => str_repeat('a', 32),
    'chatId' => '11111111-1111-1111-1111-111111111111', 'taskId' => 'fixture'];
foreach ([
    'chat_bind' => $base,
    'composer_preflight' => $base,
    'prompt_draft' => $base + ['draftText' => '<info>fixture</info>'],
    'prompt_submit' => $base + ['draftHash' => str_repeat('b', 64), 'draftLength' => 5],
    'answer_watch' => $base,
    'answer_settle' => $base,
    'message_capture' => $base,
] as $stage => $state) {
    [$code, $out, $err] = $run([$command, '--stage=' . $stage], json_encode($state, JSON_THROW_ON_ERROR));
    $payload = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
    $check($code === 0 && $err === '' && $payload['ok'] === true, "Preview failed: $stage");
    $check($payload['runtimeEffect'] === 'none' && $payload['authoritative'] === false, 'Authority changed');
    $check(!array_key_exists('runnerExecutionPlan', $payload) && !array_key_exists('authorityMode', $payload['candidate']), 'Dispatch envelope leaked');
    if ($stage === 'prompt_draft') {
        $check($payload['candidate']['arguments']['draftText'] === $state['draftText'], 'Output markup altered data');
    }
}
foreach ([
    [[$command], '{}', 'ATOMIC_PREVIEW_STAGE_REQUIRED'],
    [[$command, '--stage=chat_bind'], '[]', 'ATOMIC_PREVIEW_STATE_INVALID'],
    [[$command, '--stage=chat_bind'], '{', 'ATOMIC_PREVIEW_STATE_INVALID'],
    [[$command, '--stage=chat_bind'], str_repeat(' ', 1048577), 'ATOMIC_PREVIEW_STATE_INVALID'],
    [[$command, '--stage=chat_bind'], '{}', 'M5_ATOMIC_EXACT_VISIBLE_TARGET_REQUIRED'],
    [[$command, '--stage=prompt_submit'], json_encode($base), 'M5_ATOMIC_SUBMIT_EVIDENCE_REQUIRED'],
] as [$args, $state, $status]) {
    [$code, $out] = $run($args, $state);
    $payload = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
    $check($code === 1 && $payload['ok'] === false && $payload['status'] === $status, "Rejection failed: $status");
}
fwrite(STDOUT, "LOOPING_ATOMIC_PREVIEW_CLI_PASS\n");
