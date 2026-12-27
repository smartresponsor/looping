<?php

declare(strict_types=1);

use App\Looping\Service\ChatGptLoopWorkerShadowProjector;

require dirname(__DIR__) . '/src/Service/ChatGptLoopWorkerShadowProjector.php';

$bindingId = '11111111-1111-4111-8111-111111111111';
$sessionRef = '22222222-2222-4222-8222-222222222222';
$generation = '33333333-3333-4333-8333-333333333333';
$turnRef = '44444444-4444-4444-8444-444444444444';
$evidenceRef = static fn (int $n): string => sprintf('55555555-5555-4555-8555-%012d', $n);

$worker = static fn (array $overrides = []): array => array_merge([
    'bindingId' => $bindingId,
    'sessionRef' => $sessionRef,
    'streamGeneration' => $generation,
    'disposition' => 'observed',
    'reason' => null,
    'cursor' => 'cursor-2',
    'process' => 'alive',
    'session' => 'bound',
    'turn' => 'running',
    'turnRef' => $turnRef,
    'rebindRequired' => false,
    'evidence' => [
        ['evidenceRef' => $evidenceRef(1), 'kind' => 'turn.started', 'sequence' => 1],
        ['evidenceRef' => $evidenceRef(2), 'kind' => 'turn.progress', 'sequence' => 2],
    ],
], $overrides);

$snapshot = static fn (array $workerView, array $overrides = []): array => array_merge([
    'task' => [
        'task_ref' => 'task-546',
        'binding_id' => $bindingId,
        'session_ref' => $sessionRef,
        'turn_ref' => $turnRef,
    ],
    'worker' => $workerView,
    'budget' => ['max_polls' => 4, 'page_limit' => 32, 'polls_used' => 1],
], $overrides);

$projector = new ChatGptLoopWorkerShadowProjector();
$check = static function (array $result, string $state, string $nextAction): void {
    assert($result['status'] === 'WORKER_SHADOW_PROJECTED');
    assert($result['mode'] === 'shadow');
    assert($result['authoritative'] === false);
    assert($result['productionActivation'] === false);
    assert($result['automaticDispatch'] === false);
    assert($result['taskCompletion'] === 'not_decided_by_worker_observation');
    assert($result['shadowState'] === $state, $result['shadowState']);
    assert($result['nextAction'] === $nextAction, $result['nextAction']);
    assert($result['pollPlan']['bounded'] === true);
    assert(!array_key_exists('verified_complete', $result));
};

// Running turn: correlated identities, bounded polling continues.
$running = $projector->project($snapshot($worker()));
$check($running, 'waiting_turn', 'poll_within_budget');
assert($running['identity']['correlated'] === true);
assert($running['identity']['taskRef'] === 'task-546');
assert($running['pollPlan']['pollsRemaining'] === 3);
assert($running['completionCandidate'] === false);

// Waiting states are explicit and never dispatch.
$check($projector->project($snapshot($worker(['turn' => 'waiting_input']))), 'waiting_input', 'wait_for_input');
$check($projector->project($snapshot($worker(['turn' => 'waiting_approval']))), 'waiting_approval', 'wait_for_approval');
$check($projector->project($snapshot($worker(['turn' => 'rate_limited']))), 'rate_limited', 'wait_rate_limit_then_poll');
$check(
    $projector->project($snapshot($worker(['turn' => 'interrupted']))),
    'interrupted',
    'reconcile_interrupted_turn_without_redispatch',
);
$check(
    $projector->project($snapshot($worker(['session' => 'auth_required']))),
    'unavailable',
    'wait_for_session_then_refresh',
);

// Settlement is only a candidate for Looping verification, never completion.
$settled = $projector->project($snapshot($worker([
    'turn' => 'settled',
    'evidence' => [
        ['evidenceRef' => $evidenceRef(1), 'kind' => 'turn.started', 'sequence' => 1],
        ['evidenceRef' => $evidenceRef(2), 'kind' => 'turn.settled', 'sequence' => 2, 'turnRef' => '44444444-4444-4444-8444-444444444444'],
    ],
])));
$check($settled, 'settled_candidate', 'verify_completion_in_looping');
assert($settled['completionCandidate'] === true);

