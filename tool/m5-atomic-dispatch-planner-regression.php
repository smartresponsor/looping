<?php

declare(strict_types=1);

use App\Looping\Service\ChatGptLoopM5AtomicDispatchPlanner;

require dirname(__DIR__) . '/src/Service/ChatGptLoopM5AtomicDispatchPlanner.php';

$planner = new ChatGptLoopM5AtomicDispatchPlanner();
$closed = $planner->plan(['m5OptInEligible' => false], 'chat_bind', []);
assert($closed['status'] === 'M5_ATOMIC_DISPATCH_CUTOVER_GATE_CLOSED');
assert($closed['runnerExecutionPlan'] === null);
$gate = ['m5OptInEligible' => true];
$base = ['ports' => [9224], 'targetId' => str_repeat('a', 32),
    'chatId' => '6afa61bc-fad0-83ea-8cb9-cdba1ac0a043','taskId' => 'm5-test'];
$bind = $planner->plan($gate, 'chat_bind', $base);
assert($bind['runnerExecutionPlan']['tool'] === 'read_.browser.chatgpt.composer.preflight');
assert($bind['runnerExecutionPlan']['mutation'] === 'read');
assert($bind['runnerExecutionPlan']['arguments']['ports'] === [9224]);
assert($bind['runnerExecutionPlan']['arguments']['expectedTargetId'] === str_repeat('a', 32));
$draft = $planner->plan($gate, 'prompt_draft', $base + ['draftText' => 'hello']);
assert($draft['runnerExecutionPlan']['tool'] === 'write.browser.session.input.draft');
assert($draft['runnerExecutionPlan']['arguments']['confirmDraft'] === true);
$submit = $planner->plan($gate, 'prompt_submit', $base + ['draftHash' => str_repeat('b', 64), 'draftLength' => 5]);
assert($submit['runnerExecutionPlan']['tool'] === 'write.browser.session.submit');
assert($submit['runnerExecutionPlan']['arguments']['confirmSubmit'] === true);
$watch = $planner->plan($gate, 'answer_watch', $base);
assert($watch['runnerExecutionPlan']['tool'] === 'read_.browser.chatgpt.watch.probe');
assert($watch['runnerExecutionPlan']['arguments']['expectedTargetId'] === str_repeat('a', 32));
assert($watch['runnerExecutionPlan']['arguments']['taskClass'] === 'normal_answer');
// The watch cursor is consumer-owned; optional fields retain exact values.
$cursor = [
    'sentAt' => '2026-12-13T10:00:00Z',
    'baselineAssistantHash' => str_repeat('b', 64),
    'previousAssistantHash' => str_repeat('c', 64),
    'previousTailHash' => str_repeat('d', 64),
    'previousOutlineHash' => str_repeat('e', 64),
    'lastProgressAt' => '2026-12-13T10:00:01Z',
    'attempt' => 2,
    'previousTextLength' => 0,
    'previousOutlineSectionCount' => 3,
    'previousScrollHeight' => 640,
];
$watchWithCursor = $planner->preview('answer_watch', $base + $cursor);
assert($watchWithCursor['ok'] === true);
foreach ($cursor as $key => $value) {
    assert($watchWithCursor['candidate']['arguments'][$key] === $value);
    assert(!array_key_exists($key, $watch['runnerExecutionPlan']['arguments']));
}
assert($watchWithCursor['candidate']['arguments']['preferredChatId'] === $base['chatId']);
assert($watchWithCursor['candidate']['arguments']['expectedTargetId'] === $base['targetId']);
assert($watchWithCursor['candidate']['arguments']['requireChatId'] === true);
assert($planner->plan([], 'answer_watch', $base + $cursor)['runnerExecutionPlan'] === null);
foreach ([
    ['attempt' => -1], ['attempt' => 1001], ['attempt' => '2'],
    ['previousTextLength' => -1], ['previousScrollHeight' => 9007199254740992],
    ['previousOutlineSectionCount' => 1.5], ['baselineAssistantHash' => ' '],
    ['previousTailHash' => false],
] as $invalid) {
    assert($planner->preview('answer_watch', $base + $invalid)['candidate'] === null);
}
$initialWatch = $planner->preview('answer_watch', $base + ['attempt' => 0, 'baselineAssistantHash' => null]);
assert($initialWatch['candidate']['arguments']['attempt'] === 0);
assert(!array_key_exists('baselineAssistantHash', $initialWatch['candidate']['arguments']));
$settleWithCursor = $planner->preview('answer_settle', $base + $cursor);
assert($settleWithCursor['candidate']['arguments']['baselineAssistantHash'] === $cursor['baselineAssistantHash']);
assert(!array_key_exists('attempt', $settleWithCursor['candidate']['arguments']));
$settle = $planner->plan($gate, 'answer_settle', $base);
assert($settle['runnerExecutionPlan']['tool'] === 'read_.browser.chatgpt.answer.settle');
foreach ([[9223], [9222,9223], [9223,9224], []] as $ports) {
    $deny = $planner->plan($gate, 'chat_bind', array_replace($base, ['ports'=>$ports]));
    assert($deny['status'] === 'M5_ATOMIC_EXACT_VISIBLE_TARGET_REQUIRED');
}
assert($planner->plan($gate, 'chat_bind', array_replace($base, ['targetId'=>'unsafe']))['ok'] === false);
assert($planner->plan($gate, 'prompt_submit', array_replace($base, ['draftHash'=>null]))['ok'] === false);
assert($planner->plan($gate, 'prompt_submit', array_replace($base, ['draftLength'=>0]))['ok'] === false);
assert($planner->plan($gate, 'prompt_draft', array_replace($base, ['chatId'=>null,'draftText'=>'hello']))['ok'] === false);
assert($planner->plan($gate, 'prompt_draft', [])['ok'] === false);
foreach ([
    'chat_bind' => $base,
    'composer_preflight' => $base,
    'prompt_draft' => $base + ['draftText' => 'hello'],
    'prompt_submit' => $base + ['draftHash' => str_repeat('b', 64), 'draftLength' => 5],
    'answer_watch' => $base,
    'answer_settle' => $base,
    'message_capture' => $base,
] as $stage => $state) {
    $preview = $planner->preview($stage, $state);
    assert($preview['ok'] === true);
    assert($preview['status'] === 'M5_ATOMIC_DISPATCH_PREVIEW_READY');
    assert($preview['authoritative'] === false && $preview['runtimeEffect'] === 'none');
    assert(!array_key_exists('runnerExecutionPlan', $preview));
    assert(!array_key_exists('authorityMode', $preview['candidate']));
    assert($planner->plan([], $stage, $state)['runnerExecutionPlan'] === null);
    assert($planner->plan($gate, $stage, $state)['runnerExecutionPlan'] === $preview['candidate'] + ['authorityMode' => 'm5_opt_in']);
}
foreach (['chat_bind', 'prompt_submit', 'unknown'] as $stage) {
    $preview = $planner->preview($stage, []);
    assert($preview['ok'] === false && $preview['candidate'] === null);
    assert(!array_key_exists('runnerExecutionPlan', $preview));
    assert($preview['status'] === $planner->plan($gate, $stage, [])['status']);
}
// Consumer-only transition: exact target, fixed baseline and one charged watch step.
$watchState = $base + ['baselineAssistantHash' => str_repeat('b', 64), 'attempt' => 0];
$receipt = [
    'ok' => true, 'selected' => ['id' => $base['targetId'], 'chat_id' => $base['chatId'], 'port' => 9224],
    'probe' => ['attempt' => 0, 'latest_assistant_hash' => str_repeat('c', 64)],
    'context_update' => ['chatId' => $base['chatId'], 'attempt' => 1,
        'lastSeenAssistantHash' => str_repeat('c', 64), 'lastSeenTextLength' => 10,
        'lastSeenTailHash' => null, 'lastSeenOutlineHash' => 'outline',
        'lastSeenOutlineSectionCount' => 1, 'lastSeenScrollHeight' => 500, 'lastProgressAt' => null],
    'decision' => ['next_action' => 'WAIT_AND_PROBE'],
];
$transition = $planner->previewWatchTransition($watchState, $receipt, 120);
assert($transition['status'] === 'WATCH_CONTINUE_CANDIDATE' && $transition['remainingSteps'] === 119);
assert($transition['candidate']['arguments']['attempt'] === 1);
assert($transition['candidate']['arguments']['baselineAssistantHash'] === $watchState['baselineAssistantHash']);
assert($transition['candidate']['arguments']['previousAssistantHash'] === $receipt['probe']['latest_assistant_hash']);
assert(!isset($transition['candidate']['arguments']['previousTailHash']));
assert($transition['authoritative'] === false && $transition['runtimeEffect'] === 'none');
assert(!isset($transition['runnerExecutionPlan']) && !isset($transition['candidate']['authorityMode']));
$secondState = array_replace($watchState, $transition['cursor']);
$second = array_replace_recursive($receipt, ['probe' => ['attempt' => 1],
    'context_update' => ['attempt' => 2], 'decision' => ['next_action' => 'RUN_STABLE_CAPTURE']]);
