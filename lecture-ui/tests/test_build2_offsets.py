"""Regression: build2 must not double-apply offsets to absolute section times or add them to paragraph t."""

import sys
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))

import build2  # noqa: E402


class Build2OffsetTest(unittest.TestCase):
    def test_enrich_keeps_absolute_section_timecodes_and_normalizes_paragraph_to_raw(self) -> None:
        lecture = {
            "meta": {
                "video": {
                    "youtube": "https://youtu.be/sXqKO4cI7R0",
                    "rutube": "https://rutube.ru/video/c0134b48116d9f6b0c01d109447f983e/",
                },
                "yt_offset": 50,
                "rt_offset": 50,
                "au_offset": 50,
            },
            "sections": [{
                "id": "s1",
                "level": 2,
                "title": "Секция",
                "timecodes": {"yt": 67, "rt": 67, "au": 67},
                "content": [{
                    "type": "speech",
                    "role": "lecturer",
                    "paragraphs": [{"t_yt": 67, "t_rt": 67, "t_au": 67, "text": "Абзац"}],
                }],
            }],
        }

        enriched = build2.enrich(lecture)
        section = enriched["sections"][0]

        self.assertTrue(section["_yt_url"].endswith("t=67"), section["_yt_url"])
        self.assertEqual("1:07", section["_yt_time"])
        self.assertTrue(section["_rt_url"].endswith("t=67"), section["_rt_url"])
        self.assertEqual("1:07", section["_rt_time"])
        self.assertEqual(17, section["content"][0]["paragraphs"][0]["t"])


if __name__ == "__main__":
    unittest.main()
