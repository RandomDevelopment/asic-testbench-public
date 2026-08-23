<#
.SYNOPSIS
Safely converts one verified S21, or every eligible S21 on the LAN, to MegaMiner VNish through stock Bitmain firmware.

.DESCRIPTION
Dry-run is the default. When TargetIp is supplied, only that miner is processed.
When TargetIp is omitted, the script scans 192.0.2.220/22, excludes Nick's Canaan
Avalon Nano 3 by its hardcoded MAC address, and processes each eligible S21
independently. FirmwareDir defaults to the current Windows user's Downloads
folder. If BitmainFirmwarePath is omitted, the newest compatible local stock
Bitmain S21 image is selected and BitmainExpectedVersion is derived from its
filename. FirmwareVersion defaults to 'latest', which selects the highest
compatible MegaMiner S21 image in FirmwareDir. Supply an exact semantic version
such as 1.2.7, 1.2.8, or 1.3.3 to pin the installation. Add -Execute only after
reviewing the full dry-run output.

The current workflow is intentionally S21-only. It detects stock Bitmain,
VNish, Braiins OS, and LuxOS, uses the documented uninstall path for detected
custom firmware, applies pools between firmware transitions, verifies the final
MegaMiner build, resets VNish settings to defaults, and restores Hashcore only
when this script closed a process that was running at launch.
#>
[CmdletBinding()]
param(
    [string]$TargetIp = '',
    [string]$ExpectedModel = 's21',
    [string]$ExpectedControlBoard = '',
    [string]$AsicRsIdentityJson = '',
    [ValidatePattern('^(?:latest|\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?)$')][string]$FirmwareVersion = 'latest',
    [string]$BitmainFirmwarePath = '',
    [string]$BitmainExpectedVersion = '',
    [string]$BitmainFirmwareSha256 = '',
    [ValidateSet('sd','nand')][string]$InstallType = 'nand',
    [string]$FirmwareDir = '',
    [string]$Helper = 'C:\OpenClaw\Hashcore\hashcore_vnish_install.ps1',
    [string]$PoolScript = 'C:\Users\Windows11Games\Desktop\Set-MegaMiner-Pools.ps1',
    [string]$ToolkitDir = 'C:\Users\Windows11Games\Downloads\HashcoreToolkit-1.6.1-Windows',
    [string]$LogDir = 'C:\Users\Windows11Games\Desktop\Firmware-Install-Logs',
    [string]$Password = '<REDACTED_SECRET>',
    [string]$StockUsername = '<REDACTED_SECRET>',
    [string]$StockPassword = '<REDACTED_SECRET>',
    [string]$BraiinsUsername = '<REDACTED_SECRET>',
    [string]$BraiinsPassword = '<REDACTED_SECRET>',
    [ValidateRange(100,5000)][int]$ProbeTimeoutMs = 1200,
    [ValidateRange(16,256)][int]$ProbeBatchSize = 128,
    [int]$TransitionTimeoutMinutes = 12,
    [switch]$Execute
)

$ErrorActionPreference = 'Stop'
$scanCidr = '192.0.2.220/22'
$excludedCanaanNanoMac = '<REDACTED_IDENTITY>'
$base = "http://$TargetIp/api/v1"
$boardAliases = @{
    'aml'='aml'; 'amlogic'='aml';
    'bb'='bb'; 'beaglebone'='bb'; 'beagleboneblack'='bb';
    'xil'='xil'; 'xilinx'='xil';
    'cv'='cv'; 'cvitek'='cv';
    'stm'='stm'; 'stm32'='stm'
}

function Write-Step([string]$Stage, [string]$Message) {
    Write-Host ("[{0}] [{1}] {2}" -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $Stage.ToUpperInvariant(), $Message)
}

function Normalize([string]$Value) {
    return $Value.ToLowerInvariant() -replace '[^a-z0-9]',''
}

function Normalize-Board([string]$Value) {
    $key = Normalize $Value
    return [string]$boardAliases[$key]
}

function Normalize-Mac([string]$Value) {
    return (($Value -replace '[^0-9A-Fa-f]','').ToLowerInvariant())
}

function Stop-HashcoreProcesses {
    $instances = @(Get-CimInstance Win32_Process -Filter "Name='hashcore-toolkit.exe'" -ErrorAction SilentlyContinue)
    foreach ($instance in $instances) {
        $result = Invoke-CimMethod -InputObject $instance -MethodName Terminate -ErrorAction Stop
        if ([int]$result.ReturnValue -ne 0) {
            throw "Hashcore process $($instance.ProcessId) refused termination with WMI return $($result.ReturnValue)."
        }
    }
    $deadline = (Get-Date).AddSeconds(15)
    while ((Get-Date) -lt $deadline -and (Get-Process -Name 'hashcore-toolkit' -ErrorAction SilentlyContinue)) {
        Start-Sleep -Seconds 1
    }
    if (Get-Process -Name 'hashcore-toolkit' -ErrorAction SilentlyContinue) {
        throw 'Hashcore still has a running process after the bounded termination wait.'
    }
}

function Resolve-DownloadsDirectory {
    $currentProfile = [Environment]::GetFolderPath('UserProfile')
    if (-not [string]::IsNullOrWhiteSpace($currentProfile) -and $currentProfile -notmatch '(?i)\\systemprofile$') {
        return (Join-Path $currentProfile 'Downloads')
    }

    try {
        $interactiveUser = [string](Get-CimInstance Win32_ComputerSystem -ErrorAction Stop).UserName
        if (-not [string]::IsNullOrWhiteSpace($interactiveUser)) {
            $userName = $interactiveUser.Split('\\')[-1]
            $profile = Get-CimInstance Win32_UserProfile -ErrorAction Stop |
                Where-Object { -not $_.Special -and (Split-Path ([string]$_.LocalPath) -Leaf) -eq $userName } |
                Select-Object -First 1
            if ($null -ne $profile -and -not [string]::IsNullOrWhiteSpace([string]$profile.LocalPath)) {
                return (Join-Path ([string]$profile.LocalPath) 'Downloads')
            }
        }
    } catch {}

    if (-not [string]::IsNullOrWhiteSpace($currentProfile)) {
        return (Join-Path $currentProfile 'Downloads')
    }
    throw 'Could not resolve a Windows user profile for the default Downloads directory. Supply -FirmwareDir explicitly.'
}

if ([string]::IsNullOrWhiteSpace($FirmwareDir)) {
    $FirmwareDir = Resolve-DownloadsDirectory
}

