import unittest
from unittest.mock import patch
from xml.etree import ElementTree as ET

import check_pr_changes as gate


@patch("builtins.print")
class ChangeChecks(unittest.TestCase):
    def test_hunk_ranges(self, _print):
        diff = "@@ -1 +2 @@\n@@ -3,4 +5,0 @@\n@@ -6,0 +7,2 @@"
        self.assertEqual(gate.changed_lines(diff), {2, 7, 8})

    def test_blob_limit(self, _print):
        for size, blocked in [(5242880, False), (5242881, True)]:
            with patch.object(gate, "git", side_effect=["asset.bin" + chr(0), f"100644 blob abc {size}\tasset.bin"]):
                self.assertEqual(gate.check("base"), blocked)

    def test_changed_statements_only(self, _print):
        for name, count, blocked in [
            ("Page", 7, False), ("Page", 6, True),
            ("Payment", 9, False), ("Payment", 8, True),
        ]:
            path = f"app/{name}.php"
            lines = "".join(f'<line type="stmt" num="{i}" count="{int(i <= count)}"/>' for i in range(1, 15))
            xml = ET.fromstring(f'<coverage><file name="{path}">{lines}</file></coverage>')
            with patch.object(gate, "git", side_effect=[path + chr(0), "@@ -0,0 +1,10 @@"]), \
                 patch.object(gate.ET, "parse", return_value=xml), patch.dict(gate.os.environ, GITHUB_STEP_SUMMARY=""):
                self.assertEqual(gate.check("base", "clover.xml"), blocked)


if __name__ == "__main__":
    unittest.main()
