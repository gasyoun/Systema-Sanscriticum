"""CLI contract regression tests using only synthetic Anki export fixtures."""
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest


SCRIPT = Path(__file__).with_name("anki_export_validate.py")


class AnkiExportValidatorTest(unittest.TestCase):
    def manifest(self):
        return {
            "course_id": "synthetic",
            "course_name": "Synthetic course",
            "columns": {"iast": "word", "translation": "meaning"},
            "levels": [{"index": 1, "name": "Synthetic level", "file": "one.csv"}],
        }

    def run_validator(self, manifest):
        with tempfile.TemporaryDirectory() as root:
            directory = Path(root)
            (directory / "manifest.json").write_text(json.dumps(manifest), encoding="utf-8")
            (directory / "one.csv").write_text("word,meaning\ndharma,example\n", encoding="utf-8")
            return subprocess.run(
                [sys.executable, str(SCRIPT), root], capture_output=True, text=True, check=False
            )

    def assert_rejected(self, manifest, message):
        result = self.run_validator(manifest)
        self.assertEqual(1, result.returncode)
        self.assertIn("FAIL: " + message, result.stderr)
        self.assertNotIn("Traceback", result.stderr)
        self.assertNotIn("OK:", result.stdout)

    def test_valid_export(self):
        result = self.run_validator(self.manifest())
        self.assertEqual(0, result.returncode)
        self.assertIn("1 level(s), 1 row(s)", result.stdout)
        self.assertEqual("", result.stderr)

    def test_top_level_non_object(self):
        for value in (None, 42, [], "course_id"):
            with self.subTest(value=value):
                self.assert_rejected(value, "manifest.json must be a JSON object")

    def test_non_object_level(self):
        for value in (None, 42, [], "index name file"):
            with self.subTest(value=value):
                manifest = self.manifest()
                manifest["levels"] = [value]
                self.assert_rejected(manifest, "manifest.levels entries must be objects")

    def test_non_string_or_empty_level_file(self):
        for value in (None, 42, [], "", "  "):
            with self.subTest(value=value):
                manifest = self.manifest()
                manifest["levels"][0]["file"] = value
                self.assert_rejected(manifest, "level file must be a non-empty string")

    def test_non_string_or_empty_column_header(self):
        for value in (None, 42, [], {}, "", "  "):
            with self.subTest(value=value):
                manifest = self.manifest()
                manifest["columns"] = {"iast": value}
                self.assert_rejected(manifest, "manifest.columns values must be non-empty CSV header strings")


if __name__ == "__main__":
    unittest.main()
