#!/usr/bin/env python3
"""Run Nick's full 30-minute S21 test for 192.0.2.242."""

from __future__ import annotations

import asyncio
import fcntl
import json
import re
import sqlite3
import subprocess
import sys
import time
import urllib.request
from datetime import datetime
from pathlib import Path

import pyasic


IP = "192.0.2.242"
EXPECTED_MAC = "<REDACTED_IDENTITY>"
MAC_KEY = "<REDACTED_IDENTITY>"
UNIT = "Antminer S21 195T"
TARGET_THS = 194.86
MIN_THS = TARGET_THS * 0.90
TEST_SECONDS = 1800
POLL_SECONDS = 300
PRINTER = "TEST_PRINTER"
REPORT_ROOT = Path("/home/user/.openclaw/workspace/state/miner-reports")
REPORT_DIR = REPORT_ROOT / MAC_KEY
REPORT_DB = REPORT_ROOT / "miner_reports.sqlite3"
RENDER_SCRIPT = Path("/home/user/.openclaw/workspace/skills/miner-testing/scripts/render_miner_report.py")
LOCK_PATH = Path("/home/user/.openclaw/workspace/state/miner-watch/192.0.2.242-full30.lock")


def now() -> datetime:
    return datetime.now().astimezone()


def rate(value: object) -> float:
    if isinstance(value, dict):
        return float(value.get("rate") or value.get("value") or 0)
    return float(value or 0)


async def pyasic_poll() -> dict:
    last_error = "unknown"
    for attempt in range(1, 4):
        try:
            miner = await pyasic.get_miner(IP)
            if miner is None:
                raise RuntimeError(f"pyasic could not identify miner at {IP}")
            data = await miner.get_data(exclude=["config"])
            return data.model_dump(mode="json")
        except Exception as exc:
            last_error = f"{type(exc).__name__}: {exc}"
            if attempt < 3:
                await asyncio.sleep(5)
    raise RuntimeError(last_error)


def fetch_vnish_summary() -> dict:
    request = urllib.request.Request(
        f"http://{IP}/api/v1/summary", headers={"Accept": "application/json"}
    )
    with urllib.request.urlopen(request, timeout=12) as response:
        return json.loads(response.read().decode("utf-8")).get("miner", {})


def poll_summary() -> dict:
    data = asyncio.run(pyasic_poll())
    try:
        vnish = fetch_vnish_summary()
    except Exception as exc:
        vnish = {"fallback_error": f"{type(exc).__name__}: {exc}"}

    boards = data.get("hashboards") or []
    fans = data.get("fans") or []
    pools = data.get("pools") or []
    hashrate = rate(data.get("hashrate"))
    board_hashes = [rate((board or {}).get("hashrate")) for board in boards]
    active_boards = sum(1 for value in board_hashes if value > 1.0)
    accepted = sum(int((pool or {}).get("accepted") or 0) for pool in pools)
    rejected = sum(int((pool or {}).get("rejected") or 0) for pool in pools)
    fan_rpm = [int((fan or {}).get("speed") or 0) for fan in fans]

    chain_details = []
    for chain in vnish.get("chains") or []:
        statuses = chain.get("chip_statuses") or {}
        chain_details.append(
            {
                "id": chain.get("id"),
                "state": (chain.get("status") or {}).get("state"),
                "hashrate_ths": float(chain.get("hashrate_rt") or 0) / 1000.0,
                "working": int(statuses.get("green") or statuses.get("grey") or 0),
                "dead": int(statuses.get("red") or 0),
                "marginal": int(statuses.get("orange") or 0) + int(statuses.get("yellow") or 0),
                "total": sum(int(v or 0) for v in statuses.values()),
            }
        )

    messages = []
    for err in data.get("errors") or []:
        messages.append(str(err.get("message") if isinstance(err, dict) else err))
    miner_state = (vnish.get("miner_status") or {}).get("miner_state")
    if miner_state and str(miner_state).lower() not in {"mining", "auto-tuning"}:
        messages.append(str(miner_state))

    return {
        "captured_at": now().isoformat(timespec="seconds"),
        "ip": IP,
        "mac": data.get("mac"),
        "fw_version": data.get("fw_ver") or "1.2.7",
        "is_mining": bool(data.get("is_mining")),
        "hashrate_ths": hashrate,
        "target_ths": TARGET_THS,
        "minimum_ths": MIN_THS,
        "wattage": data.get("wattage"),
        "efficiency": data.get("efficiency_fract") or data.get("efficiency"),
        "boards_active": active_boards,
        "boards_expected": int(data.get("expected_hashboards") or 3),
        "board_hashes": board_hashes,
        "fan_rpm": fan_rpm,
        "accepted": accepted,
        "rejected": rejected,
        "messages": messages,
        "chain_details": chain_details,
        "vnish": vnish,
    }


