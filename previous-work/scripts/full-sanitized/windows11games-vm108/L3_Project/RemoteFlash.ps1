# L3+ Remote Flash Script (Hiveon to Vnish/Asic.to)
# This script performs a remote update without an SD card.

$minerIp = "192.0.2.242"
$firmwareFile = "VNISH-L3+(3.9.1).tar.gz"
$remotePath = "/tmp/upgrade.tar.gz"

function Flash-Miner {
    param($ip)

    Write-Host "--- Phase 1: Uploading Firmware ---" -ForegroundColor Cyan
    # Upload via SCP
    $scpCmd = "scp -o StrictHostKeyChecking=no $firmwareFile root@$ip`:$remotePath"
    Write-Host "Running: $scpCmd"
    iex $scpCmd

    if ($LASTEXITCODE -eq 0) {
        Write-Host "Upload successful!" -ForegroundColor Green
    } else {
        Write-Error "Upload failed. Check SSH credentials or disk space on miner."
        return
    }

    Write-Host "--- Phase 2: Triggering Update ---" -ForegroundColor Cyan
    # Hiveon and many others use 'sysupgrade' or a specific install script.
    # We will try the standard sysupgrade first.
    $sshCmd = "ssh -o StrictHostKeyChecking=no root@$ip 'sysupgrade -n $remotePath'"
    Write-Host "Running: $sshCmd"
    Write-Host "The miner will reboot and the connection will drop. This is normal." -ForegroundColor Yellow

    try {
        iex $sshCmd
    } catch {
        # Connection drop is expected
    }

    Write-Host "--- Phase 3: Post-Flash Discovery ---" -ForegroundColor Cyan
    Write-Host "Waiting 2 minutes for reboot and NAND flashing..."
    Start-Sleep -Seconds 120

    Write-Host "Scanning network 192.0.2.220/23 for new Vnish interface..."
    # We scan for port 80 or 443 on the subnet
    0..1 | ForEach-Object {
        $octet2 = $_
        1..254 | ForEach-Object {
            $testIp = "10.0.$octet2.$_"
            if (Test-Connection -ComputerName $testIp -Count 1 -Quiet) {
                Write-Host "Found active IP: $testIp - Checking for Vnish Web UI..." -NoNewline
                try {
                    $request = Invoke-WebRequest -Uri "http://$testIp" -TimeoutSec 1 -ErrorAction SilentlyContinue
                    if ($request.Content -like "*vnish*" -or $request.Content -like "*asic.to*") {
                        Write-Host " SUCCESS: VNISH FOUND AT $testIp" -ForegroundColor Green
                    } else {
                        Write-Host " (Not Vnish)"
                    }
                } catch {
                    Write-Host " (No Web UI)"
                }
            }
        }
    }
}

if (Test-Path $firmwareFile) {
    Flash-Miner -ip $minerIp
} else {
    Write-Error "Firmware file $firmwareFile not found in current directory."
}
