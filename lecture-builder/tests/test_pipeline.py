"""Regression: lecture-builder meta merging keeps nested video defaults and flat override URLs."""

import json
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))

import pipeline  # noqa: E402


class MergeMetaTest(unittest.TestCase):
    def test_partial_existing_video_keeps_both_default_keys(self) -> None:
        merged = pipeline.merge_meta({"video": {"youtube": "https://youtu.be/existing"}}, None)

        self.assertEqual("https://youtu.be/existing", merged["video"].get("youtube"))
        self.assertEqual("", merged["video"].get("rutube"))

    def test_flat_override_urls_are_written_into_video(self) -> None:
        merged = pipeline.merge_meta(
            {},
            {"youtube": "https://youtu.be/override", "rutube": "https://rutube.ru/video/override/"},
        )

        self.assertEqual("https://youtu.be/override", merged["video"].get("youtube"))
        self.assertEqual("https://rutube.ru/video/override/", merged["video"].get("rutube"))

    def test_preprocess_then_render_without_video_urls(self) -> None:
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            transcript = root / "lecture.txt"
            transcript.write_text(
                "<!-- META\nlesson_number: 1\n-->\n"
                "<h2>Раздел</h2> [00:00:17]\n"
                "[СПИКЕР 00]\n"
                "[00:00:17] Текст абзаца\n",
                encoding="utf-8",
            )
            work = root / "work"

            pipeline.preprocess(work, None, transcript, 1)

            data = json.loads((work / "data.json").read_text(encoding="utf-8"))
            self.assertEqual({"youtube": "", "rutube": ""}, data["meta"]["video"])
            pipeline.render(work)
            html = (work / "output" / "lecture.html").read_text(encoding="utf-8")
            self.assertIn("Текст абзаца", html)


if __name__ == "__main__":
    unittest.main()
