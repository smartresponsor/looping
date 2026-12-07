$ErrorActionPreference = 'Stop'
$Root = Split-Path -Parent $PSScriptRoot
$Preflight = Join-Path $Root 'tool\chat-worker-preflight.php'
$Folder = Join-Path ([System.IO.Path]::GetTempPath()) ('cmcp-worker-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $Folder | Out-Null
$Queue = Join-Path $Folder 'queue.json'
$History = Join-Path $Folder 'history.json'
$Chat = '123e4567-e89b-12d3-a456-426614174000'
$Unknown = '223e4567-e89b-12d3-a456-426614174000'
function Invoke-Preflight([string]$Id) {
    $Output = & php $Preflight $Queue $History $Id
    return @{ Code = $LASTEXITCODE; Data = ($Output | Out-String | ConvertFrom-Json) }
}
try {
    @{ conversations = @(@{ id = $Chat; title = 'Fixture' }) } | ConvertTo-Json -Depth 10 | Set-Content -LiteralPath $History
    @{ jobs = @(@{ id = 'job-1'; chat = $Chat; status = 'pending'; iterations = 1 }) } | ConvertTo-Json -Depth 10 | Set-Content -LiteralPath $Queue
    $Ready = Invoke-Preflight $Chat
    if ($Ready.Code -ne 0 -or $Ready.Data.status -ne 'PREFLIGHT_READY' -or $Ready.Data.job.id -ne 'job-1' -or $Ready.Data.browser_submission) { throw 'Ready fixture failed' }
    $UnknownResult = Invoke-Preflight $Unknown
    if ($UnknownResult.Code -eq 0 -or $UnknownResult.Data.status -ne 'PREFLIGHT_BLOCKED') { throw 'Unknown chat accepted' }
    @{ jobs = @(@{ id = 'job-1'; chat = $Chat; status = 'pending'; iterations = 1 }, @{ id = 'job-2'; chat = $Chat; status = 'pending'; iterations = 2 }) } | ConvertTo-Json -Depth 10 | Set-Content -LiteralPath $Queue
    if ((Invoke-Preflight $Chat).Code -eq 0) { throw 'Duplicate pending jobs accepted' }
    @{ jobs = @(@{ id = 'job-1'; chat = $Chat; status = 'running'; iterations = 1 }) } | ConvertTo-Json -Depth 10 | Set-Content -LiteralPath $Queue
    if ((Invoke-Preflight $Chat).Code -eq 0) { throw 'Running job accepted' }
    @{ jobs = @(@{ id = 'job-1'; chat = $Chat; status = 'pending'; iterations = 0 }) } | ConvertTo-Json -Depth 10 | Set-Content -LiteralPath $Queue
    if ((Invoke-Preflight $Chat).Code -eq 0) { throw 'Invalid budget accepted' }
    Write-Output 'CMCP_WORKER_PREFLIGHT_REGRESSION_PASSED'
} finally {
    Remove-Item -LiteralPath $Folder -Recurse -Force -ErrorAction SilentlyContinue
}
