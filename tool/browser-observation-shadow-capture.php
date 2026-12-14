<?php

declare(strict_types=1);

use App\Looping\Service\ChatGptLoopBrowserObservationProjector;
use App\Looping\Service\ChatGptLoopM5AtomicDispatchPlanner;

require dirname(__DIR__) . '/src/Service/ChatGptLoopBrowserObservationProjector.php';
require dirname(__DIR__) . '/src/Service/ChatGptLoopM5AtomicDispatchPlanner.php';

$options = getopt('', ['input:', 'output:']);
$inputPath = $options['input'] ?? null;
$outputPath = $options['output'] ?? null;
if (!is_string($inputPath) || !is_string($outputPath)) {
    fwrite(STDERR, "Usage: php tool/browser-observation-shadow-capture.php --input=<receipt.json> --output=<artifact.json>\n");
    exit(2);
}

$input = json_decode(file_get_contents($inputPath), true, 512, JSON_THROW_ON_ERROR);
$projector = new ChatGptLoopBrowserObservationProjector();
$probe = is_array($input['probe'] ?? null) ? $input['probe'] : [];
$step = is_array($input['step'] ?? null) ? $input['step'] : [];
$artifact = $projector->project($probe, $step);
$authoritative = is_array($input['authoritative'] ?? null) ? $input['authoritative'] : [];
$artifact['probeOnlyComparison'] = $projector->compareProbeOnly($probe, $step, $authoritative);
// This is a counterfactual check of the actual legacy probe receipt, not a
// new dispatch or authority. Legacy requests may not match the M5 contract.
if (array_key_exists('watchContext', $input)) {
    $context = is_array($input['watchContext']) ? $input['watchContext'] : [];
    $state = $context['state'] ?? null;
    $remaining = $context['remainingStepsBeforeProbe'] ?? null;
    $observedArgs = $context['observedArguments'] ?? null;
    $summary = ['status' => 'WATCH_CONTEXT_INVALID', 'nextStage' => null,
        'remainingSteps' => null, 'actualRequestMatchesCandidate' => false,
        'authoritative' => false, 'runtimeEffect' => 'none'];
    if (is_array($state) && is_int($remaining) && $remaining >= 0 && is_array($observedArgs)) {
        $planner = new ChatGptLoopM5AtomicDispatchPlanner();
        $preview = $planner->preview('answer_watch', $state);
        $plannedArgs = $preview['candidate']['arguments'] ?? [];
        ksort($plannedArgs);
        ksort($observedArgs);
        $transition = $planner->previewWatchTransition($state, $probe, $remaining);
        $summary['status'] = $transition['status'];
        $summary['nextStage'] = $transition['nextStage'];
        $summary['remainingSteps'] = $transition['remainingSteps'];
        $summary['actualRequestMatchesCandidate'] = $preview['ok'] && $plannedArgs === $observedArgs;
    }
    $artifact['watchTransitionPreview'] = $summary;
}
$differences = [];
foreach (['readyForCapture', 'quietEmptyBinding'] as $field) {
    if (array_key_exists($field, $authoritative) && is_bool($authoritative[$field]) && $artifact[$field] !== $authoritative[$field]) {
        $differences[$field] = ['authoritative' => $authoritative[$field], 'shadow' => $artifact[$field]];
    }
}
$artifact['parityStatus'] = $differences === [] ? 'SHADOW_BROWSER_OBSERVATION_PARITY_MATCH' : 'SHADOW_BROWSER_OBSERVATION_PARITY_DIVERGENCE';
$artifact['authoritativeReceipt'] = $authoritative;
$artifact['differences'] = $differences;
$artifact['schema'] = 'chatgpt-loop-shadow-browser-observation-v1';
$artifact['capturedAt'] = gmdate('c');
file_put_contents($outputPath, json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL);
fwrite(STDOUT, json_encode(['ok' => true, 'status' => $artifact['status'], 'parityStatus' => $artifact['parityStatus'], 'state' => $artifact['state'], 'output' => $outputPath], JSON_THROW_ON_ERROR) . PHP_EOL);
