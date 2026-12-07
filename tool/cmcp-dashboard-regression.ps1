param([switch]$UseRepositoryCache)
$ErrorActionPreference = 'Stop'
$Root = Split-Path -Parent $PSScriptRoot
$Dashboard = Join-Path $Root 'public\cmcp-dashboard.php'
$Cache = if ($UseRepositoryCache) { Join-Path $Root 'var\conversation-history.json' } else { Join-Path ([System.IO.Path]::GetTempPath()) ('cmcp-dashboard-cache-' + [guid]::NewGuid().ToString('N') + '.json') }
$State = Join-Path ([System.IO.Path]::GetTempPath()) ('cmcp-dashboard-queue-' + [guid]::NewGuid().ToString('N') + '.json')
$Port = 18765
$Uri = "http://127.0.0.1:$Port/"
$Id = '123e4567-e89b-12d3-a456-426614174000'
$Fixture = @{ok=$true;complete=$true;conversations=@(@{id=$Id;title='Regression Chat'})} | ConvertTo-Json -Depth 5
if (-not $UseRepositoryCache) { Set-Content -LiteralPath $Cache -Value $Fixture -Encoding utf8 }
$OldCache = [Environment]::GetEnvironmentVariable('CMCP_HISTORY_CACHE')
$OldQueue = [Environment]::GetEnvironmentVariable('CMCP_QUEUE_STATE')
$Process = $null
try {
    [Environment]::SetEnvironmentVariable('CMCP_HISTORY_CACHE', $Cache)
    [Environment]::SetEnvironmentVariable('CMCP_QUEUE_STATE', $State)
    $Process = Start-Process -FilePath 'php' -ArgumentList @('-S', "127.0.0.1:$Port", '-t', (Join-Path $Root 'public'), $Dashboard) -PassThru -WindowStyle Hidden
    $Response = $null
    for ($i=0; $i -lt 30; $i++) {
        Start-Sleep -Milliseconds 150
        try { $Response = Invoke-WebRequest -Uri $Uri -SessionVariable Session -TimeoutSec 2; break } catch { }
    }
    if (-not $Response -or (-not $UseRepositoryCache -and $Response.Content -notmatch 'Regression Chat')) { throw 'Dashboard did not render cached history' }
    if ($Response.Content -notmatch 'const token = "([a-f0-9]{48})"') { throw 'CSRF token not rendered' }
    $Token = $Matches[1]
    $Body = @{action='go';id=$Id;iterations=4;key='dashboard-test-1';component='RegressionComponent'} | ConvertTo-Json -Compress
    $Result = Invoke-RestMethod -Uri $Uri -Method Post -WebSession $Session -Headers @{'X-CSRF-Token'=$Token} -ContentType 'application/json' -Body $Body
    if (-not $Result.ok -or -not $Result.result.created -or $Result.result.ui.reset_iterations -ne 0) { throw 'Dashboard POST did not enqueue Go' }
    $Data = Get-Content -LiteralPath $State -Raw | ConvertFrom-Json
    if ($Data.jobs.Count -ne 1 -or $Data.jobs[0].iterations -ne 4) { throw 'Dashboard queue state incorrect' }
    $BatchBody = @{action='go-all';key='dashboard-batch-1';rows=@(@{id=$Id;iterations=3;selected=$true})} | ConvertTo-Json -Depth 6 -Compress
    $Batch = Invoke-RestMethod -Uri $Uri -Method Post -WebSession $Session -Headers @{'X-CSRF-Token'=$Token} -ContentType 'application/json' -Body $BatchBody
    if (-not $Batch.ok -or $Batch.result.jobs.Count -ne 1 -or -not $Batch.result.jobs[0].created) { throw 'Dashboard Go All failed' }
    $BatchAgain = Invoke-RestMethod -Uri $Uri -Method Post -WebSession $Session -Headers @{'X-CSRF-Token'=$Token} -ContentType 'application/json' -Body $BatchBody
    if ($BatchAgain.result.jobs[0].created) { throw 'Dashboard Go All duplicated batch' }
    $Updated = Get-Content -LiteralPath $State -Raw | ConvertFrom-Json
    if ($Updated.jobs.Count -ne 2) { throw 'Dashboard batch not persisted exactly once' }
    $BeforeSync = Get-Content -LiteralPath $Cache -Raw
    $SyncBody = @{action='sync'} | ConvertTo-Json -Compress
    $SyncResponse = Invoke-WebRequest -Uri $Uri -Method Post -WebSession $Session -Headers @{'X-CSRF-Token'=$Token} -ContentType 'application/json' -Body $SyncBody -TimeoutSec 90 -SkipHttpErrorCheck
    $SyncResult = $SyncResponse.Content | ConvertFrom-Json
    $LogPath = Join-Path $Root 'var\conversation-history-sync.jsonl'
    if (-not (Test-Path -LiteralPath $LogPath)) { throw 'History sync diagnostic log was not created' }
    if ($SyncResult.ok -eq $false) {
        if ($SyncResult.error -notmatch '\[sync ([a-f0-9]{12})\]') { throw 'Sync failure did not return a diagnostic correlation ID' }
        $DiagnosticId = $Matches[1]
        if ($SyncResult.error -match 'rate-limited' -and $SyncResult.error -notmatch 'HTTP 429') { throw 'Rate-limit response omitted upstream HTTP status' }
        $LogText = Get-Content -Raw -LiteralPath $LogPath
        if ($LogText -notmatch $DiagnosticId -or $LogText -notmatch 'sync_failed') { throw 'Sync diagnostic log does not contain the failed attempt' }
        if ((Get-Content -LiteralPath $Cache -Raw) -ne $BeforeSync) { throw 'Failed sync changed the previous cache' }
        Write-Output ('CMCP_RECENT_20_SYNC_FAILURE_LOGGED id=' + $DiagnosticId)
    } elseif ($SyncResult.ok -eq $true) {
        $Synced = Get-Content -LiteralPath $Cache -Raw | ConvertFrom-Json
        if ($Synced.conversations.Count -lt 1 -or $Synced.conversations.Count -gt 20) { throw 'Sync wrote an invalid Recent 20 cache' }
        Write-Output ('CMCP_RECENT_20_SYNC_PASSED count=' + $Synced.conversations.Count)
    } else { throw 'Sync returned an unrecognized response' }
    Write-Output 'CMCP_DASHBOARD_HTTP_REGRESSION_PASSED'
} finally {
    if ($Process) { Stop-Process -Id $Process.Id -Force -ErrorAction SilentlyContinue }
    [Environment]::SetEnvironmentVariable('CMCP_HISTORY_CACHE', $OldCache)
    [Environment]::SetEnvironmentVariable('CMCP_QUEUE_STATE', $OldQueue)
    if (-not $UseRepositoryCache) { Remove-Item -LiteralPath $Cache -Force -ErrorAction SilentlyContinue }
    Remove-Item -LiteralPath $State,($State+'.lock') -Force -ErrorAction SilentlyContinue
}
