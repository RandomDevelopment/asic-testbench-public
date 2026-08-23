import asyncio
import pyasic
import json
import sys

async def check_miner(ip):
    print(f"Checking miner at {ip}...", file=sys.stderr)
    try:
        miner = await pyasic.get_miner(ip)
        if not miner:
            print(f"No miner found at {ip}", file=sys.stderr)
            return None

        # Get data
        # pyasic models have __dict__ or properties, but we can use their getters
        model = str(await miner.get_model())
        hostname = await miner.get_hostname()
        mac = await miner.get_mac()
        hashrate = await miner.get_hashrate()

        # hashrate object to float/string
        hr_val = float(hashrate) if hashrate is not None else 0.0

        data = {
            "ip": str(miner.ip),
            "model": model,
            "hostname": hostname,
            "mac": mac,
            "hashrate_th": hr_val,
        }
        return data
    except Exception as e:
        print(f"Error checking {ip}: {e}", file=sys.stderr)
        return None

async def main():
    ips = ["192.0.2.70", "192.0.2.12"]
    tasks = [check_miner(ip) for ip in ips]
    results = await asyncio.gather(*tasks)

    valid_results = [r for r in results if r]
    print(json.dumps(valid_results, indent=2))

if __name__ == "__main__":
    asyncio.run(main())
