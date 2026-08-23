<#
.SYNOPSIS
Sets Nick's three MegaMiner SHA256 pools on one miner or every supported miner on the home LAN.

.DESCRIPTION
Dry-run is the default. When TargetIp is supplied, only that miner is inspected.
When TargetIp is omitted, the script scans 192.0.2.220/22, finds supported VNish
and stock Bitmain miners, and excludes Nick's Canaan Avalon Nano 3 by its
hardcoded MAC address. Add -Execute only after reviewing the complete dry run.
#>
[CmdletBinding()]
param(
    [string]$TargetIp = '',
    [string]$Password = '<REDACTED_SECRET>',
    [string]$StockUsername = '<REDACTED_SECRET>',
    [string]$StockPassword = '<REDACTED_SECRET>',
    [ValidateRange(100,5000)][int]$ProbeTimeoutMs = 1200,
    [ValidateRange(16,256)][int]$ProbeBatchSize = 128,
    [ValidateRange(1,5)][int]$DetectionAttempts = 3,
    [ValidateRange(30,300)][int]$ReadbackTimeoutSec = 90,
    [ValidateRange(2,30)][int]$ReadbackPollSec = 5,
    [switch]$Execute
)

$ErrorActionPreference = 'Stop'
$scanCidr = '192.0.2.220/22'
$excludedCanaanNanoMac = '<REDACTED_IDENTITY>'

function Normalize-Mac([string]$Value) {
    return (($Value -replace '[^0-9A-Fa-f]','').ToLowerInvariant())
}

function Assert-SingleTargetIp([string]$Ip) {
    $parsedIp = $null
    if (-not [System.Net.IPAddress]::TryParse($Ip, [ref]$parsedIp) -or $Ip -notmatch '^10\.0\.\d{1,3}\.\d{1,3}$') {
        throw 'TargetIp must be one valid 10.0.x.x address. Ranges and host lists are refused.'
    }
}

function Invoke-Vnish([string]$Ip, [string]$Path, [string]$Method = 'GET', $Body = $null, [string]$Token = '<REDACTED_SECRET>', [int]$TimeoutSec = 12) {
    $p = @{ Uri = "http://$Ip/api/v1/$Path"; Method = $Method; TimeoutSec = $TimeoutSec }
    if ($Token) { $p.Headers = @{ Authorization = "<REDACTED_SECRET>" } }
    if ($null -ne $Body) {
        $p.ContentType = 'application/json'
        $p.Body = ($Body | ConvertTo-Json -Depth 8 -Compress)
    }
    Invoke-RestMethod @p
}

function Invoke-Stock([string]$Ip, [string]$Path, [string]$Method = 'GET', $Body = $null, [int]$TimeoutSec = 20) {
    $curl = Get-Command curl.exe -ErrorAction Stop
    $tempBodyPath = ''
    $args = @(
        '--silent', '--fail', '--digest',
        '--user', "$StockUsername`:$StockPassword",
        '--connect-timeout', '5',
        '--max-time', [string]$TimeoutSec
    )
    if ($Method -eq 'POST') {
        # Match the stock Bitmain web UI exactly. Its jQuery request sends a
        # raw JSON body with processData=false and contentType=false. Some S21
        # builds silently ignore the pool update when application/json is
        # forced or when only the pools property is posted.
        # Some S21 stock web servers reject curl's automatic
        # Expect: 100-continue negotiation with HTTP 417. The browser UI does
        # not use that handshake, so explicitly suppress it for stock writes.
        $args += @('--request', 'POST', '--header', 'Expect:')
        if ($null -ne $Body) {
            # Windows PowerShell 5.1 can corrupt embedded JSON quotes when it
            # marshals a string argument to a native executable. Use curl's
            # @file form so the stock endpoint receives byte-for-byte JSON.
            $tempBodyPath = Join-Path ([IO.Path]::GetTempPath()) ("megaminer-stock-$([guid]::NewGuid().ToString('N')).json")
            $jsonBody = $Body | ConvertTo-Json -Depth 8 -Compress
            [IO.File]::WriteAllText($tempBodyPath, $jsonBody, (New-Object Text.UTF8Encoding($false)))
            $args += @('--data-binary', "@$tempBodyPath")
        }
    }
    $args += "http://$Ip/cgi-bin/$Path.cgi"
    try {
        $raw = & $curl.Source @args
        $curlExitCode = $LASTEXITCODE
    } finally {
        if (-not [string]::IsNullOrWhiteSpace($tempBodyPath) -and (Test-Path -LiteralPath $tempBodyPath)) {
            Remove-Item -LiteralPath $tempBodyPath -Force -ErrorAction SilentlyContinue
        }
    }
    if ($curlExitCode -ne 0) { throw "Stock Bitmain API request failed: $Method $Path on $Ip" }
    if ([string]::IsNullOrWhiteSpace([string]$raw)) { return $null }
    # Windows PowerShell captures native stdout as an array of lines. Piping
    # that array directly into ConvertFrom-Json can return Object[] instead of
    # one PSCustomObject, which breaks complete-config updates. Reassemble the
    # response before parsing it.
    $jsonText = [string]::Join([Environment]::NewLine, @($raw))
    try { return (ConvertFrom-Json -InputObject $jsonText) } catch { throw "Stock Bitmain API returned invalid JSON for $Path on $Ip." }
}

