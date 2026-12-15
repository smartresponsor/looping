param(
    [Parameter(ValueFromRemainingArguments = $true)]
    [string[]]$Args
)

$ErrorActionPreference = 'Stop'

$ScriptPath = if ($PSCommandPath) { $PSCommandPath } else { $MyInvocation.MyCommand.Path }
$BinDir = Split-Path -Parent $ScriptPath
$Root = Split-Path -Parent $BinDir
$Runner = Join-Path $Root 'tool\runner-repo-smoke.ps1'
$AdoptRunner = Join-Path $Root 'tool\runner-adopt-current-chat.ps1'
$HistoryNormalizer = Join-Path $Root 'tool\conversation-history-normalize.php'
$QueueScript = Join-Path $Root 'tool\chat-queue.php'
$DashboardScript = Join-Path $Root 'public\cmcp-dashboard.php'
$ConsoleMcpRoot = Join-Path (Split-Path -Parent $Root) 'console-mcp'
$ConsoleMcpDevConsole = Join-Path $ConsoleMcpRoot 'tool\dev-console.ps1'
$ConsoleMcpCli = Join-Path $ConsoleMcpRoot 'bin\cmcp.ps1'
function Write-AdoptionWorkerLog([string]$Event, [hashtable]$Data) {
    $LogPath = Join-Path $Root 'var\adoption-worker.jsonl'
    $LogDir = Split-Path -Parent $LogPath
    if (-not (Test-Path -LiteralPath $LogDir -PathType Container)) { New-Item -ItemType Directory -Path $LogDir -Force | Out-Null }
    $Record = [ordered]@{ at = [DateTimeOffset]::UtcNow.ToString('o'); event = $Event }
    foreach ($Entry in $Data.GetEnumerator()) { $Record[$Entry.Key] = $Entry.Value }
    Add-Content -LiteralPath $LogPath -Value ($Record | ConvertTo-Json -Compress -Depth 12) -Encoding utf8
}
function Show-CmcpUsage {
    Write-Host 'cmcp command shim'
    Write-Host ''
    Write-Host 'Status:'
    Write-Host "  bin:    $BinDir"
    Write-Host "  root:   $Root"
    Write-Host "  runner: $Runner"
    Write-Host ''
    Write-Host 'Available now:'
    Write-Host '  cmcp --version'
    Write-Host '  cmcp doctor'
    Write-Host '  cmcp list --receipt <path-to-console-history-json> [--cache <path-to-cache-json>]'
    Write-Host '  cmcp queue <state.json> <list|enqueue|go|go-all|claim|claim-ready|complete|recover|cancel> [args]'
    Write-Host '  cmcp dashboard [port] (localhost only)'
    Write-Host '  cmcp stop'
    Write-Host '  cmcp adopt <component> M<number> @location'
    Write-Host '  cmcp adopt <component> M<number> <chat-url-or-chat-id>'
    Write-Host ''
    Write-Host 'Planned next:'
    Write-Host '  cmcp go cataloging'
    Write-Host '  cmcp smoke cataloging'
}

if (-not $Args -or $Args.Count -eq 0) {
    Show-CmcpUsage
    exit 0
}

$Command = $Args[0]

