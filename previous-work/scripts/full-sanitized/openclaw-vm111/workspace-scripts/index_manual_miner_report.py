#!/usr/bin/env python3
"""Index an already-rendered miner report and verify the SQLite readback."""

from __future__ import annotations

import argparse
import sqlite3
from datetime import datetime
from pathlib import Path


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--database", required=True)
    parser.add_argument("--report", required=True)
    parser.add_argument("--mac", required=True)
    parser.add_argument("--mac-key", required=True)
    parser.add_argument("--ip", required=True)
    parser.add_argument("--model", required=True)
    parser.add_argument("--firmware", required=True)
    parser.add_argument("--printer", required=True)
    parser.add_argument("--print-job-id", required=True)
    parser.add_argument("--status", required=True)
    args = parser.parse_args()

    report_path = Path(args.report).resolve()
    report_text = report_path.read_text(encoding="utf-8")
    if f"MAC: {args.mac}" not in report_text:
        raise SystemExit("report MAC does not match requested index row")
    if "Serial: " not in report_text:
        raise SystemExit("report serial is missing")

    with sqlite3.connect(args.database) as db:
        row = db.execute(
            "SELECT id FROM miner_reports WHERE report_path = ?", (str(report_path),)
        ).fetchone()
        if row is None:
            cursor = db.execute(
                """INSERT INTO miner_reports (
                    created_at, mac, mac_key, ip, model, firmware, worker_suffix,
                    report_path, printer, print_job_id, status_summary, hashrate_ths,
                    accepted, rejected, temps_c, fans_rpm, notes
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, NULL, ?, ?, ?)""",
                (
                    datetime.now().astimezone().isoformat(timespec="seconds"),
                    args.mac,
                    args.mac_key,
                    args.ip,
                    args.model,
                    args.firmware,
                    args.mac_key,
                    str(report_path),
                    args.printer,
                    args.print_job_id,
                    args.status,
                    "not available from API",
                    "not available from API",
                    report_text,
                ),
            )
            row_id = int(cursor.lastrowid)
        else:
            row_id = int(row[0])
            db.execute(
                """UPDATE miner_reports SET
                    mac = ?, mac_key = ?, ip = ?, model = ?, firmware = ?, worker_suffix = ?,
                    printer = ?, print_job_id = ?, status_summary = ?, temps_c = ?, fans_rpm = ?, notes = ?
                   WHERE id = ?""",
                (
                    args.mac,
                    args.mac_key,
                    args.ip,
                    args.model,
                    args.firmware,
                    args.mac_key,
                    args.printer,
                    args.print_job_id,
                    args.status,
                    "not available from API",
                    "not available from API",
                    report_text,
                    row_id,
                ),
            )
        db.commit()
        readback = db.execute(
            """SELECT id, mac_key, report_path, model, print_job_id, status_summary
               FROM miner_reports WHERE id = ?""",
            (row_id,),
        ).fetchone()

    expected = (
        row_id,
        args.mac_key,
        str(report_path),
        args.model,
        args.print_job_id,
        args.status,
    )
    if readback != expected:
        raise SystemExit(f"SQLite readback mismatch: {readback!r}")
    print("|".join(str(value) for value in readback))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
