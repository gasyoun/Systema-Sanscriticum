"""Regression: the real build.make_env must render the default template with timed paragraphs."""

import sys
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))

import build  # noqa: E402


class BuildEnvTest(unittest.TestCase):
    def test_make_env_has_the_seconds_filter_used_by_the_default_template(self) -> None:
        env = build.make_env(build.TMPL_DIR)
        meta = {
            "course": "Курс",
            "lesson_title": "Занятие",
            "title": "Лекция",
            "lecturer": "Лектор",
            "host": "Ведущий",
            "organization": "ОРС",
            "period": "2026",
            "date_display": "1 января 2027",
            "lesson_number": 1,
            "video": {"youtube": "", "rutube": ""},
            "yt_offset": 0,
            "rt_offset": 0,
            "au_offset": 0,
        }
        lecture = {
            "meta": meta,
            "sections": [{
                "id": "s1",
                "level": 2,
                "title": "Раздел",
                "timecodes": {"yt": 65},
                "content": [{
                    "type": "speech",
                    "role": "lecturer",
                    "paragraphs": [{"t": 65, "text": "Текст с таймкодом"}],
                }],
            }],
        }

        html = env.get_template("template.html.j2").render(lecture=build.enrich(lecture))

        self.assertIn('class="para-timecode"', html)
        self.assertIn('title="1:05"', html)
        self.assertIn("Текст с таймкодом", html)


if __name__ == "__main__":
    unittest.main()
