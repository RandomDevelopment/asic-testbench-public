# Post-Reset L3+ Stock Flash
$ip = "192.0.2.61"
$user = "<REDACTED_SECRET>"
$pass = "<REDACTED_SECRET>"
$stockFirmware = "L3_Project\Antminer-L3+-STOCK-2019.tar.gz"

Write-Host "[*] This script should be run AFTER a physical factory reset."
Write-Host "[*] It will attempt to flash the Bitmain Stock Firmware via the standard CGI."

$secPass = ConvertTo-SecureString $pass -AsPlainText -Force
$cred = New-Object System.Management.Automation.PSCredential($user, $secPass)

try {
    Write-Host "[*] Pushing Stock Firmware..."
    # We use -H "Expect:" to bypass lighttpd errors
    curl.exe -u "${user}:${pass}" --digest -H "Expect:" -F "data=@${stockFirmware}" "http://${ip}/cgi-bin/upgrade.cgi"
    Write-Host "[+] Flash command sent. Monitor LEDs for success." -ForegroundColor Green
} catch {
    Write-Error "Flash failed: $($_.Exception.Message)"
}