function Get-UserPools($Pools) {
    $items = @($Pools)
    if ($items | Where-Object { $_.PSObject.Properties.Name -contains 'pool_type' }) {
        return @($items | Where-Object { [string]$_.pool_type -eq 'UserPool' })
    }
    return @($items | Where-Object { [string]$_.url -notmatch '^DevFee(:|$)' })
}

function Normalize-PoolUrl([string]$Value) {
    # VNish stores and returns Stratum V1 endpoints without the optional
    # stratum+tcp:// prefix. Treat those two spellings as equivalent while
    # preserving every other part of the endpoint for exact comparison.
    $normalized = ([string]$Value).Trim().ToLowerInvariant()
    return ($normalized -replace '^stratum\+tcp://', '')
}

function Assert-Pools($Saved, $Desired, [string]$Ip) {
    $savedItems = @($Saved)
    if ($savedItems.Count -ne 3) { throw "$Ip post-write readback returned $($savedItems.Count) pools, expected 3." }
    for ($i=0; $i -lt 3; $i++) {
        $savedUrl = Normalize-PoolUrl ([string]$savedItems[$i].url)
        $desiredUrl = Normalize-PoolUrl ([string]$Desired[$i].url)
        if ($savedUrl -ne $desiredUrl -or [string]$savedItems[$i].user -ne [string]$Desired[$i].user) {
            throw "$Ip post-write pool $i does not exactly match the requested URL and worker."
        }
    }
}

function Get-ScanAddresses {
    $addresses = New-Object System.Collections.Generic.List[string]
    for ($third = 0; $third -le 3; $third++) {
        for ($fourth = 1; $fourth -le 254; $fourth++) {
            $addresses.Add("10.0.$third.$fourth")
        }
    }
    return @($addresses)
}

function Find-MinerApiHosts {
    $addresses = @(Get-ScanAddresses)
    $openHosts = New-Object System.Collections.Generic.List[string]
    for ($offset = 0; $offset -lt $addresses.Count; $offset += $ProbeBatchSize) {
        $last = [Math]::Min($offset + $ProbeBatchSize - 1, $addresses.Count - 1)
        $attempts = @()
        for ($index = $offset; $index -le $last; $index++) {
            $client = New-Object System.Net.Sockets.TcpClient
            $attempts += [pscustomobject]@{
                Ip = $addresses[$index]
                Client = $client
                Task = $client.ConnectAsync($addresses[$index], 4028)
            }
        }
        Start-Sleep -Milliseconds $ProbeTimeoutMs
        foreach ($attempt in $attempts) {
            try {
                if ($attempt.Client.Connected) { $openHosts.Add([string]$attempt.Ip) }
            } finally {
                $attempt.Client.Dispose()
            }
        }
    }
    return @($openHosts | Sort-Object { [version]$_ })
}

function Get-NeighborMac([string]$Ip) {
    try {
        $neighbor = Get-NetNeighbor -AddressFamily IPv4 -IPAddress $Ip -ErrorAction SilentlyContinue |
            Where-Object { -not [string]::IsNullOrWhiteSpace([string]$_.LinkLayerAddress) } |
            Select-Object -First 1
        return [string]$neighbor.LinkLayerAddress
    } catch {
        return ''
    }
}

function Get-ExcludedCanaanNeighbors {
    try {
        return @(Get-NetNeighbor -AddressFamily IPv4 -ErrorAction SilentlyContinue |
            Where-Object {
                (Normalize-Mac ([string]$_.LinkLayerAddress)) -eq (Normalize-Mac $excludedCanaanNanoMac) -and
                [string]$_.IPAddress -match '^10\.0\.[0-3]\.\d{1,3}$'
            } |
            Select-Object -Property @{Name='Ip';Expression={[string]$_.IPAddress}}, @{Name='Mac';Expression={[string]$_.LinkLayerAddress}} -Unique)
    } catch {
        return @()
    }
}

