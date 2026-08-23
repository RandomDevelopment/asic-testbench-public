import json
import sqlite3

db_path = "/home/user/.openclaw/workspace/state/miner-reports/miner_reports.sqlite3"
report_path = "/home/user/.openclaw/workspace/state/miner-reports/202-555-0100e6/20260808-1810-s21-overheat-failed-report-corrected.txt"

with open(report_path, "r", encoding="utf-8") as handle:
    report_text = handle.read()

values = (
    "2026-08-08T20:01:27-05:00",
    "02:00:00:00:C4:A0",
    "202-555-0100e6",
    "192.0.2.101",
    "Antminer S21",
    "MegaMiner VNish 1.2.7",
    "202-555-0100e6",
    report_path,
    "TEST_PRINTER",
    "TEST_PRINTER",
    "FAILED - chain 2/hashboard 2 chip overheat; fan fault not identified",
    0.0,
    21,
    0,
    "chain 2/hashboard 2 chip reached 90 C; PCB up to 60 C",
    "last running 1590, 1650, 1650, 1560 RPM; no failed fan identified",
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
        row_id = cursor.lastrowid
        db.commit()
        row = db.execute(
            "SELECT id, mac_key, report_path, status_summary, hashrate_ths, print_job_id FROM miner_reports WHERE id = ?",
            (row_id,),
        ).fetchone()

print(json.dumps({"row": row}))
