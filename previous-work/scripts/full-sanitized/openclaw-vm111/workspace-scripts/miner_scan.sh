#!/bin/bash
# MegaMiner Vnish Discovery & Verification Script
# Scans the network for Vnish miners and verifies they are running the 'megaminer' build
# and pointed to the correct default pool.

SUBNET=${1:-"192.0.2.134/24"}
DEFAULT_POOL="pool.example.invalid:3333"
DEFAULT_PW="admin"

echo "🔎 Scanning $SUBNET for Vnish miners..."

# Find hosts with port 80 open
MINERS=$(nmap -n -Pn --open -p 80 "$SUBNET" -oG - | awk '/Up$/{print $2}')

if [ -z "$MINERS" ]; then
    echo "❌ No miners found."
    exit 0
fi

for ip in $MINERS; do
    # Check for AnthillOS/Vnish metadata
    if curl -sS -m 2 "http://$ip/" | grep -q "AnthillOS"; then
        echo -e "\n💎 Found Vnish Miner at $ip"

        # Get Auth Token
        TOKEN_JSON=$(curl -sS -m 5 -X POST -H "Content-Type: application/json" -d "{\"pw\":\"$DEFAULT_PW\"}" "http://$ip/api/v1/unlock")
        TOKEN=$(echo "$TOKEN_JSON" | grep -oP '"token":"<REDACTED_SECRET>"]+')

        if [ -z "$TOKEN" ]; then
            echo "  ⚠️  Failed to unlock (check password)"
            continue
        fi

        # Get Info
        INFO=$(curl -sS -m 5 -H "X-Auth-Token: $TOKEN" "http://$ip/api/v1/info")
        BUILD=$(echo "$INFO" | grep -oP '"build_name":"\K[^"]+')
        MODEL=$(echo "$INFO" | grep -oP '"miner":"\K[^"]+')

        # Get Pool
        POOLS=$(curl -sS -m 5 -H "X-Auth-Token: $TOKEN" "http://$ip/api/v1/summary")
        CURRENT_POOL=$(echo "$POOLS" | grep -oP '"url":"\K[^"]+' | head -1)

        echo "  📦 Model: $MODEL"

        # Verify Build
        if [ "$BUILD" == "megaminer" ]; then
            echo "  ✅ Build: megaminer"
        else
            echo "  ❌ Build: $BUILD (EXPECTED: megaminer)"
        fi

        # Verify Pool
        if [[ "$CURRENT_POOL" == *"$DEFAULT_POOL"* ]]; then
            echo "  ✅ Pool: $CURRENT_POOL"
        else
            echo "  ❌ Pool: $CURRENT_POOL (EXPECTED: $DEFAULT_POOL)"
        fi

        # Get Mining State
        STATE=$(curl -sS -m 5 "http://$ip/api/v1/status" | grep -oP '"miner_state":"\K[^"]+')
        echo "  ⚡ State: $STATE"
    fi
done
