#!/usr/bin/env python3
"""Render, index, print, and verify MegaMiner easy-test reports deterministically."""

from __future__ import annotations

import argparse
import json
import re
import sqlite3
import subprocess
import sys
import time
from datetime import datetime
from pathlib import Path
from typing import Any


DEFAULT_WORKSPACE = Path("/home/user/.openclaw/workspace")
DEFAULT_REPORT_ROOT = DEFAULT_WORKSPACE / "state/miner-reports"
DEFAULT_RENDERER = DEFAULT_WORKSPACE / "skills/miner-testing/scripts/render_miner_report.py"
DEFAULT_PRINTER = "TEST_PRINTER"


def compact(value: Any, unavailable: str = "not available from API") -> str:
    if value is None or (isinstance(value, str) and value in {"UNKNOWN", "NOT_AVAILABLE", ""}):
        return unavailable
    if isinstance(value, (dict, list)):
        return json.dumps(value, separators=(",", ":"), sort_keys=True)
    return str(value)


def number_text(value: Any, decimals: int = 2) -> str:
    if isinstance(value, (int, float)):
        return f"{float(value):.{decimals}f}"
    return "not available from API"


def mac_display(mac_key: str) -> str:
    normalized = re.sub(r"[^0-9a-f]", "", mac_key.lower())
    if len(normalized) != 12:
        raise ValueError(f"invalid MAC key: {mac_key}")
    return ":".join(normalized[index : index + 2] for index in range(0, 12, 2)).upper()


def chain_fault_reason(report: dict[str, Any], position: int) -> str:
    chains = report.get("temperatures")
    if not isinstance(chains, list):
        return "inactive"
    for chain in chains:
        if not isinstance(chain, dict) or chain.get("id") != position:
            continue
        status = chain.get("status")
        if not isinstance(status, dict):
            return "inactive"
        state = str(status.get("state") or "").lower()
        description = str(status.get("description") or "").lower()
        if "overheat" in description:
            return "chip overheat"
        if state == "stopped":
            return "stopped"
        if description:
            return description
        return state or "inactive"
    return "inactive"


def bad_board_details(report: dict[str, Any]) -> list[str]:
    boards = report.get("final_hashboards")
    if not isinstance(boards, list) or not boards:
        return []
    zero_based = any(board.get("position") == 0 for board in boards if isinstance(board, dict))
    details: list[str] = []
    for index, board in enumerate(boards):
        if not isinstance(board, dict) or board.get("active") is not False:
            continue
        position = board.get("position", index)
        if not isinstance(position, int):
            position = index
        if zero_based:
            position += 1
        details.append(f"HB{position} BAD ({chain_fault_reason(report, position)})")
    return details


def board_summary(report: dict[str, Any]) -> str:
    diagnostic = report.get("terminal_diagnostic")
    if isinstance(diagnostic, dict) and diagnostic.get("boards_summary"):
        return str(diagnostic["boards_summary"])
    observed = report.get("final_board_validation")
    boards = report.get("final_hashboards")
    expected = report.get("expected_hashboards")
    if not isinstance(expected, int) and isinstance(observed, dict):
        expected = observed.get("expected_hashboards")
    if not isinstance(boards, list) or not boards:
        return "not available from API"
    active = sum(1 for board in boards if isinstance(board, dict) and board.get("active") is True)
    details = bad_board_details(report)
    if details:
        return f"{active}/{expected or len(boards)} active; " + "; ".join(details)
    return f"{active}/{expected or len(boards)} active; no bad hashboards reported"


def board_hashes(report: dict[str, Any]) -> str:
    boards = report.get("final_hashboards")
    if not isinstance(boards, list) or not boards:
        return "not available from API"
    zero_based = any(board.get("position") == 0 for board in boards if isinstance(board, dict))
    values: list[str] = []
    for index, board in enumerate(boards):
        if not isinstance(board, dict):
            continue
        position = board.get("position", index)
        if isinstance(position, int) and zero_based:
            position += 1
        hashrate = board.get("hashrate")
        if isinstance(hashrate, dict):
            hashrate = hashrate.get("value")
        if isinstance(hashrate, (int, float)):
            values.append(f"HB{position} {float(hashrate):.2f} TH/s")
    return ", ".join(values) if values else "not available from API"


def fan_text(report: dict[str, Any]) -> str:
    diagnostic = report.get("terminal_diagnostic")
    if isinstance(diagnostic, dict) and diagnostic.get("fans_text"):
        return str(diagnostic["fans_text"])
    fans = report.get("fans")
    if not isinstance(fans, list) or not fans:
        return "not available from API"
    rpms = [item.get("rpm") for item in fans if isinstance(item, dict) and isinstance(item.get("rpm"), (int, float))]
    return " / ".join(str(int(rpm)) for rpm in rpms) + " RPM" if rpms else "not available from API"