switch ($Command) {
    '--version' {
        Write-Output 'cmcp shim 0.1.0'
        exit 0
    }
    'doctor' {
        $Ok = $true
        if (-not (Test-Path -LiteralPath $Runner -PathType Leaf)) {
            Write-Error "Runner not found: $Runner"
            $Ok = $false
        }
        if (-not (Get-Command pwsh -ErrorAction SilentlyContinue)) {
            Write-Error 'pwsh was not found in PATH.'
            $Ok = $false
        }
        if (-not (Test-Path -LiteralPath $ConsoleMcpDevConsole -PathType Leaf)) {
            Write-Error "Console MCP lifecycle command not found: $ConsoleMcpDevConsole"
            $Ok = $false
        }
        if ($Ok) {
            Write-Output 'CMCP_SHIM_READY'
            exit 0
        }
        exit 1
    }
    'list' {
        if (($Args.Count -ne 3 -and $Args.Count -ne 5) -or $Args[1] -ne '--receipt' -or [string]::IsNullOrWhiteSpace($Args[2]) -or ($Args.Count -eq 5 -and ($Args[3] -ne '--cache' -or [string]::IsNullOrWhiteSpace($Args[4])))) {
            Write-Error 'Usage: cmcp list --receipt <path-to-console-history-json> [--cache <path-to-cache-json>]'
            exit 2
        }
        if (-not (Test-Path -LiteralPath $HistoryNormalizer -PathType Leaf)) {
            Write-Error "History normalizer not found: $HistoryNormalizer"
            exit 1
        }
        $ReceiptPath = [System.IO.Path]::GetFullPath([string]$Args[2])
        if (-not (Test-Path -LiteralPath $ReceiptPath -PathType Leaf)) {
            Write-Error "History receipt not found: $ReceiptPath"
            exit 2
        }
        $Normalized = @(Get-Content -Raw -LiteralPath $ReceiptPath | & php $HistoryNormalizer)
        if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
        $Payload = ($Normalized -join "`n") | ConvertFrom-Json
        if ($Args.Count -eq 5 -and $Args[3] -eq '--cache') {
            $CachePath = [System.IO.Path]::GetFullPath([string]$Args[4])
            $CacheDir = Split-Path -Parent $CachePath
            if (-not (Test-Path -LiteralPath $CacheDir -PathType Container)) { New-Item -ItemType Directory -Path $CacheDir -Force | Out-Null }
            if ($Payload.complete -eq $true -or $Payload.recent_window -eq $true) {
                $Payload | Add-Member -NotePropertyName synced_at -NotePropertyValue ([DateTimeOffset]::UtcNow.ToString('o')) -Force
                $TempPath = $CachePath + '.' + [guid]::NewGuid().ToString('N') + '.tmp'
                try {
                    [System.IO.File]::WriteAllText($TempPath, ($Normalized -join "`n"))
                    Move-Item -LiteralPath $TempPath -Destination $CachePath -Force
                } finally {
                    Remove-Item -LiteralPath $TempPath -ErrorAction SilentlyContinue
                }
            } elseif ($Payload.status -eq 'rate_limited' -and (Test-Path -LiteralPath $CachePath -PathType Leaf)) {
                $Cached = Get-Content -Raw -LiteralPath $CachePath | ConvertFrom-Json
                if ($Cached.complete -eq $true) {
                    $Cached | Add-Member -NotePropertyName stale -NotePropertyValue $true -Force
                    $Cached | Add-Member -NotePropertyName source_status -NotePropertyValue 'rate_limited' -Force
                    $Cached | ConvertTo-Json -Depth 20
                    exit 0
                }
            }
        }
        $Normalized
        exit 0
    }
    'queue' {
        if ($Args.Count -lt 3) { Write-Error 'Usage: cmcp queue <state.json> <list|enqueue|go|go-all|claim|complete|recover|cancel> [args]'; exit 2 }
        & php $QueueScript @($Args | Select-Object -Skip 1)
        exit $LASTEXITCODE
    }
    'worker-once' {
        . (Join-Path $Root 'tool/runner-entry-lock.ps1')
        Assert-LegacyRunnerAdmission
        if (($Args.Count -ne 3 -and $Args.Count -ne 4) -or $Args[2] -notmatch '^[A-Za-z0-9_.:-]{1,128}$' -or ($Args.Count -eq 4 -and $Args[3] -notmatch '^[a-f0-9]{32}$')) {
            Write-Error 'Usage: cmcp worker-once <state.json> <worker-id> [job-id]'; exit 2
        }
        $StatePath = [string]$Args[1]
        $WorkerId = [string]$Args[2]
        if ($Args.Count -eq 4) {
            $ClaimText = (& php $QueueScript $StatePath claim-job $WorkerId ([string]$Args[3]) | Out-String)
        } else {
            $ClaimText = (& php $QueueScript $StatePath claim-ready $WorkerId | Out-String)
        }
        if ($LASTEXITCODE -ne 0) { Write-Error 'Queue claim failed'; exit 1 }
        $Claim = $ClaimText | ConvertFrom-Json
        if (-not $Claim.claimed) {
            [pscustomobject]@{ status = 'NO_READY_JOB'; claimed = $false } | ConvertTo-Json
            exit 0
        }
        $Job = $Claim.job
        $Outcome = 'EXECUTION_UNKNOWN'
        Write-AdoptionWorkerLog 'job_claimed' @{ job_id = $Job.id; chat_id = $Job.chat; component = $Job.component; iterations = $Job.iterations; worker = $WorkerId }
        try {
            $Raw = (& $AdoptRunner -ComponentName ([string]$Job.component) -ExistingLocation ([string]$Job.chat) -MaxIterations ([int]$Job.iterations) 2>&1 | Out-String)
            $ExitCode = $LASTEXITCODE
            $Receipt = $null
            try { $Receipt = $Raw | ConvertFrom-Json -ErrorAction Stop } catch {}
            if ($ExitCode -eq 0 -and $null -ne $Receipt -and $Receipt.ok -eq $true -and $Receipt.engine.cycles.status -eq 'ENGINE_CYCLE_RUN_N_COMPLETE' -and $Receipt.engine.cycles.ok -eq $true -and ([string]$Receipt.engine.cycles.stop_reason).StartsWith('decision_done_verified:') -and $Receipt.engine.cycles.outcome.status -eq 'completed' -and $Receipt.task_id -eq $Receipt.engine.cycles.task_id) {
                $Completed = (& php $QueueScript $StatePath complete $Job.id $WorkerId succeeded | Out-String) | ConvertFrom-Json
                if (-not $Completed.completed) { throw 'Queue completion rejected' }
                $Outcome = 'SUCCEEDED'
            } elseif ($null -ne $Receipt -and $Receipt.engine.cycles.outcome.status -eq 'blocked' -and $Receipt.engine.cycles.ok -eq $false) {
                $Completed = (& php $QueueScript $StatePath complete $Job.id $WorkerId blocked | Out-String) | ConvertFrom-Json
                if (-not $Completed.completed) { throw 'Queue blocked-state update rejected' }
                $Outcome = 'BLOCKED_AT_COMPOSER_PREFLIGHT'
            } elseif ($null -ne $Receipt -and $Receipt.ok -eq $false -and ($Receipt.executionStarted -eq $false -or $Receipt.mutation_attempted -eq $false) -and $Receipt.outcome_unknown -eq $false -and $Receipt.task_id -eq $null -and $Receipt.engine.enqueue.task_id -eq $null) {
                $Completed = (& php $QueueScript $StatePath complete $Job.id $WorkerId failed | Out-String) | ConvertFrom-Json
                if (-not $Completed.completed) { throw 'Queue completion rejected' }
                $Outcome = 'FAILED_BEFORE_EXECUTION'
            }
        } catch {
            $Raw = [string]$_
        }
        $ReceiptStatus = if ($null -ne $Receipt) { [string]$Receipt.status } else { $null }
        $CorrelationId = if ($null -ne $Receipt) { [string]$Receipt.correlationId } else { $null }
        Write-AdoptionWorkerLog 'job_finished' @{ job_id = $Job.id; chat_id = $Job.chat; component = $Job.component; iterations = $Job.iterations; worker = $WorkerId; outcome = $Outcome; receipt_status = $ReceiptStatus; correlation_id = $CorrelationId; mutation_attempted = if ($null -ne $Receipt) { $Receipt.mutation_attempted } else { $null }; outcome_unknown = if ($null -ne $Receipt) { $Receipt.outcome_unknown } else { $null }; task_id = if ($null -ne $Receipt) { $Receipt.task_id } else { $null }; exit_code = $ExitCode }
        [pscustomobject]@{ status = $Outcome; jobId = $Job.id; chat = $Job.chat; component = $Job.component; receipt = $Raw } | ConvertTo-Json -Depth 15
        if ($Outcome -eq 'EXECUTION_UNKNOWN') { exit 3 }
        if ($Outcome -eq 'FAILED_BEFORE_EXECUTION') { exit 1 }
        exit 0
    }
    'dashboard' {
        if ($Args.Count -gt 2 -or ($Args.Count -eq 2 -and ($Args[1] -notmatch '^[0-9]{2,5}$' -or [int]$Args[1] -lt 1024 -or [int]$Args[1] -gt 65535))) {
            Write-Error 'Usage: cmcp dashboard [port 1024..65535]'; exit 2
        }
        $Port = if ($Args.Count -eq 2) { [int]$Args[1] } else { 8765 }
        & php -S "127.0.0.1:$Port" -t (Join-Path $Root 'public') $DashboardScript
        exit $LASTEXITCODE
    }
    'stop' {
        if ($Args.Count -ne 1) {
            Write-Error 'Usage: cmcp stop'
            exit 2
        }
        if (-not (Test-Path -LiteralPath $ConsoleMcpDevConsole -PathType Leaf)) {
            Write-Error "Console MCP lifecycle command not found: $ConsoleMcpDevConsole"
            exit 1
        }
        $Pwsh = Get-Command pwsh -ErrorAction Stop
        & $Pwsh.Source -NoProfile -ExecutionPolicy Bypass -File $ConsoleMcpDevConsole stop-server
        exit $LASTEXITCODE
    }
    'adopt' {
        . (Join-Path $Root 'tool/runner-entry-lock.ps1')
        Assert-LegacyRunnerAdmission
        if ($Args.Count -lt 4 -or [string]::IsNullOrWhiteSpace($Args[1]) -or [string]::IsNullOrWhiteSpace($Args[3])) {
            Write-Error 'Usage: cmcp adopt <component> M<number> <existing-location-or-chat-reference>'
            exit 2
        }
        if (-not (Test-Path -LiteralPath $AdoptRunner -PathType Leaf)) {
            Write-Error "Adoption runner not found: $AdoptRunner"
            exit 1
        }
        $Component = [string]$Args[1]
        $MaxIterations = 3
        if ($Args.Count -ge 3 -and [string]$Args[2] -match '^M([1-9][0-9]?|100)$') {
            $MaxIterations = [int]$Matches[1]
        } elseif ($Args.Count -ge 3) {
            Write-Error 'Iteration budget must use M1 through M100, for example M13.'
            exit 2
        }
        $ExistingLocation = [string]$Args[3]
        & $AdoptRunner -ComponentName $Component -ExistingLocation $ExistingLocation -MaxIterations $MaxIterations
        exit $LASTEXITCODE
    }
    default {
        if (-not (Test-Path -LiteralPath $ConsoleMcpCli -PathType Leaf)) {
            Write-Error "Console MCP CLI not found: $ConsoleMcpCli"
            exit 1
        }
        & $ConsoleMcpCli @Args
        exit $LASTEXITCODE
    }
}
