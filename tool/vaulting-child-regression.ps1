[CmdletBinding()]
param()
$ErrorActionPreference = 'Stop'
$RepoRoot = Split-Path -Parent $PSScriptRoot
function Assert-True([bool]$Condition, [string]$Message) { if (-not $Condition) { throw $Message } }
function Assert-Throws([scriptblock]$Action, [string]$Message) {
    try { & $Action | Out-Null } catch { if ($_.Exception.Message -like "*$Message*") { return }; throw }
    throw "Expected rejection: $Message"
}
function Get-ChildGate([string]$Path) {
    $Tokens = $null; $Errors = $null
    $Ast = [System.Management.Automation.Language.Parser]::ParseFile($Path,[ref]$Tokens,[ref]$Errors)
    if ($Errors.Count -ne 0) { throw 'source parse failed' }
    $Matches = $Ast.FindAll({ param($Node) $Node -is [System.Management.Automation.Language.IfStatementAst] -and $Node.Clauses[0].Item1.Extent.Text -eq '$env:VAULTING_RUNTIME_CHILD' },$true)
    Assert-True ($Matches.Count -eq 1) 'expected exactly one routing gate'
    return [scriptblock]::Create($Matches[0].Extent.Text)
}
$Saved = @{}
$Names = @('VAULTING_RUNTIME_CHILD','CONSOLE_MCP_BEARER_TOKEN','CONSOLE_MCP_BEARER_TOKEN_PREVIOUS','BROWSER_MCP_UPSTREAM_TOKEN','BROWSER_MCP_BROWSER_WORKER_TOKEN','BROWSER_MCP_UPSTREAM_TOKEN_PREVIOUS','LOOPING_SECRET_RUNTIME_ENABLED','MCPP43_FIXTURE_EXPORTS')
foreach ($Name in $Names) { $Saved[$Name] = [Environment]::GetEnvironmentVariable($Name,'Process') }
$Temp = Join-Path ([IO.Path]::GetTempPath()) ('mcpp43-fixture-' + [guid]::NewGuid().ToString('N'))
$null = New-Item -ItemType Directory -Path $Temp
try {
    $Gate = Get-ChildGate (Join-Path $RepoRoot 'tool/runner-console-mcp-bridge.ps1')
    $SecretRuntime = Join-Path $Temp 'runtime.ps1'
    @'
param($Command,$Consumer,$Name,[switch]$IncludePrevious)
if ($Command -ne 'export-env' -or -not $IncludePrevious) { throw 'fixture invocation incorrect' }
$env:MCPP43_FIXTURE_EXPORTS = 'called'
$env:CONSOLE_MCP_BEARER_TOKEN = 'fixture-legacy-current'
$env:CONSOLE_MCP_BEARER_TOKEN_PREVIOUS = 'fixture-legacy-previous'
'@ | Set-Content -LiteralPath $SecretRuntime
    $env:VAULTING_RUNTIME_CHILD = $null
    $env:LOOPING_SECRET_RUNTIME_ENABLED = '1'
    $env:MCPP43_FIXTURE_EXPORTS = $null
    $DiagnosticAwsProvider = $false
    $InitialTokenWasFallback = $true
    $InitialPrevious = 'fixture-previous'
    $ExportedCurrentToken = $null
    $ExportedPreviousToken = $null
    & $Gate
    Assert-True ($env:MCPP43_FIXTURE_EXPORTS -eq 'called') 'legacy provider not invoked in opt-in path'
    $env:MCPP43_FIXTURE_EXPORTS = $null
    $env:VAULTING_RUNTIME_CHILD = '1'
    Assert-Throws { & $Gate } 'VAULTING_PRELOADED_CONSOLE_BEARER_REQUIRED'
    Assert-True (-not $env:MCPP43_FIXTURE_EXPORTS) 'legacy fallback invoked on missing child token'
    $InitialTokenWasFallback = $false
    . $Gate
    Assert-True ($ExportedPreviousToken -eq 'fixture-previous' -and -not $env:MCPP43_FIXTURE_EXPORTS) 'explicit previous was not retained'
    $DiagnosticAwsProvider = $true
    Assert-Throws { & $Gate } 'VAULTING_CHILD_DIRECT_AWS_DISABLED'
    $env:VAULTING_RUNTIME_CHILD = 'invalid'
    Assert-Throws { & $Gate } 'VAULTING_RUNTIME_CHILD_INVALID'
    Write-Output 'VAULTING_LOOPING_COMPAT_PASS'
} finally {
    foreach ($Name in $Names) { [Environment]::SetEnvironmentVariable($Name,$Saved[$Name],'Process') }
    Remove-Item -LiteralPath $Temp -Recurse -Force
}