def render_params(snapshot: dict, status: str, result: str, errors: str, runtime_minutes: int) -> dict:
    chains = snapshot.get("chain_details") or []
    if chains:
        working = sum(int(c["working"]) for c in chains)
        total = sum(int(c["total"]) for c in chains) or 324
        dead = sum(int(c["dead"]) for c in chains)
        marginal = sum(int(c["marginal"]) for c in chains)
        boards = (
            f"{snapshot['boards_active']}/{snapshot['boards_expected']} mining, "
            f"chip map {working}/{total} working"
        )
        if dead or marginal:
            boards += f", {dead} dead-chip indicators, {marginal} marginal indicators"
        board_hashes = ", ".join(
            f"B{int(c['id'])} {float(c['hashrate_ths']):.2f}" for c in chains
        ) + " TH/s"
    else:
        boards = f"{snapshot['boards_active']}/{snapshot['boards_expected']} mining"
        board_hashes = ", ".join(
            f"B{i + 1} {float(v):.2f}" for i, v in enumerate(snapshot["board_hashes"])
        ) + " TH/s"

    vnish = snapshot.get("vnish") or {}
    pcb = vnish.get("pcb_temp") or {}
    chip = vnish.get("chip_temp") or {}
    temps = (
        f"PCB {pcb.get('min')}-{pcb.get('max')} C, chip {chip.get('min')}-{chip.get('max')} C"
        if pcb and chip
        else "not available from API"
    )
    fans = (
        " / ".join(str(int(v)) for v in snapshot["fan_rpm"]) + " RPM"
        if snapshot["fan_rpm"]
        else "not available from API"
    )
    power = (
        str(int(snapshot["wattage"]))
        if snapshot.get("wattage") is not None and float(snapshot["wattage"]) > 0
        else "not available from API"
    )
    efficiency = (
        f"{float(snapshot['efficiency']):.2f}"
        if snapshot.get("efficiency") is not None and float(snapshot["efficiency"]) > 0
        else "not available from API"
    )
    return {
        "date": now().strftime("%Y-%m-%d %H:%M %Z"),
        "unit": UNIT,
        "ip": IP,
        "mac": EXPECTED_MAC,
        "firmware": f"MegaMiner VNish {snapshot['fw_version']}",
        "control": "AMLogic",
        "worker_suffix": MAC_KEY,
        "runtime_minutes": runtime_minutes,
        "runtime_display": f"{runtime_minutes} min",
        "runtime_mode": "show",
        "status": status,
        "hashrate_current_ths": f"{float(snapshot['hashrate_ths']):.2f}",
        "hashrate_target_ths": f"{TARGET_THS:.2f}",
        "power_w": power,
        "efficiency_j_th": efficiency,
        "boards_summary": boards,
        "board_hashes": board_hashes,
        "temps": temps,
        "fans_rpm": fans,
        "errors": errors,
        "fault_light": "not available from API",
        "result": result,
    }


def verdict(snapshot: dict) -> tuple[str, str, str]:
    if snapshot["mac"] and str(snapshot["mac"]).upper() != EXPECTED_MAC:
        return "FAIL - wrong miner identity", "wrong miner identity", f"MAC mismatch: {snapshot['mac']}"
    if not snapshot["is_mining"]:
        return "FAIL - stopped before 30 min test completed", "stopped before 30 min test completed", "miner stopped before completing the burn-in"
    if snapshot["boards_active"] < snapshot["boards_expected"]:
        return "FAIL - hashboard inactive after 30 min test", "hashboard inactive after 30 min test", f"{snapshot['boards_active']}/{snapshot['boards_expected']} boards active"
    if float(snapshot["hashrate_ths"]) < MIN_THS:
        return "FAIL - below 90% hashrate after 30 min test", "below 90% hashrate after 30 min test", f"below {MIN_THS:.2f} TH/s minimum"
    return "PASS - 30 min test passed", "30 min test passed", "none reported"


