# Deep Auth Test for L3+
$ip = "192.0.2.189"
$user = "<REDACTED_SECRET>"
$pass = "<REDACTED_SECRET>"

Write-Host "[*] Testing Basic Auth..."
$pair = "${user}:${pass}"
$base64 = [Convert]::ToBase64String([System.Text.Encoding]::ASCII.GetBytes($pair))
try {
    $r = Invoke-WebRequest -Uri "http://$ip/cgi-bin/stats.cgi" -Headers @{ Authorization = "<REDACTED_SECRET>" } -TimeoutSec 5
    Write-Host "[+] BASIC AUTH SUCCESS!" -ForegroundColor Green
} catch {
    Write-Host "[-] Basic Auth Failed: $($_.Exception.Message)"
}

Write-Host "[*] Testing Session/Cookie Auth (Form)..."
try {
    # Some Hiveon versions use a form-based login that sets a cookie
    $formBody = @{ "username"=$user; "password"=$pass }
    $r = Invoke-WebRequest -Uri "http://$ip/cgi-bin/login.cgi" -Method Post -Body $formBody -SessionVariable sess -TimeoutSec 5
    if ($r.Content -notlike "*Login*") {
        Write-Host "[+] FORM AUTH SUCCESS!" -ForegroundColor Green
    }
} catch {
    Write-Host "[-] Form Auth Failed."
}
