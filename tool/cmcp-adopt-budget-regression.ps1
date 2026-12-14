$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $false
$Root = Split-Path -Parent $PSScriptRoot
$Fixture = Join-Path ([System.IO.Path]::GetTempPath()) ('cmcp-budget-' + [guid]::NewGuid().ToString('N'))
$Pwsh = (Get-Command pwsh -ErrorAction Stop).Source
try {
    $Bin = Join-Path $Fixture 'bin'
    $Tool = Join-Path $Fixture 'tool'
    New-Item -ItemType Directory -Path $Bin,$Tool -Force | Out-Null
    $Cli = Join-Path $Bin 'cmcp.ps1'
    Copy-Item -LiteralPath (Join-Path $Root 'bin/cmcp.ps1') -Destination $Cli
    $Stub = @'
param([string]$ComponentName,[string]$ExistingLocation,[int]$MaxIterations)
Write-Output "BUDGET=$MaxIterations COMPONENT=$ComponentName LOCATION=$ExistingLocation"
exit 0
'@
    Set-Content -LiteralPath (Join-Path $Tool 'runner-adopt-current-chat.ps1') -Value $Stub -Encoding utf8
    foreach ($N in @(1,2,3,4,5,99,100)) {
        $Output = & $Pwsh -NoProfile -File $Cli adopt fixture "M$N" '@fixture'
        if ($LASTEXITCODE -ne 0 -or ($Output -join "`n") -ne "BUDGET=$N COMPONENT=fixture LOCATION=@fixture") {
            throw "Exact budget forwarding failed for M$N"
        }
        Write-Output "PASS M$N"
    }
    foreach ($Invalid in @('M0','M101','M01','M-1','M1000')) {
        $Output = & $Pwsh -NoProfile -File $Cli adopt fixture $Invalid '@fixture' 2>&1
        if ($LASTEXITCODE -eq 0 -or ($Output -join "`n") -match 'BUDGET=') {
            throw "Invalid budget admitted: $Invalid"
        }
        Write-Output "PASS reject $Invalid"
    }
    Write-Output 'CMCP_ADOPT_BUDGET_REGRESSION_PASS 12/12'
} finally {
    if (Test-Path -LiteralPath $Fixture -PathType Container) {
        Remove-Item -LiteralPath $Fixture -Recurse -Force
    }
}

