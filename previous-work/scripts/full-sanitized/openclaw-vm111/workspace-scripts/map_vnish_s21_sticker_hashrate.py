#!/usr/bin/env python3
"""Map VNish S21 stock theoretical hashrate to the chassis sticker rating."""

from __future__ import annotations

import argparse
import json
import re
from decimal import Decimal, InvalidOperation, ROUND_HALF_UP


MAPPING_ID = "s21-vnish-theory-to-sticker-2026-08-14"
S21_THEORY_TO_STICKER = {
    Decimal("153.0"): 151,
    Decimal("190.2"): 188,
    Decimal("197.2"): 195,
    Decimal("202.6"): 200,
}


def normalize_model(value: str) -> str:
    normalized = re.sub(r"[^a-z0-9]", "", value.lower())
    for prefix in ("bitmainantminer", "antminer", "bitmain"):
        if normalized.startswith(prefix):
            return normalized[len(prefix) :]
    return normalized


def resolve(model: str, theory_ths: str) -> dict[str, object]:
    try:
        reported = Decimal(theory_ths)
    except InvalidOperation as exc:
        raise ValueError(f"invalid theoretical hashrate: {theory_ths}") from exc
    if not reported.is_finite() or reported <= 0:
        raise ValueError(f"invalid theoretical hashrate: {theory_ths}")

    normalized_model = normalize_model(model)
    rounded = reported.quantize(Decimal("0.1"), rounding=ROUND_HALF_UP)
    sticker = S21_THEORY_TO_STICKER.get(rounded) if normalized_model == "s21" else None
    return {
        "mapping_id": MAPPING_ID,
        "model": normalized_model,
        "reported_theory_ths": float(reported),
        "rounded_theory_ths": float(rounded),
        "sticker_ths": sticker,
        "matched": sticker is not None,
    }


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--model", required=True)
    parser.add_argument("--theory-ths", required=True)
    args = parser.parse_args()
    try:
        result = resolve(args.model, args.theory_ths)
    except ValueError as exc:
        raise SystemExit(str(exc))
    print(json.dumps(result, separators=(",", ":"), sort_keys=True))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
