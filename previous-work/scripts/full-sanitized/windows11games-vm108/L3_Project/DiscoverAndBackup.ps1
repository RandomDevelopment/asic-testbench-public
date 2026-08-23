# L3+ Discovery and Pool Backup Script
# Subnet: 192.0.2.220/23
# Target: 192.0.2.242 (Hiveon)

$minerIp = "192.0.2.242"
$backupFile = "pool_config_backup.json"

function Get-MinerConfig {
    param($ip)
    Write-Host "Attempting to fetch pool config from $ip via SSH..." -ForegroundColor Cyan

$passwords = @(
    "<REDACTED_SECRET>"
)
$success = $false

foreach ($pw in $passwords) {
    Write-Host "Trying credentials: root / $pw ..." -ForegroundColor Gray
    # We use a simple ssh command to test the password
    $testCmd = "sshpass -p '$pw' ssh -o StrictHostKeyChecking=no -o ConnectTimeout=5 root@$ip 'cat /config/bmminer.conf 2>/dev/null || cat /etc/config/cgminer'"
    # If sshpass isn't available, we'll try a native powershell approach or just raw ssh which might prompt.
    # For now, let's assume standard ssh might work if we piped it, but sshpass is cleaner.
    # Since this is a automated attempt, I'll use a slightly different method to avoid hanging.

    $config = ssh -o StrictHostKeyChecking=no -o ConnectTimeout=5 -o BatchMode=yes root@$ip 'cat /config/bmminer.conf' 2>$null
    # ... (rest of logic)
}
        if ($config) {
            $config | Out-File $backupFile
            Write-Host "Backup saved to $backupFile" -ForegroundColor Green
            return $config
        } else {
            Write-Warning "Could not retrieve config. Ensure SSH is enabled and credentials are correct."
        }
    } catch {
        Write-Error "SSH Connection failed: $($_.Exception.Message)"
    }
}

Write-Host "Scanning for L3+ at $minerIp..."
if (Test-Connection -ComputerName $minerIp -Count 1 -Quiet) {
    Write-Host "Miner found!" -ForegroundColor Green
    Get-MinerConfig -ip $minerIp
} else {
    Write-Error "Miner at $minerIp is unreachable. Check network/cables."
}
