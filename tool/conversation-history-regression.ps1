$ErrorActionPreference = 'Stop'
$Root = Split-Path -Parent $PSScriptRoot
$Normalizer = Join-Path $PSScriptRoot 'conversation-history-normalize.php'
$Id = '123e4567-e89b-12d3-a456-426614174000'
$Cases = @(
    @{ Name = 'success'; Json = '{"ok":true,"status":"OK","conversation_count":1,"conversations":[{"id":"123e4567-e89b-12d3-a456-426614174000","title":"Test"}]}'; Expected = 'OK'; Count = 1; Complete = $true },
    @{ Name = 'duplicate'; Json = '{"ok":true,"status":"OK","conversation_count":2,"conversations":[{"id":"123e4567-e89b-12d3-a456-426614174000","title":"A"},{"id":"123e4567-e89b-12d3-a456-426614174000","title":"B"}]}'; Expected = 'OK'; Count = 1; Complete = $false },
    @{ Name = 'more_pages'; Json = '{"ok":true,"status":"OK","conversation_count":1,"has_more":true,"conversations":[{"id":"123e4567-e89b-12d3-a456-426614174000","title":"Test"}]}'; Expected = 'OK'; Count = 1; Complete = $false },
    @{ Name = 'cursor'; Json = '{"ok":true,"status":"OK","conversation_count":1,"next_cursor":"abc","conversations":[{"id":"123e4567-e89b-12d3-a456-426614174000","title":"Test"}]}'; Expected = 'OK'; Count = 1; Complete = $false },
    @{ Name = 'truncated'; Json = '{"ok":true,"status":"OK","conversation_count":1,"truncated":true,"conversations":[{"id":"123e4567-e89b-12d3-a456-426614174000","title":"Test"}]}'; Expected = 'OK'; Count = 1; Complete = $false },
    @{ Name = 'two_pages'; Json = '{"ok":true,"status":"OK","conversation_count":2,"pages":[{"ok":true,"has_more":true,"conversations":[{"id":"123e4567-e89b-12d3-a456-426614174000","title":"A"}]},{"ok":true,"has_more":false,"conversations":[{"id":"223e4567-e89b-12d3-a456-426614174000","title":"B"}]}]}'; Expected = 'OK'; Count = 2; Complete = $true },
    @{ Name = 'pages_without_total'; Json = '{"ok":true,"status":"OK","pages":[{"ok":true,"has_more":true,"conversations":[{"id":"123e4567-e89b-12d3-a456-426614174000","title":"A"}]},{"ok":true,"has_more":false,"conversations":[{"id":"223e4567-e89b-12d3-a456-426614174000","title":"B"}]}]}'; Expected = 'OK'; Count = 2; Complete = $false },
    @{ Name = 'rate_limit'; Json = '{"ok":false,"status":"CHATGPT_CONVERSATION_HISTORY_REQUEST_FAILED","http_status":429,"conversation_count":0,"conversations":[]}'; Expected = 'rate_limited'; Count = 0; Complete = $false }
)
foreach ($Case in $Cases) {
    $Output = $Case.Json | & php $Normalizer
    if ($LASTEXITCODE -ne 0) { throw "$($Case.Name): PHP failed" }
    $Result = ($Output -join "`n") | ConvertFrom-Json
    if ($Result.status -ne $Case.Expected -or $Result.returned_count -ne $Case.Count -or $Result.complete -ne $Case.Complete) {
        throw "$($Case.Name): unexpected result"
    }
}
$Cli = Join-Path $Root 'bin\cmcp.ps1'
$Receipt = Join-Path ([System.IO.Path]::GetTempPath()) ('cmcp-history-fixture-' + [guid]::NewGuid().ToString('N') + '.json')
try {
    $Cases[0].Json | Set-Content -LiteralPath $Receipt -Encoding utf8
    $CliOutput = & $Cli list --receipt $Receipt
    if ($LASTEXITCODE -ne 0) { throw 'cmcp list CLI failed' }
    $CliResult = ($CliOutput -join "`n") | ConvertFrom-Json
    if ($CliResult.returned_count -ne 1 -or $CliResult.conversations[0].id -ne $Id) {
        throw 'cmcp list CLI returned unexpected result'
    }
    $Cache = Join-Path ([System.IO.Path]::GetTempPath()) ('cmcp-history-cache-' + [guid]::NewGuid().ToString('N') + '.json')
    try {
        $Fresh = (& $Cli list --receipt $Receipt --cache $Cache | Out-String) | ConvertFrom-Json
        if ($LASTEXITCODE -ne 0 -or -not $Fresh.complete -or -not (Test-Path -LiteralPath $Cache)) {
            throw 'Complete snapshot was not cached'
        }
        $Baseline = Get-Content -Raw -LiteralPath $Cache
        $Cases[7].Json | Set-Content -LiteralPath $Receipt -Encoding utf8
        $Stale = (& $Cli list --receipt $Receipt --cache $Cache | Out-String) | ConvertFrom-Json
        if ($LASTEXITCODE -ne 0 -or $Stale.stale -ne $true -or $Stale.source_status -ne 'rate_limited' -or $Stale.conversations[0].id -ne $Id) {
            throw 'Rate-limited receipt did not return stale cached snapshot'
        }
        if ((Get-Content -Raw -LiteralPath $Cache) -ne $Baseline) {
            throw 'Rate limit overwrote the complete cache'
        }
        $Cases[1].Json | Set-Content -LiteralPath $Receipt -Encoding utf8
        $Partial = (& $Cli list --receipt $Receipt --cache $Cache | Out-String) | ConvertFrom-Json
        if ($LASTEXITCODE -ne 0 -or $Partial.complete -ne $false) {
            throw 'Partial receipt must remain incomplete'
        }
        if ((Get-Content -Raw -LiteralPath $Cache) -ne $Baseline) {
            throw 'Partial receipt overwrote the complete cache'
        }
    } finally {
        Remove-Item -LiteralPath $Cache -ErrorAction SilentlyContinue
    }
} finally {
    Remove-Item -LiteralPath $Receipt -ErrorAction SilentlyContinue
}
Write-Output 'CONVERSATION_HISTORY_NORMALIZER_REGRESSION_PASSED'