function Invoke-Vnish([string]$Path, [string]$Method = 'GET', $Body = $null, [string]$Token = '<REDACTED_SECRET>') {
    $p = @{ Uri = "$base/$Path"; Method = $Method; TimeoutSec = 20 }
    if ($Token) { $p.Headers = @{ Authorization = "<REDACTED_SECRET>" } }
    if ($null -ne $Body) {
        $p.ContentType = 'application/json'
        $p.Body = ($Body | ConvertTo-Json -Depth 8 -Compress)
    }
    Invoke-RestMethod @p
}

function Get-VnishInfo {
    try {
        $result = Invoke-Vnish 'info'
        # Braiins OS serves its HTML application shell for unknown /api/v1
        # routes. Invoke-RestMethod can return that nonempty HTML without
        # throwing, so require the VNish identity marker before classifying
        # the response as VNish firmware.
        if ([string]$result.fw_name -match '^vnish$') { return $result }
    } catch {}
    return $null
}

function Get-VnishToken {
    $unlock = Invoke-Vnish 'unlock' 'POST' @{ pw=$Password }
    if ([string]::IsNullOrWhiteSpace([string]$unlock.token)) { throw 'VNish authentication failed.' }
    return [string]$unlock.token
}

function Invoke-VnishAuthorizedPost([string]$Path, $Body = $null) {
    $token = Get-VnishToken
    return (Invoke-Vnish $Path 'POST' $Body $token)
}

function Invoke-Stock([string]$Path, [string]$Method = 'GET', $Body = $null, [string]$Ip = $TargetIp) {
    $curl = Get-Command curl.exe -ErrorAction Stop
    $args = @(
        '--silent', '--show-error', '--fail', '--digest',
        '--user', "$StockUsername`:$StockPassword",
        '--max-time', '30'
    )
    if ($Method -eq 'POST') {
        $args += @('--request', 'POST', '--header', 'Content-Type: application/json')
        if ($null -ne $Body) { $args += @('--data-binary', ($Body | ConvertTo-Json -Depth 8 -Compress)) }
    }
    $args += "http://$Ip/cgi-bin/$Path.cgi"
    $raw = & $curl.Source @args
    if ($LASTEXITCODE -ne 0) { throw "Stock Bitmain API request failed: $Method $Path" }
    if ([string]::IsNullOrWhiteSpace([string]$raw)) { return $null }
    try { return ($raw | ConvertFrom-Json) } catch { throw "Stock Bitmain API returned invalid JSON for $Path." }
}

function Get-StockMinerType([string]$Ip = $TargetIp) {
    try { return (Invoke-Stock 'miner_type' -Ip $Ip) } catch { return $null }
}

function Get-BraiinsVersion {
    try {
        $result = Invoke-RestMethod -Uri "http://$TargetIp/api/v1/version/" -Method GET -TimeoutSec 12
        if ($null -ne $result.major -and $null -ne $result.minor -and $null -ne $result.patch) { return $result }
    } catch {}
    return $null
}

function Invoke-BraiinsRestoreStock {
    Write-Step 'BRAIINS' 'Authenticating to the Braiins OS REST API.'
    $login = Invoke-RestMethod -Uri "http://$TargetIp/api/v1/auth/login" -Method POST -TimeoutSec 20 -ContentType 'application/json' -Body (@{
        username = $BraiinsUsername
        password = $BraiinsPassword
    } | ConvertTo-Json -Compress)
    if ([string]::IsNullOrWhiteSpace([string]$login.token)) { throw 'Braiins OS authentication did not return a token.' }
    Write-Step 'BRAIINS' 'Calling the documented restore-stock endpoint.'
    Invoke-RestMethod -Uri "http://$TargetIp/api/v1/upgrade/restore-stock" -Method POST -TimeoutSec 30 -Headers @{ Authorization="<REDACTED_SECRET>" } | Out-Null
}

function Invoke-LuxApi([string]$Command, [string]$Parameter = '') {
    $body = @{ command=$Command }
    if (-not [string]::IsNullOrWhiteSpace($Parameter)) { $body.parameter = $Parameter }
    return (Invoke-RestMethod -Uri "http://$TargetIp`:8080/api" -Method POST -TimeoutSec 20 -ContentType 'application/json' -Body ($body | ConvertTo-Json -Compress))
}

function Get-LuxVersion {
    try {
        $result = Invoke-LuxApi 'version'
        $description = [string]$result.STATUS[0].Description
        if ($description -match 'LUXminer|LuxOS' -or $null -ne $result.VERSION) { return $result }
    } catch {}
    return $null
}

function Assert-LuxSuccess($Response, [string]$Action) {
    $statuses = @($Response.STATUS)
    if ($statuses.Count -eq 0 -or @($statuses | Where-Object { [string]$_.STATUS -ne 'S' }).Count -gt 0) {
        $message = @($statuses | ForEach-Object { [string]$_.Msg }) -join '; '
        throw "LuxOS $Action failed: $message"
    }
}

function Invoke-LuxRestoreStock {
    Write-Step 'LUXOS' 'Checking for an existing LuxOS API session.'
    $sessionCheck = Invoke-LuxApi 'session'
    Assert-LuxSuccess $sessionCheck 'session check'
    $existingSession = [string]$sessionCheck.SESSION[0].SessionID
    if (-not [string]::IsNullOrWhiteSpace($existingSession)) {
        throw 'LuxOS already has an active API session. Refusing to steal or kill it; retry after it expires or its owner logs off.'
    }

    $sessionId = ''
    $uninstallStarted = $false
    try {
        Write-Step 'LUXOS' 'Creating a temporary LuxOS API session.'
        $logon = Invoke-LuxApi 'logon'
        Assert-LuxSuccess $logon 'logon'
        $sessionId = [string]$logon.SESSION[0].SessionID
        if ([string]::IsNullOrWhiteSpace($sessionId)) { throw 'LuxOS logon did not return a session ID.' }

        Write-Step 'LUXOS' 'Calling the documented uninstallluxos command.'
        $uninstall = Invoke-LuxApi 'uninstallluxos' $sessionId
        Assert-LuxSuccess $uninstall 'uninstall'
        $uninstallStarted = $true
    } finally {
        if (-not $uninstallStarted -and -not [string]::IsNullOrWhiteSpace($sessionId)) {
            try { Invoke-LuxApi 'logoff' $sessionId | Out-Null } catch { Write-Warning 'Could not release the LuxOS session after a failed uninstall attempt; it should expire automatically.' }
        }
    }
}

