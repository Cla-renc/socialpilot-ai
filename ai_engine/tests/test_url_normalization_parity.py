from __future__ import annotations

import json
from pathlib import Path
import unittest

from ai_engine.normalization import clean_url

FIXTURES_PATH = Path(__file__).resolve().parents[2] / "tests" / "Fixtures" / "url_normalization_fixtures.json"


class UrlNormalizationParityTests(unittest.TestCase):
    def test_shared_url_normalization_fixtures(self) -> None:
        fixtures = json.loads(FIXTURES_PATH.read_text(encoding="utf-8"))
        self.assertGreater(len(fixtures), 0)
        for case in fixtures:
            with self.subTest(case=case["name"]):
                self.assertEqual(clean_url(case["input"]), case["expected"])

    def test_none_input_returns_empty_string(self) -> None:
        self.assertEqual(clean_url(None), "")

    def test_distinct_article_ids_remain_distinct(self) -> None:
        self.assertNotEqual(
            clean_url("https://example.com/article?id=101&utm_source=rss"),
            clean_url("https://example.com/article?id=102&utm_source=rss"),
        )


if __name__ == "__main__":
    unittest.main()
