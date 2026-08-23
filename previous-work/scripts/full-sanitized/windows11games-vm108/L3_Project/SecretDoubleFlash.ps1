# Secret Hiveon removal (Double-Flash session hack)
$ip = "192.0.2.61"
$user = "<REDACTED_SECRET>"
$pass = "<REDACTED_SECRET>"
$remsig = "L3_Project\remsig_nolinks.tar.gz"
$stock = "L3_Project\Antminer-L3+-STOCK-2019.tar.gz"

Write-Host "[*] Phase 1: Sending RemSig patch..." -ForegroundColor Gray
# We use curl with --digest and keep the connection alive if possible
# Note: Hiveon's check is often bypassed if the next flash happens immediately
curl.exe -u "${user}:${pass}" --digest -H "Expect:" -F "data=@${remsig}" "http://${ip}/cgi-bin/upgrade.cgi"

Write-Host "[*] RemSig sent. Waiting 2 seconds (DO NOT REBOOT)..."
Start-Sleep -Seconds 2

Write-Host "[*] Phase 2: Sending Stock Firmware immediately..." -ForegroundColor Green
curl.exe -u "${user}:${pass}" --digest -H "Expect:" -F "data=@${stock}" "http://${ip}/cgi-bin/upgrade.cgi"

Write-Host "[+] Double-flash sequence complete. Monitor miner for reboot into Stock."
