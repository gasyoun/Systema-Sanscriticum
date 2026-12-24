"""Pure linguistic lint regression with invented morphology and in-memory evidence."""
import tempfile
import unittest
from pathlib import Path
from types import SimpleNamespace
import unicodedata

from scripts.nkrya_gloss_lint import Evidence, Lemmatizer, lint_gloss


class FixtureTag:
    def __init__(self, pos):
        self.POS = pos
        self.grammemes = set()

    def __contains__(self, value):
        return value in self.grammemes


class FixtureMorph:
    known = {
        "ёлка": ("NOUN", "ёлка"),
        "ёлки": ("NOUN", "ёлка"),
        "май": ("NOUN", "май"),
        "дом": ("NOUN", "дом"),
        "и": ("CONJ", "и"),
    }

    def word_is_known(self, token):
        return token.lower() in self.known

    def parse(self, token):
        token = token.lower()
        pos, normal = self.known.get(token, ("NOUN", token))
        return [SimpleNamespace(tag=FixtureTag(pos), normal_form=normal)]


class GlossLintUnicodeTest(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.evidence = Evidence(Path(self.directory.name) / "absent.tsv", client=None, offline=True)
        for word, frequency in [("елка", "55"), ("май", "75"), ("дом", "90")]:
            key = f"freq|{word}|S"
            self.evidence.rows[key] = {"key": key, "ipm": frequency, "category": "4"}
        self.lemmatizer = Lemmatizer(FixtureMorph())

    def test_canonically_equivalent_russian_glosses_have_identical_analysis(self):
        for text in ["ёлка", "Ёлка", "май", "ёлки", "ёлка, май"]:
            with self.subTest(text=text):
                nfd = unicodedata.normalize("NFD", text)
                self.assertNotEqual(text, nfd)
                composed = lint_gloss(text, self.lemmatizer, self.evidence)
                decomposed = lint_gloss(nfd, self.lemmatizer, self.evidence)
                self.assertEqual(composed, decomposed)
        self.assertEqual(0, self.evidence.misses)
        self.assertEqual(0, self.evidence.live)
        self.assertFalse(self.evidence.path.exists())

    def test_nfc_dictionary_form_and_existing_evidence_rules_remain(self):
        word = lint_gloss("ёлка", self.lemmatizer, self.evidence)
        self.assertEqual(["ёлка:S:4:55.00"], word["tokens"])
        self.assertEqual("ok", word["status"])
        inflected = lint_gloss("ёлки", self.lemmatizer, self.evidence)
        self.assertEqual(["inflected"], inflected["flags"])
        self.assertEqual("ёлка", inflected["gloss_lemma"])
        phrase = lint_gloss("дом и май", self.lemmatizer, self.evidence)
        self.assertEqual(["phrase"], phrase["flags"])
        self.assertEqual("ok", phrase["status"])
        self.assertEqual(["дом:S:4:90.00", "май:S:4:75.00"], phrase["tokens"])
        self.assertEqual("not_russian", lint_gloss("dharma", self.lemmatizer, self.evidence)["status"])
        self.assertEqual("empty", lint_gloss(" ", self.lemmatizer, self.evidence)["status"])
        self.assertEqual(0, self.evidence.misses)
        self.assertEqual(0, self.evidence.live)
        self.assertFalse(self.evidence.path.exists())


if __name__ == "__main__":
    unittest.main()
