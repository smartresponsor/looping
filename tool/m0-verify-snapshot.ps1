param([Parameter(Mandatory=$true)][string]$Archive)
$ErrorActionPreference = 'Stop'
if (-not (Test-Path -LiteralPath $Archive -PathType Leaf)) { throw 'Archive missing' }
$entries = @(tar -tzf $Archive)
if ($LASTEXITCODE -ne 0 -or $entries.Count -lt 5) { throw 'Archive listing failed' }
$needed = @('Looping/.git/HEAD','Looping/tool/m0-backup-snapshot.ps1')
if ($Archive -match 'ubuntu') { $needed = @('looping/.git/HEAD','looping/tool/m0-backup-snapshot.ps1') }
foreach ($n in $needed) { if (-not ($entries -contains $n)) { throw ('Missing: ' + $n) } }
$hash = (Get-FileHash -LiteralPath $Archive -Algorithm SHA256).Hash
Write-Output ('ARCHIVE=' + $Archive)
Write-Output ('ENTRIES=' + $entries.Count)
Write-Output ('SHA256=' + $hash)
$prefix = if ($Archive -match 'ubuntu') { 'looping' } else { 'Looping' }
$restoredHead = @(tar -xOf $Archive ($prefix + '/.git/HEAD')) -join ''
if ($LASTEXITCODE -ne 0 -or $restoredHead -notmatch 'refs/heads/master') { throw 'Git HEAD restore check failed' }
Write-Output ('RESTORED_HEAD=' + $restoredHead.Trim())
Write-Output 'PARTIAL_RESTORE_OK=YES'
Write-Output 'LISTING_OK=YES'
