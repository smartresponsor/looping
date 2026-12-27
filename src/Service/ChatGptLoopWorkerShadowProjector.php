<?php

declare(strict_types=1);

namespace App\Looping\Service;

/**
 * Offline/shadow projection of a Worker MCP consumer view into Looping.
 *
 * Ownership stays where the approved architecture puts it:
 * Looping -> Worker MCP -> Worker Facade -> Console MCP -> provider sessions.
 * Console MCP owns execution authority and provider observation, the facade
 * projects capabilities, Worker MCP consumes them and maintains orchestration
 * state, and Looping retains exclusive engineering task completion authority.
 *
 * This projector is deliberately not a transport, provider parser, execution
 * runtime or dispatcher. It accepts an already-obtained Worker MCP public
 * session view (plain array, e.g. from a fixture or a future read-only
 * handoff), correlates task/session/turn identities, validates the corrected
 * cursor/evidence invariant, and returns a non-authoritative shadow state
 * with a bounded poll plan and a deterministic recovery action. Provider
 * turn settlement is at most a completion candidate for Looping's own
 * verification; it never decides engineering task completion here, and no
 * production activation or automatic dispatch is possible through it.
 */
final class ChatGptLoopWorkerShadowProjector
{
    private const DISPOSITIONS = ['observed', 'bounded', 'fail_closed', 'unavailable'];
    private const TURNS = [
        'not_observed', 'running', 'waiting_input', 'waiting_approval',
        'rate_limited', 'settled', 'interrupted', 'failed', 'unsupported', 'unknown',
    ];
    private const EVIDENCE_KINDS = [
        'process.observed', 'session.observed', 'turn.started', 'turn.progress',
        'hook.stop', 'turn.waiting_input', 'turn.waiting_approval',
        'turn.rate_limited', 'turn.settled', 'turn.interrupted', 'turn.failed',
        'turn.unsupported', 'turn.unknown', 'diagnostic',
    ];
    private const FORBIDDEN_KEYS = [
        'text', 'message', 'content', 'transcript', 'argv', 'env', 'url', 'path',
        'token', 'secret', 'cookie', 'authorization', 'password', 'prompt',
        'stdout', 'stderr', 'command', 'verified_complete', 'api_key', 'access_token',
    ];
    private const UUID = '/^([0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}|00000000-0000-0000-0000-000000000000|ffffffff-ffff-ffff-ffff-ffffffffffff)$/i';

