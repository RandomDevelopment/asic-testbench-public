import sqlite3
from datetime import datetime
from pathlib import Path

db_path = Path("/home/user/.openclaw/workspace/state/miner-reports/miner_reports.sqlite3")
report_path = Path("/home/user/.openclaw/workspace/state/miner-reports/02000000012f/20260812-1323-s21-200t-machine-runtime-fail-report.txt")

with sqlite3.connect(db_path) as db:
    cursor = db.execute(
        """INSERT INTO miner_reports (
            created_at, mac, mac_key, ip, model, firmware, worker_suffix,
            report_path, printer, print_job_id, status_summary, hashrate_ths,
            accepted, rejected, temps_c, fans_rpm, notes
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)""",
        (
            datetime.now().astimezone().isoformat(),
            "02:00:00:00:87:C1",
            "02000000012f",
            "192.0.2.171",
            "Antminer S21 200T",
            "MegaMiner VNish 1.3.3",
            "02000000012f",
            str(report_path),
            "TEST_PRINTER",
            "TEST_PRINTER",
            "FAIL - whole-machine low hashrate; no single bad HB isolated",
            112.042734,
            96,
            0,
            "Boards 49 C; chip inlet 54-56 C, outlet 64-69 C",
            "4080 / 4110 / 4410 / 4290 RPM",
            report_path.read_text(encoding="utf-8"),
        ),
    )
    row_id = cursor.lastrowid
    db.commit()
    print(db.execute(
        "SELECT id, mac_key, report_path, print_job_id, status_summary FROM miner_reports WHERE id = ?",
        (row_id,),
    ).fetchone())
