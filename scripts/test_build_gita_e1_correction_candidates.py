#!/usr/bin/env python3
"""Exercise G5 classification through the CLI using only invented input files."""
import csv
import json
import sqlite3
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path


class GitaCandidateFormWhitespaceTest(unittest.TestCase):
    def test_internal_whitespace_is_multiword_without_changing_other_classifications(self):
        forms = [
            ("rama iti", "G5_gold_form_defect", "multi-word form field"),
            ("rama\u00a0iti", "G5_gold_form_defect", "multi-word form field"),
            ("rama\u202fiti", "G5_gold_form_defect", "multi-word form field"),
            ("rama\titi", "G5_gold_form_defect", "multi-word form field"),
            ("\u00a0rama\u202f", "G3_lemma_absent", "lemma rows in kosha: 0"),
            ("rama", "G3_lemma_absent", "lemma rows in kosha: 0"),
            ("rama / iti", "G5_gold_form_defect", "variant reading in form field"),
            ("ramah", "G5_gold_form_defect", "ASCII h typed for visarga ḥ"),
        ]
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            ledger = root / "synthetic.tsv"
            db = root / "synthetic.sqlite"
            manifest = root / "manifest.json"
            output = root / "review.tsv"
            util = root / "util"
            util.mkdir()

            # ASCII IAST forms in this fixture map unchanged to SLP1; the
            # synthetic empty DB ensures no linguistic corpus is consulted.
            (util / "sanskrit_util.py").write_text(
                "def to_slp1(text):\n    return text\n", encoding="utf-8"
            )
            with sqlite3.connect(db) as con:
                con.execute(
                    "CREATE TABLE inflections (form_slp1 TEXT, lemma_slp1 TEXT, "
                    "gcase TEXT, number TEXT, gender TEXT)"
                )

            with ledger.open("w", encoding="utf-8", newline="") as stream:
                writer = csv.DictWriter(
                    stream,
                    fieldnames=["verse", "form", "lemma", "gold_case_num_gender", "class", "kosha_analyses"],
                    delimiter="\t",
                )
                writer.writeheader()
                for index, (form, _, _) in enumerate(forms, 1):
                    writer.writerow({
                        "verse": f"fixture-{index}", "form": form, "lemma": "rama",
                        "gold_case_num_gender": "nom/sg/m", "class": "GAP", "kosha_analyses": "",
                    })
            manifest.write_text(
                json.dumps([{"id": "gita-inflection-qa", "rows": len(forms)}]),
                encoding="utf-8",
            )
            script = Path(__file__).with_name("build_gita_e1_correction_candidates.py").resolve()
            run = subprocess.run(
                [
                    sys.executable, str(script), "--ledger", str(ledger),
                    "--gold", str(root / "absent-gold.tsv"), "--manifest", str(manifest),
                    "--db", str(db), "--sanskrit-util", str(util), "--out", str(output),
                ],
                cwd=root, check=True, capture_output=True, text=True,
            )
            summary = json.loads(run.stdout)
            self.assertEqual(len(forms), summary["ledger_rows"])
            self.assertTrue(all(summary["checks"].values()))
            with output.open(encoding="utf-8", newline="") as stream:
                actual = list(csv.DictReader(stream, delimiter="\t"))
            self.assertEqual(len(forms), len(actual))
            for row, (form, candidate, evidence) in zip(actual, forms):
                with self.subTest(form=form):
                    self.assertEqual(form, row["form"])
                    self.assertEqual("GAP", row["ledger_class"])
                    self.assertEqual(candidate, row["candidate_class"])
                    self.assertEqual(evidence, row["evidence"])
                    self.assertEqual("", row["decision"])

            with sqlite3.connect(f"file:{db.as_posix()}?mode=ro", uri=True) as con:
                self.assertEqual(0, con.execute("SELECT COUNT(*) FROM inflections").fetchone()[0])


if __name__ == "__main__":
    unittest.main()
