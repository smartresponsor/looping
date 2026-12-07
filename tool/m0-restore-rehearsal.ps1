param([Parameter(Mandatory=$true)][string]$Archive)
$ErrorActionPreference = 'Stop'
$archiveDir = Split-Path -Parent $Archive
$dest = Join-Path $archiveDir 'restore-rehearsal'
if (Test-Path -LiteralPath $dest) { throw 'Restore destination already exists; will not overwrite' }
New-Item -ItemType Directory -Path $dest -Force | Out-Null
tar -xzf $Archive -C $dest
if ($LASTEXITCODE -ne 0) { throw 'Full extraction failed; retain partial directory for investigation' }
$repoName = if ($Archive -match 'ubuntu') { 'looping' } else { 'Looping' }
$restored = Join-Path $dest $repoName
$headFile = Join-Path $restored '.git/HEAD'
if (-not (Test-Path -LiteralPath $headFile)) { throw 'Restored Git HEAD missing' }
$head = (Get-Content -LiteralPath $headFile -Raw).Trim()
if ($head -ne 'ref: refs/heads/master') { throw ('Unexpected HEAD: ' + $head) }
$sourceArchiveHash = (Get-FileHash -LiteralPath $Archive -Algorithm SHA256).Hash
Write-Output ('RESTORE_PATH=' + $restored)
Write-Output ('HEAD=' + $head)
Write-Output ('ARCHIVE_SHA256=' + $sourceArchiveHash)
Write-Output 'FULL_EXTRACT_OK=YES'
