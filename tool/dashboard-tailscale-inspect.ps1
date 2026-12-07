$ErrorActionPreference = 'Stop'
$Tailscale = (Get-Command tailscale -ErrorAction Stop).Source
& $Tailscale serve status
if ($LASTEXITCODE -ne 0) { throw 'Cannot inspect Tailscale Serve' }
& $Tailscale serve --help | Select-Object -First 65
