import sqlite3
from datetime import datetime
from pathlib import Path

DB = Path("/home/user/.openclaw/workspace/state/miner-reports/miner_reports.sqlite3")

REPORTS = [
    {
        "mac": "02:00:00:00:EC:EA",
        "mac_key": "02000000f82b",
        "ip": "192.0.2.16",
        "report_path": "/home/user/.openclaw/workspace/state/miner-reports/02000000f82b/20260811-1644-s21-200t-pass-corrected.txt",
        "print_job_id": "TEST_PRINTER",
        "status_summary": "PASS - corrected operator disposition",
        "hashrate_ths": 197.326,
        "accepted": 203,
        "rejected": 0,
        "temps_c": "End-of-run chain 1 chip 54 thermal cutoff at 90 C; operator disposition PASS",
    },
    {
        "mac": "02:00:00:00:0E:B0",
        "mac_key": "020000002147",
        "ip": "192.0.2.56",
        "report_path": "/home/user/.openclaw/workspace/state/miner-reports/020000002147/20260811-1644-s21-200t-fail-hb2-corrected.txt",
        "print_job_id": "TEST_PRINTER",
        "status_summary": "FAIL - 1 hashboard, HB2/chain 2 localized thermal fault",
        "hashrate_ths": 0.0,
        "accepted": 386,
        "rejected": 0,
        "temps_c": "HB2/chain 2 chip 107 reached 90 C repeatedly; 11 shutdowns",
    },
]

with sqlite3.connect(DB) as db:
    inserted = []
    for item in REPORTS:
        report_text = Path(item["report_path"]).read_text(encoding="utf-8")
        cursor = db.execute(
            """INSERT INTO miner_reports (
                created_at, mac, mac_key, ip, model, firmware, worker_suffix,
                report_path, printer, print_job_id, status_summary, hashrate_ths,
                accepted, rejected, temps_c, fans_rpm, notes
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)""",
            (
                datetime.now().astimezone().isoformat(),
                item["mac"], item["mac_key"], item["ip"], "Antminer S21 200T",
                "MegaMiner VNish 1.2.7, preset 3480 watt ~ 200 TH",
                item["mac_key"], item["report_path"], "TEST_PRINTER",
                item["print_job_id"], item["status_summary"], item["hashrate_ths"],
                item["accepted"], item["rejected"], item["temps_c"],
                "All four fans passed firmware checks", report_text,
            ),
        )
        inserted.append(cursor.lastrowid)
    db.commit()
    for row_id in inserted:
        print(db.execute(
            "SELECT id, mac_key, report_path, print_job_id, status_summary FROM miner_reports WHERE id = ?",
            (row_id,),
        ).fetchone())
