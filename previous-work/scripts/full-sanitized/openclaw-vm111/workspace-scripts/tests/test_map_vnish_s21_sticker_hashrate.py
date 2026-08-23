#!/usr/bin/env python3

import sys
import unittest
from pathlib import Path


sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from map_vnish_s21_sticker_hashrate import resolve  # noqa: E402


class StickerHashrateMapTests(unittest.TestCase):
    def test_spreadsheet_rows(self):
        expected = {
            "153.0": 151,
            "190.2": 188,
            "197.2": 195,
            "202.6": 200,
        }
        for theory, sticker in expected.items():
            with self.subTest(theory=theory):
                self.assertEqual(resolve("S21", theory)["sticker_ths"], sticker)

    def test_live_pair_values(self):
        self.assertEqual(resolve("Antminer S21", "202.577")["sticker_ths"], 200)
        self.assertEqual(resolve("S21", "190.175")["sticker_ths"], 188)

    def test_unmapped_value_is_not_guessed(self):
        result = resolve("S21", "191.0")
        self.assertFalse(result["matched"])
        self.assertIsNone(result["sticker_ths"])

    def test_other_models_are_not_mapped(self):
        self.assertIsNone(resolve("S19", "202.6")["sticker_ths"])


if __name__ == "__main__":
    unittest.main()