foreach ([[], ['turnRef' => '99999999-9999-4999-8999-999999999999']] as $uncorrelated) {
    $historical = $projector->project($snapshot($worker([
        'turn' => 'settled',
        'evidence' => [['evidenceRef' => $evidenceRef(2), 'kind' => 'turn.settled', 'sequence' => 2] + $uncorrelated],
    ])));
    $check($historical, 'settled_without_evidence', 'poll_for_settlement_evidence');
    assert($historical['completionCandidate'] === false);
}

$settledBare = $projector->project($snapshot($worker(['turn' => 'settled'])));
$check($settledBare, 'settled_without_evidence', 'poll_for_settlement_evidence');
assert($settledBare['completionCandidate'] === false);

// Fail-closed after a gap: deterministic refresh recovery in the same
// generation, no stale evidence, no completion candidate.
$gapped = $projector->project($snapshot($worker([
    'disposition' => 'fail_closed',
    'reason' => 'gap',
    'cursor' => null,
    'turn' => 'unknown',
    'turnRef' => null,
    'evidence' => [],
])));
$check($gapped, 'fail_closed', 'refresh_then_poll_from_window_start');
assert($gapped['identity']['correlated'] === true);
assert($gapped['recovery'] === 'refresh_then_poll');
assert($gapped['pollPlan']['pollsRemaining'] === 4);
assert($gapped['completionCandidate'] === false);

$unavailable = $projector->project($snapshot($worker([
    'disposition' => 'fail_closed',
    'reason' => 'unavailable',
    'cursor' => null,
    'turn' => 'unknown',
    'turnRef' => null,
    'evidence' => [],
])));
$check($unavailable, 'unavailable', 'refresh_then_poll_from_window_start');

// Stale evidence beside a cleared cursor violates the corrected contract.
$stale = $projector->project($snapshot($worker(['cursor' => null])));
$check($stale, 'contract_violation', 'discard_and_refresh_worker_view');
assert($stale['completionCandidate'] === false);

// Identity mismatch fails closed in shadow, including a foreign turn.
$foreign = $snapshot($worker());
$foreign['task']['turn_ref'] = '66666666-6666-4666-8666-666666666666';
$check($projector->project($foreign), 'identity_mismatch', 'reconcile_task_session_turn_identity');
$foreignSession = $snapshot($worker());
$foreignSession['task']['session_ref'] = '66666666-6666-4666-8666-666666666666';
$check($projector->project($foreignSession), 'identity_mismatch', 'reconcile_task_session_turn_identity');

// Bounded budget: exhaustion waits for the next cycle, it is not completion,
// and out-of-range budgets are rejected instead of clamped.
$exhausted = $projector->project($snapshot(
    $worker(['disposition' => 'bounded', 'reason' => 'poll_budget']),
    ['budget' => ['max_polls' => 4, 'page_limit' => 32, 'polls_used' => 4]],
));
$check($exhausted, 'bounded_poll_budget', 'wait_next_poll_cycle');
assert($exhausted['pollPlan']['pollsRemaining'] === 0);
$check(
    $projector->project($snapshot($worker(), ['budget' => ['max_polls' => 99, 'page_limit' => 32, 'polls_used' => 0]])),
    'invalid_budget',
    'fix_bounded_poll_budget',
);

// Production activation and provider payloads are refused in shadow mode.
$check(
    $projector->project($snapshot($worker(), ['production' => true])),
    'production_not_authorized',
    'shadow_only_no_production_activation',
);
$withSecret = $worker();
$withSecret['token'] = 'must-not-be-echoed';
$secretResult = $projector->project($snapshot($withSecret));
$check($secretResult, 'contract_violation', 'discard_and_refresh_worker_view');
assert(!str_contains((string) json_encode($secretResult), 'must-not-be-echoed'));

// The projector itself must not grow a transport, parser or dispatcher.
$source = (string) file_get_contents(dirname(__DIR__) . '/src/Service/ChatGptLoopWorkerShadowProjector.php');
foreach (['curl_', 'file_get_contents(', 'proc_open', 'shell_exec', 'ConsoleMcp', 'verified_complete\' => true'] as $marker) {
    assert(!str_contains($source, $marker), $marker);
}

fwrite(STDOUT, "OK: worker shadow integration regression passed.\n");
