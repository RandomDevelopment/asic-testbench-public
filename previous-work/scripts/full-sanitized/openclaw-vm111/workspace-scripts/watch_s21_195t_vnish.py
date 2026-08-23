#!/usr/bin/env python3
"""Deterministic five-minute watch for Nick's S21 195T VNish test."""

from __future__ import annotations

import fcntl
import json
import os
import re
import sqlite3
import subprocess
import sys
import time
import urllib.request
from datetime import datetime
from pathlib import Path


IP = "192.0.2.99"
EXPECTED_MAC = "<REDACTED_IDENTITY>"
EXPECTED_POOL_URLS = [
    "pool.example.invalid:3333",
    "pool.example.invalid:3333",
    "pool.example.invalid:3333",
]
MIN_HASHRATE_THS = 192.0
REQUIRED_RUNTIME_SECONDS = 1800
STATE_PATH = Path("/home/user/.openclaw/workspace/state/miner-watch/02000000ee59.json")
LOCK_PATH = STATE_PATH.with_suffix(".lock")
TELEGRAM_CHAT = "202-555-0100"
SOURCE_MESSAGE_ID = "39650"
MAC_KEY = "<REDACTED_IDENTITY>"
REPORT_ROOT = Path("/home/user/.openclaw/workspace/state/miner-reports")
REPORT_DIR = REPORT_ROOT / MAC_KEY
REPORT_DB = REPORT_ROOT / "miner_reports.sqlite3"
RENDER_SCRIPT = Path(
    "/home/user/.openclaw/workspace/skills/miner-testing/scripts/render_miner_report.py"
)
PRINTER = "TEST_PRINTER"
VNISH_PASSWORD = "<REDACTED_SECRET>"


def now_iso() -> str:
    return datetime.now().astimezone().isoformat(timespec="seconds")


def fetch_json(path: str) -> dict:
    request = urllib.request.Request(
        f"http://{IP}/api/v1/{path}", headers={"Accept": "application/json"}
    )
    with urllib.request.urlopen(request, timeout=12) as response:
        return json.loads(response.read().decode("utf-8"))


def load_state() -> dict:
    return json.loads(STATE_PATH.read_text(encoding="utf-8"))


def save_state(state: dict) -> None:
    temp_path = STATE_PATH.with_suffix(".tmp")
    temp_path.write_text(json.dumps(state, indent=2, sort_keys=False) + "\n", encoding="utf-8")
    os.replace(temp_path, STATE_PATH)


def send_telegram(text: str) -> bool:
    result = subprocess.run(
        [
            "openclaw",
            "message",
            "send",
            "--channel",
            "telegram",
            "--target",
            TELEGRAM_CHAT,
            "--reply-to",
            SOURCE_MESSAGE_ID,
            "--message",
            text,
            "--json",
        ],
        check=False,
        capture_output=True,
        text=True,
        timeout=30,
    )
    return result.returncode == 0


def post_json(path: str, payload: dict | None = None, token: str | None = None) -> dict:
    body = None if payload is None else json.dumps(payload).encode("utf-8")
    headers = {"Accept": "application/json"}
    if body is not None:
        headers["Content-Type"] = "application/json"
    if token:
        headers["Authorization"] = f"Bearer {token}"
    request = urllib.request.Request(
        f"http://{IP}/api/v1/{path}", data=body, headers=headers, method="POST"
    )
    with urllib.request.urlopen(request, timeout=12) as response:
        raw = response.read().decode("utf-8").strip()
        return json.loads(raw) if raw else {}


