"""Regression: json_to_txt must read current speech blocks and convert absolute section times back to raw."""

import json
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))

import json_to_txt  # noqa: E402


class JsonToTxtTest(unittest.TestCase):
    @staticmethod
    def convert(payload: dict) -> str:
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            src = root / "lecture.json"
            out = root / "lecture.txt"
            src.write_text(json.dumps(payload, ensure_ascii=False), encoding="utf-8")

            json_to_txt.convert(str(src), str(out))

            return out.read_text(encoding="utf-8")

    @staticmethod
    def meta(yt_offset: int = 0) -> dict:
        return {
            "course": "Курс",
            "lesson_title": "Занятие",
            "title": "Лекция",
            "lecturer": "Лектор",
            "lesson_number": 1,
            "organization": "ОРС",
            "period": "2026",
            "date_display": "1 января 2027",
            "host": "Ведущий",
            "video": {"youtube": "https://youtu.be/sXqKO4cI7R0"},
            "yt_offset": yt_offset,
            "rt_offset": yt_offset,
            "au_offset": yt_offset,
        }

    def test_speech_blocks_are_written_and_offsets_are_restored(self) -> None:
        payload = {
            "meta": self.meta(50),
            "sections": [{
                "id": "s1",
                "level": 2,
                "title": "Раздел",
                "timecodes": {"yt": 67, "rt": 67, "au": 67},
                "content": [{
                    "type": "speech",
                    "role": "lecturer",
                    "paragraphs": [{"t_yt": 67, "t_rt": 67, "t_au": 67, "text": "Текст лекции"}],
                }],
            }],
        }

        text = self.convert(payload)

        self.assertIn("<h2>Раздел</h2>", text)
        self.assertIn("<time>17</time>", text)
        self.assertNotIn("<time>67</time>", text)
        self.assertIn("[Лектор]", text)
        self.assertIn("Текст лекции", text)
        self.assertRegex(text, r"yt_offset:\s+50")
        self.assertRegex(text, r"rt_offset:\s+50")
        self.assertRegex(text, r"au_offset:\s+50")

    def test_legacy_text_and_dialog_blocks_are_still_written(self) -> None:
        payload = {
            "meta": self.meta(),
            "sections": [{
                "id": "s1",
                "level": 2,
                "title": "Раздел",
                "timecodes": {"yt": 11, "rt": 11, "au": 11},
                "content": [
                    {"type": "text", "role": "lecturer", "paragraphs": ["Лекционный текст"]},
                    {"type": "dialog", "turns": [{"role": "host", "text": "Реплика ведущего"}]},
                ],
            }],
        }

        text = self.convert(payload)

        self.assertIn("[Лекция]", text)
        self.assertIn("Лекционный текст", text)
        self.assertIn("[Ведущий]", text)
        self.assertIn("Реплика ведущего", text)


if __name__ == "__main__":
    unittest.main()