function Get-StockFirmwareVersion($StockInfo) {
    # miner_type.cgi exposes fw_version as a build date on current S21 stock
    # firmware. The UI and ASIC.rs use get_system_info.cgi's
    # system_filesystem_version for the product version such as
    # FR-1.12(251009-S21). Prefer that field and query it when needed.
    if ($StockInfo.system_filesystem_version) { return [string]$StockInfo.system_filesystem_version }
    try {
        $systemInfo = Invoke-Stock 'get_system_info'
        if ($systemInfo.system_filesystem_version) { return [string]$systemInfo.system_filesystem_version }
    } catch {}
    if ($StockInfo.fw_version) { return [string]$StockInfo.fw_version }
    if ($StockInfo.firmware_version) { return [string]$StockInfo.firmware_version }
    if ($StockInfo.version) { return [string]$StockInfo.version }
    return ''
}

function Test-TargetMegaMiner($Info) {
    if ($null -eq $Info) { return $false }
    $modelMatches = (Normalize ([string]$Info.model)) -eq (Normalize $ExpectedModel)
    $boardMatches = (Normalize-Board ([string]$Info.platform)) -eq $ExpectedControlBoard
    return (
        [string]$Info.fw_name -match '^vnish$' -and
        [string]$Info.build_name -match '^megaminer$' -and
        [string]$Info.fw_version -eq $FirmwareVersion -and
        $modelMatches -and
        $boardMatches
    )
}

function Wait-ForStock([string]$ExpectedVersion = '') {
    $deadline = (Get-Date).AddMinutes($TransitionTimeoutMinutes)
    $attempt = 0
    while ((Get-Date) -lt $deadline) {
        $attempt++
        $stock = Get-StockMinerType
        if ($null -ne $stock) {
            $version = Get-StockFirmwareVersion $stock
            Write-Step 'WAIT' "Stock firmware answered on attempt $attempt with version '$version'."
            if ([string]::IsNullOrWhiteSpace($ExpectedVersion) -or $version -eq $ExpectedVersion) {
                return $stock
            }
        } else {
            Write-Step 'WAIT' "Stock firmware not ready on attempt $attempt."
        }
        Start-Sleep -Seconds 10
    }
    if ([string]::IsNullOrWhiteSpace($ExpectedVersion)) {
        throw "Stock Bitmain firmware did not return within $TransitionTimeoutMinutes minutes."
    }
    throw "Stock Bitmain firmware '$BitmainExpectedVersion' was not verified within $TransitionTimeoutMinutes minutes."
}

function Wait-ForTargetMegaMiner {
    $deadline = (Get-Date).AddMinutes($TransitionTimeoutMinutes)
    $attempt = 0
    while ((Get-Date) -lt $deadline) {
        $attempt++
        $info = Get-VnishInfo
        if (Test-TargetMegaMiner $info) { return $info }
        $observed = if ($null -eq $info) { 'no VNish API response' } else { "build=$($info.build_name) version=$($info.fw_version) platform=$($info.platform)" }
        Write-Step 'WAIT' "Target MegaMiner VNish not ready on attempt ${attempt}: $observed."
        Start-Sleep -Seconds 10
    }
    throw "MegaMiner VNish $FirmwareVersion was not verified within $TransitionTimeoutMinutes minutes."
}

function Invoke-PoolStage([string]$Stage) {
    Write-Step 'POOLS' $Stage
    $poolArgs = @{
        TargetIp = $TargetIp
        Password = $Password
        StockUsername = $StockUsername
        StockPassword = $StockPassword
    }
    if ($Execute) { $poolArgs.Execute = $true }
    & $PoolScript @poolArgs
}

