"""Regression: AI section structure must split at paragraph starts inside multi-paragraph speech blocks."""

import sys
import types
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))

# The module imports the SDK for type annotations only; unit tests never call the API.
if "anthropic" not in sys.modules:
    sys.modules["anthropic"] = types.ModuleType("anthropic")

import ai  # noqa: E402


class ApplyStructureTest(unittest.TestCase):
    @staticmethod
    def lecture(content):
        return {
            "meta": {},
            "sections": [{
                "level": 2,
                "title": "Исходный раздел",
                "id": "s1",
                "timecodes": {},
                "content": content,
            }],
        }

    @staticmethod
    def speech(role, texts):
        return {
            "type": "speech",
            "role": role,
            "paragraphs": [{"t": i, "text": text} for i, text in enumerate(texts)],
        }

    @staticmethod
    def texts(section):
        return [
            paragraph["text"]
            for block in section["content"]
            if block.get("type") == "speech"
            for paragraph in block.get("paragraphs", [])
        ]

    def test_splits_a_multi_paragraph_speech_block_by_paragraph_index(self) -> None:
        lecture = self.lecture([self.speech("lecturer", ["P0", "P1", "P2", "P3"])])
        items = [{"t": i} for i in range(4)]
        proposed = [
            {"level": 2, "title": "A", "start_para": 0},
            {"level": 2, "title": "B", "start_para": 1},
        ]

        sections = ai._apply_structure(lecture, items, proposed)["sections"]

        self.assertEqual(["P0"], self.texts(sections[0]))
        self.assertEqual(["P1", "P2", "P3"], self.texts(sections[1]))
        self.assertEqual(["P0", "P1", "P2", "P3"], self.texts(sections[0]) + self.texts(sections[1]))

    def test_figure_stays_with_the_section_holding_its_preceding_paragraph(self) -> None:
        figure = {"type": "figure", "src": "x.jpg", "alt": "Fig", "caption": "Fig"}
        lecture = self.lecture([
            self.speech("lecturer", ["P0", "P1"]),
            figure,
            self.speech("lecturer", ["P2", "P3"]),
        ])
        items = [{"t": i} for i in range(4)]
        proposed = [
            {"level": 2, "title": "A", "start_para": 0},
            {"level": 2, "title": "B", "start_para": 1},
        ]

        content = ai._apply_structure(lecture, items, proposed)["sections"]

        self.assertEqual(["P0"], self.texts(content[0]))
        self.assertEqual(["P1", "P2", "P3"], self.texts(content[1]))
        self.assertEqual(["speech", "figure", "speech"], [block["type"] for block in content[1]["content"]])

    def test_missing_leading_section_start_does_not_drop_leading_paragraphs(self) -> None:
        lecture = self.lecture([self.speech("lecturer", ["P0", "P1", "P2", "P3"])])
        items = [{"t": i} for i in range(4)]
        proposed = [{"level": 2, "title": "B", "start_para": 2}]

        sections = ai._apply_structure(lecture, items, proposed)["sections"]

        self.assertEqual(["P0", "P1", "P2", "P3"], self.texts(sections[0]))

    def test_restructuring_reads_paragraphs_and_figures_from_all_existing_sections(self) -> None:
        figure = {"type": "figure", "src": "x.jpg", "alt": "Fig", "caption": "Fig"}
        lecture = {
            "meta": {},
            "sections": [
                {
                    "level": 2, "title": "Старая 1", "id": "s1", "timecodes": {},
                    "content": [self.speech("lecturer", ["P0", "P1"])],
                },
                {
                    "level": 2, "title": "Старая 2", "id": "s2", "timecodes": {},
                    "content": [self.speech("lecturer", ["P2"]), figure, self.speech("lecturer", ["P3"])],
                },
            ],
        }
        items = [{"t": i} for i in range(4)]
        proposed = [
            {"level": 2, "title": "A", "start_para": 0},
            {"level": 2, "title": "B", "start_para": 2},
        ]

        sections = ai._apply_structure(lecture, items, proposed)["sections"]

        self.assertEqual(["P0", "P1", "P2", "P3"], self.texts(sections[0]) + self.texts(sections[1]))
        self.assertEqual(["P0", "P1"], self.texts(sections[0]))
        self.assertEqual(["P2", "P3"], self.texts(sections[1]))
        self.assertEqual(1, sum(1 for block in sections[1]["content"] if block.get("type") == "figure"))


if __name__ == "__main__":
    unittest.main()
