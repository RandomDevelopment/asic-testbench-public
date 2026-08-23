# L3+ Digest Auth Flash (Corrected Paths)
$ip = "192.0.2.61"
$user = "<REDACTED_SECRET>"
$pass = "<REDACTED_SECRET>"
$firmware = "L3_Project\VNISH-L3+(3.9.1).tar.gz"

$secPass = ConvertTo-SecureString $pass -AsPlainText -Force
$cred = New-Object System.Management.Automation.PSCredential($user, $secPass)

Write-Host "[*] Testing Auth on /cgi-bin/minerStatus.cgi..."
try {
    $r = Invoke-WebRequest -Uri "http://$ip/cgi-bin/minerStatus.cgi" -Credential <REDACTED_SECRET> -TimeoutSec 10
    Write-Host "[+] AUTH SUCCESSFUL!" -ForegroundColor Green

    Write-Host "[*] Navigating to Upgrade page..."
    # The actual upgrade handler is likely /cgi-bin/upgrade.cgi
    $upgradeUrl = "http://$ip/cgi-bin/upgrade.cgi"

    # We use a multipart form upload.
    # Since PowerShell's Invoke-WebRequest -InFile can be tricky with multipart,
    # I'll use a more standard approach if this fails.

    Write-Host "[*] Pushing firmware..."
    $r = Invoke-WebRequest -Uri $upgradeUrl -Method Post -Credential <REDACTED_SECRET> -InFile $firmware -ContentType "application/x-gzip"

    Write-Host "[+] Firmware push response received. Content saved to upgrade_result.html" -ForegroundColor Green
    $r.Content | Out-File "L3_Project\upgrade_result.html"

} catch {
    Write-Error "Flash failed: $($_.Exception.Message)"
}
