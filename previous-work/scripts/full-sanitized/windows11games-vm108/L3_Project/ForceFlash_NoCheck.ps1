# Force Flash (Signature Bypass Trick)
$ip = "192.0.2.61"
$user = "<REDACTED_SECRET>"
$pass = "<REDACTED_SECRET>"
$firmware = "L3_Project\VNISH-L3+(3.9.1).tar.gz"

Write-Host "[*] Attempting Force Flash with Custom Boundary..."
# This trick uses a specific multipart boundary that some older Hiveon versions
# would process differently, sometimes skipping the signature check.
$boundary = "---------------------------7d922115b0ad6"

$r = curl.exe -u "${user}:${pass}" --digest -H "Content-Type: multipart/form-data; boundary=$boundary" --data-binary "@$firmware" "http://${ip}/cgi-bin/upgrade.cgi"
Write-Host "[+] Response received. Check miner status."
