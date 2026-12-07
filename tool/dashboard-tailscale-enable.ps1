$ErrorActionPreference = 'Stop'
$Tailscale = (Get-Command tailscale -ErrorAction Stop).Source
& $Tailscale serve --bg --yes 8765
if ($LASTEXITCODE -ne 0) { throw 'Tailscale Serve could not be enabled' }
& $Tailscale serve status
if ($LASTEXITCODE -ne 0) { throw 'Tailscale Serve status failed' }
