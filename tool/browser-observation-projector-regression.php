<?php

declare(strict_types=1);

use App\Looping\Service\ChatGptLoopBrowserObservationProjector;

require dirname(__DIR__) . '/src/Service/ChatGptLoopBrowserObservationProjector.php';

$projector = new ChatGptLoopBrowserObservationProjector();

$ready = $projector->project(
    ['status' => 'LIKELY_STABLE', 'decision' => ['next_action' => 'RUN_STABLE_CAPTURE']],
    ['status' => 'READY_FOR_STABLE_CAPTURE', 'next_action' => 'RUN_PRE_ASK_CAPTURE'],
);
assert($ready['state'] === 'ready_for_capture');
assert($ready['readyForCapture'] === true);

$wait = $projector->project(
    ['status' => 'STREAMING_NO_RECENT_PROGRESS', 'decision' => ['next_action' => 'WAIT_AND_PROBE', 'next_probe_after_ms' => 9000]],
    ['status' => 'STREAMING_NO_RECENT_PROGRESS', 'next_action' => 'WAIT_AND_PROBE'],
);
assert($wait['state'] === 'wait');
assert($wait['nextProbeAfterMs'] === 3000);

$stale = $projector->project(
    ['status' => 'LIKELY_STABLE', 'probe' => ['busy' => false, 'composer_stop_control_mode' => 'not_found', 'composer_action_mode' => 'send', 'messages' => [], 'latest_assistant' => null]],
    ['status' => 'STREAMING_NO_RECENT_PROGRESS'],
);
assert($stale['state'] === 'stale_or_empty_binding');
assert($stale['quietEmptyBinding'] === true);

// Probe-only diagnostics must not turn missing observations into parity or authority.
$probeReady = ['ok' => true, 'status' => 'READY_FOR_STABLE_CAPTURE'];
$probeWait = ['ok' => true, 'status' => 'STREAMING_NO_RECENT_PROGRESS'];
$legacyReady = ['ok' => true, 'status' => 'READY_FOR_STABLE_CAPTURE'];
$legacyWait = ['ok' => true, 'status' => 'STREAMING_NO_RECENT_PROGRESS'];
$authorityReady = ['readyForCapture' => true, 'quietEmptyBinding' => false];
$authorityWait = ['readyForCapture' => false, 'quietEmptyBinding' => false];
$authorityStale = ['readyForCapture' => false, 'quietEmptyBinding' => true];
$probeEmpty = ['ok' => true, 'status' => 'LIKELY_STABLE', 'probe' => [
    'busy' => false, 'composer_stop_control_mode' => 'not_found',
    'composer_action_mode' => 'send', 'messages' => [], 'latest_assistant' => null,
]];
foreach ([
    [$probeReady, $legacyReady, $authorityReady, 'MATCH', 'ready_for_capture'],
    [$probeWait, $legacyReady, $authorityReady, 'DIFFERENT', 'wait'],
    [$probeWait, $legacyWait, $authorityWait, 'MATCH', 'wait'],
    [$probeEmpty, $legacyWait, $authorityStale, 'MATCH', 'stale_or_empty_binding'],
    [$probeReady, $legacyReady, ['readyForCapture' => true, 'quietEmptyBinding' => true], 'MATCH', 'ready_for_capture'],
    [[], $legacyReady, $authorityReady, 'INCOMPLETE', 'wait'],
    [$probeReady, [], $authorityReady, 'INCOMPLETE', 'ready_for_capture'],
    [$probeReady, $legacyReady, [], 'INCOMPLETE', 'ready_for_capture'],
    [$probeWait, $legacyWait, ['readyForCapture' => false], 'INCOMPLETE', 'wait'],
    [['ok' => false, 'status' => 'READY_FOR_STABLE_CAPTURE'], $legacyReady, $authorityReady, 'INCOMPLETE', 'ready_for_capture'],
] as [$probe, $step, $authority, $status, $state]) {
    $comparison = $projector->compareProbeOnly($probe, $step, $authority);
    assert($comparison['status'] === $status);
    assert($comparison['candidateState'] === $state);
    assert($comparison['authoritative'] === false);
    assert($comparison['runtimeEffect'] === 'none');
    assert(($comparison['legacyEffectiveState'] === null) === ($status === 'INCOMPLETE'));
}

fwrite(STDOUT, "OK: browser observation projector regression passed.\n");
