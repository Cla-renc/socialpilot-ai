from __future__ import annotations

import unittest
from unittest.mock import patch

import httpx

from ai_engine.research import ResearchOrchestrator
from ai_engine.source_registry import (
    AVAILABILITY_AUTH_REQUIRED,
    AVAILABILITY_OPERATIONAL,
    AVAILABILITY_RESTRICTED,
    SourceRegistry,
    load_canonical_provider_contract,
)
from ai_engine.sources.rss import RssConnector


class _EmptyRssConnector(RssConnector):
    async def discover(self, queries, days=30, market=None):
        self.last_feed_outcomes = [{"url": "https://example.test/feed.xml", "status": "succeeded_empty", "result_count": 0}]
        return [], 1, []


class _TimeoutConnector:
    source_key = "youtube"
    source_name = "YouTube Data API"
    is_configured = True

    async def discover(self, queries, days=30, market=None):
        raise httpx.ReadTimeout("YouTube timed out")


class _FailingConnector:
    source_key = "reddit"
    source_name = "Reddit API"
    is_configured = True

    async def discover(self, queries, days=30, market=None):
        raise RuntimeError("Reddit unexpected failure")


class CanonicalProviderContractTests(unittest.TestCase):
    def test_contract_has_eight_core_providers_plus_news_api(self):
        providers = load_canonical_provider_contract()
        ids = [p["id"] for p in providers]
        self.assertEqual(len(providers), 9)
        core = [p["id"] for p in providers if p["is_core_eight"]]
        self.assertEqual(
            set(core),
            {"tiktok", "instagram", "facebook", "youtube", "x", "reddit", "google_trends", "rss"},
        )
        self.assertIn("news_api", ids)

    def test_registry_without_rss_env_marks_rss_configuration_required(self):
        with patch.dict("os.environ", {"TREND_RSS_FEEDS": ""}, clear=False):
            reg = SourceRegistry()
            rss = reg.get("rss")
            self.assertIsNotNone(rss)
            self.assertFalse(rss.is_operational)
            self.assertEqual(rss.configuration_status, "configuration_required")
            gt = reg.get("google_trends")
            self.assertEqual(gt.availability, AVAILABILITY_OPERATIONAL)
            self.assertEqual(reg.get("tiktok").availability, AVAILABILITY_RESTRICTED)
            self.assertEqual(reg.get("instagram").availability, AVAILABILITY_AUTH_REQUIRED)


class OrchestratorProviderStateTests(unittest.IsolatedAsyncioTestCase):
    async def test_orchestrator_reports_restricted_unsupported_empty_timeout_and_failed(self):
        orchestrator = ResearchOrchestrator(
            rss=_EmptyRssConnector(["https://example.test/feed.xml"]),
            youtube=_TimeoutConnector(),
            reddit=_FailingConnector(),
        )
        payload = {
            "research_id": 99,
            "brand": {"id": 1, "name": "Test Brand", "industry": "Technology", "niche": "AI"},
            "filters": {
                "sources": ["tiktok", "facebook", "x", "unknown_source", "rss", "youtube", "reddit"],
                "days": 30,
            },
        }
        result = await orchestrator.research(payload)
        statuses = {s["source_key"]: s for s in result["sources"]}

        self.assertEqual(statuses["tiktok"]["status"], "restricted")
        self.assertEqual(statuses["facebook"]["status"], "restricted")
        self.assertEqual(statuses["x"]["status"], "restricted")
        self.assertEqual(statuses["unknown_source"]["status"], "unsupported")
        self.assertEqual(statuses["rss"]["status"], "succeeded_empty")
        self.assertEqual(statuses["youtube"]["status"], "timed_out")
        self.assertEqual(statuses["reddit"]["status"], "failed")
        self.assertEqual(result["result_state"], "no_relevant_topics")
