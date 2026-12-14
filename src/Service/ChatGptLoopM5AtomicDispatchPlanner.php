<?php

declare(strict_types=1);

namespace App\Looping\Service;

final class ChatGptLoopM5AtomicDispatchPlanner
{
    public function plan(array $cutoverGate, string $stage, array $state): array
    {
        if (($cutoverGate['m5OptInEligible'] ?? false) !== true) {
            return $this->blocked('M5_ATOMIC_DISPATCH_CUTOVER_GATE_CLOSED');
        }

        $preview = $this->preview($stage, $state);
        if (!$preview['ok']) {
            return $this->blocked($preview['status']);
        }

        $plan = $preview['candidate'];
        $plan['authorityMode'] = 'm5_opt_in';

        return ['ok' => true, 'status' => 'M5_ATOMIC_DISPATCH_PLAN_READY', 'authoritative' => false, 'runtimeEffect' => 'none', 'stage' => $stage, 'runnerExecutionPlan' => $plan];
    }

    /** Pure planning: never returns a runnerExecutionPlan or dispatch authority. */
    public function preview(string $stage, array $state): array
    {
        $taskId = $this->string($state['taskId'] ?? $state['task_id'] ?? null);
        $targetId = $this->string($state['targetId'] ?? $state['target_id'] ?? null);
        $chatId = $this->string($state['chatId'] ?? $state['chat_id'] ?? null);
        $ports = $state['ports'] ?? null;
        if ($ports !== [9224] || $targetId === null || preg_match('/^[A-Fa-f0-9]{32}$/D', $targetId) !== 1) {
            return $this->previewBlocked('M5_ATOMIC_EXACT_VISIBLE_TARGET_REQUIRED');
        }
        if ($chatId !== null && preg_match('/^[A-Fa-f0-9-]{36}$/D', $chatId) !== 1) {
            return $this->previewBlocked('M5_ATOMIC_CHAT_ID_INVALID');
        }
        if ($stage === 'prompt_submit' && (preg_match('/^[a-f0-9]{64}$/D', (string) ($state['draftHash'] ?? '')) !== 1)) {
            return $this->previewBlocked('M5_ATOMIC_SUBMIT_EVIDENCE_REQUIRED');
        }
        $timeoutMs = max(250, min(10000, (int) ($state['timeoutMs'] ?? 3000)));

        $plan = match ($stage) {
            // Browser creation remains a separately supervised step; binding is read-only.
            'chat_bind' => $this->contract('read_.browser.chatgpt.composer.preflight', [
                'ports' => $ports,
                'expectedTargetId' => $targetId,
                'timeoutMs' => $timeoutMs,
            ], 'read'),
            'composer_preflight' => $targetId === null ? null : $this->contract(
                'read_.browser.chatgpt.composer.preflight',
                ['ports' => $ports, 'expectedTargetId' => $targetId, 'timeoutMs' => $timeoutMs],
                'read',
            ),
            'prompt_draft' => $chatId === null || $this->string($state['draftText'] ?? null) === null ? null : $this->contract(
                'write.browser.session.input.draft',
                ['ports' => $ports, 'expectedTargetId' => $targetId, 'draftText' => $this->string($state['draftText']), 'allowOverwrite' => ($state['allowOverwrite'] ?? false) === true, 'confirmDraft' => true, 'timeoutMs' => $timeoutMs],
                'write',
            ),
            'prompt_submit' => $chatId === null || $this->string($state['draftHash'] ?? null) === null || !is_int($state['draftLength'] ?? null) || $state['draftLength'] < 1 ? null : $this->contract(
                'write.browser.session.submit',
                array_filter(['ports' => $ports, 'expectedTargetId' => $targetId, 'expectedDraftHash' => $this->string($state['draftHash'] ?? null), 'expectedDraftLength' => is_numeric($state['draftLength'] ?? null) ? (int) $state['draftLength'] : null, 'confirmSubmit' => true, 'timeoutMs' => $timeoutMs], static fn (mixed $value): bool => $value !== null),
                'write',
            ),
            'answer_watch' => $this->capture('read_.browser.chatgpt.watch.probe', $taskId, $chatId, $targetId, $ports, $timeoutMs, $state),
            'answer_settle' => $this->capture('read_.browser.chatgpt.answer.settle', $taskId, $chatId, $targetId, $ports, $timeoutMs, $state),
            'message_capture' => $this->capture('read_.browser.chatgpt.message.capture', $taskId, $chatId, $targetId, $ports, $timeoutMs, $state),
            default => null,
        };

        if ($plan === null) {
            return $this->previewBlocked('M5_ATOMIC_DISPATCH_STATE_INCOMPLETE');
        }

        return ['ok' => true, 'status' => 'M5_ATOMIC_DISPATCH_PREVIEW_READY', 'authoritative' => false, 'runtimeEffect' => 'none', 'stage' => $stage, 'candidate' => $plan];
    }