$ready = $planner->previewWatchTransition($secondState, $second, $transition['remainingSteps']);
assert($ready['status'] === 'WATCH_SETTLE_CANDIDATE' && $ready['remainingSteps'] === 118);
assert($ready['candidate']['tool'] === 'read_.browser.chatgpt.answer.settle');
assert($ready['candidate']['arguments']['baselineAssistantHash'] === $watchState['baselineAssistantHash']);
foreach ([null, $watchState['baselineAssistantHash']] as $hash) {
    $stale = array_replace_recursive($second, ['probe' => ['latest_assistant_hash' => $hash],
        'context_update' => ['lastSeenAssistantHash' => $hash]]);
    assert($planner->previewWatchTransition($secondState, $stale, 2)['status'] === 'WATCH_CONTINUE_CANDIDATE');
}
foreach ([
    ['selected' => ['id' => str_repeat('f', 32)]], ['selected' => ['port' => 9223]],
    ['selected' => ['chat_id' => null]], ['context_update' => ['chatId' => 'other']],
] as $wrong) {
    $denied = $planner->previewWatchTransition($watchState, array_replace_recursive($receipt, $wrong), 3);
    assert($denied['status'] === 'WATCH_IDENTITY_MISMATCH' && $denied['candidate'] === null && $denied['cursor'] === []);
}
assert($planner->previewWatchTransition($watchState, $second, 3)['status'] === 'WATCH_CURSOR_MISMATCH');
assert($planner->previewWatchTransition($watchState, array_replace($receipt, ['ok' => false]), 3)['status'] === 'WATCH_OBSERVATION_REJECTED');
assert($planner->previewWatchTransition($base, $receipt, 3)['status'] === 'WATCH_STATE_INCOMPLETE');
assert($planner->previewWatchTransition($watchState, $receipt, 1)['candidate'] === null);
assert($planner->previewWatchTransition($watchState, $receipt, 0)['remainingSteps'] === 0);
assert($planner->previewWatchTransition($watchState, array_replace($receipt, ['decision' => ['next_action' => 'RETRY_SUBMIT']]), 3)['candidate'] === null);

