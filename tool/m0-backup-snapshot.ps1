param([string]$BackupRoot = '')
$ErrorActionPreference = 'Stop'
$repo = (Resolve-Path '.').Path
$workspace = Split-Path -Parent (Split-Path -Parent $repo)
$platform = if ($IsWindows) { 'windows' } else { 'ubuntu' }
$root = if ($BackupRoot) { $BackupRoot } elseif ($IsWindows) { Join-Path (Split-Path -Parent $workspace) 'mcp-backups' } else { Join-Path $workspace 'mcp-backups' }
$stamp = (Get-Date).ToUniversalTime().ToString('yyyyMMddTHHmmssZ')
$dest = Join-Path $root ('looping-' + $platform + '-' + $stamp)
New-Item -ItemType Directory -Path $dest -Force | Out-Null
git status --porcelain=v1 -uall | Out-File -Encoding utf8 (Join-Path $dest 'git-status.txt')
git rev-parse HEAD | Out-File -Encoding ascii (Join-Path $dest 'head.txt')
git diff --binary > (Join-Path $dest 'tracked.patch')
git diff --cached --binary > (Join-Path $dest 'staged.patch')
$archive = Join-Path $dest 'worktree.tar.gz'
$tarArgs = @('-czf', $archive)
if ($IsWindows) { $tarArgs += '--exclude=Looping/.console-mcp/local-php-server-log/8765-2026-10-29T17-12-30-065Z-stderr.log' }
$tarArgs += @('-C', (Split-Path -Parent $repo), (Split-Path -Leaf $repo))
& tar @tarArgs
if ($LASTEXITCODE -ne 0) { throw 'tar failed' }
$hash = (Get-FileHash -Algorithm SHA256 $archive).Hash
if ($hash -ne (Get-FileHash -Algorithm SHA256 $archive).Hash) { throw 'hash mismatch' }
Write-Output ('SNAPSHOT=' + $archive)
Write-Output ('SHA256=' + $hash)
