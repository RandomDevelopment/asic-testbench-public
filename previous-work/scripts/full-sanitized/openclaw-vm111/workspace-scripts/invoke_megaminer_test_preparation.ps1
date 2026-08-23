<#
.SYNOPSIS
Runs one deterministic Windows-side preparation stage for multiple verified miners.

.DESCRIPTION
This is the batch interface used by easy_miner_test.sh on OpenClaw VM 111.
The Bash orchestrator discovers miners with ASIC.rs and passes a base64-encoded
JSON manifest containing only verified targets. This script never performs its
own broad, unscoped flash.

Operation Pools calls Set-MegaMiner-Pools.ps1 once per manifest target inside a
single PowerShell execution. Operation VNish calls the full S21 firmware
orchestrator for S21 units and the proven Hashcore CLI helper for S19j Pro
units. S19j Pro custom-firmware removal is intentionally not guessed: stock
Bitmain and an existing VNish build are supported, while unknown, Braiins, and
LuxOS sources stop safely for that miner.

Dry-run is the default. Add -Execute only after the VM 111 Bash orchestrator has
validated the ASIC.rs manifest and completed its own dry-run review.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)]
    [ValidateSet('Pools', 'VNish')]
    [string]$Operation,

    [Parameter(Mandatory = $true)]
    [string]$TargetsJsonBase64,

    [ValidatePattern('^(?:latest|\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?)$')]
    [string]$FirmwareVersion = 'latest',

    [string]$FirmwareDir = '',
    [string]$PoolScript = 'C:\Users\Windows11Games\Desktop\Set-MegaMiner-Pools.ps1',
    [string]$S21EnforceScript = 'C:\Users\Windows11Games\Desktop\Enforce-MegaMiner-VNish.ps1',
    [string]$HashcoreHelper = 'C:\OpenClaw\Hashcore\hashcore_vnish_install.ps1',
    [string]$ToolkitDir = 'C:\Users\Windows11Games\Downloads\HashcoreToolkit-1.6.1-Windows',
    [string]$LogDir = 'C:\Users\Windows11Games\Desktop\Miner-Test-Automation',
    [string]$Password = '<REDACTED_SECRET>',
    [ValidateRange(3, 30)][int]$TransitionTimeoutMinutes = 20,
    [switch]$Execute
)

$ErrorActionPreference = 'Stop'
$excludedCanaanNanoMac = '<REDACTED_IDENTITY>'
$supportedModels = @('s21', 's19jpro')
$boardAliases = @{
    'aml'='aml'; 'amlogic'='aml';
    'bb'='bb'; 'beaglebone'='bb'; 'beagleboneblack'='bb';
    'xil'='xil'; 'xilinx'='xil';
    'cv'='cv'; 'cvitek'='cv';
    'stm'='stm'; 'stm32'='stm'
}

