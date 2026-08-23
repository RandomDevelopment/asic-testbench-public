import json
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

import easy_miner_session_notify as notify


class EasyMinerSessionNotifyTests(unittest.TestCase):
    def test_resolve_accepts_session_id(self):
        listing = {
            "sessions": [
                {
                    "key": "agent:main:dashboard:abc",
                    "sessionId": "00000000-0000-4000-8000-000000000000",
                }
            ]
        }
        with patch.object(notify, "run_openclaw", return_value=listing):
            self.assertEqual(
                notify.resolve_session(
                    "00000000-0000-4000-8000-000000000000", "main"
                ),
                "agent:main:dashboard:abc",
            )

    def test_inject_retries_and_requires_message_id(self):
        with patch.object(
            notify,
            "run_openclaw",
            side_effect=[notify.NotifyError("busy"), {"ok": True, "messageId": "m1"}],
        ), patch.object(notify.time, "sleep"):
            result = notify.inject("agent:main:dashboard:abc", "done", "Easy", 2)
        self.assertEqual(result["messageId"], "m1")

    def test_terminal_message_includes_durable_and_pause_proof(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            (root / "final-report.json").write_text(
                json.dumps(
                    [
                        {
                            "ip": "192.0.2.86",
                            "serial_number": "SERIAL1",
                            "status": "PASS",
                            "sqlite_ready_fields": {"unit": "Bitmain Antminer S21 200T"},
                            "post_test_state": {
                                "verified_paused": True,
                                "hashrate": {"value": 0},
                            },
                        }
                    ]
                ),
                encoding="utf-8",
            )
            (root / "finalization-result.json").write_text(
                json.dumps(
                    {
                        "results": [
                            {
                                "ip": "192.0.2.86",
                                "status": "PASS",
                                "sqlite_row_id": 99,
                                "print_job_id": "Printer-100",
                                "print_verified": True,
                                "report_path": "/tmp/report.txt",
                                "sqlite_readback": {"status_summary": "PASS - PASS"},
                            }
                        ]
                    }
                ),
                encoding="utf-8",
            )
            message = notify.format_terminal(root, 0, "")
        self.assertIn("192.0.2.86: PASS", message)
        self.assertIn("SQLite row 99", message)
        self.assertIn("print job Printer-100, verified=true", message)
        self.assertIn("paused=true, 0 TH/s", message)


if __name__ == "__main__":
    unittest.main()
