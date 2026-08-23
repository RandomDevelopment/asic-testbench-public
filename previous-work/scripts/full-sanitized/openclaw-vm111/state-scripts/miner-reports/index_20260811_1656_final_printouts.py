import sqlite3
from datetime import datetime
from pathlib import Path

db_path = Path("/home/user/.openclaw/workspace/state/miner-reports/miner_reports.sqlite3")
items = [
    (
        "02:00:00:00:EC:EA", "02000000f82b", "192.0.2.16",
        "/home/user/.openclaw/workspace/state/miner-reports/02000000f82b/20260811-1656-s21-200t-pass-report.txt",
        "TEST_PRINTER", "PASS", 197.326, 203, 0,
        "Five-minute samples ranged from 183.91 to 197.33 TH/s",
    ),
    (
        "02:00:00:00:0E:B0", "020000002147", "192.0.2.56",
        "/home/user/.openclaw/workspace/state/miner-reports/020000002147/20260811-1656-s21-200t-fail-hb2-report.txt",
        "TEST_PRINTER", "FAIL - 1 hashboard, HB2/chain 2", 0.0, 386, 0,
        "HB2/chain 2 chip 107 reached 90 C repeatedly; 11 shutdowns",
    ),
]

with sqlite3.connect(db_path) as db:
    row_ids = []
    for mac, mac_key, ip, report_path, job, status, hashrate, accepted, rejected, temps in items:
        text = Path(report_path).read_text(encoding="utf-8")
        cursor = db.execute(
            """INSERT INTO miner_reports (
                created_at, mac, mac_key, ip, model, firmware, worker_suffix,
                report_path, printer, print_job_id, status_summary, hashrate_ths,
                accepted, rejected, temps_c, fans_rpm, notes
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)""",
            (
                datetime.now().astimezone().isoformat(), mac, mac_key, ip,
                "Antminer S21 200T", "MegaMiner VNish 1.2.7, preset 3480 watt ~ 200 TH",
                mac_key, report_path, "TEST_PRINTER", job, status, hashrate,
                accepted, rejected, temps, "All four fans passed firmware checks", text,
            ),
        )
        row_ids.append(cursor.lastrowid)
    db.commit()
    for row_id in row_ids:
        print(db.execute(
            "SELECT id, mac_key, report_path, print_job_id, status_summary FROM miner_reports WHERE id = ?",
            (row_id,),
        ).fetchone())
