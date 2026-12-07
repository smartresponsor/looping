param([int]$Port = 18987)
$ErrorActionPreference = 'Stop'
$listener = [System.Net.HttpListener]::new()
$listener.Prefixes.Add("http://127.0.0.1:$Port/")
try {
  $listener.Start()
  Write-Output "M2_STREAM_LISTENING port=$Port"
  $ctx = $listener.GetContext()
  $res = $ctx.Response
  $res.StatusCode = 200
  $res.ContentType = 'text/event-stream'
  $res.Headers.Add('Access-Control-Allow-Origin', '*')
  $res.Headers.Add('Cache-Control', 'no-cache, no-transform')
  $res.SendChunked = $true
  for ($i = 0; $i -lt 3; $i++) {
    $bytes = [System.Text.Encoding]::UTF8.GetBytes("data: $i`n`n")
    $res.OutputStream.Write($bytes, 0, $bytes.Length)
    $res.OutputStream.Flush()
    Write-Output "M2_STREAM_SENT index=$i time=$([DateTimeOffset]::UtcNow.ToUnixTimeMilliseconds())"
    if ($i -lt 2) { Start-Sleep -Milliseconds 1000 }
  }
  $res.Close()
} finally { $listener.Stop(); $listener.Close() }
