#!/bin/bash
IP=$1
START_PORT=$2
END_PORT=$3

echo "Scanning $IP from port $START_PORT to $END_PORT..."

for ((port=$START_PORT; port<=$END_PORT; port++))
do
  (echo >/dev/tcp/$IP/$port) >/dev/null 2>&1 && echo "Port $port is OPEN" &
  if (( $port % 100 == 0 )); then wait; fi
done
wait
