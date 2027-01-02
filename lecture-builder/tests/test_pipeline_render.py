"""Regression: pipeline.render must normalize legacy content blocks and offset paragraph timestamps."""

import json
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))

import pipeline  # noqa: E402


class RenderNormalizationTest(unittest.TestCase):
    @staticmethod
    def render_payload(payload: dict) -> str:
        with tempfile.TemporaryDirectory() as temp:
            work = Path(temp)
            (work / "data.json").write_text(json.dumps(payload, ensure_ascii=False), encoding="utf-8")

            pipeline.render(work)

            return (work / "output" / "lecture.html").read_text(encoding="utf-8")

    @staticmethod
    def payload(content: list, **meta_overrides) -> dict:
        meta = pipeline.default_meta()
        meta.update(meta_overrides)
        return {
            "meta": meta,
            "sections": [{
                "level": 2,
                "title": "Секция",
                "id": "s1",
                "timecodes": {"yt": 0, "rt": 0, "au": 0},
                "content": content,
            }],
        }

    def test_render_keeps_legacy_dialog_text_and_interjection_blocks(self) -> None:
        payload = self.payload([
            {"type": "dialog", "turns": [{"role": "host", "text": "Строка диалога один"}]},
            {"type": "text", "role": "lecturer", "paragraphs": ["Текстовый абзац"]},
            {"type": "interjection", "speaker": "host", "text": "Реплика ведущего"},
        ])

        html = self.render_payload(payload)

        self.assertIn("Строка диалога один", html)
        self.assertIn("Текстовый абзац", html)
        self.assertIn("Реплика ведущего", html)

    def test_offset_speech_paragraph_still_gets_a_timecode(self) -> None:
        payload = self.payload(
            [{
                "type": "speech",
                "role": "lecturer",
                "paragraphs": [{"t_yt": 67, "t_rt": 67, "t_au": 67, "text": "Абзац с офсетом"}],
            }],
            yt_offset=50,
            rt_offset=50,
            au_offset=50,
        )
        payload["sections"][0]["timecodes"] = {"yt": 67, "rt": 67, "au": 67}

        html = self.render_payload(payload)

        self.assertIn("class=\"para-timecode\"", html)
        self.assertIn('data-t="17"', html)
        self.assertIn('title="0:17"', html)
        self.assertIn("Абзац с офсетом", html)


if __name__ == "__main__":
    unittest.main()
