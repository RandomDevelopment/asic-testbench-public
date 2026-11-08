#!/bin/bash
set -eu
{
  echo 'ASIC Testbench development appliance'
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
  if [[ -z "$addresses" ]]; then echo 'Waiting for a DHCP IPv4 address.'; fi
  for address in $addresses; do
    echo "  http://$address/"
  done
  echo 'Use bridged networking in VirtualBox for access to your miner LAN.'
  if [[ -f /var/lib/testbench/instance/instance.env ]]; then
    code=$(sed -n 's/^TESTBENCH_SETUP_CODE=//p' /var/lib/testbench/instance/instance.env)
    echo "First-run setup code: $code"
    echo 'Open /setup, enter this code, and choose your own administrator password.'
    echo 'The code stops working after the first administrator is created.'
  else
    echo 'Application initialization is still in progress.'
  fi
  echo 'Observation only. Configure, resume and stop miners manually.'
  echo 'Updates unavailable until an approved signed development feed is configured.'
} > /etc/issue
cat /etc/issue > /dev/tty1
cat /etc/issue > /dev/ttyS0
