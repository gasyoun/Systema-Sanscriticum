"""Regression: makejson.build_sections must preserve speech before headings and in headingless input."""

import sys
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))

import makejson  # noqa: E402


class BuildSectionsPrologueTest(unittest.TestCase):
    def test_dialog_before_first_heading_is_preserved_in_s0(self) -> None:
        tokens = [
            ("mode", "dialog", "host"),
            ("paragraph", "Вступление до заголовка"),
            ("heading", 2, "Первый раздел"),
            ("mode", "dialog", "host"),
            ("paragraph", "Основная часть"),
        ]

        sections = makejson.build_sections(tokens, 0, 0, 0)

        self.assertEqual(["s0", "s1"], [section["id"] for section in sections])
        self.assertEqual("Вступление до заголовка", sections[0]["content"][0]["turns"][0]["text"])
        self.assertEqual("Основная часть", sections[1]["content"][0]["turns"][0]["text"])

    def test_dialog_without_any_heading_is_preserved_in_s0(self) -> None:
        tokens = [
            ("mode", "dialog", "guest"),
            ("paragraph", "Транскрипт без заголовков"),
        ]

        sections = makejson.build_sections(tokens, 0, 0, 0)

        self.assertEqual(1, len(sections))
        self.assertEqual("s0", sections[0]["id"])
        self.assertEqual("guest", sections[0]["content"][0]["turns"][0]["role"])
        self.assertEqual("Транскрипт без заголовков", sections[0]["content"][0]["turns"][0]["text"])


if __name__ == "__main__":
    unittest.main()