    /**
     * Preview one completed watch call in the consumer's existing step budget.
     * No dispatch, binding changes, or completion authority is granted here.
     * The caller supplies the state used to plan that exact observation.
     */
    public function previewWatchTransition(array $state, array $receipt, int $remainingSteps): array
    {
        $remaining = max(0, $remainingSteps - 1);
        $result = static fn (string $status, ?string $stage = null, array $cursor = [], ?array $candidate = null): array => [
            'status' => $status, 'authoritative' => false, 'runtimeEffect' => 'none',
            'remainingSteps' => $remaining, 'nextStage' => $stage, 'cursor' => $cursor,
            'candidate' => $candidate,
        ];
        if ($remainingSteps <= 0) return $result('WATCH_BUDGET_EXHAUSTED');
        $plan = $this->preview('answer_watch', $state);
        $args = $plan['candidate']['arguments'] ?? [];
        if (!$plan['ok'] || ($args['requireChatId'] ?? false) !== true
            || !array_key_exists('baselineAssistantHash', $state)) {
            return $result('WATCH_STATE_INCOMPLETE');
        }
        $selected = $receipt['selected'] ?? [];
        $context = $receipt['context_update'] ?? [];
        $probe = $receipt['probe'] ?? [];
        $decision = $receipt['decision'] ?? [];
        if (($receipt['ok'] ?? false) !== true || !is_array($selected) || !is_array($context)
            || !is_array($probe) || !is_array($decision)) return $result('WATCH_OBSERVATION_REJECTED');
        if (($selected['id'] ?? null) !== $args['expectedTargetId']
            || ($selected['port'] ?? null) !== $args['ports'][0]
            || ($selected['chat_id'] ?? null) !== $args['preferredChatId']
            || ($context['chatId'] ?? null) !== $args['preferredChatId']) {
            return $result('WATCH_IDENTITY_MISMATCH');
        }
        $attempt = $args['attempt'] ?? 0;
        if (($probe['attempt'] ?? null) !== $attempt || ($context['attempt'] ?? null) !== $attempt + 1) {
            return $result('WATCH_CURSOR_MISMATCH');
        }
        $cursor = ['attempt' => $context['attempt']];
        foreach ([
            'previousAssistantHash' => 'lastSeenAssistantHash', 'previousTextLength' => 'lastSeenTextLength',
            'previousTailHash' => 'lastSeenTailHash', 'previousOutlineHash' => 'lastSeenOutlineHash',
            'previousOutlineSectionCount' => 'lastSeenOutlineSectionCount', 'previousScrollHeight' => 'lastSeenScrollHeight',
            'lastProgressAt' => 'lastProgressAt',
        ] as $key => $source) {
            if (!array_key_exists($source, $context)) return $result('WATCH_CURSOR_INCOMPLETE');
            $cursor[$key] = $context[$source];
        }
        if (!array_key_exists('latest_assistant_hash', $probe)
            || $probe['latest_assistant_hash'] !== $cursor['previousAssistantHash']) {
            return $result('WATCH_CURSOR_MISMATCH');
        }
        $next = array_replace($state, $cursor);
        if (!$this->preview('answer_watch', $next)['ok']) return $result('WATCH_CURSOR_INVALID');
        if ($remaining === 0) return $result('WATCH_BUDGET_EXHAUSTED', null, $cursor);
        $action = $decision['next_action'] ?? null;
        if (!in_array($action, ['WAIT_AND_PROBE', 'RUN_STABLE_CAPTURE'], true)) {
            return $result('WATCH_DECISION_REVIEW_REQUIRED', null, $cursor);
        }
        $hash = $cursor['previousAssistantHash'];
        $ready = $action === 'RUN_STABLE_CAPTURE' && is_string($hash) && $hash !== ''
            && $hash !== $state['baselineAssistantHash'];
        $stage = $ready ? 'answer_settle' : 'answer_watch';
        $candidate = $this->preview($stage, $next)['candidate'];
        return $result($ready ? 'WATCH_SETTLE_CANDIDATE' : 'WATCH_CONTINUE_CANDIDATE', $stage, $cursor, $candidate);
    }