def temperature_text(report: dict[str, Any]) -> str:
    chains = report.get("temperatures")
    if not isinstance(chains, list):
        return compact(chains)
    pcb: list[float] = []
    chip: list[float] = []
    for chain in chains:
        if not isinstance(chain, dict):
            continue
        for key, destination in (("pcb_temp", pcb), ("chip_temp", chip)):
            values = chain.get(key)
            if not isinstance(values, dict):
                continue
            for item in (values.get("min"), values.get("max")):
                if isinstance(item, (int, float)) and item > 0:
                    destination.append(float(item))
    if pcb and chip:
        return f"PCB {min(pcb):g}-{max(pcb):g} C, chip {min(chip):g}-{max(chip):g} C"
    return "not available from API"


def board_result(report: dict[str, Any]) -> str | None:
    details = bad_board_details(report)
    if not details:
        return None
    return "; ".join(detail.replace(" BAD (", " ").rstrip(")") for detail in details)


def message_text(messages: Any) -> str:
    if not isinstance(messages, list) or not messages:
        return "none reported"
    values = []
    for message in messages:
        if isinstance(message, dict):
            values.append(str(message.get("message") or message.get("code") or compact(message)))
        else:
            values.append(str(message))
    return "; ".join(dict.fromkeys(values))


def build_params(report: dict[str, Any]) -> dict[str, Any]:
    required = ("run_id", "ip", "mac", "serial_number", "model", "control_board", "status")
    missing = [key for key in required if not report.get(key)]
    if missing:
        raise ValueError("missing report fields: " + ", ".join(missing))

    mac_key = re.sub(r"[^0-9a-f]", "", str(report["mac"]).lower())
    status = str(report["status"]).upper()
    firmware_version = compact(report.get("firmware_version"), "unknown")
    firmware_brand = compact(report.get("firmware_brand"), "unknown")
    runtime_seconds = report.get("machine_runtime_seconds")
    if not isinstance(runtime_seconds, (int, float)):
        runtime_seconds = report.get("actual_duration_seconds", 0)
    runtime_minutes = max(0, int(float(runtime_seconds) // 60))
    hashrate = (report.get("hashrate_ths") or {}).get("last") if isinstance(report.get("hashrate_ths"), dict) else None
    target_hashrate = (report.get("sqlite_ready_fields") or {}).get("hashrate_target_ths")
    sticker_hashrate = report.get("sticker_hashrate_ths")
    if isinstance(sticker_hashrate, (int, float)):
        sticker_text = f"{float(sticker_hashrate):g}"
        unit_name = f"Bitmain Antminer {str(report['model']).upper()} {sticker_text}T"
        target_hashrate = sticker_hashrate
    else:
        unit_name = f"Bitmain Antminer {str(report['model']).upper()}"
    power = (report.get("power_w") or {}).get("last") if isinstance(report.get("power_w"), dict) else None
    efficiency = (report.get("efficiency_j_th") or {}).get("last") if isinstance(report.get("efficiency_j_th"), dict) else None
    result_reason = compact(report.get("result_reason"), "UNKNOWN")
    actionable_board_result = board_result(report)
    errors = actionable_board_result or message_text(report.get("errors"))
    diagnostic = report.get("terminal_diagnostic")
    if status != "PASS" and actionable_board_result and not isinstance(diagnostic, dict):
        result_reason = actionable_board_result
    if isinstance(diagnostic, dict):
        if diagnostic.get("result_reason"):
            result_reason = str(diagnostic["result_reason"])
        if diagnostic.get("errors"):
            errors = str(diagnostic["errors"])

    return {
        "date": datetime.now().astimezone().strftime("%Y-%m-%d %H:%M %Z"),
        "unit": unit_name,
        "ip": str(report["ip"]),
        "mac": mac_display(mac_key),
        "serial_number": compact(report.get("serial_number")),
        "firmware": f"{'MegaMiner' if firmware_brand.lower() == 'megaminer' else firmware_brand} VNish {firmware_version}",
        "control": str(report["control_board"]),
        "worker_suffix": mac_key,
        "runtime_minutes": runtime_minutes,
        "runtime_display": f"{runtime_minutes} min",
        "runtime_mode": "show",
        "status": "PASS" if status == "PASS" else "FAIL",
        "hashrate_current_ths": number_text(hashrate),
        "hashrate_target_ths": number_text(target_hashrate),
        "power_w": number_text(power, 0),
        "efficiency_j_th": number_text(efficiency),
        "boards_summary": board_summary(report),
        "board_hashes": board_hashes(report),
        "temps": temperature_text(report),
        "fans_rpm": fan_text(report),
        "errors": errors,
        "fault_light": compact((report.get("sqlite_ready_fields") or {}).get("fault_light")),
        "result": result_reason,
    }


def render_report(renderer: Path, params_path: Path) -> str:
    result = subprocess.run(
        [sys.executable, str(renderer), "--input", str(params_path)],
        check=False,
        capture_output=True,
        text=True,
        timeout=30,
    )
    if result.returncode != 0:
        raise RuntimeError(result.stderr.strip() or result.stdout.strip() or "report renderer failed")
    return result.stdout


def get_or_insert_row(
    db_path: Path, report: dict[str, Any], params: dict[str, Any], report_path: Path, report_text: str, printer: str
) -> tuple:
    db_path.parent.mkdir(parents=True, exist_ok=True)
    mac_key = params["worker_suffix"]
    hashrate = report.get("hashrate_ths", {}).get("last") if isinstance(report.get("hashrate_ths"), dict) else None
    with sqlite3.connect(db_path) as db:
        row = db.execute(
            "SELECT id, mac_key, report_path, print_job_id, status_summary, notes FROM miner_reports WHERE report_path = ?",
            (str(report_path),),
        ).fetchone()
        if row is None:
            cursor = db.execute(
                """INSERT INTO miner_reports (
                    created_at, mac, mac_key, ip, model, firmware, worker_suffix,
                    report_path, printer, print_job_id, status_summary, hashrate_ths,
                    accepted, rejected, temps_c, fans_rpm, notes
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, NULL, NULL, ?, ?, ?)""",
                (
                    datetime.now().astimezone().isoformat(timespec="seconds"),
                    params["mac"],
                    mac_key,
                    report["ip"],
                    report["model"],
                    params["firmware"],
                    mac_key,
                    str(report_path),
                    printer,
                    f"{params['status']} - {params['result']}",
                    float(hashrate) if isinstance(hashrate, (int, float)) else None,
                    params["temps"],
                    params["fans_rpm"],
                    report_text,
                ),
            )
            db.commit()
            row = db.execute(
                "SELECT id, mac_key, report_path, print_job_id, status_summary, notes FROM miner_reports WHERE id = ?",
                (cursor.lastrowid,),
            ).fetchone()
        else:
            report_changed = row[5] != report_text
            db.execute(
                """UPDATE miner_reports SET
                    mac = ?, mac_key = ?, ip = ?, model = ?, firmware = ?, worker_suffix = ?,
                    printer = ?, print_job_id = ?, status_summary = ?, hashrate_ths = ?, temps_c = ?, fans_rpm = ?, notes = ?
                   WHERE id = ?""",
                (
                    params["mac"],
                    mac_key,
                    report["ip"],
                    report["model"],
                    params["firmware"],
                    mac_key,
                    printer,
                    None if report_changed else row[3],
                    f"{params['status']} - {params['result']}",
                    float(hashrate) if isinstance(hashrate, (int, float)) else None,
                    params["temps"],
                    params["fans_rpm"],
                    report_text,
                    row[0],
                ),
            )
            db.commit()
            row = db.execute(
                "SELECT id, mac_key, report_path, print_job_id, status_summary, notes FROM miner_reports WHERE id = ?",
                (row[0],),
            ).fetchone()
    if not row or row[1] != mac_key or row[2] != str(report_path):
        raise RuntimeError("SQLite insert/readback mismatch")
    return row


def print_and_verify(report_path: Path, printer: str) -> tuple[str, bool]:
    result = subprocess.run(
        ["lp", "-d", printer, str(report_path)], check=False, capture_output=True, text=True, timeout=30
    )
    if result.returncode != 0:
        raise RuntimeError(result.stderr.strip() or result.stdout.strip() or "lp failed")
    match = re.search(r"request id is (\S+)", result.stdout)
    if not match:
        raise RuntimeError(f"could not parse CUPS job id: {result.stdout.strip()}")
    job_id = match.group(1)
    for _ in range(12):
        checks = []
        for command in (["lpstat", "-o", printer], ["lpstat", "-W", "completed", "-o", printer]):
            checks.append(subprocess.run(command, check=False, capture_output=True, text=True, timeout=10).stdout)
        if any(job_id in output for output in checks):
            return job_id, True
        time.sleep(2)
    return job_id, False


def update_print_job(db_path: Path, row_id: int, job_id: str) -> tuple:
    with sqlite3.connect(db_path) as db:
        db.execute("UPDATE miner_reports SET print_job_id = ? WHERE id = ?", (job_id, row_id))
        db.commit()
        row = db.execute(
            "SELECT id, mac_key, report_path, print_job_id, status_summary FROM miner_reports WHERE id = ?", (row_id,)
        ).fetchone()
    if not row or row[3] != job_id:
        raise RuntimeError("SQLite print-job update/readback mismatch")
    return row


def finalize_one(
    report: dict[str, Any], report_root: Path, renderer: Path, db_path: Path, printer: str, do_print: bool
) -> dict[str, Any]:
    params = build_params(report)
    mac_key = params["worker_suffix"]
    run_id = re.sub(r"[^0-9A-Za-z_.-]", "_", str(report["run_id"]))
    run_dir = report_root / mac_key / "runs" / run_id
    run_dir.mkdir(parents=True, exist_ok=True)
    params_path = run_dir / "final-report-params.json"
    report_path = report_root / mac_key / f"{run_id}-{report['model']}-{params['status'].lower()}-report.txt"
    params_path.write_text(json.dumps(params, indent=2, sort_keys=True) + "\n", encoding="utf-8")
    report_text = render_report(renderer, params_path)
    report_path.parent.mkdir(parents=True, exist_ok=True)
    report_path.write_text(report_text, encoding="utf-8")

    row = get_or_insert_row(db_path, report, params, report_path, report_text, printer)
    job_id = row[3]
    print_verified = False
    if do_print:
        if job_id:
            for command in (["lpstat", "-o", printer], ["lpstat", "-W", "completed", "-o", printer]):
                check = subprocess.run(command, check=False, capture_output=True, text=True, timeout=10)
                if job_id in check.stdout:
                    print_verified = True
                    break
        if not print_verified:
            job_id, print_verified = print_and_verify(report_path, printer)
            row = update_print_job(db_path, int(row[0]), job_id)
        if not print_verified:
            raise RuntimeError(f"CUPS did not confirm print job {job_id}")

    return {
        "ip": report["ip"],
        "mac_key": mac_key,
        "status": params["status"],
        "report_path": str(report_path),
        "params_path": str(params_path),
        "sqlite_row_id": int(row[0]),
        "sqlite_readback": {
            "id": int(row[0]),
            "mac_key": row[1],
            "report_path": row[2],
            "print_job_id": row[3],
            "status_summary": row[4],
        },
        "printer": printer if do_print else "NOT_REQUESTED",
        "print_job_id": job_id or "NOT_REQUESTED",
        "print_verified": print_verified if do_print else False,
    }


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--input", required=True, help="easy-test final-report.json")
    parser.add_argument("--output", required=True, help="machine-readable finalization result JSON")
    parser.add_argument("--report-root", default=str(DEFAULT_REPORT_ROOT))
    parser.add_argument("--renderer", default=str(DEFAULT_RENDERER))
    parser.add_argument("--printer", default=DEFAULT_PRINTER)
    parser.add_argument("--no-print", action="store_true")
    args = parser.parse_args()

    input_path = Path(args.input)
    output_path = Path(args.output)
    report_root = Path(args.report_root)
    renderer = Path(args.renderer)
    db_path = report_root / "miner_reports.sqlite3"
    if not input_path.is_file():
        raise SystemExit(f"input file not found: {input_path}")
    if not renderer.is_file():
        raise SystemExit(f"renderer not found: {renderer}")
    reports = json.loads(input_path.read_text(encoding="utf-8"))
    if not isinstance(reports, list) or not reports:
        raise SystemExit("input must contain at least one report object")

    results: list[dict[str, Any]] = []
    failed = False
    for report in reports:
        try:
            results.append(finalize_one(report, report_root, renderer, db_path, args.printer, not args.no_print))
        except Exception as exc:
            failed = True
            results.append(
                {
                    "ip": report.get("ip", "UNKNOWN") if isinstance(report, dict) else "UNKNOWN",
                    "status": "ERROR",
                    "error": str(exc),
                }
            )
    payload = {
        "schema_version": "1.0",
        "timestamp": datetime.now().astimezone().isoformat(timespec="seconds"),
        "status": "ERROR" if failed else "PASS",
        "results": results,
    }
    output_path.write_text(json.dumps(payload, indent=2, sort_keys=True) + "\n", encoding="utf-8")
    print("===MEGAMINER_REPORT_FINALIZATION_BEGIN===")
    print(json.dumps(payload, separators=(",", ":"), sort_keys=True))
    print("===MEGAMINER_REPORT_FINALIZATION_END===")
    return 62 if failed else 0


if __name__ == "__main__":
    raise SystemExit(main())
