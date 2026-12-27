#!/usr/bin/env python3
"""Offline synthetic fixtures for the documented ligature probe metric contract."""

import json
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path


SCRIPT = Path(__file__).with_name("ligature_mastery_eval.py")
USERS = ("a", "b", "c", "d", "e", "f", "g")


class LigatureMasteryEvalTest(unittest.TestCase):
    def probes(self):
        return [
            {
                "pair_id": "fixture",
                "probe": "fixture",
                "correct": correct,
                "is_twins": twins,
                "u": user,
                "created_at": "2000-01-01",
            }
            for user, twins, correct in (
                ("a", True, True),
                ("a", False, False),  # positive individual M3
                ("b", True, False),
                ("b", False, True),  # negative individual M3
                # c has no probes
                ("d", True, True),  # no control
                ("e", False, True),  # no twins
                ("f", True, True),
                ("f", False, True),  # zero, but measured M3
                ("g", True, False),
                ("g", False, False),  # M3 zero, M1/M2 below threshold
            )
        ]

    def run_eval(self, probes, iast="kt"):
        snapshot = {
            "meta": {"exported_at": "2000-01-01"},
            "decks": [{"id": 1, "slug": "fixture-ligature"}],
            "ligature_cards": [],
            "review_logs": [
                {
                    "u": user,
                    "deck_id": 1,
                    "card_id": index,
                    "scheduled_days": 21,
                    "rating": 1 if user == "g" else 3,
                }
                for index, user in enumerate(USERS, 1)
            ],
            "twins_probes": probes,
        }
        with tempfile.TemporaryDirectory() as root:
            directory = Path(root)
            snapshot_path = directory / "fixture.json"
            content_path = directory / "fixture.js"
            snapshot_path.write_text(json.dumps(snapshot), encoding="utf-8")
            content_path.write_text(
                f'const fixture = [{{ rank: 1, devanagari: "क्त", iast: "{iast}" }}];',
                encoding="utf-8",
            )
            return subprocess.run(
                [
                    sys.executable, str(SCRIPT), "--snapshot", str(snapshot_path),
                    "--content", str(content_path), "--json",
                ],
                capture_output=True,
                text=True,
                check=False,
            )

    def assert_review_totals_unchanged(self, result):
        expected = {"value": 6 / 7, "num": 6, "den": 7}
        for metric in ("m1_retention_21d", "m2_recognition_accuracy"):
            self.assertEqual(expected, result[metric]["ligature"])
            self.assertEqual(expected, result[metric]["pilot_all"])

    def test_documented_probes_and_individual_m3_with_aggregate_unchanged(self):
        for extra_rating in (False, True):
            with self.subTest(extra_rating=extra_rating):
                probes = self.probes()
                if extra_rating:
                    for probe in probes:
                        probe["rating"] = 3  # review ratings do not describe these probes
                output = self.run_eval(probes)
                self.assertEqual(0, output.returncode, output.stderr)
                result = json.loads(output.stdout)
                self.assert_review_totals_unchanged(result)
                self.assertEqual(
                    {
                        "value": 0.0,
                        "twins": {"value": 0.6, "num": 3, "den": 5},
                        "control": {"value": 0.6, "num": 3, "den": 5},
                    },
                    result["m3_twins_delta"],
                )
                self.assertEqual(2, result["ligature_mastered_users"]["count"])
                self.assertEqual(7, result["ligature_mastered_users"]["denominator"])
                self.assertEqual(0, result["harm_false_canonical_forms"]["count"])

    def test_probe_only_user_does_not_enlarge_mastery_and_negative_pool_does_not_mask_local_success(self):
        probes = self.probes()
        for twins in (True, False):
            probes.extend(
                {
                    "pair_id": "fixture",
                    "probe": "fixture",
                    "correct": not twins,
                    "is_twins": twins,
                    "u": "probe-only",
                    "created_at": "2000-01-01",
                }
                for _ in range(2)
            )
        output = self.run_eval(probes)
        self.assertEqual(0, output.returncode, output.stderr)
        result = json.loads(output.stdout)
        self.assert_review_totals_unchanged(result)
        self.assertEqual(
            {
                "value": 3 / 7 - 5 / 7,
                "twins": {"value": 3 / 7, "num": 3, "den": 7},
                "control": {"value": 5 / 7, "num": 5, "den": 7},
            },
            result["m3_twins_delta"],
        )
        self.assertEqual(2, result["ligature_mastered_users"]["count"])
        self.assertEqual(7, result["ligature_mastered_users"]["denominator"])

    def test_absence_is_not_zero_delta(self):
        output = self.run_eval([])
        self.assertEqual(0, output.returncode, output.stderr)
        result = json.loads(output.stdout)
        self.assert_review_totals_unchanged(result)
        empty = {"value": None, "num": 0, "den": 0}
        self.assertEqual({"value": None, "twins": empty, "control": empty}, result["m3_twins_delta"])
        self.assertEqual(0, result["ligature_mastered_users"]["count"])
        self.assertEqual(7, result["ligature_mastered_users"]["denominator"])

    def test_invalid_probe_boolean_fails_clearly(self):
        for invalid in (None, 1, "false"):
            with self.subTest(invalid=invalid):
                probes = self.probes()
                probes[0]["correct"] = invalid
                output = self.run_eval(probes)
                self.assertNotEqual(0, output.returncode)
                self.assertIn("twins_probes.correct must be boolean", output.stderr)
                self.assertNotIn("Traceback", output.stderr)
                self.assertEqual("", output.stdout)

    def test_harm_canary_remains_independent(self):
        output = self.run_eval([], iast="incorrect")
        self.assertEqual(2, output.returncode, output.stderr)
        result = json.loads(output.stdout)
        self.assertEqual(1, result["harm_false_canonical_forms"]["count"])
        self.assertEqual(1, result["harm_false_canonical_forms"]["denominator"])


if __name__ == "__main__":
    unittest.main()
