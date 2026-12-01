from __future__ import annotations

import unittest

from ai_engine.sources.google_trends import GoogleTrendsConnector
from ai_engine.sources.rss import parse_feed


class LocalFixtureEvidenceTests(unittest.TestCase):
    def test_rss_parse_feed_preserves_guid_url_date_and_does_not_invent_metrics(self):
        xml_bytes = b"""<?xml version="1.0" encoding="UTF-8"?>
        <rss version="2.0">
          <channel>
            <title>Local Test Feed</title>
            <item>
              <title>Zero Cost Trend Intelligence</title>
              <link>https://news.example.test/zero-cost</link>
              <guid>rss-guid-101</guid>
              <pubDate>Mon, 30 Nov 2026 10:00:00 GMT</pubDate>
              <description>Editorial summary for testing.</description>
            </item>
          </channel>
        </rss>"""

        items = parse_feed(xml_bytes, "https://news.example.test/rss.xml", "Local Test Feed")
        self.assertEqual(len(items), 1)
        item = items[0]
        self.assertEqual(item["source_key"], "rss")
        self.assertEqual(item["source_item_id"], "rss-guid-101")
        self.assertEqual(item["url"], "https://news.example.test/zero-cost")
        self.assertIsNotNone(item["published_at"])
        self.assertEqual(item["metrics"], {})
        self.assertEqual(item["metric_units"], {})

    def test_google_trends_rss_preserves_traffic_units_and_omits_missing_metrics(self):
        xml_bytes = b"""<?xml version="1.0" encoding="UTF-8"?>
        <rss version="2.0" xmlns:ht="https://trends.google.com/trending/rss">
          <channel>
            <item>
              <title>AI Workflow</title>
              <link>https://trends.google.com/trends/explore?geo=US&amp;q=AI+Workflow</link>
              <pubDate>Mon, 30 Nov 2026 12:00:00 GMT</pubDate>
              <ht:approx_traffic>20,000+</ht:approx_traffic>
            </item>
            <item>
              <title>Unquantified Query</title>
              <link>https://trends.google.com/trends/explore?geo=US&amp;q=Unquantified</link>
              <pubDate>Mon, 30 Nov 2026 12:00:00 GMT</pubDate>
            </item>
          </channel>
        </rss>"""

        connector = GoogleTrendsConnector()
        items = connector._parse_trends_rss(xml_bytes, "US", ["AI"])
        self.assertEqual(len(items), 2)
        self.assertEqual(items[0]["metrics"], {"interest": 20000})
        self.assertEqual(items[0]["metric_units"], {"interest": "approx_search_traffic"})
        self.assertEqual(items[1]["metrics"], {})
        self.assertEqual(items[1]["metric_units"], {})
