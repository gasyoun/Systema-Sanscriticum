"""Regression: makejson2 must preserve paragraphs even when no role token precedes them."""

import sys
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))

import makejson2  # noqa: E402


class DefaultRoleSpeechTest(unittest.TestCase):
    def test_paragraph_without_role_under_a_heading_is_preserved(self) -> None:
        sections = makejson2.build_sections([
            ("heading", 2, "Первый раздел", 0),
            ("para", None, "Текст без маркера роли"),
        ])

        self.assertEqual(1, len(sections))
        self.assertEqual("Текст без маркера роли", sections[0]["content"][0]["paragraphs"][0]["text"])
        self.assertEqual("", sections[0]["content"][0]["role"])

    def test_headingless_paragraph_without_role_is_preserved_in_s0(self) -> None:
        sections = makejson2.build_sections([
            ("para", None, "Строка без заголовка и роли"),
        ])

        self.assertEqual(1, len(sections))
        self.assertEqual("s0", sections[0]["id"])
        self.assertEqual("Строка без заголовка и роли", sections[0]["content"][0]["paragraphs"][0]["text"])
        self.assertEqual("", sections[0]["content"][0]["role"])


if __name__ == "__main__":
    unittest.main()
