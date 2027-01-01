"""Regression: build_sections must not drop speech before the first heading or without headings."""

import sys
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))

import makejson2  # noqa: E402


class BuildSectionsPrologueTest(unittest.TestCase):
    def test_speech_before_first_heading_is_preserved_in_s0(self) -> None:
        tokens = [
            ("role", "host"),
            ("para", None, "Вступление до заголовка"),
            ("heading", 2, "Первый раздел", None),
            ("role", "host"),
            ("para", None, "Основная часть"),
        ]

        sections = makejson2.build_sections(tokens)

        self.assertEqual(["s0", "s1"], [section["id"] for section in sections])
        self.assertEqual("Вступление до заголовка", sections[0]["content"][0]["paragraphs"][0]["text"])
        self.assertEqual("Основная часть", sections[1]["content"][0]["paragraphs"][0]["text"])

    def test_speech_without_any_heading_is_preserved_in_s0(self) -> None:
        tokens = [
            ("role", "guest"),
            ("para", None, "Транскрипт без заголовков"),
        ]

        sections = makejson2.build_sections(tokens)

        self.assertEqual(1, len(sections))
        self.assertEqual("s0", sections[0]["id"])
        self.assertEqual("guest", sections[0]["content"][0]["role"])
        self.assertEqual("Транскрипт без заголовков", sections[0]["content"][0]["paragraphs"][0]["text"])


if __name__ == "__main__":
    unittest.main()