// Exercise the actual existing shadow artifact CLI, not only the planner.
$inputFile = tempnam(sys_get_temp_dir(), 'watch-input-');
$outputFile = tempnam(sys_get_temp_dir(), 'watch-output-');
assert(is_string($inputFile) && is_string($outputFile));
$shadowInput = ['probe' => $receipt, 'step' => ['ok' => true, 'status' => 'WAITING'],
    'authoritative' => ['readyForCapture' => false, 'quietEmptyBinding' => false]];
$runCapture = static function (array $input) use ($inputFile, $outputFile): array {
    file_put_contents($inputFile, json_encode($input, JSON_THROW_ON_ERROR));
    $process = proc_open([PHP_BINARY, __DIR__ . '/browser-observation-shadow-capture.php',
        '--input=' . $inputFile, '--output=' . $outputFile],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    assert(is_resource($process));
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    assert(proc_close($process) === 0, $stderr);
    $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
    assert(array_keys($result) === ['ok', 'status', 'parityStatus', 'state', 'output']);
    return json_decode(file_get_contents($outputFile), true, 512, JSON_THROW_ON_ERROR);
};
try {
    $oldArtifact = $runCapture($shadowInput);
    assert(!array_key_exists('watchTransitionPreview', $oldArtifact));
    $watchContext = ['state' => $watchState, 'remainingStepsBeforeProbe' => 120,
        'observedArguments' => $planner->preview('answer_watch', $watchState)['candidate']['arguments']];
    $exactArtifact = $runCapture($shadowInput + ['watchContext' => $watchContext]);
    $summary = $exactArtifact['watchTransitionPreview'];
    assert($summary['status'] === 'WATCH_CONTINUE_CANDIDATE' && $summary['remainingSteps'] === 119);
    assert($summary['actualRequestMatchesCandidate'] === true && $summary['authoritative'] === false);
    assert($summary['runtimeEffect'] === 'none' && !array_key_exists('candidate', $summary));
    unset($exactArtifact['watchTransitionPreview'], $exactArtifact['capturedAt'], $oldArtifact['capturedAt']);
    assert($exactArtifact === $oldArtifact);
    unset($watchContext['observedArguments']['ports']);
    $legacyArtifact = $runCapture($shadowInput + ['watchContext' => $watchContext]);
    assert($legacyArtifact['watchTransitionPreview']['actualRequestMatchesCandidate'] === false);
    $wrongTarget = array_replace_recursive($shadowInput, ['probe' => ['selected' => ['port' => 9223]]]);
    assert($runCapture($wrongTarget + ['watchContext' => $watchContext])['watchTransitionPreview']['status'] === 'WATCH_IDENTITY_MISMATCH');
    assert($runCapture($shadowInput + ['watchContext' => []])['watchTransitionPreview']['status'] === 'WATCH_CONTEXT_INVALID');
    $watchContext['remainingStepsBeforeProbe'] = 1;
    assert($runCapture($shadowInput + ['watchContext' => $watchContext])['watchTransitionPreview']['status'] === 'WATCH_BUDGET_EXHAUSTED');
} finally {
    unlink($inputFile);
    unlink($outputFile);
}

fwrite(STDOUT, "OK: M5 strict visible target planner and independent preview regression passed.\n");
