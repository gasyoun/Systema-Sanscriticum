#!/usr/bin/env python3
"""Synthetic Anki field parsing checks, without importing an actual deck."""
import unittest

from scripts.anki_apkg_to_srs_export import split_back, split_front


class SplitFrontTest(unittest.TestCase):
    def test_phrase_keeps_word_separation(self):
        for front in (
            "आप कैसे हैं<br>āp kaise haiṃ",
            "आप&nbsp; कैसे\tहैं<br><br>āp kaise haiṃ[sound:phrase.mp3]",
            "आप कैसे हैं āp kaise haiṃ",
        ):
            with self.subTest(front=front):
                self.assertEqual(split_front(front), ("आप कैसे हैं", "āp kaise haiṃ"))

    def test_sanskrit_phrase_keeps_word_separation_without_romanization(self):
        self.assertEqual(split_front("धर्मो रक्षति रक्षितः"), ("धर्मो रक्षति रक्षितः", ""))

    def test_single_words_and_non_devanagari_front_are_unchanged(self):
        self.assertEqual(split_front("धर्म<br>dharma"), ("धर्म", "dharma"))
        self.assertEqual(split_front("धर्म dharma"), ("धर्म", "dharma"))
        self.assertEqual(split_front("dharma"), ("", "dharma"))
        self.assertEqual(split_front("अ॒ग्नि"), ("अ॒ग्नि", ""))


class SplitBackTest(unittest.TestCase):
    def test_an_image_never_becomes_the_translation(self):
        image = '<img src="sun.png" alt="illustration">'
        for back, expected in (
            (f"{image}<br>sun", "sun"),
            (f"sun<br>{image}", "sun"),
            (f"sun {image}", "sun"),
            (image, ""),
        ):
            with self.subTest(back=back):
                self.assertEqual(split_back(back), expected)


if __name__ == "__main__":
    unittest.main()