function Write-Stage([string]$Stage, [string]$Message) {
    Write-Host ('[{0}] [{1}] {2}' -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $Stage.ToUpperInvariant(), $Message)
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

function Normalize([string]$Value) {
    return (([string]$Value).ToLowerInvariant() -replace '[^a-z0-9]', '')
}

function Normalize-Mac([string]$Value) {
    return (([string]$Value).ToLowerInvariant() -replace '[^0-9a-f]', '')
}

function Normalize-Board([string]$Value) {
    return [string]$boardAliases[(Normalize $Value)]
}

function Resolve-DownloadsDirectory {
    $profile = [Environment]::GetFolderPath('UserProfile')
    if (-not [string]::IsNullOrWhiteSpace($profile) -and $profile -notmatch '(?i)\\systemprofile$') {
        return (Join-Path $profile 'Downloads')
    }

    # QGA launches PowerShell as LocalSystem, so UserProfile can point at
    # systemprofile. Resolve the interactive desktop user's profile instead.
    try {
        $interactiveUser = [string](Get-CimInstance Win32_ComputerSystem -ErrorAction Stop).UserName
        if (-not [string]::IsNullOrWhiteSpace($interactiveUser)) {
            $userName = $interactiveUser.Split('\\')[-1]
            $userProfile = Get-CimInstance Win32_UserProfile -ErrorAction Stop |
                Where-Object { -not $_.Special -and (Split-Path ([string]$_.LocalPath) -Leaf) -eq $userName } |
                Select-Object -First 1
            if ($null -ne $userProfile -and -not [string]::IsNullOrWhiteSpace([string]$userProfile.LocalPath)) {
                return (Join-Path ([string]$userProfile.LocalPath) 'Downloads')
            }
        }
    } catch {}

    # The VM has one approved automation desktop profile. Use it only after the
    # generic profile resolution paths fail, and still require the directory to
    # exist before any operation begins.
    $knownDesktopDownloads = 'C:\Users\Windows11Games\Downloads'
    if (Test-Path -LiteralPath $knownDesktopDownloads) { return $knownDesktopDownloads }
    throw 'Unable to resolve the Windows11Games Downloads directory. Supply -FirmwareDir explicitly.'
}

function Assert-Target($Target) {
    $ip = [string]$Target.ip
    $parsed = $null
    if (-not [System.Net.IPAddress]::TryParse($ip, [ref]$parsed) -or $ip -notmatch '^10\.0\.[0-3]\.\d{1,3}$') {
        throw "Manifest target '$ip' is not one valid address inside 192.0.2.220/22."
    }

    $model = Normalize ([string]$Target.model)
    if ($model -notin $supportedModels) {
        throw "Manifest target $ip model '$($Target.model)' is unsupported. Only S21 and S19j Pro are permitted."
    }

    $mac = Normalize-Mac ([string]$Target.mac)
    if ($mac.Length -ne 12) { throw "Manifest target $ip does not contain a valid ASIC.rs MAC address." }
    if ($mac -eq $excludedCanaanNanoMac) { throw "Manifest target $ip is the hardcoded Canaan Nano exclusion." }

    $board = Normalize-Board ([string]$Target.control_board)
    if ([string]::IsNullOrWhiteSpace($board)) {
        throw "Manifest target $ip does not contain a supported ASIC.rs control-board value."
    }

    return [pscustomobject][ordered]@{
        ip = $ip
        mac = $mac
        model = $model
        control_board = $board
        source_firmware = (Normalize ([string]$Target.source_firmware))
    }
}

function Invoke-Pools($Target) {
    $args = @{ TargetIp=[string]$Target.ip; Password=$Password }
    if ($Execute) { $args.Execute = $true }
    Write-Stage 'POOLS' "Calling the pool setter for $($Target.ip), model=$($Target.model), MAC=$($Target.mac)."
    & $PoolScript @args
}

function Get-VnishInfo([string]$Ip) {
    try {
        return Invoke-RestMethod -Uri "http://$Ip/api/v1/info" -Method GET -TimeoutSec 15
    } catch {
        return $null
    }
}

function Get-VnishToken([string]$Ip) {
    $unlock = Invoke-RestMethod -Uri "http://$Ip/api/v1/unlock" -Method POST -TimeoutSec 20 -ContentType 'application/json' -Body (@{pw=$Password} | ConvertTo-Json -Compress)
    if ([string]::IsNullOrWhiteSpace([string]$unlock.token)) { throw "$Ip VNish authentication did not return a token." }
    return [string]$unlock.token
}

function Test-StockBitmain([string]$Ip) {
    $curl = Get-Command curl.exe -ErrorAction Stop
    & $curl.Source --silent --fail --digest --user 'root:root' --connect-timeout 5 --max-time 15 "http://$Ip/cgi-bin/get_system_info.cgi" | Out-Null
    return ($LASTEXITCODE -eq 0)
}

function Resolve-S19FirmwareVersion($Target) {
    if ($FirmwareVersion -ne 'latest') { return $FirmwareVersion }
    $token = "<REDACTED_SECRET>"
    $matches = @(Get-ChildItem -LiteralPath $FirmwareDir -File -Filter '*.tar.gz' | ForEach-Object {
        if ($_.Name.ToLowerInvariant() -match ('^' + [regex]::Escape($token) + '(?<version>\d+\.\d+\.\d+)-install(?: \(\d+\))?\.tar\.gz$')) {
            [pscustomobject]@{ Version=[string]$Matches.version; Parsed=[version]$Matches.version; File=$_ }
        }
    })
    if ($matches.Count -eq 0) {
        throw "No compatible MegaMiner S19j Pro/$($Target.control_board)/nand image exists in $FirmwareDir."
    }
    return [string](($matches | Sort-Object Parsed -Descending | Select-Object -First 1).Version)
}

function Test-ExactMegaMiner($Info, $Target, [string]$Version) {
    if ($null -eq $Info) { return $false }
    return (
        (Normalize ([string]$Info.model)) -eq [string]$Target.model -and
        (Normalize-Board ([string]$Info.platform)) -eq [string]$Target.control_board -and
        [string]$Info.fw_name -match '^(?i:vnish)$' -and
        [string]$Info.build_name -match '^(?i:megaminer)$' -and
        [string]$Info.fw_version -eq $Version
    )
}

function Wait-ExactMegaMiner($Target, [string]$Version) {
    $deadline = (Get-Date).AddMinutes($TransitionTimeoutMinutes)
    $attempt = 0
    while ((Get-Date) -lt $deadline) {
        $attempt++
        $info = Get-VnishInfo ([string]$Target.ip)
        if (Test-ExactMegaMiner $info $Target $Version) { return $info }
        $seen = if ($null -eq $info) { 'no VNish API response' } else { "build=$($info.build_name), version=$($info.fw_version), model=$($info.model), platform=$($info.platform)" }
        Write-Stage 'WAIT' "$($Target.ip) MegaMiner target is not ready on attempt ${attempt}: $seen."
        Start-Sleep -Seconds 15
    }
    throw "$($Target.ip) did not verify as MegaMiner VNish $Version within $TransitionTimeoutMinutes minutes."
}

function Reset-VnishDefaults($Target, [string]$Version) {
    $ip = [string]$Target.ip
    Write-Stage 'DEFAULTS' "$ip resetting VNish settings to factory defaults."
    $token = Get-VnishToken $ip
    Invoke-RestMethod -Uri "http://$ip/api/v1/settings/factory-reset" -Method POST -TimeoutSec 30 -Headers @{Authorization="<REDACTED_SECRET>"} -ContentType 'application/json' -Body '{}' | Out-Null
    Wait-ExactMegaMiner $Target $Version | Out-Null
    Invoke-Pools $Target
}

function Invoke-S21Vnish($Target) {
    $identity = [ordered]@{
        ip = [string]$Target.ip
        mac = [string]$Target.mac
        model = 'S21'
        control_board = [string]$Target.control_board
        identity_source = 'asic-rs-easy-test-manifest'
    } | ConvertTo-Json -Compress
    $args = @{
        TargetIp = [string]$Target.ip
        ExpectedModel = 's21'
        ExpectedControlBoard = [string]$Target.control_board
        AsicRsIdentityJson = $identity
        FirmwareVersion = $FirmwareVersion
        FirmwareDir = $FirmwareDir
        PoolScript = $PoolScript
        ToolkitDir = $ToolkitDir
        TransitionTimeoutMinutes = $TransitionTimeoutMinutes
    }
    if ($Execute) { $args.Execute = $true }
    Write-Stage 'VNISH' "Calling the full S21 orchestrator for $($Target.ip)."
    & $S21EnforceScript @args
}

function Invoke-S19Vnish($Target) {
    $version = Resolve-S19FirmwareVersion $Target
    $info = Get-VnishInfo ([string]$Target.ip)
    if (Test-ExactMegaMiner $info $Target $version) {
        Write-Stage 'VNISH' "$($Target.ip) already runs exact MegaMiner VNish $version."
        if ($Execute) { Reset-VnishDefaults $Target $version } else { Write-Stage 'DRYRUN' "Would reset VNish defaults and reapply pools on $($Target.ip)." }
        return
    }

    $operation = ''
    $sourceType = ''
    if ($null -ne $info) {
        $operation = 'update'
        $sourceType = 'old-vnish'
        Write-Stage 'DETECT' "$($Target.ip) answered as a non-target VNish build; selecting the Hashcore update workflow."
    } elseif (Test-StockBitmain ([string]$Target.ip)) {
        $operation = 'install'
        $sourceType = 'bitmain'
        Write-Stage 'DETECT' "$($Target.ip) answered as stock Bitmain; selecting the Hashcore install workflow."
    } else {
        throw "$($Target.ip) S19j Pro source firmware is neither verified stock Bitmain nor VNish. Braiins, LuxOS, and unknown S19j Pro uninstall workflows are refused."
    }

    $helperArgs = @{
        TargetIp = [string]$Target.ip
        ToolkitDir = $ToolkitDir
        FirmwareDir = $FirmwareDir
        FirmwareVersion = $version
        FirmwareName = 'megaminer'
        Operation = $operation
        Model = 's19jpro'
        FirmwareModelHint = 's19jpro'
        Platform = [string]$Target.control_board
        InstallType = 'nand'
        FirmwareType = $sourceType
        Limit = 1
    }
    if ($Execute) { $helperArgs.RunInstall = $true }
    & $HashcoreHelper @helperArgs

    if (-not $Execute) {
        Write-Stage 'DRYRUN' "No S19j Pro firmware or settings change was made on $($Target.ip)."
        return
    }

    Wait-ExactMegaMiner $Target $version | Out-Null
    Invoke-Pools $Target
    Reset-VnishDefaults $Target $version
    $final = Get-VnishInfo ([string]$Target.ip)
    if (-not (Test-ExactMegaMiner $final $Target $version)) {
        throw "$($Target.ip) failed final exact MegaMiner VNish verification."
    }
}

if ([string]::IsNullOrWhiteSpace($FirmwareDir)) { $FirmwareDir = Resolve-DownloadsDirectory }
foreach ($required in @($PoolScript, $FirmwareDir)) {
    if (-not (Test-Path -LiteralPath $required)) { throw "Required path not found: $required" }
}
if ($Operation -eq 'VNish') {
    foreach ($required in @($S21EnforceScript, $HashcoreHelper, $ToolkitDir)) {
        if (-not (Test-Path -LiteralPath $required)) { throw "Required VNish path not found: $required" }
    }
}

try {
    $manifestText = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($TargetsJsonBase64))
    $decodedManifest = $manifestText | ConvertFrom-Json
} catch {
    throw 'TargetsJsonBase64 is not valid base64-encoded JSON.'
}

