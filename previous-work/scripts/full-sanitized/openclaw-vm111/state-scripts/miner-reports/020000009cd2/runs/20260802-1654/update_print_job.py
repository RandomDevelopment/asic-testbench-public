import json
import sqlite3

db_path = "/home/user/.openclaw/workspace/state/miner-reports/miner_reports.sqlite3"
row_id = 22
job_id = "TEST_PRINTER"

with sqlite3.connect(db_path) as db:
    db.execute(
        "UPDATE miner_reports SET print_job_id = ? WHERE id = ?",
        (job_id, row_id),
    )
    db.commit()
    row = db.execute(
        "SELECT id, mac_key, report_path, status_summary, hashrate_ths, print_job_id FROM miner_reports WHERE id = ?",
        (row_id,),
    ).fetchone()

print(json.dumps({"row": row}))
