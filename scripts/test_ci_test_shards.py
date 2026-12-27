"""Controls for the CI test splitter: no file may be lost, doubled or invented."""
from pathlib import Path
import tempfile
import unittest

from defusedxml import ElementTree as ET

import ci_test_shards as shards

CONFIG = """<phpunit><testsuites>
<testsuite name="Unit"><directory>tests/Unit</directory></testsuite>
<testsuite name="Feature"><directory>tests/Feature</directory></testsuite>
</testsuites><php><env name="KEEP" value="1"/></php></phpunit>"""


class Shards(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name).resolve()
        (self.root / "phpunit.xml").write_text(CONFIG, encoding="utf-8")
        for name in ["Unit/ATest", "Feature/BTest", "Feature/Deep/CTest", "Feature/Helper", "Browser/DTest"]:
            path = self.root / "tests" / (name + ".php")
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text("<?php\n", encoding="utf-8")
        self.files = ["tests/Feature/BTest.php", "tests/Feature/Deep/CTest.php", "tests/Unit/ATest.php"]

    def junit(self, *files):
        # The file attribute names a trait on purpose: the class decides.
        names = [f.removeprefix("tests/").removesuffix(".php").replace("/", "\\") for f in files]
        cases = "".join(f'<testcase class="Tests\\{n}" file="/ci/tests/Shared.php" time="1.5"/>' for n in names)
        path = self.root / f"junit-{len(list(self.root.glob('junit-*')))}.xml"
        path.write_text(f"<testsuites>{cases}</testsuites>", encoding="utf-8")
        return shards.reported(path)

    def test_files_come_from_phpunit_xml(self):
        self.assertEqual(shards.test_files(self.root), self.files)

    def test_missing_directory_is_refused(self):
        (self.root / "tests/Unit/ATest.php").unlink()
        with self.assertRaises(SystemExit):
            shards.test_files(self.root)

    def test_split_keeps_every_file_once_and_balances(self):
        files = [f"tests/{i}Test.php" for i in range(50)]
        timings = {"default": 1.0, "files": {files[0]: 20.0, files[1]: 20.0, "tests/GoneTest.php": 99.0}}
        parts = shards.split(files, 4, timings)
        self.assertEqual(sorted(f for part in parts for f in part), sorted(files))
        weights = [sum(timings["files"].get(f, 1.0) for f in part) for part in parts]
        self.assertLessEqual(max(weights) - min(weights), 1.0)
        self.assertEqual(parts, shards.split(files, 4, timings))

    def test_written_config_keeps_the_environment(self):
        shards.write_config(self.root, self.files[:2], "part.xml")
        tree = ET.parse(self.root / "part.xml")
        self.assertEqual([f.text for f in tree.iterfind("./testsuites/testsuite/file")], self.files[:2])
        self.assertEqual(len(tree.findall(".//directory")), 0)
        self.assertEqual(tree.find("./php/env").get("name"), "KEEP")

    def test_verify(self):
        a, b, c = self.files
        self.assertEqual(shards.verify(self.files, [self.junit(a, a), self.junit(b, c)]), [])
        self.assertEqual(shards.verify(self.files, [self.junit(a), self.junit(b)]), [f"never ran: {c}"])
        self.assertEqual(shards.verify(self.files, [self.junit(a, b), self.junit(b, c)]), [f"ran in 2 parts: {b}"])
        extra = "tests/Browser/DTest.php"
        self.assertEqual(shards.verify(self.files, [self.junit(a, b, c, extra)]), [f"not in the suite: {extra}"])


if __name__ == "__main__":
    unittest.main()