# Windows PowerShell 5.1 preserves a top-level JSON array as one pipeline object.
# Wrapping ConvertFrom-Json directly in @() therefore produced a one-item array
# whose .ip property expanded to every address, for example
# "192.0.2.235 192.0.2.222". Materialize each decoded entry explicitly so batch
# manifests stay one target per validation and execution iteration.
$manifest = New-Object System.Collections.Generic.List[object]
if ($decodedManifest -is [System.Array]) {
    foreach ($entry in $decodedManifest) { [void]$manifest.Add($entry) }
} elseif ($null -ne $decodedManifest) {
    [void]$manifest.Add($decodedManifest)
}
if ($manifest.Count -eq 0) { throw 'Target manifest is empty.' }

$seenIps = @{}
$targets = New-Object System.Collections.Generic.List[object]
foreach ($entry in $manifest) {
    $target = Assert-Target $entry
    if ($seenIps.ContainsKey($target.ip)) { throw "Duplicate target IP in manifest: $($target.ip)" }
    $seenIps[$target.ip] = $true
    $targets.Add($target)
}

New-Item -ItemType Directory -Path $LogDir -Force | Out-Null
$stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
$logPath = Join-Path $LogDir "prep-$($Operation.ToLowerInvariant())-$stamp.log"
$resultPath = Join-Path $LogDir "prep-$($Operation.ToLowerInvariant())-$stamp.json"
Start-Transcript -LiteralPath $logPath -Force | Out-Null

