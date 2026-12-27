import os
from io import BytesIO
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

from defusedxml import ElementTree as ET
from defusedxml.common import DTDForbidden

import check_pr_changes as gate


@patch("builtins.print")
class ChangeChecks(unittest.TestCase):
    def test_hunk_ranges(self, _print):
        diff = "@@ -1 +2 @@\n@@ -3,4 +5,0 @@\n@@ -6,0 +7,2 @@"
        self.assertEqual(gate.changed_lines(diff), {2, 7, 8})

    def test_refuse_doctype(self, _print):
        report = BytesIO(b"<!DOCTYPE coverage><coverage/>")
        with patch.object(gate, "git", return_value=""), self.assertRaises(DTDForbidden):
            gate.check("base", report)

    def test_rename_only_does_not_count_existing_uncovered_lines(self, _print):
        with tempfile.TemporaryDirectory() as root, patch.dict(os.environ, GITHUB_STEP_SUMMARY=""):
            previous = os.getcwd()
            try:
                os.chdir(root)
                gate.git("init", "--quiet")
                Path("app").mkdir()
                Path("app/Old.php").write_text("<?php\nreturn 1;\n")
                gate.git("add", "app")
                commit = ("-c", "user.name=CI", "-c", "user.email=ci@example.invalid", "commit", "-qm")
                gate.git(*commit, "base")
                gate.git("mv", "app/Old.php", "app/New.php")
                gate.git(*commit, "rename")
                report = BytesIO(b'<coverage><file name="app/New.php"><line type="stmt" num="2" count="0"/></file></coverage>')
                self.assertFalse(gate.check("HEAD^", report))
                Path("app/New.php").write_text("<?php\nreturn 2;\n")
                gate.git("add", "app")
                gate.git(*commit, "change")
                report.seek(0)
                self.assertTrue(gate.check("HEAD^^", report))
            finally:
                os.chdir(previous)

    def test_blob_limit(self, _print):
        for size, blocked in [(5242880, False), (5242881, True)]:
            with patch.object(gate, "git", side_effect=["A\0asset.bin\0", f"100644 blob abc {size}\tasset.bin"]):
                self.assertEqual(gate.check("base"), blocked)

    def test_changed_statements_only(self, _print):
        for name, count, blocked in [
            ("Page", 7, False), ("Page", 6, True),
            ("Payment", 9, False), ("Payment", 8, True),
        ]:
            path = f"app/{name}.php"
            lines = "".join(f'<line type="stmt" num="{i}" count="{int(i <= count)}"/>' for i in range(1, 15))
            xml = ET.fromstring(f'<coverage><file name="{path}">{lines}</file></coverage>')
            with patch.object(gate, "git", side_effect=["M\0" + path + chr(0), "@@ -0,0 +1,10 @@"]), \
                 patch.object(gate.ET, "parse", return_value=xml), patch.dict(gate.os.environ, GITHUB_STEP_SUMMARY=""):
                self.assertEqual(gate.check("base", "clover.xml"), blocked)

    def test_statement_covered_by_any_report_counts(self, _print):
        def report(covered):
            lines = "".join(f'<line type="stmt" num="{i}" count="{int(i in covered)}"/>' for i in range(1, 11))
            return BytesIO(f'<coverage><file name="app/Page.php">{lines}</file></coverage>'.encode())

        # 4 + 3 different statements reach the 70% only together; the same 4
        # twice must stay 4, not become 8.
        for second, blocked in [({5, 6, 7}, False), ({1, 2, 3, 4}, True)]:
            with patch.object(gate, "git", side_effect=["M\0app/Page.php\0", "@@ -0,0 +1,10 @@"]), \
                 patch.dict(gate.os.environ, GITHUB_STEP_SUMMARY=""):
                self.assertEqual(gate.check("base", report({1, 2, 3, 4}), report(second)), blocked)


if __name__ == "__main__":
    unittest.main()
