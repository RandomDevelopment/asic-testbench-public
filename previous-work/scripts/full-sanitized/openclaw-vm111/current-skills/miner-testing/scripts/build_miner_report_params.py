#!/usr/bin/env python3
"""Build strict miner report params from a reusable miner snapshot."""

import argparse
import json
from datetime import datetime
from pathlib import Path

REQUIRED_KEYS = [
    "date",
    "unit",
    "ip",
    "mac",
    "serial_number",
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
    "boards_summary",
    "board_hashes",
    "temps",
    "fans_rpm",
    "errors",
    "fault_light",
    "result",
]


def fmt_ths(value_ghs):
    return f"{float(value_ghs) / 1000:.2f}"


def runtime_display(seconds):
    minutes = int(round(float(seconds) / 60))
    if minutes < 60:
        return minutes, f"{minutes} min"
    return minutes, f"{minutes // 60} hr {minutes % 60} min"


def summarize_vnish(summary):
    miner = summary.get("miner", {})
    chains = miner.get("chains") or []
    status = miner.get("miner_status", {}).get("miner_state", "unknown")
    minutes, runtime = runtime_display(miner.get("miner_status", {}).get("miner_state_time", 0))

    mining_chains = sum(1 for chain in chains if chain.get("status", {}).get("state") == "mining")
    total_chains = len(chains) or "unknown"
    red = sum(int((chain.get("chip_statuses") or {}).get("red") or 0) for chain in chains)
    total_chips = sum(sum(int(v or 0) for v in (chain.get("chip_statuses") or {}).values()) for chain in chains)
    non_red = total_chips - red if total_chips else "unknown"

    if chains and total_chips:
        boards_summary = f"{mining_chains}/{total_chains} mining, chip map {non_red}/{total_chips} non-red"
    elif chains:
        boards_summary = f"{mining_chains}/{total_chains} mining"
    else:
        boards_summary = "not available from API"

    if chains:
        board_hashes = ", ".join(
            f"B{chain.get('id')} {float(chain.get('hashrate_rt') or 0) / 1000:.2f}"
            for chain in chains
        ) + " TH/s"
    else:
        board_hashes = "not available from API"

    pcb = miner.get("pcb_temp") or {}
    chip = miner.get("chip_temp") or {}
    if pcb and chip:
        temps = f"PCB {pcb.get('min')}-{pcb.get('max')} C, chip {chip.get('min')}-{chip.get('max')} C"
    else:
        temps = "not available from API"

    fans = (((miner.get("cooling") or {}).get("fans")) or [])
    fans_rpm = " / ".join(str(int(fan.get("rpm") or 0)) for fan in fans) + " RPM" if fans else "not available from API"

    errors = "none reported"
    if red:
        errors = f"none reported; {red} red chip marker"

    return {
        "date": datetime.now().astimezone().strftime("%Y-%m-%d %H:%M %Z"),
        "unit": miner.get("miner_type", "unknown").replace(" (Vnish 1.3.3)", ""),
        "ip": "unknown",
        "mac": "unknown",
        "serial_number": "not available from API",
        "firmware": "VNish 1.3.3",
        "control": "unknown",
        "worker_suffix": "<REDACTED_SECRET>",
        "runtime_minutes": minutes,
        "runtime_display": runtime,
        "runtime_mode": "auto",
        "status": "TESTING - auto-tuning" if status == "auto-tuning" else "PASS - functional",
        "hashrate_current_ths": f"{float(miner.get('average_hashrate') or 0):.2f}",
        "hashrate_target_ths": fmt_ths(miner.get("hr_stock") or 0),
        "power_w": str(int(miner.get("power_consumption") or 0)),
        "efficiency_j_th": f"{float(miner.get('power_efficiency') or 0):.2f}",
        "boards_summary": boards_summary,
        "board_hashes": board_hashes,
        "temps": temps,
        "fans_rpm": fans_rpm,
        "errors": errors,
        "fault_light": "unknown",
        "result": "mining; continue burn-in",
    }


def main():
    parser = argparse.ArgumentParser(description="Build strict miner report params")
    parser.add_argument("--snapshot", required=True)
    parser.add_argument("--output", required=True)
    parser.add_argument("--set", action="append", default=[], help="Override key=value")
    args = parser.parse_args()

    snapshot = json.loads(Path(args.snapshot).read_text(encoding="utf-8"))
    vnish = snapshot.get("sources", {}).get("firmware", {}).get("vnish_summary", {})
    if not vnish.get("ok"):
        raise SystemExit("snapshot does not contain a successful vnish_summary fallback")

    params = summarize_vnish(vnish["data"])
    params["ip"] = snapshot.get("ip", params["ip"])
    asic_source = snapshot.get("sources", {}).get("asic_rs", {})
    miner_data = asic_source.get("miner_data", {}) if isinstance(asic_source, dict) else {}
    serial_number = (
        snapshot.get("serial_number")
        or (asic_source.get("serial_number") if isinstance(asic_source, dict) else None)
        or (miner_data.get("serial_number") if isinstance(miner_data, dict) else None)
    )
    if serial_number:
        params["serial_number"] = str(serial_number)

    for override in args.set:
        if "=" not in override:
            raise SystemExit("--set overrides must be key=value")
        key, value = override.split("=", 1)
        if key not in REQUIRED_KEYS:
            raise SystemExit(f"unknown report param override: {key}")
        params[key] = value

    missing = [key for key in REQUIRED_KEYS if key not in params]
    if missing:
        raise SystemExit("missing report params: " + ", ".join(missing))
    extra = sorted(set(params) - set(REQUIRED_KEYS))
    if extra:
        raise SystemExit("extra report params: " + ", ".join(extra))

    Path(args.output).write_text(json.dumps(params, indent=2, sort_keys=True) + "\n", encoding="utf-8")


if __name__ == "__main__":
    main()
