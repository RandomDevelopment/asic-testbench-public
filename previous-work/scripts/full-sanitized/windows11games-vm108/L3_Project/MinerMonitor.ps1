# Miner Discovery Monitor
$ip = "192.0.2.61"
Write-Host "[*] Monitoring network for $ip... Press Ctrl+C to stop."

while ($true) {
    if (Test-Connection $ip -Count 1 -Quiet) {
        Write-Host "[!] MINER IS ONLINE AT $ip" -ForegroundColor Green
        [console]::beep(1000, 500)
        break
    }
    Start-Sleep -Seconds 5
}
