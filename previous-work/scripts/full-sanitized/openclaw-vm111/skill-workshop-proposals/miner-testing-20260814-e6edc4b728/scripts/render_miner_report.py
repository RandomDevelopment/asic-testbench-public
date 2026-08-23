#!/usr/bin/env python3
"""Render Nick's one-page miner test report from strict JSON params."""

import argparse
import json
import re
import sys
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

VALID_RUNTIME_MODES = {"auto", "show", "hide"}
BANNED_PRINTOUT_LANGUAGE = ("corrected", "correction", "superseded", "revised", "operator disposition")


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
        if isinstance(value, str):
            lowered = value.lower()
            for banned in BANNED_PRINTOUT_LANGUAGE:
                if banned in lowered:
                    raise SystemExit(f"{key} contains prohibited printout-history language: {banned}")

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


def failed_hashboard_lines(p: dict) -> list[str]:
    if str(p["status"]).strip().upper().startswith("PASS"):
        return []
    summary = str(p["boards_summary"])
    bad_section = re.search(r"bad(?:/inactive)?\\s+(.+)$", summary, re.IGNORECASE)
    if not bad_section:
        return []
    bad = sorted({int(value) for value in re.findall(r"\\bHB(\\d+)\\b", bad_section.group(1), re.IGNORECASE)})
    if not bad:
        return []
    bad_labels = ", ".join(f"HB{value}" for value in bad)
    heading = "FAILED HASHBOARD" if len(bad) == 1 else "FAILED HASHBOARDS"
    lines = [f"{heading}: {bad_labels}"]
    expected_match = re.match(r"\\s*\\d+/(\\d+)\\b", summary)
    if expected_match:
        expected = int(expected_match.group(1))
        bad_set = set(bad)
        lines.append("; ".join(f"HB{value} {'BAD' if value in bad_set else 'GOOD'}" for value in range(1, expected + 1)))
    return lines


def render(p: dict) -> str:
    def with_unit(value: str, unit: str) -> str:
        if value == "not available from API":
            return value
        return f"{value} {unit}"

    lines = [
        "MINER TEST REPORT",
        f"Date: {p['date']}",
        f"Unit: {p['unit']}",
        f"IP: {p['ip']}   MAC: {p['mac']}",
        f"Serial: {p['serial_number']}",
        f"Firmware: {p['firmware']}   Control: {p['control']}",
        f"Worker suffix: {p['worker_suffix']}",
    ]

    if should_show_runtime(p):
        lines.append(f"Runtime: {p['runtime_display']}")

    lines.extend([
        "",
        f"Status: {p['status']}",
    ])
    lines.extend(failed_hashboard_lines(p))
    lines.extend([
        f"Hashrate: {p['hashrate_current_ths']} TH/s current / {p['hashrate_target_ths']} TH/s target",
        f"Power: {with_unit(p['power_w'], 'W')}",
        f"Efficiency: {with_unit(p['efficiency_j_th'], 'J/TH')}",
        "",
        f"Boards: {p['boards_summary']}",
        f"Board hash: {p['board_hashes']}",
        f"Temps: {p['temps']}",
        f"Fans: {p['fans_rpm']}",
        "",
        f"Errors: {p['errors']}",
        f"Fault light: {p['fault_light']}",
    ])

    if not str(p["status"]).strip().upper().startswith("PASS"):
        lines.append(f"Result: {p['result']}")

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
