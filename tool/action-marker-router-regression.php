<?php

declare(strict_types=1);

use App\Looping\Service\ChatGptLoopActionMarkerRouter;

require dirname(__DIR__) . '/src/Service/ChatGptLoopActionMarkerRouter.php';

// PCRE compilation or execution warnings are regression failures, not skipped rules.
set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $severity, $file, $line);
});
$router = new ChatGptLoopActionMarkerRouter();

$failDirty = $router->classify('PHPUnit failed. Worktree is dirty and needs commit.');
assert($failDirty['marker'] === 'fix fail, commit and continue');

$resolved = $router->classify('Previous failure fixed. PHPUnit passed and workspace clean. Continue with the next step.');
assert($resolved['marker'] === 'next');
assert($resolved['signals']['fail'] === 0);

$human = $router->classify('An architectural decision is required before proceeding.');
assert($human['marker'] === 'human decision required');

$done = $router->classify('Task complete. PHPUnit passed. Workspace clean. Signed commit created.');
assert($done['marker'] === 'done');
assert($done['terminalCandidate'] === true);

$commit = $router->classify('Signed commit created.');
assert($commit['marker'] === 'commit and continue');

$unknown = $router->classify('Inspected repository state.');
assert($unknown['marker'] === 'recheck and continue');

assert($router->normalize('COMPLETE') === 'done');
assert($router->normalize('go_next') === 'continue');
assert($router->normalize('red') === 'fix fail and continue');

