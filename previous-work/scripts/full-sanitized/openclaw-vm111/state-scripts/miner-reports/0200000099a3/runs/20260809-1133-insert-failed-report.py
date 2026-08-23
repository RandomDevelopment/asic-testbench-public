import json
import sqlite3

db_path = "/home/user/.openclaw/workspace/state/miner-reports/miner_reports.sqlite3"
report_path = "/home/user/.openclaw/workspace/state/miner-reports/202-555-0100a3/20260809-1135-s21-chain-break-failed-report.txt"

with open(report_path, "r", encoding="utf-8") as handle:
    report_text = handle.read()

values = (
    "2026-08-09T11:35:00-05:00",
    "02:00:00:00:D0:0F",
    "202-555-0100a3",
    "192.0.2.63",
    "Antminer S21 195T",
    "VNish 1.2.7",
    "202-555-0100a3",
    report_path,
    "TEST_PRINTER",
    None,
    "FAIL - chain break detected; 0 TH/s; 0 W; pause command returned success:false but readback is_mining=false",
    0.0,
    14,
    1,
    "PCB 0-0 C; chip 0-0 C",
    "0, 0, 0, 0 RPM",
    report_text,
)

with sqlite3.connect(db_path) as db:
    row = db.execute(
        "SELECT id, mac_key, report_path, status_summary, hashrate_ths, print_job_id FROM miner_reports WHERE report_path = ?",
        (report_path,),
    ).fetchone()
    if row is None:
        cursor = db.execute(
            """INSERT INTO miner_reports (
                created_at, mac, mac_key, ip, model, firmware, worker_suffix,
                report_path, printer, print_job_id, status_summary, hashrate_ths,
                accepted, rejected, temps_c, fans_rpm, notes
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)""",
            values,
        )
        db.commit()
        row = db.execute(
            "SELECT id, mac_key, report_path, status_summary, hashrate_ths, print_job_id FROM miner_reports WHERE id = ?",
            (cursor.lastrowid,),
        ).fetchone()

print(json.dumps({"row": row}))
