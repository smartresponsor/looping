<?php

declare(strict_types=1);

namespace App\Looping\Service;

final class ChatGptLoopActionMarkerRouter
{
    private const CONTINUING = ['continue','next','go','do it','commit','commit and continue','commit and next','fix fail and continue','fix fail and go','fix fail and next','fix fail and commit','fix fail, commit and continue','fix blocker and continue','recheck and continue'];

    // Port of the pinned Console classifier cf3d9a0dbc83dcc779654d8851d7fe7075cbc0b0.
    // This remains a non-authoritative shadow classifier.
    private const SIGNAL_PATTERNS = [
        'fail' => [
            '~\\bFAIL(?:ED|ING)?\\b~i',
            '~\\bfail(?:ed|ing|ure)?\\b~i',
            '~\\berror\\b~i',
            '~\\binvalid\\b~i',
            '~\\bincomplete\\b~i',
            '~\\bfailed\\s+gate\\b~i',
            '~\\bexit\\s+code\\s*[1-9]\\d*\\b~i',
        ],
        'blocker' => [
            '~\\bblocker\\b~i',
            '~\\bblocked\\b~i',
            '~\\bcannot\\s+proceed\\b~i',
            '~\\bcan\'t\\s+proceed\\b~i',
        ],
        'gate' => [
            '~\\bcomposer\\s+qa\\b~i',
            '~\\bphpunit\\b~i',
            '~\\bphpstan\\b~i',
            '~\\blint\\b~i',
            '~\\btest(?:s)?\\b~i',
            '~\\bgate(?:s)?\\b~i',
        ],
        'dirty' => [
            '~\\bdirty\\s+(?:worktree|workspace|tree)\\b~i',
            '~\\buncommitted\\b~i',
            '~\\bnot\\s+committed\\b~i',
            '~\\bcommit\\s+needed\\b~i',
            '~\\bneeds?\\s+commit\\b~i',
        ],
        'commit' => [
            '~\\bcommit\\s+(?:created|made|done|exists|recorded)\\b~i',
            '~\\bcommitted\\b~i',
            '~\\bsigned\\s+commit\\b~i',
            '~\\bcommit:\\s*[a-f0-9]{7,40}\\b~i',
            '~\\b[a-f0-9]{7,40}\\s+[—-]\\s+~i',
        ],
        'clean' => [
            '~\\bworkspace\\s+clean\\b~i',
            '~\\bworktree\\s+clean\\b~i',
            '~\\bgit\\s+status\\s+clean\\b~i',
            '~\\bnothing\\s+to\\s+commit\\b~i',
        ],
        'green' => [
            '~\\bPASS(?:ED)?\\b~i',
            '~\\bgreen\\b~i',
            '~\\bok\\b~i',
            '~\\bsuccess(?:ful)?\\b~i',
            '~\\bgates?\\s+green\\b~i',
        ],
        'next' => [
            '~\\bnext\\s+(?:action|step|iteration)\\b~i',
            '~\\bcontinue\\s+(?:with|to)\\b~i',
            '~\\bgo\\s+next\\b~i',
        ],
        'question' => [
            '~\\bwhich\\s+(?:option|one)\\b~i',
            '~\\bwhat\\s+should\\b~i',
            '~\\bshould\\s+i\\b~i',
            '~\\bdo\\s+you\\s+want\\b~i',
            '~\\bplease\\s+confirm\\b~i',
            '~\\boption\\s+[12ab]\\b~i',
            '~\\b(?:a|1)\\s+or\\s+(?:b|2)\\b~i',
            '~\\b(?:что|какой|какую|какое)\\s+(?:выбрать|делать|сделать)\\b~iu',
            '~\\bнужно\\s+ли\\s+(?:мне\\s+)?\\b~iu',
            '~\\bследует\\s+ли\\s+(?:мне\\s+)?\\b~iu',
            '~\\bподтвердите\\b~iu',
        ],
        'human' => [
            '~^(?:status\\s*[:=-]\\s*)?human\\s+(?:decision|input|approval)\\s+required[.!]?\\s*$~im',
            '~\\bhuman\\s+(?:decision|input|approval)\\s+is\\s+required\\b~i',
            '~\\brequires?\\s+(?:a\\s+)?human\\s+(?:decision|input|approval)\\b~i',
            '~^(?:status\\s*[:=-]\\s*)?user\\s+(?:decision|input|approval)\\s+required[.!]?\\s*$~im',
            '~\\buser\\s+(?:decision|input|approval)\\s+is\\s+required\\b~i',
            '~\\brequires?\\s+(?:the\\s+)?user(?:\'s)?\\s+(?:decision|input|approval)\\b~i',
            '~\\bproduct\\s+decision\\s+is\\s+required\\b~i',
            '~\\brequires?\\s+(?:a\\s+)?product\\s+decision\\b~i',
            '~\\barchitectural\\s+decision\\s+is\\s+required\\b~i',
            '~\\brequires?\\s+(?:an\\s+)?architectural\\s+decision\\b~i',
            '~\\bneed(?:s|ed)?\\s+(?:the\\s+)?user(?:\'s)?\\s+(?:decision|input|approval)\\b~i',
            '~\\brequires?\\s+(?:explicit\\s+)?approval\\b~i',
            '~\\bcannot\\s+safely\\s+(?:choose|decide|proceed)\\b~i',
        ],
        'done' => [
            '~\\boriginal\\s+(?:specification|task|scope)\\s+(?:is\\s+)?(?:complete|completed|done)\\b~i',
            '~\\ball\\s+(?:requested\\s+)?(?:scope|work|items)\\s+(?:is\\s+)?(?:complete|completed|done)\\b~i',
            '~\\bno\\s+remaining\\s+(?:work|items|tasks|action)\\b~i',
            '~\\btask\\s+(?:is\\s+)?(?:complete|completed|done)\\b~i',
        ],
    ];

