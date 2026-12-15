$ErrorActionPreference='Stop'
# No live calls, no credentials, no existing runtime changes. Spawn child
# PowerShell processes under the retired process configuration only.
$Root=Split-Path -Parent $PSScriptRoot
$Pwsh=(Get-Process -Id $PID).Path
$Prior=[Environment]::GetEnvironmentVariable('CONSOLE_MCP_ORCHESTRATION_OWNER','Process')
$Fixture=Join-Path ([IO.Path]::GetTempPath()) ('loop-retire-'+[guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $Fixture | Out-Null
try {
    $env:CONSOLE_MCP_ORCHESTRATION_OWNER='loop-mcp'
    $Calls=@(
      @{p='bin/cmcp.ps1'; a=@('worker-once',(Join-Path $Fixture 'queue.json'),'test-worker')},
      @{p='bin/cmcp.ps1'; a=@('adopt','fixture','M1','00000000-0000-0000-0000-000000000000')},
      @{p='tool/runner-adopt-current-chat.ps1'; a=@('-ComponentName','fixture','-ExistingLocation','00000000-0000-0000-0000-000000000000')},
      @{p='tool/runner-daemon.ps1'; a=@('-Task','fixture')},
      @{p='tool/runner-adapter.ps1'; a=@('-Task','fixture')},
      @{p='tool/runner-feed-result.ps1'; a=@('-ResultPath',(Join-Path $Fixture 'result.json'))},
      @{p='tool/runner-transport-adapter.ps1'; a=@('-Task','fixture','-PayloadPath',(Join-Path $Fixture 'payload.json'),'-ResultPath',(Join-Path $Fixture 'result.json'))},
      @{p='tool/runner-scheduled-task.ps1'; a=@('-TargetRepo',$Fixture,'-MaxIterations','1','-Name','fixture','-InitialPrompt','fixture','-AdoptChatId','00000000-0000-0000-0000-000000000000','-ExpectedTargetId','00000000000000000000000000000000')},
      @{p='tool/runner-task-bank-loop.ps1'; a=@('-TargetRepo',$Fixture,'-MaxIterations','1','-Name','fixture')},
      @{p='tool/runner-repo-smoke.ps1'; a=@('-TargetRepo',$Fixture)},
      @{p='tool/runner-runtime-smoke.ps1'; a=@()}
    )
    foreach($Call in $Calls){
      $Script=Join-Path $Root $Call.p
      $Params=$Call.a
      $Output=& $Pwsh -NoProfile -NonInteractive -File $Script @Params 2>&1 | Out-String
      if($LASTEXITCODE -eq 0 -or $Output -notmatch 'LEGACY_ORCHESTRATION_RETIRED_OR_INVALID'){throw ('RETIREMENT_GATE_FAILED '+$Call.p+' '+$Output)}
    }
    if(@(Get-ChildItem -LiteralPath $Fixture -Force).Count -ne 0){throw 'RETIREMENT_FIXTURE_MUTATED'}
    & node (Join-Path $PSScriptRoot 'legacy-runner-retirement-regression.mjs')
    if($LASTEXITCODE -ne 0){throw 'NODE_RETIREMENT_GATE_FAILED'}
    $env:CONSOLE_MCP_ORCHESTRATION_OWNER='invalid'
    & node (Join-Path $PSScriptRoot 'legacy-runner-retirement-regression.mjs')
    if($LASTEXITCODE -ne 0){throw 'INVALID_OWNER_GATE_FAILED'}
    Write-Output 'LOOPING_NATIVE_RETIREMENT_PASS'
} finally {
    [Environment]::SetEnvironmentVariable('CONSOLE_MCP_ORCHESTRATION_OWNER',$Prior,'Process')
    Remove-Item -LiteralPath $Fixture -Recurse -Force
}
