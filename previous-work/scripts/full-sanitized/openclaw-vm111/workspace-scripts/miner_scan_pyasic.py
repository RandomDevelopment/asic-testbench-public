import asyncio
import pyasic
import json
import sys

async def scan_miners():
    # Scan the local network for miners
    # Defaulting to 192.0.2.134/24 as seen in previous logs
    ip_range = "192.0.2.134/24"
    print(f"Scanning {ip_range} for miners...", file=sys.stderr)

    try:
        network = pyasic.MinerNetwork(ip_range)
        miners = await network.scan()

        results = []
        for miner in miners:
            data = {
                "ip": str(miner.ip),
                "model": await miner.get_model(),
                "hostname": await miner.get_hostname(),
                "mac": await miner.get_mac(),
            }
            results.append(data)

        print(json.dumps(results, indent=2))
    except Exception as e:
        print(f"Error during scan: {e}", file=sys.stderr)
        sys.exit(1)

if __name__ == "__main__":
    asyncio.run(scan_miners())
