#!/usr/bin/env python3
"""Render Nick's one-page miner test report from strict JSON params."""

import argparse
import json
import sys
from pathlib import Path

REQUIRED_KEYS = [
    "date",
    "unit",
    "ip",
    "mac",
    "firmware",
    "control",
    "worker_suffix",
    "runtime_minutes",
    "runtime_display",
    "runtime_mode",
    "status",
    "hashrate_current_ths",
    "hashrate_target_ths",
    "power_w",
    "efficiency_j_th",
    "primary_pool",
    "primary_pool_accepted",
    "primary_pool_rejected",
    "backup_pools",
    "boards_active",
    "boards_total",
    "chips_active",
    "chips_total",
    "board_hashes",
    "temps",
    "fans_rpm",
    "errors",
    "fault_light",
    "result",
]

VALID_RUNTIME_MODES = {"auto", "show", "hide"}


def load_params(path: Path) -> dict:
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
    except Exception as exc:
        raise SystemExit(f"failed to read JSON params: {exc}")

    if not isinstance(data, dict):
        raise SystemExit("params must be a JSON object")

    keys = set(data.keys())
    required = set(REQUIRED_KEYS)
    missing = [key for key in REQUIRED_KEYS if key not in data]
    extra = sorted(keys - required)

    if missing:
        raise SystemExit("missing required keys: " + ", ".join(missing))
    if extra:
        raise SystemExit("unexpected keys: " + ", ".join(extra))

    for key in REQUIRED_KEYS:
        value = data[key]
        if value is None:
            raise SystemExit(f"{key} must not be null; use N/A or unknown")
        if isinstance(value, str) and value.strip() == "":
            raise SystemExit(f"{key} must not be blank; use N/A or unknown")

    try:
        runtime_minutes = float(data["runtime_minutes"])
    except (TypeError, ValueError):
        raise SystemExit("runtime_minutes must be numeric")
    if runtime_minutes < 0:
        raise SystemExit("runtime_minutes must be >= 0")

    runtime_mode = str(data["runtime_mode"]).strip().lower()
    if runtime_mode not in VALID_RUNTIME_MODES:
        raise SystemExit("runtime_mode must be auto, show, or hide")
    data["runtime_mode"] = runtime_mode
    data["runtime_minutes"] = runtime_minutes

    return data


def should_show_runtime(p: dict) -> bool:
    if p["runtime_mode"] == "show":
        return True
    if p["runtime_mode"] == "hide":
        return False
    return p["runtime_minutes"] >= 10


def render(p: dict) -> str:
    lines = [
        "MINER TEST REPORT",
        f"Date: {p['date']}",
        f"Unit: {p['unit']}",
        f"IP: {p['ip']}   MAC: {p['mac']}",
        f"Firmware: {p['firmware']}   Control: {p['control']}",
        f"Worker suffix: {p['worker_suffix']}",
    ]

    if should_show_runtime(p):
        lines.append(f"Runtime: {p['runtime_display']}")

    lines.extend([
        "",
        f"Status: {p['status']}",
        f"Hashrate: {p['hashrate_current_ths']} TH/s current / {p['hashrate_target_ths']} TH/s target",
        f"Power: {p['power_w']} W",
        f"Efficiency: {p['efficiency_j_th']} J/TH",
        f"Shares: {p['primary_pool']} {p['primary_pool_accepted']} accepted / {p['primary_pool_rejected']} rejected",
        f"Backup pools: {p['backup_pools']}",
        "",
        f"Boards: {p['boards_active']}/{p['boards_total']} active, chips {p['chips_active']}/{p['chips_total']}",
        f"Board hash: {p['board_hashes']}",
        f"Temps: {p['temps']}",
        f"Fans: {p['fans_rpm']}",
        "",
        f"Errors: {p['errors']}",
        f"Fault light: {p['fault_light']}",
        f"Result: {p['result']}",
    ])

    return "\n".join(lines) + "\n"


def main() -> int:
    parser = argparse.ArgumentParser(description="Render a strict one-page miner test report")
    parser.add_argument("--input", required=True, help="Path to strict JSON params")
    args = parser.parse_args()

    params = load_params(Path(args.input))
    sys.stdout.write(render(params))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
