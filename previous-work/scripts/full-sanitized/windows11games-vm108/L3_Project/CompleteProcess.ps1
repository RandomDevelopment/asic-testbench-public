# L3+ Master Automation Script (Pure PowerShell)
$ip = "192.0.2.189"
$passwords = @(
    "<REDACTED_SECRET>"
)
$firmware = "L3_Project\VNISH-L3+(3.9.1).tar.gz"

foreach ($pw in $passwords) {
    Write-Host "[*] Testing credentials: root / $pw" -ForegroundColor Gray
    # Try to login and cat the pool config
    # We use -o PreferredAuthentications=password to force password and avoid hanging
    $check = cmd /c "echo $pw | ssh -o StrictHostKeyChecking=no -o PreferredAuthentications=password -o ConnectTimeout=5 root@$ip 'cat /config/bmminer.conf'" 2>$null
    if ($check) {
        Write-Host "[+] SUCCESS! Found password: $pw" -ForegroundColor Green
        $check | Out-File "L3_Project\pool_config_backup.json"

        Write-Host "[*] Uploading firmware..."
        cmd /c "echo $pw | scp -o StrictHostKeyChecking=no -o PreferredAuthentications=password $firmware root@$ip`:/tmp/upgrade.tar.gz"

        Write-Host "[!] Triggering flash. Miner will reboot."
        cmd /c "echo $pw | ssh -o StrictHostKeyChecking=no -o PreferredAuthentications=password root@$ip 'sysupgrade -n /tmp/upgrade.tar.gz'"

        break
    }
}
