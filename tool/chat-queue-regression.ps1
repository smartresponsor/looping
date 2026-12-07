$ErrorActionPreference = 'Stop'
$Root = Split-Path -Parent $PSScriptRoot
$Cli = Join-Path $Root 'bin\cmcp.ps1'
$State = Join-Path ([System.IO.Path]::GetTempPath()) ('cmcp-queue-' + [guid]::NewGuid().ToString('N') + '.json')
$Chat = '123e4567-e89b-12d3-a456-426614174000'
try {
    $First = (& $Cli queue $State enqueue $Chat 5 request-1 | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or -not $First.created) { throw 'First enqueue failed' }
    $Second = (& $Cli queue $State enqueue $Chat 5 request-1 | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or $Second.created -or $Second.job.id -ne $First.job.id) { throw 'Idempotent enqueue failed' }
    $Listed = (& $Cli queue $State list | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or $Listed.jobs.Count -ne 1) { throw 'Queue list failed' }
    $Cancelled = (& $Cli queue $State cancel $First.job.id | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or -not $Cancelled.cancelled) { throw 'Cancel failed' }
    $Listed = (& $Cli queue $State list | Out-String) | ConvertFrom-Json
    if ($Listed.jobs[0].status -ne 'cancelled') { throw 'Cancellation not persisted' }
    $Next = (& $Cli queue $State enqueue $Chat 3 request-2 | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or -not $Next.created) { throw 'Second enqueue failed' }
    $Claim = (& $Cli queue $State claim worker-a | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or -not $Claim.claimed -or $Claim.job.id -ne $Next.job.id) { throw 'Claim failed' }
    $OtherClaim = (& $Cli queue $State claim worker-b | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or $OtherClaim.claimed) { throw 'Duplicate claim permitted' }
    $WrongWorker = (& $Cli queue $State complete $Next.job.id worker-b succeeded | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or $WrongWorker.completed) { throw 'Wrong worker completed job' }
    $Completed = (& $Cli queue $State complete $Next.job.id worker-a succeeded | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or -not $Completed.completed) { throw 'Worker completion failed' }
    $Repeated = (& $Cli queue $State complete $Next.job.id worker-a succeeded | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or $Repeated.completed) { throw 'Duplicate completion permitted' }
    $FreshRecovery = (& $Cli queue $State recover 60 | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or $FreshRecovery.count -ne 0) { throw 'Fresh jobs must not be recovered' }
    $Third = (& $Cli queue $State enqueue $Chat 2 request-3 | Out-String) | ConvertFrom-Json
    $ThirdClaim = (& $Cli queue $State claim worker-c | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or $ThirdClaim.job.id -ne $Third.job.id) { throw 'Recovery fixture claim failed' }
    $Data = Get-Content -Raw -LiteralPath $State | ConvertFrom-Json
    foreach ($Job in $Data.jobs) {
        if ($Job.id -eq $Third.job.id) { $Job.claimed_at = '2020-01-01T00:00:00+00:00' }
    }
    $Data | ConvertTo-Json -Depth 20 | Set-Content -LiteralPath $State
    $Recovery = (& $Cli queue $State recover 60 | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or $Recovery.count -ne 1 -or $Recovery.recovered[0] -ne $Third.job.id) { throw 'Stale recovery failed' }
    $After = (& $Cli queue $State list | Out-String) | ConvertFrom-Json
    if (($After.jobs | Where-Object id -eq $Third.job.id).status -ne 'needs_review') { throw 'Recovery status not persisted' }
    $NoReplay = (& $Cli queue $State claim worker-d | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or $NoReplay.claimed) { throw 'Recovered job was replayed' }
    $Go = (& $Cli queue $State go $Chat 4 go-request-1 | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or -not $Go.created -or $Go.ui.reset_iterations -ne 0 -or $Go.ui.selected -ne $false) { throw 'Individual Go did not return reset contract' }
    $GoAgain = (& $Cli queue $State go $Chat 4 go-request-1 | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or $GoAgain.created -or $GoAgain.job.id -ne $Go.job.id -or $GoAgain.ui.reset_iterations -ne 0) { throw 'Idempotent Go failed' }
    $Final = (& $Cli queue $State list | Out-String) | ConvertFrom-Json
    if (($Final.jobs | Where-Object key -eq 'go-request-1').Count -ne 1) { throw 'Go duplicated job' }
    $Selection = $State + '.selection.json'
    $Id2 = '223e4567-e89b-12d3-a456-426614174000'
    try {
        @(
            @{ id = $Chat; iterations = 6; selected = $true },
            @{ id = $Id2; iterations = 2; selected = $true }
        ) | ConvertTo-Json -Depth 5 | Set-Content -LiteralPath $Selection
        $Batch = (& $Cli queue $State go-all $Selection batch-1 | Out-String) | ConvertFrom-Json
        if ($LASTEXITCODE -ne 0 -or $Batch.jobs.Count -ne 2 -or $Batch.ui.$Chat.reset_iterations -ne 0 -or $Batch.ui.$Id2.selected -ne $false) {
            throw 'Go All failed'
        }
        $Again = (& $Cli queue $State go-all $Selection batch-1 | Out-String) | ConvertFrom-Json
        if ($LASTEXITCODE -ne 0 -or @($Again.jobs | Where-Object created).Count -ne 0) { throw 'Go All duplicated batch' }
        $Before = (& $Cli queue $State list | Out-String) | ConvertFrom-Json
        @(
            @{ id = $Chat; iterations = 6; selected = $true },
            @{ id = $Id2; iterations = 3; selected = $true }
        ) | ConvertTo-Json -Depth 5 | Set-Content -LiteralPath $Selection
        $Conflict = & $Cli queue $State go-all $Selection batch-1 2>&1
        if ($LASTEXITCODE -eq 0) { throw 'Conflicting batch accepted' }
        $AfterConflict = (& $Cli queue $State list | Out-String) | ConvertFrom-Json
        if ($Before.jobs.Count -ne $AfterConflict.jobs.Count) { throw 'Conflict mutated queue' }
        @(
            @{ id = $Chat; iterations = 8; selected = $true },
            @{ id = $Id2; iterations = 0; selected = $true }
        ) | ConvertTo-Json -Depth 5 | Set-Content -LiteralPath $Selection
        $Invalid = & $Cli queue $State go-all $Selection batch-2 2>&1
        if ($LASTEXITCODE -eq 0) { throw 'Invalid batch accepted' }
        $AfterInvalid = (& $Cli queue $State list | Out-String) | ConvertFrom-Json
        if ($Before.jobs.Count -ne $AfterInvalid.jobs.Count) { throw 'Invalid batch partially committed' }
    } finally {
        Remove-Item -LiteralPath $Selection -ErrorAction SilentlyContinue
    }
    $LegacyPending = (& $Cli queue $State claim-ready worker-ready | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or $LegacyPending.claimed) { throw 'Unbound jobs must not be executable' }
    $Ready = (& $Cli queue $State enqueue $Id2 7 ready-request-1 Canonizing | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or -not $Ready.created -or $Ready.job.component -ne 'Canonizing') { throw 'Component enqueue failed' }
    $ReadyClaim = (& $Cli queue $State claim-ready worker-ready | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or -not $ReadyClaim.claimed -or $ReadyClaim.job.id -ne $Ready.job.id) { throw 'Ready claim failed' }
    $OtherReady = (& $Cli queue $State enqueue $Chat 2 other-ready Canonizing | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or -not $OtherReady.created) { throw 'Second ready job enqueue failed' }
    $TargetClaim = (& $Cli queue $State claim-job worker-target $OtherReady.job.id | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or -not $TargetClaim.claimed -or $TargetClaim.job.id -ne $OtherReady.job.id) { throw 'Exact job claim failed' }
    $ReadyList = (& $Cli queue $State list | Out-String) | ConvertFrom-Json
    if (($ReadyList.jobs | Where-Object id -eq $Ready.job.id).status -ne 'running') { throw 'Exact claim consumed a different ready job' }
    $TargetComplete = (& $Cli queue $State complete $OtherReady.job.id worker-target succeeded | Out-String) | ConvertFrom-Json
    $BlockedReady = (& $Cli queue $State enqueue $Id2 1 blocked-ready Looping | Out-String) | ConvertFrom-Json
    $BlockedClaim = (& $Cli queue $State claim-job worker-blocked $BlockedReady.job.id | Out-String) | ConvertFrom-Json
    $BlockedComplete = (& $Cli queue $State complete $BlockedReady.job.id worker-blocked blocked | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or -not $BlockedComplete.completed -or $BlockedComplete.job.status -ne 'blocked') { throw 'Blocked job status persistence failed' }
    if ($LASTEXITCODE -ne 0 -or -not $TargetComplete.completed) { throw 'Exact job completion failed' }
    $ReadyComplete = (& $Cli queue $State complete $Ready.job.id worker-ready succeeded | Out-String) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or -not $ReadyComplete.completed) { throw 'Ready completion failed' }
    $WrongComponent = & $Cli queue $State enqueue $Id2 7 ready-request-1 DifferentComponent 2>&1
    if ($LASTEXITCODE -eq 0) { throw 'Component idempotency conflict accepted' }
    $WorkerSource = Get-Content -Raw -LiteralPath $Cli
    if ($WorkerSource -notmatch "ENGINE_CYCLE_RUN_N_COMPLETE" -or $WorkerSource -notmatch "decision_done_verified:" -or $WorkerSource -notmatch "Receipt\.engine\.cycles\.outcome\.status -eq 'completed'") { throw 'Worker terminal receipt contract drifted' }
    if ($WorkerSource -match "Receipt\.terminal -eq") { throw 'Unverified terminal receipt fields returned' }
    Write-Output 'CHAT_QUEUE_REGRESSION_PASSED'
} finally {
    Remove-Item -LiteralPath $State, ($State + '.lock') -ErrorAction SilentlyContinue
}
