from __future__ import annotations

from datetime import datetime, timedelta, timezone
import unittest

from ai_engine.clustering import TrendClusteringEngine
from ai_engine.context import BrandContext
from ai_engine.momentum import calculate_lifecycle, calculate_momentum
from ai_engine.normalization import clean_url
from ai_engine.recommendation_engine import TrendRecommendationEngine
from ai_engine.scoring import calculate_explainable_trend_score


class UnifiedClusteringAndIntelligenceTests(unittest.TestCase):
    def setUp(self) -> None:
        self.engine = TrendClusteringEngine(similarity_threshold=0.55)
        self.now = datetime(2026, 12, 1, 12, 0, 0, tzinfo=timezone.utc)

    def test_01_identical_source_items_deduplicated_by_id_and_url(self) -> None:
        articles = [
            {
                "source_key": "youtube",
                "source_item_id": "yt_abc123",
                "title": "AI Marketing Workflows 2026",
                "url": "https://www.youtube.com/watch?v=abc123&utm_source=share",
                "published_at": self.now.isoformat(),
                "collected_at": self.now.isoformat(),
                "metrics": {"views": 12000},
                "metric_units": {"views": "views"},
            },
            {
                "source_key": "youtube",
                "source_item_id": "yt_abc123",
                "title": "AI Marketing Workflows 2026",
                "url": "https://youtube.com/watch?v=abc123&feature=youtu.be",
                "published_at": (self.now + timedelta(hours=2)).isoformat(),
                "collected_at": (self.now + timedelta(hours=3)).isoformat(),
                "summary": "Detailed walkthrough of AI marketing automation.",
                "metrics": {"likes": 450},
                "metric_units": {"likes": "likes"},
            },
        ]
        clusters = self.engine.cluster_articles(articles)
        self.assertEqual(len(clusters), 1)
        cluster = clusters[0]
        self.assertEqual(cluster.evidence_count, 1)
        self.assertEqual(cluster.deduplicated_count, 1)
        self.assertEqual(cluster.distinct_source_count, 1)
        # Missing summary and likes metric enriched without overwriting original published_at
        ev = cluster.evidence_items[0]
        self.assertEqual(ev["summary"], "Detailed walkthrough of AI marketing automation.")
        self.assertEqual(ev["metrics"]["views"], 12000)
        self.assertEqual(ev["metrics"]["likes"], 450)
        self.assertEqual(ev["published_at"], self.now.isoformat())

    def test_02_same_story_across_providers_is_clustered(self) -> None:
        articles = [
            {
                "source_key": "youtube",
                "source_item_id": "yt_1",
                "title": "OpenAI Releases GPT-5 Reasoning Model",
                "url": "https://youtube.com/watch?v=gpt5",
                "published_at": self.now,
                "metrics": {"views": 95000},
                "metric_units": {"views": "views"},
            },
            {
                "source_key": "reddit",
                "source_item_id": "rd_9",
                "title": "GPT-5 Reasoning Model Released by OpenAI",
                "url": "https://reddit.com/r/MachineLearning/comments/gpt5",
                "published_at": self.now,
                "metrics": {"score": 1400},
                "metric_units": {"score": "upvotes"},
            },
            {
                "source_key": "rss",
                "title": "OpenAI GPT-5 Reasoning Model Launch Overview",
                "url": "https://technews.example/openai-gpt5-launch",
                "published_at": self.now,
            },
        ]
        clusters = self.engine.cluster_articles(articles)
        self.assertEqual(len(clusters), 1)
        c = clusters[0]
        self.assertTrue(c.is_cross_platform)
        self.assertEqual(c.distinct_source_count, 3)
        self.assertEqual(c.evidence_count, 3)
        self.assertEqual(set(c.participating_platforms), {"youtube", "reddit", "rss"})

    def test_03_similar_words_in_unrelated_stories_do_not_merge(self) -> None:
        articles = [
            {
                "source_key": "rss",
                "title": "Summer Fashion Guide 2026 for Urban Minimalists",
                "url": "https://fashion.example/summer-guide",
                "category": "fashion",
            },
            {
                "source_key": "youtube",
                "title": "Mountain Bike Repair Guide 2026 for Beginners",
                "url": "https://youtube.com/watch?v=bikeguide",
                "category": "sports",
            },
        ]
        clusters = self.engine.cluster_articles(articles)
        self.assertEqual(len(clusters), 2)

    def test_04_missing_source_ids_handled_safely_without_inventing(self) -> None:
        articles = [
            {
                "source_key": "rss",
                "title": "Cloud Cost Governance Best Practices",
                "url": "https://cloud.example/cost-1",
            },
            {
                "source_key": "google_trends",
                "title": "Cloud Cost Governance Best Practices",
                "url": "https://trends.google.com/trends/explore?q=cloud+cost",
            },
        ]
        clusters = self.engine.cluster_articles(articles)
        self.assertEqual(len(clusters), 1)
        for ev in clusters[0].evidence_items:
            self.assertIsNone(ev.get("source_item_id"))

    def test_05_repeated_runs_preserve_stable_cluster_identities_regardless_of_order(self) -> None:
        a1 = {
            "source_key": "youtube",
            "title": "Kubernetes Cost Optimization Strategies",
            "url": "https://youtube.com/watch?v=k8s1",
            "published_at": self.now,
        }
        a2 = {
            "source_key": "reddit",
            "title": "Strategies for Kubernetes Cost Optimization",
            "url": "https://reddit.com/r/devops/comments/k8s1",
            "published_at": self.now,
        }
        clusters_run1 = self.engine.cluster_articles([a1, a2])
        clusters_run2 = self.engine.cluster_articles([a2, a1])
        self.assertEqual(len(clusters_run1), 1)
        self.assertEqual(len(clusters_run2), 1)
        self.assertEqual(clusters_run1[0].cluster_id, clusters_run2[0].cluster_id)

        # Even if a later run has a modified headline, reconciling against history preserves cluster_id
        historical = [
            {
                "cluster_id": clusters_run1[0].cluster_id,
                "title": clusters_run1[0].cluster_title,
                "normalized_title": clusters_run1[0].normalized_title,
                "researched_at": (self.now - timedelta(days=2)).isoformat(),
            }
        ]
        a3 = {
            "source_key": "rss",
            "title": "2026 Kubernetes Cost Optimization Strategies for Teams",
            "url": "https://devops.example/k8s-cost-2026",
            "published_at": self.now,
        }
        clusters_run3 = self.engine.cluster_articles([a3], historical_topics=historical)
        self.assertEqual(len(clusters_run3), 1)
        self.assertEqual(clusters_run3[0].cluster_id, clusters_run1[0].cluster_id)
        self.assertEqual(clusters_run3[0].reconciliation_action, "matched_existing")

    def test_06_duplicate_provider_observations_do_not_inflate_source_diversity(self) -> None:
        articles = [
            {
                "source_key": "reddit",
                "source_item_id": f"rd_{i}",
                "title": "Sustainable Packaging Trends in Ecommerce",
                "url": f"https://reddit.com/r/ecommerce/comments/{i}",
                "published_at": self.now,
                "metrics": {"score": 100 + i},
                "metric_units": {"score": "upvotes"},
            }
            for i in range(4)
        ]
        clusters = self.engine.cluster_articles(articles)
        self.assertEqual(len(clusters), 1)
        c = clusters[0]
        self.assertEqual(c.distinct_source_count, 1)
        self.assertFalse(c.is_cross_platform)
        self.assertEqual(c.evidence_count, 4)

    def test_07_scoring_preserves_missing_metrics_and_separates_units(self) -> None:
        evidence = [
            {
                "source_key": "youtube",
                "title": "AI Agents in Production",
                "url": "https://youtube.com/watch?v=1",
                "metrics": {"views": 10000},
                "metric_units": {"views": "views"},
            },
            {
                "source_key": "reddit",
                "title": "AI Agents in Production",
                "url": "https://reddit.com/r/ai/1",
                "metrics": {"score": 250},
                "metric_units": {"score": "upvotes"},
            },
            {
                "source_key": "rss",
                "title": "AI Agents in Production",
                "url": "https://news.example/ai-agents",
                "metrics": {},
                "metric_units": {},
            },
        ]
        score, breakdown = calculate_explainable_trend_score(
            relevance_score=80,
            published_at=None,
            geographic_market=None,
            observed_market=None,
            distinct_source_keys=["youtube", "reddit", "rss"],
            participating_platforms=["youtube", "reddit", "rss"],
            evidence_items=evidence,
            cross_platform_weight=1.30,
            lifecycle_status="insufficient_history",
            reference_now=self.now,
        )
        self.assertTrue(0 <= score <= 100)
        self.assertIsNone(breakdown["measured"]["age_days"])
        self.assertEqual(breakdown["measured"]["distinct_source_count"], 3)
        self.assertEqual(breakdown["heuristic"]["timeliness_basis"], "heuristic_default_missing_published_at")
        self.assertEqual(breakdown["measured"]["observed_metric_units"]["youtube"], {"views": "views"})
        self.assertEqual(breakdown["measured"]["observed_metric_units"]["reddit"], {"score": "upvotes"})
        self.assertNotIn("rss", breakdown["measured"]["observed_metric_units"])

    def test_08_momentum_and_lifecycle_require_sufficient_history(self) -> None:
        sources = [{"source_key": "rss", "published_at": self.now.isoformat()}]
        mom, mom_ev = calculate_momentum("AI Agents", self.now, sources, [])
        life, life_ev = calculate_lifecycle("AI Agents", self.now, sources, [])
        self.assertIsNone(mom)
        self.assertEqual(life, "insufficient_history")
        self.assertIn("Insufficient historical evidence", life_ev)

        # With 2+ observations spanning >= 2 days and >= 20% citation increase -> growing
        history = [
            {
                "title": "AI Agents",
                "researched_at": (self.now - timedelta(days=3)).isoformat(),
                "source_count": 1,
            }
        ]
        more_sources = [
            {"source_key": "rss", "published_at": self.now.isoformat()},
            {"source_key": "youtube", "published_at": self.now.isoformat()},
        ]
        mom2, _ = calculate_momentum("AI Agents", self.now, more_sources, history)
        life2, _ = calculate_lifecycle("AI Agents", self.now, more_sources, history)
        self.assertEqual(mom2, "growing")
        self.assertEqual(life2, "growing")

        # Expired when latest source & prior observation are > 30 days old
        stale_now = self.now
        stale_sources = [{"source_key": "rss", "published_at": (stale_now - timedelta(days=45)).isoformat()}]
        stale_history = [
            {
                "title": "AI Agents",
                "researched_at": (stale_now - timedelta(days=40)).isoformat(),
                "source_count": 2,
            }
        ]
        life_exp, _ = calculate_lifecycle("AI Agents", stale_now, stale_sources, stale_history)
        self.assertEqual(life_exp, "expired")

    def test_09_merge_and_split_reconciliation_preserves_traceability(self) -> None:
        # Merge: two historical clusters bridged into one unified cluster
        historical_merge = [
            {
                "cluster_id": "cl_hist_1",
                "title": "OpenAI GPT-5 Release",
                "normalized_title": "openai gpt 5 release",
            },
            {
                "cluster_id": "cl_hist_2",
                "title": "OpenAI GPT-5 Model Launch",
                "normalized_title": "openai gpt 5 model launch",
            },
        ]
        merged_clusters = self.engine.cluster_articles(
            [
                {
                    "source_key": "rss",
                    "title": "OpenAI GPT-5 Release & Model Launch",
                    "url": "https://example.com/gpt5-merged",
                }
            ],
            historical_topics=historical_merge,
        )
        self.assertEqual(len(merged_clusters), 1)
        self.assertEqual(merged_clusters[0].reconciliation_action, "merged")
        self.assertEqual(len(merged_clusters[0].merged_from_cluster_ids), 1)
        self.assertIn("merged", merged_clusters[0].reconciliation_rationale.lower())

        # Split: two distinct new clusters both match the same broad historical cluster
        historical_split = [
            {
                "cluster_id": "cl_broad_ai",
                "title": "Enterprise AI Automation Tools",
                "normalized_title": "enterprise ai automation tools",
            }
        ]
        split_clusters = self.engine.cluster_articles(
            [
                {
                    "source_key": "rss",
                    "title": "Enterprise AI Automation Tools for Healthcare",
                    "url": "https://example.com/ai-health",
                },
                {
                    "source_key": "youtube",
                    "title": "Enterprise AI Automation Tools for Finance",
                    "url": "https://youtube.com/watch?v=aifinance",
                },
            ],
            historical_topics=historical_split,
        )
        # Force separate clusters for this split test by using a strict threshold engine
        strict_engine = TrendClusteringEngine(similarity_threshold=0.90)
        split_clusters = strict_engine.cluster_articles(
            [
                {
                    "source_key": "rss",
                    "title": "Enterprise AI Automation Tools",
                    "url": "https://example.com/ai-base",
                },
                {
                    "source_key": "youtube",
                    "title": "Enterprise AI Automation Tools Healthcare",
                    "url": "https://youtube.com/watch?v=aihealth",
                },
            ],
            historical_topics=historical_split,
        )
        # Reconcile directly with a lower reconciliation threshold to simulate split
        self.engine.reconcile_with_history(split_clusters, historical_split)
        actions = {c.reconciliation_action for c in split_clusters}
        self.assertEqual(actions, {"matched_existing", "split"})
        split_child = [c for c in split_clusters if c.reconciliation_action == "split"][0]
        self.assertEqual(split_child.split_from_cluster_id, "cl_broad_ai")

    def test_10_url_normalization_sorts_params_and_strips_www(self) -> None:
        u1 = clean_url("https://www.example.com/news/story/?b=2&utm_source=x&a=1#top")
        u2 = clean_url("https://example.com/news/story?a=1&b=2")
        self.assertEqual(u1, u2)
        self.assertEqual(u1, "https://example.com/news/story?a=1&b=2")


if __name__ == "__main__":
    unittest.main()