    private const RESOLVED_FAIL_LINE_PATTERNS = [
        '~\\bno\\s+fails?\\b~i',
        '~\\bno\\s+failures?\\b~i',
        '~\\bwithout\\s+failures?\\b~i',
        '~\\bno\\s+errors?\\b~i',
        '~\\bnon[- ]fail(?:ing|ed)?\\b~i',
        '~\\b(?:did|does|do|is|are|was|were|has|have)\\s+not\\s+fail(?:ed|ing)?\\b~i',
        '~\\bnot\\s+(?:an?\\s+)?(?:fail|failure|error|blocker)\\b~i',
        '~\\b(?:fail|failure|error|blocker)\\s*[:=]\\s*0\\b~i',
        '~\\b(?:no|without)\\s+(?:current\\s+)?(?:active\\s+)?(?:fail|failure|error|blocker)(?:\\s*\\/\\s*(?:fail|failure|error|blocker))?\\b~i',
        '~(?:нет|отсутствует|отсутствуют)\\s+(?:текущ(?:его|их)\\s+)?(?:active\\s+)?(?:fail|failure|error|blocker)(?:\\s*\\/\\s*(?:fail|failure|error|blocker))?~iu',
        '~(?:fail|failure|error|blocker)(?:\\s*\\/\\s*(?:fail|failure|error|blocker))?.{0,48}(?:evidence\\s+)?(?:нет|отсутствует|отсутствуют)~iu',
        '~\\b(?:fail|failure|error|blocker)(?:\\s*\\/\\s*(?:fail|failure|error|blocker))?\\b.{0,48}\\b(?:absent|none|not\\s+present)\\b~i',
        '~\\b(?:historical|retrospective|earlier|prior|previous)\\b.{0,120}\\b(?:fail|failure|error|blocker|blocked)\\b~i',
        '~\\b(?:fail|failure|error|blocker|blocked)\\b.{0,120}\\b(?:historical|retrospective|earlier|prior|previous)\\b~i',
        '~(?:историческ\\w*|ретроспектив\\w*|ранее|раньше|предыдущ\\w*).{0,120}\\b(?:fail|failure|error|blocker|blocked)\\b~iu',
        '~\\b(?:fail|failure|error|blocker|blocked)\\b.{0,120}(?:историческ\\w*|ретроспектив\\w*|ранее|раньше|предыдущ\\w*)~iu',
        '~\\b(?:fail|failure|error|blocker)(?:[-/ ](?:fail|failure|error|blocker))?\\b.{0,96}\\b(?:hardening|routing|filter(?:ing)?|suppression|coverage)\\b.{0,120}\\b(?:present|implemented|complete|green|excludes?|removes?|removed|verified|passes?)\\b~i',
        '~\\b(?:hardening|routing|filter(?:ing)?|suppression|coverage)\\b.{0,96}\\b(?:fail|failure|error|blocker)(?:[-/ ](?:fail|failure|error|blocker))?\\b.{0,120}\\b(?:present|implemented|complete|green|excludes?|removes?|removed|verified|passes?)\\b~i',
        '~\\b(?:decision|round|marker|status)\\b.{0,80}\\bfix\\s+(?:fail|blocker)(?:\\s+and\\s+(?:continue|go|next|commit))?\\b~i',
        '~\\b(?:previous|prior|earlier|first)\\s+(?:decision|round|marker|status)\\b.{0,80}\\b(?:fail|blocker|blocked)\\b~i',
        '~\\b(?:fail|failure|error|blocker)\\b.{0,48}\\b(?:fixed|resolved|repaired|closed|cleared|eliminated|gone)\\b~i',
        '~\\b(?:fixed|resolved|repaired|closed|cleared|eliminated)\\b.{0,48}\\b(?:fail|failure|error|blocker)\\b~i',
        '~\\b(?:fail|failure|error|blocker)\\b.{0,48}(?:исправлен|исправлена|исправлено|устран[её]н|устранена|устранено|закрыт|закрыта|закрыто)~iu',
        '~(?:исправлен|исправлена|исправлено|устран[её]н|устранена|устранено|закрыт|закрыта|закрыто).{0,48}\\b(?:fail|failure|error|blocker)\\b~iu',
        '~\\bfail[- ]closed\\b~i',
        '~\\bfalse\\s+settle\\s+(?:fixed|resolved|eliminated|устран[её]н)\\b~iu',
    ];