    /**
     * @param array{
     *     task?: array{task_ref?: mixed, binding_id?: mixed, session_ref?: mixed, turn_ref?: mixed},
     *     worker?: array<string, mixed>,
     *     budget?: array{max_polls?: mixed, page_limit?: mixed, polls_used?: mixed},
     *     mode?: mixed,
     *     production?: mixed
     * } $snapshot
     *
     * @return array<string, mixed>
     */
    public function project(array $snapshot): array
    {
        $task = is_array($snapshot['task'] ?? null) ? $snapshot['task'] : [];
        $worker = is_array($snapshot['worker'] ?? null) ? $snapshot['worker'] : [];
        $budget = is_array($snapshot['budget'] ?? null) ? $snapshot['budget'] : [];

        $identity = [
            'taskRef' => $this->stringOrNull($task['task_ref'] ?? null),
            'bindingId' => $this->uuidOrNull($worker['bindingId'] ?? null),
            'sessionRef' => $this->uuidOrNull($worker['sessionRef'] ?? null),
            'streamGeneration' => $this->uuidOrNull($worker['streamGeneration'] ?? null),
            'turnRef' => $this->uuidOrNull($worker['turnRef'] ?? null),
        ];
        $disposition = $this->stringOrNull($worker['disposition'] ?? null);
        $reason = $this->stringOrNull($worker['reason'] ?? null);
        $turn = $this->stringOrNull($worker['turn'] ?? null);
        $evidence = is_array($worker['evidence'] ?? null) ? array_values($worker['evidence']) : null;
        $pollPlan = $this->pollPlan($budget);

        $base = [
            'ok' => true,
            'status' => 'WORKER_SHADOW_PROJECTED',
            'mode' => 'shadow',
            'authoritative' => false,
            'productionActivation' => false,
            'automaticDispatch' => false,
            'taskCompletion' => 'not_decided_by_worker_observation',
            'completionCandidate' => false,
            'identity' => $identity + ['correlated' => false],
            'observation' => [
                'disposition' => $disposition,
                'reason' => $reason,
                'turn' => $turn,
                'evidenceCount' => $evidence === null ? 0 : count($evidence),
                'lastSequence' => $this->lastSequence($evidence),
            ],
            'pollPlan' => $pollPlan,
        ];

        if (($snapshot['production'] ?? false) === true || ($snapshot['mode'] ?? null) === 'production') {
            return $this->resolve($base, 'production_not_authorized', 'shadow_only_no_production_activation', 'none');
        }
        if ($pollPlan['valid'] !== true) {
            return $this->resolve($base, 'invalid_budget', 'fix_bounded_poll_budget', 'none');
        }
        if ($this->containsForbiddenKey($worker)) {
            return $this->resolve($base, 'contract_violation', 'discard_and_refresh_worker_view', 'refresh_then_poll');
        }
        if (!$this->correlated($task, $identity, $turn, $disposition)) {
            return $this->resolve($base, 'identity_mismatch', 'reconcile_task_session_turn_identity', 'refresh_then_poll');
        }
        $base['identity']['correlated'] = true;

        $session = $this->stringOrNull($worker['session'] ?? null);
        $process = $this->stringOrNull($worker['process'] ?? null);
        if (!in_array($disposition, self::DISPOSITIONS, true) || !in_array($turn, self::TURNS, true)
            || !in_array($session, ['bound', 'disconnected', 'auth_required', 'unsupported', 'unknown'], true)
            || !in_array($process, ['alive', 'exited', 'absent', 'reused', 'unknown'], true)
            || ($reason !== null && strlen($reason) > 64)
            || (($disposition === 'fail_closed' || $disposition === 'unavailable')
                && ($turn !== 'unknown' || $identity['turnRef'] !== null))
            || !$this->consistentEvidence($worker, $disposition, $evidence)) {
            return $this->resolve($base, 'contract_violation', 'discard_and_refresh_worker_view', 'refresh_then_poll');
        }

        if ($disposition === 'fail_closed' || $disposition === 'unavailable') {
            // Corrected Worker MCP contract: a cleared cursor carries no
            // evidence, and a successful refresh in the same generation
            // restarts polling from the beginning of the available window.
            $state = $reason === 'unavailable' || $disposition === 'unavailable' ? 'unavailable' : 'fail_closed';
            $action = $reason === 'rebind' || ($worker['rebindRequired'] ?? false) === true
                ? 'rebind_session_then_refresh'
                : 'refresh_then_poll_from_window_start';

            return $this->resolve($base, $state, $action, 'refresh_then_poll');
        }
        if (($worker['rebindRequired'] ?? false) === true) {
            return $this->resolve($base, 'rebind_required', 'rebind_session_then_refresh', 'refresh_then_poll');
        }

        if (in_array($session, ['auth_required', 'disconnected', 'unsupported'], true)) {
            return $this->resolve($base, 'unavailable', 'wait_for_session_then_refresh', 'refresh_then_poll');
        }
        if (in_array($process, ['absent', 'exited', 'reused'], true) && $turn !== 'settled') {
            return $this->resolve($base, 'interrupted', 'reconcile_interrupted_turn_without_redispatch', 'refresh_then_poll');
        }

        $remaining = $pollPlan['pollsRemaining'];
        switch ($turn) {
            case 'waiting_input':
                return $this->resolve($base, 'waiting_input', 'wait_for_input', 'poll_within_budget');
            case 'waiting_approval':
                return $this->resolve($base, 'waiting_approval', 'wait_for_approval', 'poll_within_budget');
            case 'rate_limited':
                return $this->resolve($base, 'rate_limited', 'wait_rate_limit_then_poll', 'poll_within_budget');
            case 'interrupted':
            case 'failed':
                return $this->resolve($base, 'interrupted', 'reconcile_interrupted_turn_without_redispatch', 'refresh_then_poll');
            case 'unsupported':
            case 'unknown':
                return $this->resolve($base, 'unavailable', 'refresh_then_poll_from_window_start', 'refresh_then_poll');
            case 'settled':
                $candidate = $this->hasKind($evidence, 'turn.settled', $identity['turnRef']);
                $base['completionCandidate'] = $candidate;

                return $this->resolve(
                    $base,
                    $candidate ? 'settled_candidate' : 'settled_without_evidence',
                    $candidate ? 'verify_completion_in_looping'
                        : ($remaining === 0 ? 'wait_next_poll_cycle' : 'poll_for_settlement_evidence'),
                    $candidate || $remaining === 0 ? 'none' : 'poll_within_budget',
                );
            default: // running, not_observed
                if ($remaining === 0) {
                    return $this->resolve($base, 'bounded_poll_budget', 'wait_next_poll_cycle', 'none');
                }

                return $this->resolve($base, 'waiting_turn', 'poll_within_budget', 'poll_within_budget');
        }
    }

