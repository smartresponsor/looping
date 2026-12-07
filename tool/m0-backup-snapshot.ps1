$ErrorActionPreference = 'Stop'
$repo = (Resolve-Path '.').Path
$root = 'D:\PhpStormProjects\mcp-backups'
$stamp = (Get-Date).ToUniversalTime().ToString('yyyyMMddTHHmmssZ')
$dest = Join-Path $root ('looping-windows-' + $stamp)
New-Item -ItemType Directory -Path $dest -Force | Out-Null
git status --porcelain=v1 -uall | Out-File -Encoding utf8 (Join-Path $dest 'git-status.txt')
git rev-parse HEAD | Out-File -Encoding ascii (Join-Path $dest 'head.txt')
git diff --binary > (Join-Path $dest 'tracked.patch')
git diff --cached --binary > (Join-Path $dest 'staged.patch')
$archive = Join-Path $dest 'worktree.tar.gz'
tar -czf $archive --exclude='Looping/.console-mcp/local-php-server-log/8765-2026-10-29T17-12-30-065Z-stderr.log' -C (Split-Path -Parent $repo) (Split-Path -Leaf $repo)
if ($LASTEXITCODE -ne 0) { throw 'tar failed' }
$hash = (Get-FileHash -Algorithm SHA256 $archive).Hash
if ($hash -ne (Get-FileHash -Algorithm SHA256 $archive).Hash) { throw 'hash mismatch' }
Write-Output ('SNAPSHOT=' + $archive)
Write-Output ('SHA256=' + $hash)