    public function classify(string $text): array
    {
        $text = trim($text);
        $signals = $this->signals($text);
        $has = static fn(string $name): bool => ($signals[$name] ?? 0) > 0;
        $marker = 'recheck and continue';
        $confidence = 0.66;

        if ($text === '') {
            $confidence = 0.78;
        } elseif (preg_match('/^(?:status\\s*[:=-]\\s*)?DONE[.!]?\\s*$/im', $text) === 1) {
            // A canonical terminal proposal still requires independent completion verification.
            $marker = 'done';
            $confidence = 0.99;
        } elseif ($has('human')) {
            $marker = 'human decision required';
            $confidence = 0.96;
        } elseif ($has('fail') && $has('dirty')) {
            $marker = 'fix fail, commit and continue';
            $confidence = 0.94;
        } elseif ($has('fail')) {
            $marker = 'fix fail and continue';
            $confidence = ($has('commit') || $has('gate')) ? 0.92 : 0.86;
        } elseif ($has('blocker')) {
            $marker = 'fix blocker and continue';
            $confidence = 0.84;
        } elseif ($has('question')) {
            $marker = 'recheck and continue';
            $confidence = 0.74;
        } elseif ($has('done') && $has('green') && $has('clean') && $has('commit')) {
            $marker = 'done';
            $confidence = 0.91;
        } elseif ($has('green') && $has('next')) {
            $marker = 'next';
            $confidence = 0.86;
        } elseif ($has('green')) {
            $marker = 'continue';
            $confidence = 0.80;
        } elseif ($has('commit')) {
            $marker = 'commit and continue';
            $confidence = 0.78;
        }

        return [
            'ok' => true,
            'status' => $marker,
            'marker' => $marker,
            'authoritative' => false,
            'terminalCandidate' => in_array($marker, ['done','human decision required'], true),
            'continue' => in_array($marker, self::CONTINUING, true),
            'replyBackRequired' => !in_array($marker, ['done','human decision required'], true),
            'confidence' => $confidence,
            'signals' => $signals,
        ];
    }

    public function normalize(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        $normalized = preg_replace('/\s+/', ' ', str_replace(['_','.','-'], ' ', strtolower(trim($value))));
        if (!is_string($normalized) || $normalized === '') return null;
        if (in_array($normalized, [...self::CONTINUING,'human decision required','done'], true)) return $normalized;

        return match ($normalized) {
            'green','allow','correct and continue','attention','go next' => 'continue',
            'do fix','red' => 'fix fail and continue',
            'recheck','wait','retry' => 'recheck and continue',
            'complete','completed','task done' => 'done',
            default => null,
        };
    }

    private function signals(string $text): array
    {
        $active = $this->activeIssueSegments($text);
        $signals = [];
        foreach (self::SIGNAL_PATTERNS as $name => $patterns) {
            $signals[$name] = in_array($name, ['fail', 'blocker'], true)
                ? array_sum(array_map(fn (string $segment): int => $this->count($segment, $patterns), $active))
                : $this->count($text, $patterns);
        }
        return $signals;
    }

    private function activeIssueSegments(string $text): array
    {
        $segments = preg_split('/(?:\\r?\\n)|(?<=[.!?;])\\s+|\\s+(?:but|however|yet|though|although|но|однако|зато)\\s+/iu', $text) ?: [];
        return array_values(array_filter(array_map('trim', $segments), static function (string $segment): bool {
            if ($segment === '') return false;
            foreach (self::RESOLVED_FAIL_LINE_PATTERNS as $pattern) {
                if (preg_match($pattern, $segment) === 1) return false;
            }
            return true;
        }));
    }

    private function count(string $text, array $patterns): int
    {
        $count = 0;
        foreach ($patterns as $pattern) {
            $matched = preg_match_all($pattern, $text, $matches);
            if (is_int($matched) && $matched > 0) $count += $matched;
        }
        return $count;
    }
}
