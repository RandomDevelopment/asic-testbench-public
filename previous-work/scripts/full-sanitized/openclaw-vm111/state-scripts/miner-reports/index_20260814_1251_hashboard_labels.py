#!/usr/bin/env python3
import argparse
import json
import sqlite3
from datetime import datetime
from pathlib import Path

ROOT = Path("/home/user/.openclaw/workspace/state/miner-reports")
DB = ROOT / "miner_reports.sqlite3"

REPORTS = [
    {
        "mac": "02:00:00:00:F3:66",
        "mac_key": "02000000cee4",
        "ip": "192.0.2.235",
        "path": ROOT / "02000000cee4/20260814-1251-hashboard-identified-report.txt",
        "status": "FAIL - BAD HASHBOARDS: HB2, HB3",
    },
    {
        "mac": "02:00:00:00:65:4A",
        "mac_key": "020000002b0f",
        "ip": "192.0.2.222",
        "path": ROOT / "020000002b0f/20260814-1251-hashboard-identified-report.txt",
        "status": "FAIL - BAD HASHBOARD: HB2",
    },
]


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--job-84")
    parser.add_argument("--job-85")
    args = parser.parse_args()
    jobs = {"192.0.2.235": args.job_84, "192.0.2.222": args.job_85}
    rows = []
    with sqlite3.connect(DB) as db:
        for report in REPORTS:
            text = report["path"].read_text(encoding="utf-8")
            row = db.execute(
                "SELECT id FROM miner_reports WHERE report_path = ?",
                (str(report["path"]),),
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
                        report["mac"], report["mac_key"], report["ip"], "S21",
                        "MegaMiner VNish 1.3.3", report["mac_key"], str(report["path"]),
                        "TEST_PRINTER", jobs[report["ip"]], report["status"],
                        "not available from API", "not available from API", text,
                    ),
                )
                row_id = cursor.lastrowid
            else:
                row_id = row[0]
                db.execute(
                    "UPDATE miner_reports SET print_job_id = COALESCE(?, print_job_id), status_summary = ?, notes = ? WHERE id = ?",
                    (jobs[report["ip"]], report["status"], text, row_id),
                )
            readback = db.execute(
                "SELECT id, mac_key, ip, report_path, print_job_id, status_summary FROM miner_reports WHERE id = ?",
                (row_id,),
            ).fetchone()
            rows.append({
                "id": readback[0], "mac_key": readback[1], "ip": readback[2],
                "report_path": readback[3], "print_job_id": readback[4],
                "status_summary": readback[5],
            })
        db.commit()
    print(json.dumps(rows, indent=2, sort_keys=True))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
