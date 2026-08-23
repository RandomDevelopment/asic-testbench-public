import asyncio
import pyasic
import json
import sys
import httpx
import os

async def provision_miner(ip):
    print(f"Provisioning miner at {ip}...", file=sys.stderr)
    try:
        miner = await pyasic.get_miner(ip)
        if not miner:
            print(f"No miner found at {ip}", file=sys.stderr)
            return False

        base_url = f"http://{ip}/api/v1"

        async with httpx.AsyncClient(timeout=10.0) as client:
            # Unlock
            await client.post(f"{base_url}/unlock", json={"pw": "admin"})

            # Pools
            print("Setting pools...", file=sys.stderr)
            pool_data = {"pools": [{"url": "pool.example.invalid:3333", "user": "<REDACTED_SECRET>", "pw": "x"}]}
            await client.post(f"{base_url}/config", json=pool_data)

            # Hostname
            print("Setting hostname...", file=sys.stderr)
            await client.post(f"{base_url}/config", json={"hostname": "AntMiner sold by MegaMiner"})

            # Tuning reset
            print("Resetting tuning...", file=sys.stderr)
            await client.post(f"{base_url}/tuning/reset")

            # Profile 200t
            print("Setting tune profile to 200t...", file=sys.stderr)
            await client.post(f"{base_url}/tuning/profile", json={"profile": "200t"})

            # Config Apply
            await client.post(f"{base_url}/config/apply")

        return {
            "ip": ip,
            "success": True,
            "model": str(await miner.get_model()),
            "status": "Provisioned pools, hostname, and tune profile."
        }

    except Exception as e:
        print(f"Error provisioning {ip}: {e}", file=sys.stderr)
        return False

async def main():
    # Only provisioning .34 as .32 is offline
    result = await provision_miner("192.0.2.70")
    if result:
        print(json.dumps(result, indent=2))
    else:
        sys.exit(1)

if __name__ == "__main__":
    asyncio.run(main())
