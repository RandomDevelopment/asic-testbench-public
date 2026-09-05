#!/usr/bin/env python3
"""Thin wrapper so the documented `python3 tests/scripts/validate-fixtures.py`
entry point operates on the fixture corpus in tests/fixtures/ instead of the
scripts directory it happens to live in. The real validator is maintained once,
in tests/fixtures/scripts/validate-fixtures.py."""

import runpy
import sys
from pathlib import Path

REAL_VALIDATOR = Path(__file__).resolve().parent.parent / "fixtures" / "scripts" / "validate-fixtures.py"

if __name__ == "__main__":
    runpy.run_path(str(REAL_VALIDATOR), run_name="__main__")
    sys.exit(0)