    /**
     * @param array<string, mixed> $base
     *
     * @return array<string, mixed>
     */
    private function resolve(array $base, string $shadowState, string $nextAction, string $recovery): array
    {
        $base['shadowState'] = $shadowState;
        $base['nextAction'] = $nextAction;
        $base['recovery'] = $recovery;
        if ($recovery !== 'poll_within_budget') {
            $base['pollPlan']['pollsRemaining'] = $recovery === 'refresh_then_poll'
                ? $base['pollPlan']['maxPolls']
                : $base['pollPlan']['pollsRemaining'];
        }

        return $base;
    }

    /**
     * @param array<string, mixed> $task
     * @param array<string, ?string> $identity
     */
    private function correlated(array $task, array $identity, ?string $turn, ?string $disposition): bool
    {
        if ($identity['taskRef'] === null || strlen((string) $identity['taskRef']) > 128 || $identity['bindingId'] === null
            || $identity['sessionRef'] === null || $identity['streamGeneration'] === null) {
            return false;
        }
        $expectedBinding = $this->uuidOrNull($task['binding_id'] ?? null);
        $expectedSession = $this->uuidOrNull($task['session_ref'] ?? null);
        $expectedTurn = $this->uuidOrNull($task['turn_ref'] ?? null);
        if ($expectedBinding === null || $expectedSession === null) {
            return false;
        }
        if (!hash_equals(strtolower($expectedBinding), strtolower((string) $identity['bindingId']))
            || !hash_equals(strtolower($expectedSession), strtolower((string) $identity['sessionRef']))) {
            return false;
        }
        if ($disposition === 'fail_closed' || $disposition === 'unavailable') {
            // The corrected contract publishes turn unknown / turnRef null
            // when closed; binding and session correlation above is what
            // authorizes the deterministic refresh recovery.
            return $identity['turnRef'] === null;
        }
        if ($expectedTurn !== null) {
            // A named turn must be the observed turn; a settled/running turn
            // without its reference is not correlated enough to act on.
            if ($identity['turnRef'] === null
                || !hash_equals(strtolower($expectedTurn), strtolower((string) $identity['turnRef']))) {
                return false;
            }
        } elseif (in_array($turn, ['running', 'settled', 'waiting_input', 'waiting_approval', 'rate_limited'], true)
            && $identity['turnRef'] === null) {
            return false;
        }

        return true;
    }