// Source-pinned regression cases from Console MCP ff43b7cddeeeab826f7add81b1bb346a95b6f7de.
// These are marker/zero-signal expectations, not proof of completed task or dispatch authority.
$cases = json_decode(<<<'JSON'
[
  {
    "name": "failDecision",
    "input": "Status RED: useful RC progress committed, but QA gate found blocker.\nCommit created: 8f86dcc — Fail closed on incomplete RC evidence\nWorkspace clean\ncomposer validate PASS\nphpstan PASS\ncomposer qa FAIL: phpunit-junit-gate.php reported incomplete or invalid PHPUnit JUnit report",
    "marker": "fix fail and continue",
    "zeros": []
  },
  {
    "name": "dirtyFail",
    "input": "composer qa FAIL\nWorktree dirty\nChanged files were not committed yet",
    "marker": "fix fail, commit and continue",
    "zeros": []
  },
  {
    "name": "greenNext",
    "input": "composer qa PASS\nphpunit PASS\nWorkspace clean\nNext action: continue with the next bounded RC evidence pass",
    "marker": "next",
    "zeros": []
  },
  {
    "name": "localGreen",
    "input": "composer qa PASS\nphpstan PASS\nWorkspace clean",
    "marker": "continue",
    "zeros": []
  },
  {
    "name": "doneReport",
    "input": "Original specification is complete\nAll requested scope complete\nCommit created: abcdef1\nWorkspace clean\ncomposer qa PASS\nNo remaining work",
    "marker": "done",
    "zeros": []
  },
  {
    "name": "canonicalDoneWithDiagnosticWords",
    "input": "DONE\nVerified worktree clean and git diff --check PASS.\nNo independent completion blocker remains; the completion verifier remains authoritative.",
    "marker": "done",
    "zeros": []
  },
  {
    "name": "questionReport",
    "input": "Which option should I choose, option 1 or option 2?",
    "marker": "recheck and continue",
    "zeros": []
  },
  {
    "name": "humanDecisionReport",
    "input": "This requires a product decision from the user before I can safely proceed. Which option should I implement?",
    "marker": "human decision required",
    "zeros": []
  },
  {
    "name": "retrospectiveMarkerMention",
    "input": "Round 1: not_ready on answer_capture because Runtime.evaluate failed.\nThe decision (continue / done / human decision required) is absent because gateway_decision was not reached.\nAfter fixing the technical failure, rerun the same soak until real decisions or an actual human decision required / verified completion boundary is reached.",
    "marker": "fix fail and continue",
    "zeros": [
      "human"
    ]
  },
  {
    "name": "retrospectiveDecisionMarker",
    "input": "First decision round completed: fix fail and continue.\nGates run:\nconsole_typecheck → PASS\nNext action: retry the bounded continuation; 2 decision slots remain.",
    "marker": "next",
    "zeros": [
      "fail",
      "blocker"
    ]
  },
  {
    "name": "explicitHistoricalNoActiveIssue",
    "input": "Status: GREEN / NEXT.\nsource hardening excludes retrospective lines like earlier decision fix fail and continue / earlier blocked state from active issue evidence;\nGate: console_typecheck → PASS\nРанее встречавшиеся decision/failure формулировки являются историческим evidence; текущего active fail/blocker evidence нет. Текущее состояние — green.\nNext action: continue the same bounded chat.",
    "marker": "next",
    "zeros": [
      "fail",
      "blocker"
    ]
  },
  {
    "name": "positiveFailBlockerHardening",
    "input": "Status: GREEN / NEXT.\nThe retrospective/negated fail-blocker hardening is present in the current source and regression coverage.\nHistorical fix fail/blocked-state wording is removed from active issue evidence before classification.\nCurrent green+next evidence therefore routes to next.\nGate: console_typecheck PASS.\nNext action: continue the bounded soak.",
    "marker": "next",
    "zeros": [
      "fail",
      "blocker"
    ]
  },
  {
    "name": "zeroIssueCounters",
    "input": "Status: GREEN / NEXT.\nDurable execution state advanced correctly: auto_iteration_count = 1, max_auto_iterations = 3, and round 1 was classified continue with fail=0, blocker=0, question=0, human=0.\nGate run this round: console_typecheck → PASS.\nNext action: continue the same bounded READ_ONLY soak.",
    "marker": "next",
    "zeros": [
      "fail",
      "blocker"
    ]
  },
  {
    "name": "negatedNonFailingDiagnostic",
    "input": "Status: GREEN / CONTINUE.\nA direct npm-test connector attempt first returned infrastructure HTTP 502; rerunning through the repository gate succeeded, so there is no repository defect from that event.\nOne non-failing diagnostic remains: Node emitted DEP0190. It did not fail the gate; under this READ_ONLY run it is only an unresolved technical finding.\nNext action: continue the next bounded READ_ONLY round while safe in-scope work remains.",
    "marker": "next",
    "zeros": [
      "fail",
      "blocker"
    ]
  },
  {
    "name": "mixedNegatedAndActiveIssue",
    "input": "The earlier diagnostic had no errors, but the current build failed with exit code 1.\nHistorical blocker coverage is green; however current execution is blocked and cannot proceed.",
    "marker": "fix fail and continue",
    "zeros": []
  },
  {
    "name": "resolvedLiveFailure",
    "input": "Status: reported fail исправлен, verification green, worktree clean.\nRuntime.evaluate / answer_capture: fixed and message capture now returns MESSAGES_CAPTURED.\nAdditional fail-closed settle hardening is complete; false settle eliminated.\nconsole_typecheck — PASS\nnpm_test — PASS\nNext action: continue the remaining bounded soak budget.",
    "marker": "next",
    "zeros": [
      "fail"
    ]
  },
  {
    "name": "proseQuestions",
    "input": "Что имеем? Stable continuation and green gates.\nЧто осталось? Capture the next bounded assistant artifact.\nGates: npm run typecheck PASS.\nNext action: continue the bounded soak.",
    "marker": "next",
    "zeros": [
      "question"
    ]
  },
  {
    "name": "negatedFailure",
    "input": "composer qa PASS without failures. No errors. Next action: go next.",
    "marker": "next",
    "zeros": [
      "fail"
    ]
  },
  {
    "name": "resolvedFailure",
    "input": "Reported fail fixed and verification green.\nWorkspace clean.\nconsole_smoke PASS.\nNext action: continue the remaining bounded soak.",
    "marker": "next",
    "zeros": [
      "fail"
    ]
  }
]
JSON, true, 512, JSON_THROW_ON_ERROR);
$differences = [];
foreach ($cases as $case) {
    $result = $router->classify($case['input']);
    if ($result['marker'] !== $case['marker']) {
        $differences[] = $case['name'] . ': expected ' . $case['marker'] . ', got ' . $result['marker'];
    }
    foreach ($case['zeros'] as $signal) {
        if ($result['signals'][$signal] !== 0) {
            $differences[] = $case['name'] . ': nonzero ' . $signal;
        }
    }
    assert($result['authoritative'] === false);
    assert($result['replyBackRequired'] === !in_array($result['marker'], ['done', 'human decision required'], true));
}
if ($differences !== []) {
    fwrite(STDERR, implode(PHP_EOL, $differences) . PHP_EOL);
    exit(1);
}
fwrite(STDOUT, "OK: 19 pinned Console marker regression cases passed.\n");

fwrite(STDOUT, "OK: action marker router regression passed.\n");