$hashcoreAtLaunch = @(Get-Process -Name 'hashcore-toolkit' -ErrorAction SilentlyContinue)
$hashcoreWasRunning = $hashcoreAtLaunch.Count -gt 0
$hashcoreGuiPath = [string]$(if ($hashcoreWasRunning -and $hashcoreAtLaunch[0].Path) { $hashcoreAtLaunch[0].Path } else { Join-Path $ToolkitDir 'hashcore-toolkit.exe' })
$hashcoreClosedByScript = $false
$hashcoreStopAttempted = $false
$results = @()
$failures = @()

try {
    Write-Stage 'START' "Operation=$Operation; mode=$(if ($Execute) {'EXECUTE'} else {'DRY_RUN'}); targets=$($targets.Count); log=$logPath."

    # Hashcore GUI can hold resources needed by the CLI. Close it once for the
    # whole S19j Pro batch, and restore it only if it was running at launch.
    if ($Operation -eq 'VNish' -and @($targets | Where-Object {$_.model -eq 's19jpro'}).Count -gt 0) {
        $running = @(Get-Process -Name 'hashcore-toolkit' -ErrorAction SilentlyContinue)
        if ($running.Count -gt 0 -and $Execute) {
            Write-Stage 'HASHCORE' "Closing $($running.Count) Hashcore GUI process(es) before CLI use."
            $hashcoreStopAttempted = $true
            Stop-HashcoreProcesses
            $hashcoreClosedByScript = $true
        } else {
            Write-Stage 'HASHCORE' "Launch-time running state=$hashcoreWasRunning; no process close needed in current mode."
        }
    }

    foreach ($target in $targets) {
        try {
            Write-Stage 'TARGET' "Starting $Operation for $($target.ip), model=$($target.model), board=$($target.control_board), MAC=$($target.mac)."
            if ($Operation -eq 'Pools') {
                if ($target.model -eq 's21' -and $target.source_firmware -in @('braiins','braiinsos','luxos')) {
                    Write-Stage 'DEFERRED' "$($target.ip) source firmware=$($target.source_firmware); standalone pools are deferred to the full S21 MegaMiner VNish orchestrator."
                } else {
                    Invoke-Pools $target
                }
            } elseif ($target.model -eq 's21') {
                Invoke-S21Vnish $target
            } else {
                Invoke-S19Vnish $target
            }
            $results += [pscustomobject][ordered]@{ip=$target.ip; model=$target.model; operation=$Operation; status=$(if ($Execute) {'PASS'} else {'DRY_RUN'}); reason=''}
            Write-Stage 'TARGET' "$($target.ip) completed $Operation."
        } catch {
            $failures += [pscustomobject][ordered]@{ip=$target.ip; model=$target.model; operation=$Operation; status='ERROR'; reason=$_.Exception.Message}
            Write-Stage 'ERROR' "$($target.ip) failed ${Operation}: $($_.Exception.Message)"
        }
    }
} finally {
    $hashcoreNowRunning = [bool](Get-Process -Name 'hashcore-toolkit' -ErrorAction SilentlyContinue)
    if ($hashcoreWasRunning -and ($hashcoreClosedByScript -or ($hashcoreStopAttempted -and -not $hashcoreNowRunning))) {
        Write-Stage 'HASHCORE' 'Restarting Hashcore because this script closed a launch-time process.'
        Start-Process -FilePath $hashcoreGuiPath
        $deadline = (Get-Date).AddSeconds(30)
        while ((Get-Date) -lt $deadline -and -not (Get-Process -Name 'hashcore-toolkit' -ErrorAction SilentlyContinue)) { Start-Sleep -Seconds 1 }
        if (-not (Get-Process -Name 'hashcore-toolkit' -ErrorAction SilentlyContinue)) {
            $failures += [pscustomobject][ordered]@{ip='WINDOWS'; model='NOT_APPLICABLE'; operation=$Operation; status='ERROR'; reason='Hashcore was running at launch, was closed by this script, and did not restart.'}
        }
    }

    $summary = [ordered]@{
        schema_version = '1.0'
        timestamp_utc = (Get-Date).ToUniversalTime().ToString('o')
        operation = $Operation
        mode = $(if ($Execute) {'EXECUTE'} else {'DRY_RUN'})
        target_count = $targets.Count
        success_count = $results.Count
        failure_count = $failures.Count
        hashcore_was_running = $hashcoreWasRunning
        hashcore_stop_attempted = $hashcoreStopAttempted
        hashcore_closed_by_script = $hashcoreClosedByScript
        results = @($results)
        failures = @($failures)
        transcript = $logPath
    }
    $summary | ConvertTo-Json -Depth 8 | Set-Content -LiteralPath $resultPath -Encoding UTF8
    Write-Stage 'RESULT' "Machine-readable result: $resultPath"
    Write-Host ('MM_PREP_RESULT_JSON=' + (($summary | ConvertTo-Json -Depth 8 -Compress)))
    try { Stop-Transcript | Out-Null } catch {}
}

if ($failures.Count -gt 0) { exit 41 }
exit 0