function Get-MinerContext([string]$Ip, [switch]$DetailedFailure) {
    $diagnostics = New-Object System.Collections.Generic.List[string]
    for ($attempt = 1; $attempt -le $DetectionAttempts; $attempt++) {
        try {
            $info = Invoke-Vnish $Ip 'info' 'GET' $null '' 5
            $summary = Invoke-Vnish $Ip 'summary' 'GET' $null '' 5
            $mac = [string]$info.system.network_status.mac
            $currentPools = @(Get-UserPools $summary.miner.pools)
            if ((Normalize-Mac $mac).Length -ne 12) { throw 'VNish API returned no valid MAC address.' }
            return [pscustomobject]@{
                Ip = $Ip
                FirmwareType = 'vnish'
                Mac = $mac
                CurrentPools = $currentPools
            }
        } catch {
            $diagnostics.Add("attempt $attempt VNish: $($_.Exception.Message)")
        }

        try {
            $info = Invoke-Stock $Ip 'get_system_info' 'GET' $null 8
            $stockConfig = Invoke-Stock $Ip 'get_miner_conf' 'GET' $null 8
            $mac = [string]$info.macaddr
            $currentPools = @($stockConfig.pools)
            if ((Normalize-Mac $mac).Length -ne 12) { throw 'Stock Bitmain API returned no valid MAC address.' }
            return [pscustomobject]@{
                Ip = $Ip
                FirmwareType = 'stock'
                Mac = $mac
                CurrentPools = $currentPools
                RawConfig = $stockConfig
            }
        } catch {
            $diagnostics.Add("attempt $attempt stock: $($_.Exception.Message)")
        }

        if ($attempt -lt $DetectionAttempts) {
            Write-Host "RETRY: $Ip did not identify as VNish or stock Bitmain on attempt $attempt/$DetectionAttempts; waiting 5 seconds."
            Start-Sleep -Seconds 5
        }
    }

    if ($DetailedFailure) {
        throw "$Ip did not answer as VNish or supported stock Bitmain after $DetectionAttempts attempt(s). Diagnostics: $($diagnostics -join ' | ')"
    }
    return $null
}

function Wait-PoolReadback($Context, $Desired, [string]$Token = '<REDACTED_SECRET>') {
    $ip = [string]$Context.Ip
    $deadline = (Get-Date).AddSeconds($ReadbackTimeoutSec)
    $attempt = 0
    $lastError = 'No readback attempt completed.'
    $readToken = $Token

    while ((Get-Date) -lt $deadline) {
        $attempt++
        try {
            if ($Context.FirmwareType -eq 'vnish') {
                if ([string]::IsNullOrWhiteSpace($readToken)) {
                    $unlock = Invoke-Vnish $ip 'unlock' 'POST' @{ pw=$Password }
                    if ([string]::IsNullOrWhiteSpace([string]$unlock.token)) { throw 'VNish authentication returned no token.' }
                    $readToken = [string]$unlock.token
                }
                $saved = @((Invoke-Vnish $ip 'settings' 'GET' $null $readToken).miner.pools)
            } else {
                $saved = @((Invoke-Stock $ip 'get_miner_conf').pools)
            }
            Assert-Pools $saved $Desired $ip
            Write-Host "READBACK: $ip verified all three pools on attempt $attempt."
            return $saved
        } catch {
            $lastError = $_.Exception.Message
            $readToken = '<REDACTED_SECRET>'
            $remaining = [Math]::Max(0, [int](($deadline - (Get-Date)).TotalSeconds))
            Write-Host "WAIT: $ip pool readback attempt $attempt failed: $lastError. Remaining timeout: ${remaining}s."
            if ((Get-Date).AddSeconds($ReadbackPollSec) -lt $deadline) {
                Start-Sleep -Seconds $ReadbackPollSec
            } else {
                break
            }
        }
    }
    throw "$ip did not return the exact requested pools within $ReadbackTimeoutSec seconds. Last readback error: $lastError"
}

function Get-DesiredPools([string]$Suffix) {
    return @(
        [pscustomobject][ordered]@{ url='stratum+tcp://pool1.example.invalid:3333'; user="<REDACTED_SECRET>"; pass='<REDACTED_SECRET>'; order=0; id=0 },
        [pscustomobject][ordered]@{ url='stratum+tcp://pool2.example.invalid:3333'; user="<REDACTED_SECRET>"; pass='<REDACTED_SECRET>'; order=1; id=1 },
        [pscustomobject][ordered]@{ url='stratum+tcp://pool3.example.invalid:3333'; user="<REDACTED_SECRET>"; pass='<REDACTED_SECRET>'; order=2; id=2 }
    )
}

