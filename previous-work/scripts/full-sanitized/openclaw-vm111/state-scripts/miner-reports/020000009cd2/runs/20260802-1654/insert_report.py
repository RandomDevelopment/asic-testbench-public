import json
import sqlite3

db_path = "/home/user/.openclaw/workspace/state/miner-reports/miner_reports.sqlite3"
report_path = "/home/user/.openclaw/workspace/state/miner-reports/020000009cd2/20260802-1654-s21-188t-failed-report.txt"
with open(report_path, "r", encoding="utf-8") as handle:
    report_text = handle.read()

values = (
    "2026-08-02T16:54:00-05:00",
    "02:00:00:00:04:DA",
    "020000009cd2",
    "192.0.2.82",
    "Antminer S21 188T",
    "VNish 1.2.6-rc5",
    "020000009cd2",
    report_path,
    "TEST_PRINTER",
    None,
    "FAILED - hashboard 1 detects 0/108 ASICs",
    83.27,
    204,
    0,
    "PCB 30-56 C, chip 45-65 C",
    "3540, 3480, 3450, 3540 RPM",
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