def build_report_params(
    info: dict, summary: dict, *, hashrate_ths: float, elapsed: int
) -> dict:
    chains = summary.get("chains") or []
    mining_chains = sum(
        1 for chain in chains if str((chain.get("status") or {}).get("state")) == "mining"
    )
    red_chips = sum(
        int((chain.get("chip_statuses") or {}).get("red") or 0) for chain in chains
    )
    total_chips = sum(
        sum(int(value or 0) for value in (chain.get("chip_statuses") or {}).values())
        for chain in chains
    )
    non_red = total_chips - red_chips
    boards_summary = (
        f"{mining_chains}/{len(chains)} mining, chip map {non_red}/{total_chips} non-red"
        if chains and total_chips
        else "not available from API"
    )
    board_hashes = (
        ", ".join(
            f"B{chain.get('id')} {float(chain.get('hashrate_rt') or 0) / 1000:.2f}"
            for chain in chains
        )
        + " TH/s"
        if chains
        else "not available from API"
    )
    pcb = summary.get("pcb_temp") or {}
    chip = summary.get("chip_temp") or {}
    temps = (
        f"PCB {pcb.get('min')}-{pcb.get('max')} C, chip {chip.get('min')}-{chip.get('max')} C"
        if pcb and chip
        else "not available from API"
    )
    fans = ((summary.get("cooling") or {}).get("fans") or [])
    fans_rpm = (
        " / ".join(str(int(fan.get("rpm") or 0)) for fan in fans) + " RPM"
        if fans
        else "not available from API"
    )
    power = summary.get("power_consumption")
    efficiency = summary.get("power_efficiency")
    runtime_minutes = max(30, int(elapsed // 60))
    firmware_version = str(info.get("fw_version") or "1.2.7")
    platform = str(info.get("platform") or "").lower()

    return {
        "date": datetime.now().astimezone().strftime("%Y-%m-%d %H:%M %Z"),
        "unit": "Antminer S21 195T",
        "ip": IP,
        "mac": EXPECTED_MAC,
        "firmware": f"MegaMiner VNish {firmware_version}",
        "control": "AMLogic" if platform == "aml" else (platform or "unknown"),
        "worker_suffix": MAC_KEY,
        "runtime_minutes": runtime_minutes,
        "runtime_display": f"{runtime_minutes} min",
        "runtime_mode": "show",
        "status": "PASS - functional",
        "hashrate_current_ths": f"{hashrate_ths:.2f}",
        "hashrate_target_ths": "195.00",
        "power_w": str(int(power)) if power and float(power) > 0 else "not available from API",
        "efficiency_j_th": (
            f"{float(efficiency):.2f}"
            if efficiency is not None and float(efficiency) > 0
            else "not available from API"
        ),
        "boards_summary": boards_summary,
        "board_hashes": board_hashes,
        "temps": temps,
        "fans_rpm": fans_rpm,
        "errors": "none reported",
        "fault_light": "not available from API",
        "result": "30 min test passed",
    }


def render_and_save_report(
    state: dict, info: dict, summary: dict, *, hashrate_ths: float, elapsed: int
) -> tuple[Path, Path, Path]:
    stamp = datetime.now().astimezone().strftime("%Y%m%d-%H%M%S")
    run_dir = REPORT_DIR / "runs" / stamp
    run_dir.mkdir(parents=True, exist_ok=True)
    REPORT_DIR.mkdir(parents=True, exist_ok=True)
    snapshot_path = run_dir / "qualifying-pre-pause-snapshot.json"
    params_path = run_dir / "final-report-params.json"
    report_path = REPORT_DIR / f"{stamp}-s21-195t-pass-report.txt"

    snapshot = {
        "captured_at": now_iso(),
        "ip": IP,
        "mac": EXPECTED_MAC,
        "info": info,
        "summary": summary,
        "good_elapsed_seconds": elapsed,
        "minimum_hashrate_ths": MIN_HASHRATE_THS,
    }
    snapshot_path.write_text(
        json.dumps(snapshot, indent=2, sort_keys=True) + "\n", encoding="utf-8"
    )
    params = build_report_params(
        info, summary, hashrate_ths=hashrate_ths, elapsed=elapsed
    )
    params_path.write_text(
        json.dumps(params, indent=2, sort_keys=True) + "\n", encoding="utf-8"
    )
    result = subprocess.run(
        [sys.executable, str(RENDER_SCRIPT), "--input", str(params_path)],
        check=False,
        capture_output=True,
        text=True,
        timeout=30,
    )
    if result.returncode != 0:
        raise RuntimeError(result.stderr.strip() or result.stdout.strip() or "report render failed")
    report_path.write_text(result.stdout, encoding="utf-8")
    return report_path, snapshot_path, params_path


def print_report(report_path: Path) -> tuple[str, bool]:
    result = subprocess.run(
        ["lp", "-d", PRINTER, str(report_path)],
        check=False,
        capture_output=True,
        text=True,
        timeout=30,
    )
    if result.returncode != 0:
        raise RuntimeError(result.stderr.strip() or result.stdout.strip() or "lp failed")
    match = re.search(r"request id is (\S+)", result.stdout)
    if not match:
        raise RuntimeError(f"could not parse CUPS job id: {result.stdout.strip()}")
    job_id = match.group(1)

    verified = False
    for _ in range(12):
        active = subprocess.run(
            ["lpstat", "-o", PRINTER],
            check=False,
            capture_output=True,
            text=True,
            timeout=10,
        )
        completed = subprocess.run(
            ["lpstat", "-W", "completed", "-o", PRINTER],
            check=False,
            capture_output=True,
            text=True,
            timeout=10,
        )
        if job_id in active.stdout or job_id in completed.stdout:
            verified = True
            break
        time.sleep(2)
    return job_id, verified


def verify_print_job(job_id: str) -> bool:
    for args in (
        ["lpstat", "-o", PRINTER],
        ["lpstat", "-W", "completed", "-o", PRINTER],
    ):
        result = subprocess.run(
            args,
            check=False,
            capture_output=True,
            text=True,
            timeout=10,
        )
        if job_id in result.stdout:
            return True
    return False


def insert_report_row(
    report_path: Path, report_text: str, params: dict, *, print_job_id: str | None
) -> tuple:
    values = (
        datetime.now().astimezone().isoformat(timespec="seconds"),
        EXPECTED_MAC,
        MAC_KEY,
        IP,
        "Antminer S21 195T",
        params["firmware"],
        MAC_KEY,
        str(report_path),
        PRINTER,
        print_job_id,
        "PASS - 30 min test passed",
        float(params["hashrate_current_ths"]),
        None,
        None,
        params["temps"],
        params["fans_rpm"],
        report_text,
    )
    with sqlite3.connect(REPORT_DB) as db:
        cursor = db.execute(
            """INSERT INTO miner_reports (
                created_at, mac, mac_key, ip, model, firmware, worker_suffix,
                report_path, printer, print_job_id, status_summary, hashrate_ths,
                accepted, rejected, temps_c, fans_rpm, notes
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)""",
            values,
        )
        row_id = cursor.lastrowid
        db.commit()
        row = db.execute(
            """SELECT id, mac_key, report_path, status_summary, hashrate_ths,
                      print_job_id
               FROM miner_reports WHERE id = ?""",
            (row_id,),
        ).fetchone()
    if not row or row[0] != row_id or row[2] != str(report_path):
        raise RuntimeError("SQLite report readback did not match the inserted report")
    return row


def pause_and_verify() -> tuple[bool, str, float, list[int]]:
    unlock = post_json("unlock", {"pw": VNISH_PASSWORD})
    token = str(unlock.get("token") or "")
    if not token:
        raise RuntimeError("VNish unlock did not return a token")
    post_json("mining/stop", token=token)

    last_state = "unknown"
    last_hashrate = -1.0
    last_fans: list[int] = []
    for _ in range(30):
        miner = fetch_json("summary").get("miner", {})
        last_state = str((miner.get("miner_status") or {}).get("miner_state", "unknown"))
        last_hashrate = float(miner.get("hr_realtime") or 0.0) / 1000.0
        last_fans = [
            int(fan.get("rpm") or 0)
            for fan in ((miner.get("cooling") or {}).get("fans") or [])
        ]
        if last_state not in {"mining", "auto-tuning"} and last_hashrate < 1.0:
            return True, last_state, last_hashrate, last_fans
        time.sleep(2)
    return False, last_state, last_hashrate, last_fans


def remove_job(job_id: str | None) -> bool:
    if not job_id:
        return False
    result = subprocess.run(
        ["openclaw", "cron", "remove", job_id, "--json"],
        check=False,
        capture_output=True,
        text=True,
        timeout=30,
    )
    return result.returncode == 0


def compact_result(state: dict, *, reason: str, elapsed: int = 0) -> None:
    print(
        json.dumps(
            {
                "ok": True,
                "ip": IP,
                "mac": EXPECTED_MAC,
                "hashrate_ths": state.get("last_hashrate_ths"),
                "qualifying": state.get("last_qualifying"),
                "good_elapsed_seconds": elapsed,
                "reason": reason,
            },
            separators=(",", ":"),
        )
    )


def record_workflow_failure(state: dict, stage: str, exc: Exception) -> int:
    failures = int(state.get("workflow_failures", 0)) + 1
    state["workflow_failures"] = failures
    state["last_workflow_stage"] = stage
    state["last_workflow_error"] = f"{type(exc).__name__}: {exc}"
    state["last_workflow_error_at"] = now_iso()
    if failures >= 3 and not state.get("workflow_failure_notified"):
        delivered = send_telegram(
            f"The S21 195T completed its qualifying run, but the automatic {stage} "
            "step failed three times. I have not claimed the workflow complete, and the "
            "monitor will keep retrying without changing tuning or pools."
        )
        state["workflow_failure_notified"] = delivered
    save_state(state)
    print(
        json.dumps(
            {
                "ok": False,
                "stage": stage,
                "workflow_failures": failures,
                "error": state["last_workflow_error"],
            },
            separators=(",", ":"),
        )
    )
    return 1


def main() -> int:
    LOCK_PATH.parent.mkdir(parents=True, exist_ok=True)
    with LOCK_PATH.open("w", encoding="utf-8") as lock_handle:
        try:
            fcntl.flock(lock_handle, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            print('{"ok":true,"skipped":"monitor already running"}')
            return 0

        state = load_state()
        state["source_message_id"] = SOURCE_MESSAGE_ID
        if state.get("completion_notified") or state.get("blocker_notified"):
            compact_result(state, reason="terminal state already notified")
            return 0

        observed_at = now_iso()
        now_epoch = int(time.time())

        try:
            info = fetch_json("info")
            summary = fetch_json("summary").get("miner", {})
        except Exception as exc:
            failures = int(state.get("consecutive_unreachable", 0)) + 1
            state.update(
                {
                    "last_observed_at": observed_at,
                    "last_qualifying": False,
                    "last_state": "unreachable",
                    "consecutive_unreachable": failures,
                    "good_window_started_at": None,
                    "good_window_started_epoch": None,
                    "last_error": f"{type(exc).__name__}: {exc}",
                }
            )
            if failures >= 3:
                text = (
                    "The S21 195T test monitor is blocked: 192.0.2.99 was unreachable for "
                    "three consecutive five-minute checks. I left the miner and firmware "
                    "settings unchanged."
                )
                delivered = send_telegram(text)
                state["blocker_notified"] = delivered
                save_state(state)
                removed = remove_job(state.get("cron_job_id")) if delivered else False
                print(json.dumps({"ok": False, "blocker": "unreachable", "delivered": delivered, "job_removed": removed}))
                return 1 if not delivered else 0
            save_state(state)
            compact_result(state, reason=f"unreachable poll {failures}/3")
            return 0

        network = info.get("system", {}).get("network_status", {})
        mac = str(network.get("mac", "")).upper()
        firmware_name = str(info.get("fw_name", ""))
        model = str(info.get("model", "")).lower()
        chains = summary.get("chains") or []
        user_pools = [pool for pool in (summary.get("pools") or []) if pool.get("pool_type") == "UserPool"]
        pool_urls = [str(pool.get("url", "")) for pool in user_pools[:3]]
        primary = user_pools[0] if user_pools else {}
        hashrate_ths = float(summary.get("hr_realtime") or 0.0) / 1000.0
        miner_status = summary.get("miner_status") or {}
        miner_state = str(miner_status.get("miner_state", "unknown"))
        miner_state_time = int(miner_status.get("miner_state_time") or 0)
        overall_hw_errors = int(summary.get("hw_errors") or 0)
        chain_hw_errors = sum(int(chain.get("hw_errors") or 0) for chain in chains)
        chain_states = [str((chain.get("status") or {}).get("state", "")) for chain in chains]
        red_chips = sum(
            int((chain.get("chip_statuses") or {}).get("red") or 0)
            for chain in chains
        )
        total_chips = sum(
            sum(int(value or 0) for value in (chain.get("chip_statuses") or {}).values())
            for chain in chains
        )

        blockers = []
        if mac != EXPECTED_MAC:
            blockers.append(f"MAC mismatch ({mac or 'missing'})")
        if firmware_name.lower() != "vnish":
            blockers.append(f"firmware mismatch ({firmware_name or 'missing'})")
        if model != "s21":
            blockers.append(f"model mismatch ({model or 'missing'})")
        if len(chains) != 3:
            blockers.append(f"expected 3 chains, found {len(chains)}")
        if overall_hw_errors or chain_hw_errors:
            blockers.append(f"hardware errors {overall_hw_errors + chain_hw_errors}")
        if pool_urls != EXPECTED_POOL_URLS:
            blockers.append("MegaMiner pool URL set changed")

        state.update(
            {
                "last_observed_at": observed_at,
                "last_hashrate_ths": round(hashrate_ths, 6),
                "last_state": miner_state,
                "last_mining_runtime_seconds": miner_state_time,
                "last_chain_states": chain_states,
                "last_hardware_errors": overall_hw_errors + chain_hw_errors,
                "last_red_chips": red_chips,
                "last_total_chips": total_chips,
                "last_primary_pool_status": primary.get("status"),
                "last_primary_accepted": int(primary.get("accepted") or 0),
                "last_power_w": summary.get("power_consumption"),
                "last_efficiency_j_th": summary.get("power_efficiency"),
                "consecutive_unreachable": 0,
                "last_error": None,
            }
        )

        if blockers:
            state["last_qualifying"] = False
            state["good_window_started_at"] = None
            state["good_window_started_epoch"] = None
            text = (
                "The S21 195T test monitor found a real blocker: "
                + "; ".join(blockers)
                + ". I left the miner and firmware settings unchanged."
            )
            delivered = send_telegram(text)
            state["blocker_notified"] = delivered
            save_state(state)
            removed = remove_job(state.get("cron_job_id")) if delivered else False
            print(json.dumps({"ok": False, "blockers": blockers, "delivered": delivered, "job_removed": removed}))
            return 1 if not delivered else 0

        operating_cleanly = (
            miner_state in {"mining", "auto-tuning"}
            and len(chains) == 3
            and all(chain_state == "mining" for chain_state in chain_states)
            and red_chips == 0
            and primary.get("status") == "active"
            and int(primary.get("accepted") or 0) > 0
        )
        qualifies = operating_cleanly and hashrate_ths >= MIN_HASHRATE_THS
        state["last_qualifying"] = qualifies

        # Nick's acceptance rule is 30 minutes of uninterrupted healthy mining,
        # with a passing hashrate snapshot. A momentary five-minute hashrate sample
        # below 192 TH/s does not restart the miner's runtime clock.
        elapsed = miner_state_time if operating_cleanly else 0

        if elapsed >= REQUIRED_RUNTIME_SECONDS and qualifies and not state.get("qualification_completed"):
            state["qualification_completed"] = True
            state["qualification_completed_at"] = observed_at
            state["qualification_elapsed_seconds"] = elapsed
            state["passing_info"] = info
            state["passing_summary"] = summary
            state["passing_snapshot"] = {
                "hashrate_ths": round(hashrate_ths, 6),
                "miner_state": miner_state,
                "chain_states": chain_states,
                "red_chips": red_chips,
                "total_chips": total_chips,
                "primary_pool_status": primary.get("status"),
                "primary_accepted": int(primary.get("accepted") or 0),
                "power_w": summary.get("power_consumption"),
                "efficiency_j_th": summary.get("power_efficiency"),
            }
            save_state(state)

        if state.get("qualification_completed"):
            passing_info = state.get("passing_info") or info
            passing_summary = state.get("passing_summary") or summary
            passing = state.get("passing_snapshot") or {}
            passing_hashrate = float(passing.get("hashrate_ths") or hashrate_ths)
            passing_red_chips = int(passing.get("red_chips") or 0)
            passing_elapsed = int(
                state.get("qualification_elapsed_seconds") or REQUIRED_RUNTIME_SECONDS
            )

            try:
                if not state.get("report_path"):
                    report_path, snapshot_path, params_path = render_and_save_report(
                        state,
                        passing_info,
                        passing_summary,
                        hashrate_ths=passing_hashrate,
                        elapsed=passing_elapsed,
                    )
                    state["report_path"] = str(report_path)
                    state["snapshot_path"] = str(snapshot_path)
                    state["params_path"] = str(params_path)
                    save_state(state)
                report_path = Path(state["report_path"])
                report_text = report_path.read_text(encoding="utf-8")
                params = json.loads(Path(state["params_path"]).read_text(encoding="utf-8"))
            except Exception as exc:
                return record_workflow_failure(state, "report generation", exc)

            if not state.get("report_sent"):
                try:
                    if not send_telegram(report_text.rstrip()):
                        raise RuntimeError("Telegram did not confirm report delivery")
                    state["report_sent"] = True
                    state["report_sent_at"] = now_iso()
                    state["workflow_failures"] = 0
                    save_state(state)
                except Exception as exc:
                    return record_workflow_failure(state, "report delivery", exc)

            try:
                if not state.get("print_job_id"):
                    print_job_id, print_verified = print_report(report_path)
                    state["print_job_id"] = print_job_id
                    state["print_verified"] = print_verified
                    save_state(state)
                elif not state.get("print_verified"):
                    state["print_verified"] = verify_print_job(state["print_job_id"])
                    save_state(state)
                if not state.get("print_verified"):
                    raise RuntimeError(
                        f"CUPS has not confirmed print job {state.get('print_job_id')}"
                    )
            except Exception as exc:
                return record_workflow_failure(state, "report printing", exc)

            try:
                if not state.get("report_row_id"):
                    row = insert_report_row(
                        report_path,
                        report_text,
                        params,
                        print_job_id=state.get("print_job_id"),
                    )
                    state["report_row_id"] = row[0]
                    state["report_row_readback"] = list(row)
                    save_state(state)
            except Exception as exc:
                return record_workflow_failure(state, "report indexing", exc)

            try:
                if not state.get("pause_verified"):
                    paused, paused_state, paused_hashrate, paused_fans = pause_and_verify()
                    state["pause_verified"] = paused
                    state["pause_state"] = paused_state
                    state["pause_hashrate_ths"] = round(paused_hashrate, 6)
                    state["pause_fans_rpm"] = paused_fans
                    state["pause_checked_at"] = now_iso()
                    save_state(state)
                    if not paused:
                        raise RuntimeError(
                            f"pause not verified: state={paused_state}, "
                            f"hashrate={paused_hashrate:.2f} TH/s"
                        )
            except Exception as exc:
                return record_workflow_failure(state, "miner pause verification", exc)

            final_text = (
                f"S21 195T test complete: PASS. It ran continuously for "
                f"{passing_elapsed // 60} minutes with 3/3 boards mining and "
                f"{passing_red_chips} red chips, and the passing snapshot was at least 192 TH/s. "
                f"Final test hashrate: {passing_hashrate:.2f} TH/s. MAC: {EXPECTED_MAC}. "
                f"IP: {IP}. Report: {state['report_path']}. SQLite row: "
                f"{state['report_row_id']}. Print job: {state['print_job_id']} "
                f"(verified). Pause verified: state {state['pause_state']}, "
                f"hashrate {state['pause_hashrate_ths']:.2f} TH/s, fans "
                f"{state.get('pause_fans_rpm')}. You can change the machine."
            )
            delivered = send_telegram(final_text)
            state["completion_notified"] = delivered
            state["completed_at"] = now_iso() if delivered else None
            state["workflow_failures"] = 0 if delivered else int(state.get("workflow_failures", 0)) + 1
            save_state(state)
            removed = remove_job(state.get("cron_job_id")) if delivered else False
            print(
                json.dumps(
                    {
                        "ok": delivered,
                        "passed": True,
                        "report_path": state["report_path"],
                        "report_row_id": state["report_row_id"],
                        "print_job_id": state["print_job_id"],
                        "pause_verified": state["pause_verified"],
                        "delivered": delivered,
                        "job_removed": removed,
                    },
                    separators=(",", ":"),
                )
            )
            return 0 if delivered else 1

        save_state(state)
        compact_result(state, reason="qualifying" if qualifies else "warming or below threshold", elapsed=elapsed)
        return 0


if __name__ == "__main__":
    sys.exit(main())
