#!/bin/bash
set -eu
{
  echo 'ASIC Testbench development appliance'
  echo "Appliance host name: $(hostname)"
  echo 'Open a browser on the same trusted LAN:'
  addresses=$(python3 - <<'PYADDR'
import fcntl, socket, struct
with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as connection:
    for _, name in socket.if_nameindex():
        if name == 'lo' or name.startswith(('docker', 'br-', 'veth')):
            continue
        try:
            response = fcntl.ioctl(connection.fileno(), 0x8915, struct.pack('256s', name.encode()[:15]))
            print(socket.inet_ntoa(response[20:24]))
        except OSError:
            pass
PYADDR
)
  if [[ -z "$addresses" ]]; then echo 'Network: waiting for an IPv4 address.'; else echo 'Network: IPv4 address available.'; fi
  for address in $addresses; do
    echo "  http://$address/"
  done
  echo 'Use bridged networking in VirtualBox for access to your miner LAN.'
  instance=/var/lib/testbench/instance
  if [[ -f "$instance/instance.env" && -f "$instance/compose.json" ]]; then
    if status=$(timeout 5s docker compose --env-file "$instance/instance.env" -f "$instance/compose.json" exec -T web php artisan app:setup-status --no-ansi 2>/dev/null); then
      echo 'Service: application and database available.'
      echo "$status"
    else
      echo 'Service: setup status unavailable. Check the web address.'
    fi
  else
    echo 'Application initialization is still in progress.'
  fi
  echo 'Open the browser to configure access or sign in.'
} > /etc/issue
cat /etc/issue > /dev/tty1
cat /etc/issue > /dev/ttyS0
