# Hashcore VNish single-target install helper for Windows11Games.
#
# Default behavior is dry-run. Add -RunInstall only after external identity
# verification confirms the target IP/MAC/model is the intended miner.

[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)]
    [string]$TargetIp,

    [string]$ToolkitDir = 'C:\Users\Windows11Games\Downloads\HashcoreToolkit-1.6.1-Windows',
    [string]$FirmwareDir = 'C:\Users\Windows11Games\Downloads',
    [string]$WorkDir = 'C:\OpenClaw\Hashcore',
    [string]$FirmwareName = 'megaminer',
    [Parameter(Mandatory = $true)]
    [ValidatePattern('^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$')]
    [string]$FirmwareVersion,
    [ValidateSet('install', 'update')]
    [string]$Operation = 'install',
    [string]$Model = 's19jpro',
    [string]$FirmwareModelHint = '',
    [switch]$OmitModelFilter,
    [string]$ForceModel = '',

    [ValidateSet('xil', 'aml', 'bb', 'cv', 'stm')]
    [string]$Platform = 'bb',

    [ValidateSet('sd', 'nand')]
    [string]$InstallType = 'nand',

    [ValidateSet('unknown', 'hashcore', 'old-vnish', 'bitmain', 'canaan', 'micro-bt', 'luxor', 'braiins', 'auradine', 'epic', 'jasminer', 'pit-bit', 'ice-river', 'sealminer', 'mock')]
    [string]$FirmwareType = 'bitmain',

    [int]$Port = 22,
    [int]$Limit = 1,
    [switch]$RunInstall,
    [switch]$AllowRangeTarget,
    [switch]$OpenFirmwareDrive,
    [string]$GoogleDriveFolderUrl = 'https://source.example.invalid/redacted',
    [string]$RcloneRemote = '',
    [switch]$RefreshFirmware,
    [switch]$TailLog,
    [int]$TailSeconds = 180
)

$ErrorActionPreference = 'Stop'

function Fail([string]$Message) {
    throw $Message
}

function Test-SingleIp([string]$Value) {
    $parsed = $null
    if (-not [System.Net.IPAddress]::TryParse($Value, [ref]$parsed)) {
        return $false
    }
    return $Value -match '^10\.0\.\d{1,3}\.\d{1,3}$'
}

function Convert-ModelToFirmwareToken([string]$Value) {
    $token = $Value.ToLowerInvariant()
    $token = $token -replace 'plus$', '-plus'
    $token = $token -replace 'hydro$', '-hydro'
    $token = $token -replace 'imm$', '-imm'
    return $token
}

function Quote-Arg([string]$Value) {
    if ($Value -match '[\s"]') {
        return '"' + ($Value -replace '"', '\"') + '"'
    }
    return $Value
}

if (-not $AllowRangeTarget -and -not (Test-SingleIp $TargetIp)) {
    Fail "TargetIp must be one single 10.0.x.xxx address. Use -AllowRangeTarget only for dry-run range experiments, never for a real install."
}

if ($RunInstall -and $AllowRangeTarget) {
    Fail "Refusing to run install with -AllowRangeTarget. Real installs must use one verified miner IP."
}

if ($RunInstall -and $Limit -ne 1) {
    Fail "Refusing to run install unless -Limit is 1."
}

$toolkitExe = Join-Path $ToolkitDir 'hashcore-toolkit.exe'
$logPath = Join-Path $env:APPDATA 'Hashcore\Hashcore Toolkit\logs\current.log'
$targetFile = Join-Path $WorkDir 'hashcore-target.txt'
$transcriptFile = Join-Path $WorkDir ("hashcore-install-{0}-{1}.log" -f ($TargetIp -replace '[^\d]', '-'), (Get-Date -Format 'yyyyMMdd-HHmmss'))

if (-not (Test-Path -LiteralPath $toolkitExe -PathType Leaf)) {
    Fail "Hashcore Toolkit executable not found: $toolkitExe"
}

if (-not (Test-Path -LiteralPath $FirmwareDir)) {
    Fail "Firmware directory not found: $FirmwareDir"
}

New-Item -ItemType Directory -Force -Path $WorkDir | Out-Null
Set-Content -LiteralPath $targetFile -Value $TargetIp -Encoding ASCII

# MegaMiner branding is a hard safety boundary, not merely a default. Older
# transcripts show this helper was once called with vnish-official. Refuse any
# non-MegaMiner name before a real installation can begin.
if ($FirmwareName -notmatch '^(?i:megaminer)$') {
    Fail "FirmwareName must be exactly 'megaminer'. Public VNish and other reseller builds are refused."
}

if ($OpenFirmwareDrive) {
    Start-Process $GoogleDriveFolderUrl
}

