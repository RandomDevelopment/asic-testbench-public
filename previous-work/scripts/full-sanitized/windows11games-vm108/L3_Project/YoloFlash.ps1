# L3+ Master Automation Script (YOLO Mode)
$ip = "192.0.2.61"
$passwords = @(
    "<REDACTED_SECRET>"
)
$firmware = "L3_Project\VNISH-L3+(3.9.1).tar.gz"

foreach ($pw in $passwords) {
    Write-Host "[*] Trying root / $pw on $ip..." -ForegroundColor Gray

    # Check Web Auth first
    $pair = "root:$pw"
    $base64 = [Convert]::ToBase64String([System.Text.Encoding]::ASCII.GetBytes($pair))
    $authSuccess = $false
    try {
        $r = Invoke-WebRequest -Uri "http://$ip/cgi-bin/stats.cgi" -Headers @{ Authorization = "<REDACTED_SECRET>" } -TimeoutSec 5 -ErrorAction Stop
        $authSuccess = $true
        Write-Host "[+] Web Auth Success: $pw" -ForegroundColor Green
    } catch {
        # Try SSH if Web fails
        $check = cmd /c "echo $pw | ssh -o StrictHostKeyChecking=no -o PreferredAuthentications=password -o ConnectTimeout=5 root@$ip 'cat /config/bmminer.conf || cat /etc/config/cgminer'" 2>$null
        if ($check) {
            $authSuccess = $true
            Write-Host "[+] SSH Auth Success: $pw" -ForegroundColor Green
            $check | Out-File "L3_Project\pool_config_backup.json"
        }
    }

    if ($authSuccess) {
        # Proceed with Backup if not already done via SSH
        if (!(Test-Path "L3_Project\pool_config_backup.json")) {
             $r = Invoke-WebRequest -Uri "http://$ip/cgi-bin/get_miner_conf.cgi" -Headers @{ Authorization = "<REDACTED_SECRET>" }
             $r.Content | Out-File "L3_Project\pool_config_backup.json"
        }

        Write-Host "[*] Uploading firmware to $ip..."
        # We'll use SCP for the upload as it's more reliable for large files
        cmd /c "echo $pw | scp -o StrictHostKeyChecking=no -o PreferredAuthentications=password $firmware root@$ip`:/tmp/upgrade.tar.gz"

        Write-Host "[!] Triggering flash. Miner will reboot and change firmware."
        cmd /c "echo $pw | ssh -o StrictHostKeyChecking=no -o PreferredAuthentications=password root@$ip 'sysupgrade -n /tmp/upgrade.tar.gz'"

        Write-Host "[+] Flash command sent. Monitoring for reboot..."
        break
    }
}
