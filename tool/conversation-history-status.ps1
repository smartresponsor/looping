param(
    [Parameter(Mandatory = $true)][ValidateSet('ready','rate_limited','discovery_failed','request_failed')][string]$Status,
    [string]$Detail = ''
)
$ErrorActionPreference = 'Stop'
$Root = Split-Path -Parent $PSScriptRoot
$Dir = Join-Path $Root 'var'
if (-not (Test-Path -LiteralPath $Dir -PathType Container)) {
    New-Item -ItemType Directory -Path $Dir -Force | Out-Null
}
$Target = Join-Path $Dir 'conversation-history-status.json'
$Payload = @{
    status = $Status
    detail = $Detail
    checked_at = [DateTimeOffset]::UtcNow.ToString('o')
} | ConvertTo-Json -Depth 4
$Temp = $Target + '.' + [guid]::NewGuid().ToString('N') + '.tmp'
try {
    [System.IO.File]::WriteAllText($Temp, $Payload)
    Move-Item -LiteralPath $Temp -Destination $Target -Force
} finally {
    Remove-Item -LiteralPath $Temp -ErrorAction SilentlyContinue
}
Write-Output "CMCP_HISTORY_STATUS_RECORDED: $Status"