    private function capture(string $tool, ?string $taskId, ?string $chatId, ?string $targetId, array $ports, int $timeoutMs, array $state): ?array
    {
        if ($taskId === null || $targetId === null) return null;

        $arguments = ['ports' => $ports, 'preferredChatId' => $chatId, 'expectedTargetId' => $targetId, 'expectedTaskId' => $taskId, 'requireChatId' => $chatId !== null, 'maxMessages' => max(1, min(100, (int) ($state['maxMessages'] ?? 30))), 'timeoutMs' => $timeoutMs];
        if ($tool === 'read_.browser.chatgpt.watch.probe') {
            $arguments['phase'] = 'reply_watch';
            $arguments['taskClass'] = $state['taskClass'] ?? 'normal_answer';
            // The consumer retains a fixed interaction baseline and the cursor
            // from its last accepted observation. Never reset the cursor here.
            foreach (['sentAt', 'baselineAssistantHash', 'previousAssistantHash', 'previousTailHash', 'previousOutlineHash', 'lastProgressAt'] as $key) {
                if (!isset($state[$key])) continue;
                if (!is_string($state[$key]) || trim($state[$key]) === '') return null;
                $arguments[$key] = $state[$key];
            }
            foreach (['attempt', 'previousTextLength', 'previousOutlineSectionCount', 'previousScrollHeight'] as $key) {
                if (!isset($state[$key])) continue;
                $value = $state[$key];
                $maximum = $key === 'attempt' ? 1000 : 9007199254740991;
                if (!is_int($value) || $value < 0 || $value > $maximum) return null;
                $arguments[$key] = $value;
            }
        }
        if ($tool === 'read_.browser.chatgpt.answer.settle') {
            $arguments['readinessProfile'] = $state['readinessProfile'] ?? 'rc_gate';
            $arguments['requireComposerSendMode'] = true;
            if ($this->string($state['baselineAssistantHash'] ?? null) !== null) $arguments['baselineAssistantHash'] = $this->string($state['baselineAssistantHash']);
        }

        return $this->contract($tool, array_filter($arguments, static fn (mixed $value): bool => $value !== null), 'read');
    }

    private function contract(string $tool, array $arguments, string $mutation): array
    {
        return ['tool' => $tool, 'arguments' => $arguments, 'mutation' => $mutation];
    }

    private function previewBlocked(string $status): array
    {
        return ['ok' => false, 'status' => $status, 'authoritative' => false, 'runtimeEffect' => 'none', 'candidate' => null];
    }

    private function blocked(string $status): array
    {
        return ['ok' => false, 'status' => $status, 'authoritative' => false, 'runtimeEffect' => 'none', 'runnerExecutionPlan' => null];
    }

    private function string(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
