#!/usr/bin/env python3
"""Synthetic CSV validation parity with the Anki importer's optional UTF-8 BOM."""
import json
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path


SCRIPT = Path(__file__).with_name("anki_export_validate.py")


class AnkiExportBomTest(unittest.TestCase):
    def run_validator(self, encoding, quoted=False, missing_header=False):
        with tempfile.TemporaryDirectory() as root:
            directory = Path(root)
            manifest = {
                "course_id": "fixture",
                "course_name": "Synthetic",
                "columns": {
                    "devanagari": "word",
                    "iast": "roman",
                    "translation": "meaning",
                },
                "levels": [{"index": 1, "name": "Fixture", "file": "one.csv"}],
            }
            (directory / "manifest.json").write_text(json.dumps(manifest), encoding="utf-8")
            headers = ["word", "roman", "other" if missing_header else "meaning"]
            header = ",".join(f'"{item}"' if quoted else item for item in headers)
            (directory / "one.csv").write_text(
                header + '\nधर्मः,dharmaḥ,"invented, gloss"\n', encoding=encoding
            )
            return subprocess.run(
                [sys.executable, str(SCRIPT), root],
                capture_output=True,
                text=True,
                check=False,
            )

    def test_optional_bom_with_plain_or_quoted_headers_is_accepted(self):
        for encoding in ("utf-8", "utf-8-sig"):
            for quoted in (False, True):
                with self.subTest(encoding=encoding, quoted=quoted):
                    result = self.run_validator(encoding, quoted)
                    self.assertEqual(0, result.returncode, result.stderr)
                    self.assertIn("1 level(s), 1 row(s)", result.stdout)
                    self.assertEqual("", result.stderr)

    def test_missing_header_is_still_rejected_with_or_without_bom(self):
        for encoding in ("utf-8", "utf-8-sig"):
            for quoted in (False, True):
                with self.subTest(encoding=encoding, quoted=quoted):
                    result = self.run_validator(encoding, quoted, missing_header=True)
                    self.assertEqual(1, result.returncode)
                    self.assertIn("missing header 'meaning'", result.stderr)
                    self.assertNotIn("OK:", result.stdout)


if __name__ == "__main__":
    unittest.main()