def save_render_print_index(snapshot: dict, status: str, result: str, errors: str, runtime_minutes: int) -> dict:
    REPORT_DIR.mkdir(parents=True, exist_ok=True)
    stamp = now().strftime("%Y%m%d-%H%M")
    slug = "s21-195t-30m-pass" if status.startswith("PASS") else "s21-chain2-30m-lowhash-failed"
    snapshot_path = REPORT_DIR / f"{stamp}-{slug}-snapshot.json"
    params_path = REPORT_DIR / f"{stamp}-{slug}-params.json"
    report_path = REPORT_DIR / f"{stamp}-{slug}-report.txt"
    snapshot_path.write_text(json.dumps(snapshot, indent=2, sort_keys=True) + "\n", encoding="utf-8")
    params = render_params(snapshot, status, result, errors, runtime_minutes)
    params_path.write_text(json.dumps(params, indent=2, sort_keys=True) + "\n", encoding="utf-8")

    rendered = subprocess.run(
        [sys.executable, str(RENDER_SCRIPT), "--input", str(params_path)],
        check=False,
        capture_output=True,
        text=True,
        timeout=30,
    )
    if rendered.returncode != 0:
        raise RuntimeError(rendered.stderr.strip() or rendered.stdout.strip() or "report render failed")
    report_path.write_text(rendered.stdout, encoding="utf-8")

    lp = subprocess.run(
        ["lp", "-d", PRINTER, str(report_path)],
        check=False,
        capture_output=True,
        text=True,
        timeout=30,
    )
    if lp.returncode != 0:
        raise RuntimeError(lp.stderr.strip() or lp.stdout.strip() or "lp failed")
    match = re.search(r"request id is (\\S+)", lp.stdout)
    print_job = match.group(1) if match else lp.stdout.strip()
    time.sleep(5)
    completed = subprocess.run(
        ["lpstat", "-W", "completed", "-o", PRINTER],
        check=False,
        capture_output=True,
        text=True,
        timeout=10,
    )
    active = subprocess.run(
        ["lpstat", "-o", PRINTER],
        check=False,
        capture_output=True,
        text=True,
        timeout=10,
    )
    print_verified = print_job in completed.stdout or print_job in active.stdout

    with sqlite3.connect(REPORT_DB) as db:
        cur = db.execute(
            """INSERT INTO miner_reports (
                created_at, mac, mac_key, ip, model, firmware, worker_suffix,
                report_path, printer, print_job_id, status_summary, hashrate_ths,
                accepted, rejected, temps_c, fans_rpm, notes
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)""",
            (
                now().isoformat(timespec="seconds"),
                EXPECTED_MAC,
                MAC_KEY,
                IP,
                UNIT,
                params["firmware"],
                MAC_KEY,
                str(report_path),
                PRINTER,
                print_job,
                params["status"],
                float(params["hashrate_current_ths"]),
                int(snapshot.get("accepted") or 0),
                int(snapshot.get("rejected") or 0),
                params["temps"],
                params["fans_rpm"],
                rendered.stdout,
            ),
        )
        row_id = cur.lastrowid
        db.commit()
        row = db.execute(
            "SELECT id, mac_key, report_path, status_summary, hashrate_ths, print_job_id FROM miner_reports WHERE id=?",
            (row_id,),
        ).fetchone()

    return {
        "report_path": str(report_path),
        "snapshot_path": str(snapshot_path),
        "params_path": str(params_path),
        "print_job_id": print_job,
        "print_verified": print_verified,
        "sqlite_row": list(row) if row else None,
    }


def main() -> int:
    LOCK_PATH.parent.mkdir(parents=True, exist_ok=True)
    with LOCK_PATH.open("w", encoding="utf-8") as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise SystemExit("watcher already running for 192.0.2.242")

        start = time.monotonic()
        start_wall = now().isoformat(timespec="seconds")
        polls = []
        final_snapshot = None
        print(json.dumps({"event": "start", "ip": IP, "target": TARGET_THS, "minimum": MIN_THS, "start": start_wall}), flush=True)

        while True:
            elapsed = int(time.monotonic() - start)
            snap = poll_summary()
            snap["test_elapsed_seconds"] = elapsed
            polls.append(snap)
            print(
                json.dumps(
                    {
                        "event": "poll",
                        "elapsed_seconds": elapsed,
                        "hashrate_ths": round(float(snap["hashrate_ths"]), 2),
                        "wattage": snap["wattage"],
                        "is_mining": snap["is_mining"],
                        "boards": f"{snap['boards_active']}/{snap['boards_expected']}",
                        "accepted": snap["accepted"],
                    }
                ),
                flush=True,
            )
            final_snapshot = snap
            if not snap["is_mining"] or elapsed >= TEST_SECONDS:
                break
            time.sleep(max(1, min(POLL_SECONDS, TEST_SECONDS - elapsed)))

        assert final_snapshot is not None
        final_snapshot["test_started_at"] = start_wall
        final_snapshot["polls"] = [
            {
                "captured_at": p["captured_at"],
                "elapsed_seconds": p["test_elapsed_seconds"],
                "hashrate_ths": p["hashrate_ths"],
                "wattage": p["wattage"],
                "is_mining": p["is_mining"],
                "boards_active": p["boards_active"],
                "accepted": p["accepted"],
            }
            for p in polls
        ]
        status, result, errors = verdict(final_snapshot)
        runtime_minutes = max(1, round(final_snapshot["test_elapsed_seconds"] / 60))
        report = save_render_print_index(final_snapshot, status, result, errors, runtime_minutes)
        print(
            json.dumps(
                {
                    "event": "done",
                    "status": status,
                    "result": result,
                    "hashrate_ths": final_snapshot["hashrate_ths"],
                    "minimum_ths": MIN_THS,
                    "report": report,
                },
                indent=2,
            ),
            flush=True,
        )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
