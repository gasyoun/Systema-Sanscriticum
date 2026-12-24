#!/usr/bin/env python3
"""Exercise DOCX paragraph parsing with an entirely synthetic ZIP."""
import tempfile
import unittest
import zipfile
from pathlib import Path

from scripts.build_subhashita_srs_deck import docx_paras, parse_recordings_verses, ru_for_entry


class DocxParasTest(unittest.TestCase):
    def test_explicit_breaks_preserve_word_separation_and_inline_runs(self):
        xml = """<?xml version="1.0" encoding="UTF-8"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    <w:p>
      <w:r><w:t>1. ध</w:t></w:r>
      <w:r><w:t>र्मो</w:t><w:tab/><w:t>रक्षति</w:t></w:r>
    </w:p>
    <w:p>
      <w:r><w:t>रक्षितः</w:t><w:br/><w:t>सदा</w:t></w:r>
    </w:p>
    <w:p>
      <w:r><w:t>два</w:t><w:br/><w:t>слова</w:t><w:cr/><w:t>ещё</w:t></w:r>
    </w:p>
    <w:p><w:r><w:t xml:space="preserve">  </w:t><w:tab/></w:r></w:p>
    <w:p>
      <w:r><w:t xml:space="preserve">раз </w:t><w:t>два</w:t></w:r>
    </w:p>
  </w:body>
</w:document>"""
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "synthetic.docx"
            with zipfile.ZipFile(path, "w") as archive:
                archive.writestr("word/document.xml", xml)
            paragraphs = docx_paras(path)

        self.assertEqual(paragraphs, [
            "1. धर्मो रक्षति", "रक्षितः सदा", "два слова ещё", "раз два",
        ])
        self.assertEqual(parse_recordings_verses(paragraphs), {
            1: "धर्मो रक्षति रक्षितः सदा",
        })

    def test_russian_translation_stops_at_next_explicit_entry(self):
        cases = [
            (["मूलम्", "धर्मः", "तात्पर्यम्", "Первый перевод.",
              "मूलम्", "कर्म", "तात्पर्यम्", "Второй перевод."],
             "Первый перевод."),
            (["मूलम्", "धर्मः", "तात्पर्यम्", "Первый перевод.",
              "____", "Примечание первого.",
              "मूलम्", "कर्म", "तात्पर्यम्", "Второй перевод."],
             "Первый перевод. Примечание первого."),
            (["मूलम्", "धर्मः", "तात्पर्यम्", "Первый перевод.",
              "____", "Примечание первого."],
             "Первый перевод. Примечание первого."),
            (["मूलम्", "धर्मः", "तात्पर्यम्",
              "मूलम्", "कर्म", "तात्पर्यम्", "Второй перевод."],
             None),
        ]
        for paragraphs, expected in cases:
            with self.subTest(paragraphs=paragraphs):
                self.assertEqual(ru_for_entry(paragraphs, 0), expected)


if __name__ == "__main__":
    unittest.main()