function Invoke-VnishPoolWrite([string]$Ip, $Desired) {
    # A VNish factory reset can return the identity endpoint before its HTTP
    # worker is fully stable. Treat connection resets during this exact,
    # idempotent pool write as transient and retry within the same bounded
    # timeout used for readback.
    $deadline = (Get-Date).AddSeconds($ReadbackTimeoutSec)
    $attempt = 0
    $lastError = 'No VNish pool write attempt completed.'
    while ((Get-Date) -lt $deadline) {
        $attempt++
        try {
            $unlock = Invoke-Vnish $Ip 'unlock' 'POST' @{ pw=$Password }
            if ([string]::IsNullOrWhiteSpace([string]$unlock.token)) { throw "$Ip VNish authentication returned no token." }
            $token = [string]$unlock.token
            Invoke-Vnish $Ip 'settings' 'POST' @{ miner=@{ pools=$Desired } } $token | Out-Null
            Write-Host "WRITE: $Ip accepted the VNish pool request on attempt $attempt."
            return $token
        } catch {
            $lastError = $_.Exception.Message
            $remaining = [Math]::Max(0, [int](($deadline - (Get-Date)).TotalSeconds))
            Write-Host "WAIT: $Ip VNish pool write attempt $attempt failed: $lastError. Remaining timeout: ${remaining}s."
            if ((Get-Date).AddSeconds($ReadbackPollSec) -lt $deadline) {
                Start-Sleep -Seconds $ReadbackPollSec
            } else {
                break
            }
        }
    }
    throw "$Ip did not accept the VNish pool write within $ReadbackTimeoutSec seconds. Last write error: $lastError"
}

function Invoke-PoolUpdate($Context) {
    $ip = [string]$Context.Ip
    $mac = [string]$Context.Mac
    $suffix = Normalize-Mac $mac
    if ($suffix.Length -ne 12) { throw "$ip returned an invalid MAC address: $mac" }
    $desired = @(Get-DesiredPools $suffix)

    Write-Host ''
    Write-Host "Target: $ip  firmware: $($Context.FirmwareType)  MAC: $mac  worker suffix: $suffix"
    Write-Host 'Current pools:'
    $Context.CurrentPools | Select-Object id,url,user,status | Format-Table -AutoSize
    Write-Host 'Desired replacement pools:'
    $desired | Select-Object id,url,user | Format-Table -AutoSize

    if (-not $Execute) {
        Write-Host "DRY RUN: no pool write was made on $ip."
        return [pscustomobject]@{ Ip=$ip; Mac=$mac; Firmware=$Context.FirmwareType; Result='dry-run' }
    }

    if ($Context.FirmwareType -eq 'vnish') {
        $token = Invoke-VnishPoolWrite $ip $desired
        $saved = @(Wait-PoolReadback $Context $desired $token)
    } else {
        $stockDesired = @($desired | ForEach-Object { [ordered]@{ url=$_.url; user=$_.user; pass=$_.pass } })
        # The stock UI does not post get_miner_conf verbatim. It maps the
        # readback keys bitmain-work-mode and bitmain-freq-level to the form
        # keys miner-mode and freq-level. Reproduce that exact UI payload so
        # current fan/mode settings are preserved and the pools are accepted.
        $stockConfig = $Context.RawConfig
        if ($null -eq $stockConfig) { $stockConfig = Invoke-Stock $ip 'get_miner_conf' }
        $stockPayload = [ordered]@{
            'bitmain-fan-ctrl' = [bool]$stockConfig.'bitmain-fan-ctrl'
            'bitmain-fan-pwm' = [string]$stockConfig.'bitmain-fan-pwm'
            'bitmain-hashrate-percent' = [string]$stockConfig.'bitmain-hashrate-percent'
            'bitmain-user-ip-cat' = [int]$stockConfig.'bitmain-user-ip-cat'
            'miner-mode' = [int]$stockConfig.'bitmain-work-mode'
            pools = $stockDesired
        }
        if ($null -ne $stockConfig.'bitmain-freq-level') {
            $stockPayload['freq-level'] = [string]$stockConfig.'bitmain-freq-level'
        }
        $setResponse = Invoke-Stock $ip 'set_miner_conf' 'POST' $stockPayload
        if ($null -eq $setResponse -or [string]$setResponse.stats -ne 'success') {
            $responseCode = if ($null -eq $setResponse) { 'empty response' } else { [string]$setResponse.code }
            throw "$ip stock Bitmain set_miner_conf did not return stats=success. Response: $responseCode"
        }
        $saved = @(Wait-PoolReadback $Context $desired)
    }

    Write-Host "VERIFIED: $ip exact $($Context.FirmwareType) post-write URL/worker readback matched all three pools."
    $saved | Select-Object id,url,user,status | Format-Table -AutoSize
    return [pscustomobject]@{ Ip=$ip; Mac=$mac; Firmware=$Context.FirmwareType; Result='verified' }
}

