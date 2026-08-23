import json
import sqlite3

db_path = "/home/user/.openclaw/workspace/state/miner-reports/miner_reports.sqlite3"
report_path = "/home/user/.openclaw/workspace/state/miner-reports/02000000af78/20260802-1822-s21-195t-pass-report.txt"
with open(report_path, "r", encoding="utf-8") as handle:
    report_text = handle.read()

values = (
    "2026-08-02T18:22:00-05:00",
    "02:00:00:00:06:52",
    "02000000af78",
    "192.0.2.111",
    "Antminer S21 195T",
    "MegaMiner VNish 1.2.7",
    "02000000af78",
    report_path,
    "TEST_PRINTER",
    None,
    "PASS - 30 min test passed",
    182.82,
    None,
    None,
    "PCB 41-52 C, chip 52-74 C",
    "7000, 6990, 7000, 7000 RPM",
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
