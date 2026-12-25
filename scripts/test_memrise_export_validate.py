"""Offline regression tests for Memrise level completeness; no importer or network."""

import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest


VALIDATOR = Path(__file__).with_name("memrise_export_validate.py")


class MemriseExportValidateTest(unittest.TestCase):
    def run_validator(self, level: str | None) -> subprocess.CompletedProcess:
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            (directory / "manifest.json").write_text(json.dumps({
                "course_id": 123,
                "course_name": "Synthetic course",
                "columns": {"iast": "term", "translation": "gloss"},
                "levels": [{"file": "level_01.csv"}],
            }), encoding="utf-8")
            if level is not None:
                (directory / "level_01.csv").write_bytes(level.encode("utf-8"))
            return subprocess.run(
                [sys.executable, str(VALIDATOR), str(directory)],
                capture_output=True, text=True, encoding="utf-8", check=False,
            )

    def test_levels_without_data_are_rejected(self):
        for level in (
            "term,gloss\n",
            "term,gloss\n\n",
            "term,gloss\n,\n",
            'term,gloss\n"  ","\t"\n',
            "term,gloss,extra\n,,unmapped\n",
            'term,gloss\n\n,"  "\n"",\n',
        ):
            with self.subTest(level=level):
                result = self.run_validator(level)
                self.assertEqual(1, result.returncode, result.stdout + result.stderr)
                self.assertIn("zero data rows", result.stderr)

    def test_levels_with_data_are_accepted(self):
        for level in (
            "term,gloss\nnamaḥ,поклон\n",
            "term,gloss\n\n0,\n",
            "term,gloss\n,0\n",
            'term,gloss\n,"строка\nпереноса"\n',
            "extra,gloss,term\nunmapped,,nāma\n",
            "term,gloss\n,\nnāma,имя\n",
        ):
            with self.subTest(level=level):
                result = self.run_validator(level)
                self.assertEqual(0, result.returncode, result.stdout + result.stderr)
                self.assertIn("matches the manifest contract", result.stdout)

    def test_existing_file_and_header_checks_remain(self):
        for level, error in (
            (None, "level file declared in manifest not found"),
            ("", "is empty (no header row)"),
            ("term,wrong\nnāma,имя\n", "missing manifest-declared"),
            ("\ufeffterm,gloss\nnāma,имя\n", "missing manifest-declared"),
        ):
            with self.subTest(level=level):
                result = self.run_validator(level)
                self.assertEqual(1, result.returncode, result.stdout + result.stderr)
                self.assertIn(error, result.stderr)


if __name__ == "__main__":
    unittest.main()