    /**
     * Cursor and evidence are one consistent pair in the corrected contract:
     * a cleared cursor (including every fail-closed view) carries no
     * evidence, sequences are consecutive, references unique, kinds known.
     *
     * @param array<string, mixed> $worker
     * @param ?list<mixed> $evidence
     */
    private function consistentEvidence(array $worker, ?string $disposition, ?array $evidence): bool
    {
        if ($evidence === null || count($evidence) > 64) {
            return false;
        }
        $cursor = $worker['cursor'] ?? null;
        if ($cursor !== null && (!is_string($cursor) || $cursor === '' || strlen($cursor) > 512)) {
            return false;
        }
        if (($cursor === null || $disposition === 'fail_closed' || $disposition === 'unavailable')
            && $evidence !== []) {
            return false;
        }
        if (($disposition === 'fail_closed' || $disposition === 'unavailable') && $cursor !== null) {
            return false;
        }
        $refs = [];
        $previous = null;
        foreach ($evidence as $item) {
            if (!is_array($item)) {
                return false;
            }
            $ref = $this->uuidOrNull($item['evidenceRef'] ?? null);
            $kind = $this->stringOrNull($item['kind'] ?? null);
            $sequence = $item['sequence'] ?? null;
            if ($ref === null || isset($refs[strtolower($ref)])
                || !in_array($kind, self::EVIDENCE_KINDS, true)
                || !is_int($sequence) || $sequence < 1
                || ($previous !== null && $sequence !== $previous + 1)) {
                return false;
            }
            $refs[strtolower($ref)] = true;
            $previous = $sequence;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $budget
     *
     * @return array{valid: bool, maxPolls: int, pageLimit: int, pollsUsed: int, pollsRemaining: int, bounded: bool}
     */
    private function pollPlan(array $budget): array
    {
        $maxPolls = $budget['max_polls'] ?? 4;
        $pageLimit = $budget['page_limit'] ?? 32;
        $pollsUsed = $budget['polls_used'] ?? 0;
        $valid = is_int($maxPolls) && $maxPolls >= 1 && $maxPolls <= 8
            && is_int($pageLimit) && $pageLimit >= 1 && $pageLimit <= 64
            && is_int($pollsUsed) && $pollsUsed >= 0;
        $maxPolls = is_int($maxPolls) ? max(0, min(8, $maxPolls)) : 0;
        $pageLimit = is_int($pageLimit) ? max(0, min(64, $pageLimit)) : 0;
        $pollsUsed = is_int($pollsUsed) ? max(0, $pollsUsed) : 0;

        return [
            'valid' => $valid,
            'maxPolls' => $maxPolls,
            'pageLimit' => $pageLimit,
            'pollsUsed' => $pollsUsed,
            'pollsRemaining' => max(0, $maxPolls - $pollsUsed),
            'bounded' => true,
        ];
    }

    /** @param ?list<mixed> $evidence */
    private function hasKind(?array $evidence, string $kind, ?string $turnRef): bool
    {
        foreach ($evidence ?? [] as $item) {
            if ($turnRef !== null && is_array($item) && ($item['kind'] ?? null) === $kind
                && $this->uuidOrNull($item['turnRef'] ?? null) !== null
                && hash_equals(strtolower($turnRef), strtolower($item['turnRef']))) {
                return true;
            }
        }

        return false;
    }

    /** @param ?list<mixed> $evidence */
    private function lastSequence(?array $evidence): ?int
    {
        if ($evidence === null || $evidence === []) {
            return null;
        }
        $last = $evidence[array_key_last($evidence)];

        return is_array($last) && is_int($last['sequence'] ?? null) ? $last['sequence'] : null;
    }

    /** @param array<string, mixed> $value */
    private function containsForbiddenKey(array $value, int $depth = 0): bool
    {
        if ($depth > 6) {
            return false;
        }
        foreach ($value as $key => $child) {
            if (in_array((string) $key, self::FORBIDDEN_KEYS, true)) {
                return true;
            }
            if (is_array($child) && $this->containsForbiddenKey($child, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function uuidOrNull(mixed $value): ?string
    {
        return is_string($value) && preg_match(self::UUID, $value) === 1 ? $value : null;
    }
}
