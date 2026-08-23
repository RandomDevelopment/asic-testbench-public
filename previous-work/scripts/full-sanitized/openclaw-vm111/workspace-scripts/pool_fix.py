import httpx
import json
import asyncio

async def update_pools():
    ip = "192.0.2.70"
    base_url = f"http://{ip}/api/v1"
    async with httpx.AsyncClient(timeout=10.0) as client:
        # Unlock
        resp = await client.post(f"{base_url}/unlock", json={"pw": "admin"})
        token = resp.json().get("token")
        headers = {"Authorization": f"Bearer {token}"}

        # Get Current Config
        config_resp = await client.get(f"{base_url}/config", headers=headers)
        print(f"Config GET status: {config_resp.status_code}")
        config = config_resp.json()

        # Update Pools
        config['pools'] = [{"url": "stratum+tcp://pool1.example.invalid:3333", "user": "<REDACTED_SECRET>", "pw": "x"}]
        config['system']['hostname'] = "AntMiner sold by MegaMiner"

        # POST Config
        apply_resp = await client.post(f"{base_url}/config", json=config, headers=headers)
        print(f"Config POST status: {apply_resp.status_code}")

        # Apply
        await client.post(f"{base_url}/config/apply", headers=headers)
        print("Config Apply triggered.")

if __name__ == "__main__":
    asyncio.run(update_pools())
