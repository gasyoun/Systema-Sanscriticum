"""Regression: extract.parse_section_content must read the template's direct dialog-turn blocks."""

import sys
import unittest
from pathlib import Path

from bs4 import BeautifulSoup

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))

import extract  # noqa: E402


DIALOG_TURN = (
    '<div class="dialog-turn" data-block-type="speech">'
    '<div class="dialog-speaker">ЛЕКТОР</div>'
    '<div class="dialog-text"><p><span class="para-text">Текст лекции</span></p></div>'
    '</div>'
)


class ExtractDialogTest(unittest.TestCase):
    def test_direct_dialog_turn_is_extracted(self) -> None:
        soup = BeautifulSoup(DIALOG_TURN, "html.parser")

        blocks = extract.parse_section_content([soup.find("div", class_="dialog-turn")])

        self.assertEqual(1, len(blocks))
        self.assertEqual("dialog", blocks[0]["type"])
        self.assertEqual("lecturer", blocks[0]["turns"][0]["role"])
        self.assertEqual("Текст лекции", blocks[0]["turns"][0]["text"])

    def test_legacy_dialog_wrapper_is_still_extracted(self) -> None:
        soup = BeautifulSoup('<div class="dialog">' + DIALOG_TURN + '</div>', "html.parser")

        blocks = extract.parse_section_content([soup.find("div", class_="dialog")])

        self.assertEqual(1, len(blocks))
        self.assertEqual("dialog", blocks[0]["type"])
        self.assertEqual("Текст лекции", blocks[0]["turns"][0]["text"])


if __name__ == "__main__":
    unittest.main()