Write-Host 'Dry-run is the default. Add -Execute to replace all three pools.'
$bulkMode = [string]::IsNullOrWhiteSpace($TargetIp)
$contexts = New-Object System.Collections.Generic.List[object]
$excluded = New-Object System.Collections.Generic.List[object]

if (-not $bulkMode) {
    Assert-SingleTargetIp $TargetIp
    $context = Get-MinerContext $TargetIp -DetailedFailure
    $contexts.Add($context)
} else {
    Write-Host "BULK MODE: no TargetIp supplied. Scanning $scanCidr for miner API port 4028."
    Write-Host "EXCLUSION: Canaan Avalon Nano 3 MAC $excludedCanaanNanoMac will never be changed in bulk mode."
    $minerApiHosts = @(Find-MinerApiHosts)
    Write-Host "SCAN: found $($minerApiHosts.Count) host(s) with TCP port 4028 open. Identifying supported miners."

    foreach ($device in @(Get-ExcludedCanaanNeighbors)) {
        Write-Host "EXCLUDED: $($device.Ip) MAC $($device.Mac) matches the hardcoded Canaan Nano exclusion."
        $excluded.Add([pscustomobject]@{ Ip=$device.Ip; Mac=$device.Mac; Reason='Canaan Nano hardcoded exclusion' })
    }

    foreach ($ip in $minerApiHosts) {
        $neighborMac = Get-NeighborMac $ip
        if ((Normalize-Mac $neighborMac) -eq (Normalize-Mac $excludedCanaanNanoMac)) {
            if (@($excluded | Where-Object { $_.Ip -eq $ip }).Count -eq 0) {
                Write-Host "EXCLUDED: $ip MAC $neighborMac matches the hardcoded Canaan Nano exclusion."
                $excluded.Add([pscustomobject]@{ Ip=$ip; Mac=$neighborMac; Reason='Canaan Nano hardcoded exclusion' })
            }
            continue
        }

        $context = Get-MinerContext $ip
        if ($null -eq $context) { continue }
        if ((Normalize-Mac $context.Mac) -eq (Normalize-Mac $excludedCanaanNanoMac)) {
            if (@($excluded | Where-Object { $_.Ip -eq $ip }).Count -eq 0) {
                Write-Host "EXCLUDED: $ip firmware-reported MAC $($context.Mac) matches the hardcoded Canaan Nano exclusion."
                $excluded.Add([pscustomobject]@{ Ip=$ip; Mac=$context.Mac; Reason='Canaan Nano hardcoded exclusion' })
            }
            continue
        }
        $contexts.Add($context)
    }

    if ($contexts.Count -eq 0) { throw "No supported non-Canaan miners were discovered on $scanCidr." }
    Write-Host "DISCOVERED: $($contexts.Count) supported non-Canaan miner(s) eligible for pool configuration."
}

$results = New-Object System.Collections.Generic.List[object]
$failures = New-Object System.Collections.Generic.List[object]
foreach ($context in $contexts) {
    try {
        $results.Add((Invoke-PoolUpdate $context))
    } catch {
        Write-Error -ErrorAction Continue "FAILED: $($context.Ip): $($_.Exception.Message)"
        $failures.Add([pscustomobject]@{ Ip=$context.Ip; Mac=$context.Mac; Error=$_.Exception.Message })
        if (-not $bulkMode) { throw }
    }
}

Write-Host ''
Write-Host 'SUMMARY:'
$results | Format-Table -AutoSize
if ($excluded.Count -gt 0) {
    Write-Host 'Excluded devices:'
    $excluded | Format-Table -AutoSize
}
if ($failures.Count -gt 0) {
    Write-Host 'Failures:'
    $failures | Format-Table -AutoSize
    throw "$($failures.Count) miner(s) failed. Review the failure table above."
}

if ($Execute) {
    Write-Host "COMPLETE: verified pool replacement on $($results.Count) miner(s); excluded $($excluded.Count) Canaan Nano device(s)."
} else {
    Write-Host "DRY RUN COMPLETE: reviewed $($results.Count) miner(s); excluded $($excluded.Count) Canaan Nano device(s); no writes were made."
}