function Install-BitmainFirmware {
    $curl = Get-Command curl.exe -ErrorAction Stop
    Write-Host "BITMAIN FLASH: $BitmainFirmwarePath"
    $raw = & $curl.Source @(
        '--silent', '--show-error', '--fail', '--digest',
        '--user', "$StockUsername`:$StockPassword",
        '--max-time', '240',
        '--header', 'Expect:',
        '--form', "firmware=@$BitmainFirmwarePath;type=application/octet-stream",
        "http://$TargetIp/cgi-bin/upgrade_clear.cgi"
    )
    if ($LASTEXITCODE -ne 0) { throw 'Official Bitmain firmware upload failed.' }
    if (-not [string]::IsNullOrWhiteSpace([string]$raw)) {
        try {
            $response = $raw | ConvertFrom-Json
            if ($response.stats -and [string]$response.stats -ne 'success') {
                throw "Bitmain firmware rejected the upload: $($response.stats)"
            }
        } catch [System.ArgumentException] {
            throw 'Bitmain firmware upload returned invalid JSON.'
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

function Get-BulkMinerContext([string]$Ip) {
    $neighborMac = Get-NeighborMac $Ip
    if ((Normalize-Mac $neighborMac) -eq (Normalize-Mac $excludedCanaanNanoMac)) {
        return [pscustomobject]@{ Ip=$Ip; Mac=$neighborMac; Eligible=$false; Excluded=$true; Reason='Canaan Nano hardcoded MAC exclusion' }
    }

    $firmware = ''
    $model = ''
    $board = ''
    $mac = $neighborMac

    try {
        $info = Invoke-RestMethod -Uri "http://$Ip/api/v1/info" -Method GET -TimeoutSec 7
        if ($null -ne $info) {
            $firmware = 'vnish'
            $model = [string]$(if ($info.model) { $info.model } elseif ($info.miner_model) { $info.miner_model } else { '' })
            $board = [string]$(if ($info.platform) { $info.platform } elseif ($info.control_board) { $info.control_board } else { '' })
            if ($info.system.network_status.mac) { $mac = [string]$info.system.network_status.mac }
        }
    } catch {}

    if ([string]::IsNullOrWhiteSpace($firmware)) {
        try {
            $systemInfo = Invoke-Stock 'get_system_info' -Ip $Ip
            $typeInfo = Get-StockMinerType $Ip
            if ($null -ne $systemInfo -or $null -ne $typeInfo) {
                $firmware = 'stock-bitmain'
                $model = [string]$(
                    if ($systemInfo.minertype) { $systemInfo.minertype }
                    elseif ($systemInfo.miner_type) { $systemInfo.miner_type }
                    elseif ($systemInfo.model) { $systemInfo.model }
                    elseif ($typeInfo.miner_type) { $typeInfo.miner_type }
                    elseif ($typeInfo.minertype) { $typeInfo.minertype }
                    elseif ($typeInfo.model) { $typeInfo.model }
                    else { '' }
                )
                $board = [string]$(
                    if ($systemInfo.control_board) { $systemInfo.control_board }
                    elseif ($systemInfo.platform) { $systemInfo.platform }
                    elseif ($typeInfo.control_board) { $typeInfo.control_board }
                    elseif ($typeInfo.platform) { $typeInfo.platform }
                    else { '' }
                )
                if ($systemInfo.macaddr) { $mac = [string]$systemInfo.macaddr }
                elseif ($systemInfo.mac) { $mac = [string]$systemInfo.mac }
            }
        } catch {}
    }

    if ([string]::IsNullOrWhiteSpace($firmware)) {
        try {
            $braiins = Invoke-RestMethod -Uri "http://$Ip/api/v1/version/" -Method GET -TimeoutSec 7
            if ($null -ne $braiins.major -and $null -ne $braiins.minor) {
                $firmware = 'braiins'
                $model = [string]$(if ($braiins.model) { $braiins.model } elseif ($braiins.miner_model) { $braiins.miner_model } else { '' })
                $board = [string]$(if ($braiins.platform) { $braiins.platform } elseif ($braiins.control_board) { $braiins.control_board } else { '' })
            }
        } catch {}
    }

    if ([string]::IsNullOrWhiteSpace($firmware)) {
        try {
            $lux = Invoke-RestMethod -Uri "http://$Ip`:8080/api" -Method POST -TimeoutSec 7 -ContentType 'application/json' -Body '{"command":"version"}'
            $description = [string]$lux.STATUS[0].Description
            if ($description -match 'LUXminer|LuxOS' -or $null -ne $lux.VERSION) {
                $firmware = 'luxos'
                $model = [string]$(if ($lux.VERSION[0].Model) { $lux.VERSION[0].Model } elseif ($lux.MODEL) { $lux.MODEL } else { '' })
                $board = [string]$(if ($lux.VERSION[0].Platform) { $lux.VERSION[0].Platform } else { '' })
            }
        } catch {}
    }

    if ((Normalize-Mac $mac) -eq (Normalize-Mac $excludedCanaanNanoMac)) {
        return [pscustomobject]@{ Ip=$Ip; Mac=$mac; Eligible=$false; Excluded=$true; Reason='Canaan Nano hardcoded MAC exclusion' }
    }
    if ([string]::IsNullOrWhiteSpace($firmware)) {
        return [pscustomobject]@{ Ip=$Ip; Mac=$mac; Eligible=$false; Excluded=$false; Reason='port 4028 was open, but supported firmware and identity were not identified' }
    }
    if ([string]::IsNullOrWhiteSpace($model)) {
        return [pscustomobject]@{ Ip=$Ip; Mac=$mac; Firmware=$firmware; Eligible=$false; Excluded=$false; Reason='firmware answered, but model was not identified' }
    }
    if ((Normalize $model) -ne 's21') {
        return [pscustomobject]@{ Ip=$Ip; Mac=$mac; Model=$model; Firmware=$firmware; Eligible=$false; Excluded=$false; Reason='unsupported model; this workflow is S21-only' }
    }

    $normalizedBoard = Normalize-Board $board
    if ([string]::IsNullOrWhiteSpace($normalizedBoard) -and -not [string]::IsNullOrWhiteSpace($ExpectedControlBoard)) {
        $normalizedBoard = Normalize-Board $ExpectedControlBoard
        Write-Step 'DISCOVERY' "$Ip did not report a control board; using operator-supplied ExpectedControlBoard '$normalizedBoard'."
    }
    if ([string]::IsNullOrWhiteSpace($normalizedBoard)) {
        return [pscustomobject]@{ Ip=$Ip; Mac=$mac; Model=$model; Firmware=$firmware; Eligible=$false; Excluded=$false; Reason='S21 control board could not be identified' }
    }
    if (-not [string]::IsNullOrWhiteSpace($ExpectedControlBoard) -and $normalizedBoard -ne (Normalize-Board $ExpectedControlBoard)) {
        return [pscustomobject]@{ Ip=$Ip; Mac=$mac; Model=$model; ControlBoard=$normalizedBoard; Firmware=$firmware; Eligible=$false; Excluded=$false; Reason="control board does not match requested '$ExpectedControlBoard'" }
    }

    return [pscustomobject]@{
        Ip = $Ip
        Mac = $mac
        Model = 's21'
        ControlBoard = $normalizedBoard
        Firmware = $firmware
        Eligible = $true
        Excluded = $false
        Reason = ''
    }
}

if ([string]::IsNullOrWhiteSpace($TargetIp)) {
    if (-not [string]::IsNullOrWhiteSpace($ExpectedControlBoard) -and [string]::IsNullOrWhiteSpace((Normalize-Board $ExpectedControlBoard))) {
        throw "ExpectedControlBoard must be one of: xil, aml, bb, cv, stm. Received '$ExpectedControlBoard'."
    }

    New-Item -ItemType Directory -Path $LogDir -Force | Out-Null
    $bulkStamp = Get-Date -Format 'yyyyMMdd-HHmmss'
    $bulkLogPath = Join-Path $LogDir "Enforce-MegaMiner-VNish-BULK-$bulkStamp.log"
    function Write-Bulk([string]$Message) {
        $line = "[{0}] {1}" -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $Message
        Write-Host $line
        Add-Content -LiteralPath $bulkLogPath -Value $line
    }

    Write-Bulk "BULK MODE: no TargetIp supplied. Scanning $scanCidr for miner API port 4028."
    Write-Bulk "EXCLUSION: Canaan Avalon Nano 3 MAC $excludedCanaanNanoMac will never be modified in bulk mode."
    Write-Bulk "MODE: $(if ($Execute) { 'EXECUTE' } else { 'DRY RUN' }); firmware version request: $FirmwareVersion."

    $hosts = @(Find-MinerApiHosts)
    Write-Bulk "SCAN: found $($hosts.Count) host(s) with TCP port 4028 open."
    $eligible = New-Object System.Collections.Generic.List[object]
    $excluded = New-Object System.Collections.Generic.List[object]
    $skipped = New-Object System.Collections.Generic.List[object]

    foreach ($device in @(Get-ExcludedCanaanNeighbors)) {
        if (@($excluded | Where-Object { $_.Ip -eq $device.Ip }).Count -eq 0) {
            $excluded.Add([pscustomobject]@{ Ip=$device.Ip; Mac=$device.Mac; Reason='Canaan Nano hardcoded MAC exclusion' })
            Write-Bulk "EXCLUDED: $($device.Ip) MAC $($device.Mac) matches the hardcoded Canaan Nano exclusion."
        }
    }

    foreach ($hostIp in $hosts) {
        $context = Get-BulkMinerContext $hostIp
        if ($context.Excluded) {
            if (@($excluded | Where-Object { $_.Ip -eq $context.Ip }).Count -eq 0) {
                $excluded.Add($context)
                Write-Bulk "EXCLUDED: $($context.Ip) MAC $($context.Mac), $($context.Reason)."
            }
        } elseif ($context.Eligible) {
            $eligible.Add($context)
            Write-Bulk "ELIGIBLE: $($context.Ip) MAC $($context.Mac) model=$($context.Model) board=$($context.ControlBoard) firmware=$($context.Firmware)."
        } else {
            $skipped.Add($context)
            Write-Bulk "SKIPPED: $($context.Ip) MAC $($context.Mac), $($context.Reason)."
        }
    }

    if ($eligible.Count -eq 0) {
        Write-Bulk "STOP: no eligible non-Canaan S21 miners were discovered. Excluded=$($excluded.Count), skipped=$($skipped.Count)."
        throw "No eligible non-Canaan S21 miners were discovered on $scanCidr. Bulk log: $bulkLogPath"
    }

    $results = New-Object System.Collections.Generic.List[object]
    $failures = New-Object System.Collections.Generic.List[object]
    foreach ($context in $eligible) {
        Write-Bulk "START: $($context.Ip), model=$($context.Model), board=$($context.ControlBoard), firmware=$($context.Firmware)."
        $identityJson = [ordered]@{
            ip = [string]$context.Ip
            mac = [string]$context.Mac
            model = [string]$context.Model
            control_board = [string]$context.ControlBoard
            identity_source = 'firmware-api-bulk-discovery'
        } | ConvertTo-Json -Compress
        $childArgs = @{
            TargetIp = [string]$context.Ip
            ExpectedModel = [string]$context.Model
            ExpectedControlBoard = [string]$context.ControlBoard
            AsicRsIdentityJson = $identityJson
            FirmwareVersion = $FirmwareVersion
            BitmainFirmwarePath = $BitmainFirmwarePath
            BitmainExpectedVersion = $BitmainExpectedVersion
            BitmainFirmwareSha256 = $BitmainFirmwareSha256
            InstallType = $InstallType
            FirmwareDir = $FirmwareDir
            Helper = $Helper
            PoolScript = $PoolScript
            ToolkitDir = $ToolkitDir
            LogDir = $LogDir
            Password = $Password
            StockUsername = $StockUsername
            StockPassword = $StockPassword
            BraiinsUsername = $BraiinsUsername
            BraiinsPassword = $BraiinsPassword
            ProbeTimeoutMs = $ProbeTimeoutMs
            ProbeBatchSize = $ProbeBatchSize
            TransitionTimeoutMinutes = $TransitionTimeoutMinutes
        }
        if ($Execute) { $childArgs.Execute = $true }

        try {
            & $PSCommandPath @childArgs
            $result = if ($Execute) { 'verified' } else { 'dry-run' }
            $results.Add([pscustomobject]@{ Ip=$context.Ip; Mac=$context.Mac; Model=$context.Model; Board=$context.ControlBoard; Result=$result })
            Write-Bulk "SUCCESS: $($context.Ip) completed with result '$result'."
        } catch {
            $failures.Add([pscustomobject]@{ Ip=$context.Ip; Mac=$context.Mac; Error=$_.Exception.Message })
            Write-Bulk "FAILED: $($context.Ip): $($_.Exception.Message)"
        }
    }

    Write-Host ''
    Write-Host 'BULK SUMMARY:'
    $results | Format-Table -AutoSize
    if ($excluded.Count -gt 0) {
        Write-Host 'Excluded devices:'
        $excluded | Select-Object Ip,Mac,Reason | Format-Table -AutoSize
    }
    if ($skipped.Count -gt 0) {
        Write-Host 'Skipped devices:'
        $skipped | Select-Object Ip,Mac,Model,Firmware,Reason | Format-Table -AutoSize
    }
    if ($failures.Count -gt 0) {
        Write-Host 'Failures:'
        $failures | Format-Table -AutoSize
        Write-Bulk "BULK FAILED: successes=$($results.Count), failures=$($failures.Count), excluded=$($excluded.Count), skipped=$($skipped.Count)."
        throw "$($failures.Count) eligible miner(s) failed. Bulk log: $bulkLogPath"
    }

    Write-Bulk "BULK COMPLETE: successes=$($results.Count), failures=0, excluded=$($excluded.Count), skipped=$($skipped.Count)."
    if (-not $Execute) { Write-Host 'DRY RUN: no firmware, settings, pool, or Hashcore changes were made.' }
    return
}

$runStamp = Get-Date -Format 'yyyyMMdd-HHmmss'
$safeTarget = $TargetIp -replace '[^0-9A-Za-z.-]', '_'
$logPath = Join-Path $LogDir "Enforce-MegaMiner-VNish-$safeTarget-$runStamp.log"
$transcriptStarted = $false
New-Item -ItemType Directory -Path $LogDir -Force | Out-Null
Start-Transcript -LiteralPath $logPath -Force | Out-Null
$transcriptStarted = $true
Write-Step 'LOG' "Run transcript: $logPath"

try {

$parsedIp = $null
if (-not [System.Net.IPAddress]::TryParse($TargetIp, [ref]$parsedIp) -or $TargetIp -notmatch '^10\.0\.\d{1,3}\.\d{1,3}$') {
    throw 'TargetIp must be one valid 10.0.x.x address. Ranges and host lists are refused.'
}
if ([string]::IsNullOrWhiteSpace((Normalize-Board $ExpectedControlBoard))) {
    throw "ExpectedControlBoard must be one of: xil, aml, bb, cv, stm. Received '$ExpectedControlBoard'."
}
if ([string]::IsNullOrWhiteSpace($AsicRsIdentityJson)) {
    throw 'AsicRsIdentityJson is required in single-target mode. In bulk mode the script builds one identity record per firmware-identified S21.'
}
if ($TransitionTimeoutMinutes -lt 3 -or $TransitionTimeoutMinutes -gt 30) {
    throw 'TransitionTimeoutMinutes must be between 3 and 30.'
}
foreach ($requiredPath in @($Helper, $PoolScript, $FirmwareDir, $ToolkitDir)) {
    if (-not (Test-Path -LiteralPath $requiredPath)) { throw "Required path not found: $requiredPath" }
}

try {
    $identityText = if (Test-Path -LiteralPath $AsicRsIdentityJson) {
        Get-Content -LiteralPath $AsicRsIdentityJson -Raw
    } else {
        $AsicRsIdentityJson
    }
    $identity = $identityText | ConvertFrom-Json
} catch { throw 'AsicRsIdentityJson is neither valid JSON nor a readable JSON file.' }

$model = [string]$(if ($identity.model) { $identity.model } elseif ($identity.device_info.model) { $identity.device_info.model } else { '' })
$board = [string]$(
    if ($identity.control_board) { $identity.control_board }
    elseif ($identity.control_board_version.name) { $identity.control_board_version.name }
    elseif ($identity.control_board_version) { $identity.control_board_version }
    else { '' }
)
$ip = [string]$(if ($identity.ip) { $identity.ip } else { '' })
$identitySource = [string]$(if ($identity.identity_source) { $identity.identity_source } else { 'asic-rs' })
if ($ip -ne $TargetIp) { throw "asic-rs identity IP '$ip' does not exactly match target '$TargetIp'." }
if ((Normalize $model) -ne (Normalize $ExpectedModel)) { throw "asic-rs model '$model' does not match expected '$ExpectedModel'." }
if ((Normalize-Board $board) -ne $ExpectedControlBoard) { throw "asic-rs control board '$board' does not match expected '$ExpectedControlBoard'." }

$token = Normalize $ExpectedModel
if ($token -ne 's21') {
    throw "This workflow is intentionally limited to the S21. Model '$ExpectedModel' needs a separately verified rollback and stock-bridge procedure."
}

$candidateRegex = "^megaminer-{0}-{1}-{2}-v(?<version>\d+\.\d+\.\d+)-install(?: \(\d+\))?\.tar\.gz$" -f [regex]::Escape($token), [regex]::Escape($ExpectedControlBoard), [regex]::Escape($InstallType)
$allCompatibleCandidates = @(Get-ChildItem -LiteralPath $FirmwareDir -Filter '*.tar.gz' | ForEach-Object {
    $match = [regex]::Match($_.Name.ToLowerInvariant(), $candidateRegex)
    if ($match.Success) {
        $versionText = [string]$match.Groups['version'].Value
        [pscustomobject]@{ File=$_; Version=$versionText; ParsedVersion=[version]$versionText }
    }
})

if ($FirmwareVersion -eq 'latest') {
    if ($allCompatibleCandidates.Count -eq 0) {
        throw "No compatible MegaMiner VNish images were found for S21/$ExpectedControlBoard/$InstallType."
    }
    $FirmwareVersion = [string]($allCompatibleCandidates | Sort-Object ParsedVersion -Descending | Select-Object -First 1).Version
    Write-Step 'FIRMWARE' "Auto-selected latest compatible local MegaMiner VNish version $FirmwareVersion."
}

$pattern = "megaminer-$token-$ExpectedControlBoard-$InstallType-v$FirmwareVersion-install*.tar.gz"
$candidates = @($allCompatibleCandidates |
    Where-Object { $_.Version -eq $FirmwareVersion } |
    ForEach-Object { $_.File } |
    Sort-Object @{ Expression = { if ($_.Name -match '\(\d+\)') { 1 } else { 0 } } }, Name)
if ($candidates.Count -eq 0) { throw "No MegaMiner-branded VNish candidate found for '$pattern'." }
$candidateHashes = @($candidates | ForEach-Object { (Get-FileHash -LiteralPath $_.FullName -Algorithm SHA256).Hash })
if (@($candidateHashes | Select-Object -Unique).Count -ne 1) {
    throw "Multiple different MegaMiner VNish images match '$pattern'; refusing an ambiguous install."
}
$candidate = $candidates[0]
if ($candidate.Name -notmatch '^megaminer-' -or $candidate.Name -match '(luxor|braiins|hashcore)') {
    throw "Refusing non-MegaMiner or ambiguously branded VNish firmware: $($candidate.Name)"
}

if ([string]::IsNullOrWhiteSpace($BitmainFirmwarePath)) {
    $stockCandidates = @(Get-ChildItem -LiteralPath $FirmwareDir -File | Where-Object {
        $_.Name -match '(?i)s21' -and
        ($_.Extension -eq '.bmu' -or $_.Name -match '(?i)\.tar\.gz$') -and
        $_.Name -notmatch '(?i)(megaminer|vnish|hashcore|braiins|luxor|revert|uninstall|install|update)'
    } | ForEach-Object {
        $dateRank = 0
        $versionRank = [version]'0.0'
        if ($_.Name -match '(?<!\d)(?<date>\d{6})(?!\d)') {
            $dateRank = [int]$Matches['date']
        }
        if ($_.Name -match '(?i)(?:^|[-_])FR[-_]?(?<version>\d+(?:\.\d+)*)') {
            try { $versionRank = [version]$Matches['version'] } catch {}
        }
        [pscustomobject]@{
            File = $_
            DateRank = $dateRank
            VersionRank = $versionRank
            ExtensionRank = $(if ($_.Extension -eq '.bmu') { 2 } else { 1 })
            CanonicalRank = $(if ($_.Name -match ' \(\d+\)(?:\.tar)?\.[^.]+$') { 0 } else { 1 })
        }
    } | Sort-Object DateRank,VersionRank,ExtensionRank,CanonicalRank,@{Expression={$_.File.LastWriteTimeUtc}} -Descending)

    if ($stockCandidates.Count -eq 0) {
        throw "No compatible stock Bitmain S21 firmware image was found in '$FirmwareDir'. Supply -BitmainFirmwarePath explicitly or place the current Bitmain S21 image in Downloads."
    }
    $BitmainFirmwarePath = [string]$stockCandidates[0].File.FullName
    Write-Step 'BITMAIN' "Auto-selected newest compatible local stock S21 image: $BitmainFirmwarePath"
}

if (-not (Test-Path -LiteralPath $BitmainFirmwarePath -PathType Leaf)) {
    throw "Bitmain firmware path not found: $BitmainFirmwarePath"
}
$bitmainItem = Get-Item -LiteralPath $BitmainFirmwarePath
if ($bitmainItem.Name -match '(megaminer|vnish|hashcore|braiins|luxor)' -or $bitmainItem.Extension -notin @('.bmu','.gz')) {
    throw "Refusing a non-Bitmain-looking production image: $($bitmainItem.Name)"
}
if ($bitmainItem.Name -notmatch [regex]::Escape($token)) {
    throw "Bitmain image '$($bitmainItem.Name)' does not name expected model token '$token'."
}
if ([string]::IsNullOrWhiteSpace($BitmainExpectedVersion)) {
    $derivedExpectedVersion = [System.IO.Path]::GetFileNameWithoutExtension($bitmainItem.Name)
    if ($derivedExpectedVersion -match '(?i)\.tar$') {
        $derivedExpectedVersion = [System.IO.Path]::GetFileNameWithoutExtension($derivedExpectedVersion)
    }
    $BitmainExpectedVersion = $derivedExpectedVersion
    Write-Step 'BITMAIN' "Derived expected stock firmware version from the selected filename: $BitmainExpectedVersion"
}
if (-not [string]::IsNullOrWhiteSpace($BitmainFirmwareSha256)) {
    $actualHash = (Get-FileHash -LiteralPath $bitmainItem.FullName -Algorithm SHA256).Hash
    if ($actualHash -ne ($BitmainFirmwareSha256 -replace '\s','')) { throw 'Bitmain firmware SHA256 does not match the supplied expected hash.' }
}

$hashcoreAtLaunch = @(Get-Process -Name 'hashcore-toolkit' -ErrorAction SilentlyContinue)
$hashcoreWasRunning = $hashcoreAtLaunch.Count -gt 0
$hashcoreGuiPath = [string]$(if ($hashcoreWasRunning -and $hashcoreAtLaunch[0].Path) { $hashcoreAtLaunch[0].Path } else { Join-Path $ToolkitDir 'hashcore-toolkit.exe' })

Write-Host 'Dry-run is the default. Add -Execute only after reviewing every identity, image, version, and stage line.'
Write-Host "Verified identity: IP=$ip model=$model control_board=$board source=$identitySource"
Write-Host "Requested MegaMiner VNish version: $FirmwareVersion"
Write-Host "Verified MegaMiner VNish candidate: $($candidate.FullName)"
Write-Host "Bitmain production image: $($bitmainItem.FullName)"
Write-Host "Expected Bitmain production version: $BitmainExpectedVersion"
Write-Host "Hashcore running when script launched: $hashcoreWasRunning"
Write-Host 'Hashcore target limit: 1'

$vnishInfo = Get-VnishInfo
$stockInfo = $null
$braiinsInfo = $null
$luxInfo = $null
$detectedFirmware = ''
if ($null -ne $vnishInfo) {
    $detectedFirmware = 'vnish'
} else {
    $braiinsInfo = Get-BraiinsVersion
    if ($null -ne $braiinsInfo) {
        $detectedFirmware = 'braiins'
    } else {
        $luxInfo = Get-LuxVersion
        if ($null -ne $luxInfo) {
            $detectedFirmware = 'luxos'
        } else {
            $stockInfo = Get-StockMinerType
            if ($null -ne $stockInfo) { $detectedFirmware = 'stock-bitmain' }
        }
    }
}
if ([string]::IsNullOrWhiteSpace($detectedFirmware)) {
    throw 'Target firmware could not be identified as VNish, stock Bitmain, Braiins OS, or LuxOS. Refusing an unknown uninstall workflow.'
}
Write-Step 'DETECT' "Detected source firmware: $detectedFirmware."

if (Test-TargetMegaMiner $vnishInfo) {
    Write-Host "ALREADY TARGET: MegaMiner VNish $FirmwareVersion is installed. Firmware chain skipped."
    Invoke-PoolStage 'already-target before default reset'
    if (-not $Execute) {
        Write-Host 'PLAN: factory-reset VNish settings, wait for the same MegaMiner build, and apply pools once more.'
        Write-Host 'DRY RUN: no factory reset or pool write was started.'
        return
    }
    Write-Host 'DEFAULTS: invoking the documented VNish settings factory-reset endpoint.'
    Invoke-VnishAuthorizedPost 'settings/factory-reset' | Out-Null
    $vnishInfo = Wait-ForTargetMegaMiner
    Write-Host "VERIFIED DEFAULT RESET RETURN: build=$($vnishInfo.build_name) firmware=$($vnishInfo.fw_version)"
    Invoke-PoolStage 'already-target final pools after VNish default reset'
    # The factory reset can briefly make the VNish identity endpoint unavailable
    # even after pool readback succeeds. Use the same bounded readiness loop as
    # the installation checks instead of failing on one transient response.
    $finalInfo = Wait-ForTargetMegaMiner
    if (-not (Test-TargetMegaMiner $finalInfo)) { throw 'Final MegaMiner VNish identity/version/board verification failed.' }
    Write-Host "COMPLETE: existing MegaMiner VNish $FirmwareVersion was retained, VNish defaults were reset, pools were read back, and Hashcore was not touched."
    return
}

if (-not $Execute) {
    if ($detectedFirmware -eq 'vnish') {
        Invoke-PoolStage 'before rollback or stock update'
    } else {
        Write-Step 'POOLS' "Skipping source-firmware pool changes on $detectedFirmware. Pools will be applied after MegaMiner VNish is installed."
    }
    Write-Host 'PLAN: uninstall VNish, Braiins OS, or LuxOS with its documented vendor endpoint when detected, then wait for stock.'
    Write-Host "PLAN: verify or flash Bitmain '$BitmainExpectedVersion' without requiring stock pool writes."
    Write-Host "PLAN: close Hashcore only if needed, install MegaMiner VNish '$FirmwareVersion', and restore Hashcore only if this script closed a launch-time process."
    Write-Host 'PLAN: apply pools, factory-reset VNish settings, wait for the same MegaMiner build, and apply pools once more.'
    & $Helper -TargetIp $TargetIp -ToolkitDir $ToolkitDir -FirmwareDir $FirmwareDir -Model $ExpectedModel -FirmwareModelHint $token -Platform $ExpectedControlBoard -InstallType $InstallType -FirmwareVersion $FirmwareVersion -FirmwareName megaminer -FirmwareType bitmain -Limit 1
    Write-Host 'DRY RUN: no rollback, flash, process stop, factory reset, or pool write was started.'
    return
}

if ($detectedFirmware -eq 'vnish') {
    Invoke-PoolStage 'before rollback or stock update'
} elseif ($detectedFirmware -eq 'stock-bitmain') {
    Write-Step 'POOLS' 'Source is already stock; skipping stock pool writes until MegaMiner VNish is installed.'
} else {
    Write-Step 'POOLS' "Skipping pre-uninstall pool write on $detectedFirmware; the pool helper will run as soon as stock firmware returns."
}

if ($detectedFirmware -eq 'vnish') {
    Write-Step 'ROLLBACK' 'Removing VNish and booting the embedded stock firmware.'
    Invoke-VnishAuthorizedPost 'firmware/remove' @{ remove_stock_logs=$true } | Out-Null
    $stockInfo = Wait-ForStock
    Write-Step 'VERIFY' "Stock returned after VNish removal: firmware=$(Get-StockFirmwareVersion $stockInfo)."
} elseif ($detectedFirmware -eq 'braiins') {
    Invoke-BraiinsRestoreStock
    $stockInfo = Wait-ForStock
    Write-Step 'VERIFY' "Stock returned after Braiins OS removal: firmware=$(Get-StockFirmwareVersion $stockInfo)."
} elseif ($detectedFirmware -eq 'luxos') {
    Invoke-LuxRestoreStock
    $stockInfo = Wait-ForStock
    Write-Step 'VERIFY' "Stock returned after LuxOS removal: firmware=$(Get-StockFirmwareVersion $stockInfo)."
} else {
    Write-Step 'ROLLBACK' "Skipped because the miner already answers as stock Bitmain firmware $(Get-StockFirmwareVersion $stockInfo)."
}

Write-Step 'POOLS' 'Skipping stock-firmware pool writes; final pools will be applied through the verified MegaMiner VNish API.'
$currentStockVersion = Get-StockFirmwareVersion $stockInfo
if ($currentStockVersion -eq $BitmainExpectedVersion) {
    # Re-uploading the identical current S21 image can be rejected with HTTP
    # 417 on recent stock Bitmain builds. The production-version requirement
    # is already satisfied, so keep the workflow idempotent and proceed.
    Write-Step 'BITMAIN' "Skipped stock upload because the miner already runs $BitmainExpectedVersion."
} else {
    Install-BitmainFirmware
    $stockInfo = Wait-ForStock $BitmainExpectedVersion
}
Write-Host "VERIFIED BITMAIN PRODUCTION: firmware=$(Get-StockFirmwareVersion $stockInfo)"
Write-Step 'POOLS' 'Bitmain production firmware is verified; proceeding to MegaMiner VNish before pool replacement.'

$hashcoreClosedByScript = $false
$hashcoreStopAttempted = $false
try {
    $runningNow = @(Get-Process -Name 'hashcore-toolkit' -ErrorAction SilentlyContinue)
    if ($runningNow.Count -gt 0) {
        Write-Host "HASHCORE: closing $($runningNow.Count) running process(es) before CLI use."
        $hashcoreStopAttempted = $true
        Stop-HashcoreProcesses
        $hashcoreClosedByScript = $true
    }

    & $Helper -TargetIp $TargetIp -ToolkitDir $ToolkitDir -FirmwareDir $FirmwareDir -Model $ExpectedModel -FirmwareModelHint $token -Platform $ExpectedControlBoard -InstallType $InstallType -FirmwareVersion $FirmwareVersion -FirmwareName megaminer -FirmwareType bitmain -Limit 1 -RunInstall
} finally {
    $hashcoreNowRunning = [bool](Get-Process -Name 'hashcore-toolkit' -ErrorAction SilentlyContinue)
    if ($hashcoreWasRunning -and ($hashcoreClosedByScript -or ($hashcoreStopAttempted -and -not $hashcoreNowRunning))) {
        Write-Host 'HASHCORE: restarting because it was running when this script launched and this script closed it.'
        Start-Process -FilePath $hashcoreGuiPath
        $deadline = (Get-Date).AddSeconds(20)
        while ((Get-Date) -lt $deadline -and -not (Get-Process -Name 'hashcore-toolkit' -ErrorAction SilentlyContinue)) { Start-Sleep -Seconds 1 }
        if (-not (Get-Process -Name 'hashcore-toolkit' -ErrorAction SilentlyContinue)) { throw 'Hashcore was closed by this script but did not restart.' }
        Write-Host 'VERIFIED HASHCORE RESTORE: process is running.'
    }
}

$vnishInfo = Wait-ForTargetMegaMiner
Write-Host "VERIFIED MEGAMINER VNISH: build=$($vnishInfo.build_name) firmware=$($vnishInfo.fw_name) $($vnishInfo.fw_version) control_board=$($vnishInfo.platform)"
Invoke-PoolStage 'after MegaMiner VNish install and before default reset'

Write-Host 'DEFAULTS: invoking the documented VNish settings factory-reset endpoint.'
Invoke-VnishAuthorizedPost 'settings/factory-reset' | Out-Null
$vnishInfo = Wait-ForTargetMegaMiner
Write-Host "VERIFIED DEFAULT RESET RETURN: build=$($vnishInfo.build_name) firmware=$($vnishInfo.fw_version)"
Invoke-PoolStage 'final pools after VNish default reset'

# The factory reset can briefly make the VNish identity endpoint unavailable
# even after pool readback succeeds. Use the bounded readiness loop here too.
$finalInfo = Wait-ForTargetMegaMiner
if (-not (Test-TargetMegaMiner $finalInfo)) { throw 'Final MegaMiner VNish identity/version/board verification failed.' }
Write-Host "COMPLETE: MegaMiner VNish $FirmwareVersion is verified, VNish defaults were reset, MegaMiner pools were read back, and Hashcore launch-time state was preserved."
Write-Host 'REQUIRED: rerun asic-rs get_miner/get_miner_data externally and confirm IP, MAC, model, control board, firmware, and pools before treating the miner as production-ready.'
} catch {
    Write-Step 'FAIL' $_.Exception.Message
    if (-not [string]::IsNullOrWhiteSpace([string]$_.InvocationInfo.PositionMessage)) {
        Write-Host $_.InvocationInfo.PositionMessage
    }
    Write-Host "FAILURE LOG: $logPath"
    throw
} finally {
    if ($transcriptStarted) {
        try { Stop-Transcript | Out-Null } catch { Write-Warning "Could not close transcript cleanly: $($_.Exception.Message)" }
    }
}
