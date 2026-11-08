#!/bin/bash
set -eu
{
  echo 'ASIC Testbench development appliance'
  echo 'Open a browser on the same trusted LAN:'
  for address in $(ip -o -4 address show scope global | awk '$2 !~ /^(docker|br-|veth)/ {split($4,a,"/"); print a[1]}'); do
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