if ($RefreshFirmware) {
    if ([string]::IsNullOrWhiteSpace($RcloneRemote)) {
        Write-Warning "No -RcloneRemote configured. Opening MegaMiner firmware Drive folder for manual refresh."
        Start-Process $GoogleDriveFolderUrl
    } else {
        $rclone = Get-Command rclone.exe -ErrorAction SilentlyContinue
        if (-not $rclone) {
            Fail "Refresh requested, but rclone.exe is not installed in the Windows VM."
        }
        & $rclone.Source copy $RcloneRemote $FirmwareDir --include "*.tar.gz" --progress
    }
}

$firmwareToken = if ([string]::IsNullOrWhiteSpace($FirmwareModelHint)) {
    Convert-ModelToFirmwareToken $Model
} else {
    $FirmwareModelHint
}

$candidatePattern = "$FirmwareName-$firmwareToken-$Platform-$InstallType-v$FirmwareVersion-$Operation*.tar.gz"
$candidates = Get-ChildItem -LiteralPath $FirmwareDir -Filter '*.tar.gz' |
    Where-Object { $_.Name -like $candidatePattern } |
    Sort-Object @{ Expression = { if ($_.Name -match '\(\d+\)') { 1 } else { 0 } } }, Name

if (-not $candidates) {
    Write-Warning "No exact local firmware match for pattern: $candidatePattern"
    Write-Warning "Use -OpenFirmwareDrive or -RefreshFirmware, or adjust -FirmwareModelHint/-Platform/-InstallType/-FirmwareVersion."
    if ($RunInstall) { Fail 'Refusing install because no exact firmware candidate exists.' }
} else {
    $candidateHashes = @($candidates | ForEach-Object { (Get-FileHash -LiteralPath $_.FullName -Algorithm SHA256).Hash })
    if (@($candidateHashes | Select-Object -Unique).Count -ne 1) {
        Fail "Multiple different firmware images match '$candidatePattern'; refusing an ambiguous selection."
    }
    Write-Host "Firmware candidate:"
    Write-Host ("  {0}" -f $candidates[0].FullName)
    if ($candidates.Count -gt 1) {
        Write-Host ("  Identical duplicate files ignored: {0}" -f ($candidates.Count - 1))
    }
}

$argsList = @(
    $Operation,
    '--fw-dir', $FirmwareDir,
    '--fw-version', $FirmwareVersion,
    '--fw-name', $FirmwareName,
    '--limit', [string]$Limit,
    '--platform', $Platform,
    '--install-type', $InstallType
)

if ($Operation -eq 'install') {
    $argsList += @('--port', [string]$Port)
}

if (-not $OmitModelFilter) {
    $argsList += @('--model', $Model)
}

if (-not [string]::IsNullOrWhiteSpace($ForceModel)) {
    $argsList += @('--force-model', $ForceModel)
}

$argsList += @(
    '--fw-type', $FirmwareType,
    '--ips-file', $targetFile
)

$displayCommand = (Quote-Arg $toolkitExe) + ' cli ' + (($argsList | ForEach-Object { Quote-Arg $_ }) -join ' ')

Write-Host "Target file: $targetFile"
Write-Host "Target IP: $TargetIp"
Write-Host "Hashcore command:"
Write-Host $displayCommand

if (-not $RunInstall) {
    Write-Host "Dry run only. Re-run with -RunInstall after asic-rs identity verification."
    return
}

Write-Host "Starting Hashcore CLI $Operation. Transcript: $transcriptFile"
Start-Transcript -Path $transcriptFile -Append | Out-Null
try {
    $runningHashcore = @(Get-Process -Name 'hashcore-toolkit' -ErrorAction SilentlyContinue)
    if ($runningHashcore.Count -gt 0) {
        Fail "Hashcore GUI/process is still running. The batch orchestrator must close it before CLI use and restore its launch-time state afterward."
    }
    Push-Location $ToolkitDir
    # Call the executable directly. The historical .bat wrapper sometimes
    # returned a blank LASTEXITCODE, which made every run look like a failure
    # without preserving an authoritative process result.
    & $toolkitExe 'cli' @argsList
    $exitCode = $LASTEXITCODE
    Pop-Location
    if ($null -eq $exitCode -or [string]::IsNullOrWhiteSpace([string]$exitCode)) {
        Fail 'Hashcore CLI returned no process exit code. This usually means a GUI/single-instance conflict; no success is assumed.'
    }
    Write-Host "Hashcore CLI exit code: $exitCode"
    if ($exitCode -ne 0) {
        Fail "Hashcore CLI $Operation failed with exit code $exitCode"
    }
} finally {
    Stop-Transcript | Out-Null
}

if ($TailLog -and (Test-Path -LiteralPath $logPath)) {
    $deadline = (Get-Date).AddSeconds($TailSeconds)
    Write-Host "Tailing Hashcore log until $deadline"
    while ((Get-Date) -lt $deadline) {
        Get-Content -LiteralPath $logPath -Tail 40
        Start-Sleep -Seconds 10
    }
}
