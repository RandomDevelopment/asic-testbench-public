import json
import sqlite3

db_path = "/home/user/.openclaw/workspace/state/miner-reports/miner_reports.sqlite3"
report_path = "/home/user/.openclaw/workspace/state/miner-reports/020000006f9b/20260714-2106-s19jpro-report.txt"
with open(report_path, "r", encoding="utf-8") as handle:
    report_text = handle.read()

values = (
    "2026-07-14T21:06:00-05:00",
    "02:00:00:00:B2:AB",
    "020000006f9b",
    "192.0.2.177",
    "Antminer S19j Pro",
    "MegaMiner VNish 1.3.3",
    "020000006f9b",
    report_path,
    "TEST_PRINTER",
    None,
    "30 min test passed",
    109.27958,
    134,
    0,
    "PCB 44-54 C, chip 59-69 C",
    "5850, 6000, 6000, 6000 RPM",
    report_text,
)

with sqlite3.connect(db_path) as db:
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
