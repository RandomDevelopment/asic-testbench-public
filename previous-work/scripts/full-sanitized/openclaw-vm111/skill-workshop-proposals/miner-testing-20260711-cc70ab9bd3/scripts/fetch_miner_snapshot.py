#!/usr/bin/env python3
"""Fetch a reusable miner snapshot for report generation.

The preferred data source is asic-rs. VNish/Hashcore direct HTTP summary is a
fallback for board/temp fields when asic-rs omits them.
"""

import argparse
import json
import subprocess
import sys
import urllib.error
import urllib.request
from datetime import datetime
from pathlib import Path

VNISH_DEFAULT_PASSWORD = "<REDACTED_SECRET>"


def run_json_command(command):
    try:
        result = subprocess.run(command, check=False, capture_output=True, text=True, timeout=30)
    except Exception as exc:
        return {"ok": False, "error": str(exc), "command": command}
    if result.returncode != 0:
        return {"ok": False, "error": result.stderr.strip() or result.stdout.strip(), "command": command}
    try:
        return {"ok": True, "data": json.loads(result.stdout)}
    except json.JSONDecodeError:
        return {"ok": True, "data_raw": result.stdout}


def fetch_vnish_summary(ip):
    url = f"http://{ip}/api/v1/summary"
    request = urllib.request.Request(url, headers={"Accept": "application/json"})
    try:
        with urllib.request.urlopen(request, timeout=8) as response:
            return {"ok": True, "data": json.loads(response.read().decode("utf-8")), "auth": "<REDACTED_SECRET>"}
    except urllib.error.HTTPError as exc:
        if exc.code not in (401, 403):
            return {"ok": False, "error": f"HTTP {exc.code}: {exc.reason}"}
    except Exception as exc:
        return {"ok": False, "error": str(exc)}

    # Fresh VNish installs commonly use admin/admin-style web auth. This script
    # records only that default auth was attempted, not credentials in reports.
    password_mgr = urllib.request.HTTPPasswordMgrWithDefaultRealm()
    password_mgr.add_password(None, f"http://{ip}/", "root", VNISH_DEFAULT_PASSWORD)
    opener = urllib.request.build_opener(urllib.request.HTTPBasicAuthHandler(password_mgr))
    try:
        with opener.open(request, timeout=8) as response:
            return {"ok": True, "data": json.loads(response.read().decode("utf-8")), "auth": "<REDACTED_SECRET>"}
    except Exception as exc:
        return {"ok": False, "error": str(exc), "auth": "<REDACTED_SECRET>"}


def main():
    parser = argparse.ArgumentParser(description="Fetch miner snapshot for one-page report")
    parser.add_argument("--ip", required=True)
    parser.add_argument("--output")
    args = parser.parse_args()

    snapshot = {
        "ip": args.ip,
        "generated_at": datetime.now().astimezone().isoformat(timespec="seconds"),
        "sources": {
            "asic_rs": {},
            "firmware": {},
        },
    }

    # Placeholder command hook for local environments that expose asic-rs CLI JSON.
    # Native MCP calls remain preferred inside OpenClaw turns.
    snapshot["sources"]["asic_rs"]["note"] = "Use OpenClaw asic-rs MCP first in-agent; CLI hook intentionally conservative."
    snapshot["sources"]["firmware"]["vnish_summary"] = fetch_vnish_summary(args.ip)

    text = json.dumps(snapshot, indent=2, sort_keys=True) + "\n"
    if args.output:
        Path(args.output).write_text(text, encoding="utf-8")
    else:
        sys.stdout.write(text)


if __name__ == "__main__":
    main()
