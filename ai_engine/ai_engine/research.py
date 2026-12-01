from __future__ import annotations

import asyncio
import os
import re
import time
from datetime import datetime, timezone
from typing import Any

import httpx

from .clustering import TrendClusteringEngine
from .context import BrandContext, generate_queries
from .duplicate_detection import duplicate_index, normalize_title
from .momentum import calculate_lifecycle, calculate_momentum
from .ollama import OllamaAngleGenerator
from .recommendation_engine import TrendRecommendationEngine
from .scoring import analyze_relevance, calculate_explainable_trend_score, rank_opportunity, relevance_tier, tokens
from .source_registry import (
    AVAILABILITY_AUTH_REQUIRED,
    AVAILABILITY_RESTRICTED,
    SourceRegistry,
)
from .sources.facebook import FacebookConnector
from .sources.google_trends import GoogleTrendsConnector
from .sources.instagram import InstagramConnector
from .sources.news_api import NewsApiConnector
from .sources.reddit import RedditConnector
from .sources.rss import RssConnector, validate_feed_url
from .sources.tiktok import TikTokConnector
from .sources.x import XConnector
from .sources.youtube import YouTubeConnector

_DEFAULT_MIN_RELEVANCE = 25


class ResearchOrchestrator:
    def __init__(
        self,
        rss: RssConnector | None = None,
        news_api: NewsApiConnector | None = None,
        reddit: RedditConnector | None = None,
        youtube: YouTubeConnector | None = None,
        google_trends: GoogleTrendsConnector | None = None,
        instagram: InstagramConnector | None = None,
        tiktok: TikTokConnector | None = None,
        facebook: FacebookConnector | None = None,
        x: XConnector | None = None,
        angle_generator: OllamaAngleGenerator | None = None,
        source_registry: SourceRegistry | None = None,
        recommendation_engine: TrendRecommendationEngine | None = None,
    ) -> None:
        # Default RSS connector uses env var; will be overridden per-request if
        # the Laravel payload supplies rss_feeds in filters.
        env_feeds = [
            item.strip()
            for item in os.getenv("TREND_RSS_FEEDS", "").split(",")
            if item.strip()
        ]
        self._default_rss_feeds = env_feeds
        self.rss = rss or RssConnector(env_feeds)
        self.news_api = news_api or NewsApiConnector()
        self.reddit = reddit or RedditConnector()
        self.youtube = youtube or YouTubeConnector()
        self.google_trends = google_trends or GoogleTrendsConnector()
        self.instagram = instagram or InstagramConnector()
        self.tiktok = tiktok or TikTokConnector()
        self.facebook = facebook or FacebookConnector()
        self.x = x or XConnector()
        self.angle_generator = angle_generator or OllamaAngleGenerator()
        self.source_registry = source_registry or SourceRegistry()
        self.recommendation_engine = recommendation_engine or TrendRecommendationEngine(
            angle_generator=self.angle_generator
        )

    def _get_connector(self, key: str, request_rss_feeds: list[str] | None = None) -> Any:
        if key == "rss":
            # Prefer request-scoped feed URLs (propagated from Laravel config)
            if request_rss_feeds is not None:
                return RssConnector(request_rss_feeds)
            return self.rss
        connectors = {
            "news_api": self.news_api,
            "reddit": self.reddit,
            "youtube": self.youtube,
            "google_trends": self.google_trends,
            "instagram": self.instagram,
            "tiktok": self.tiktok,
            "facebook": self.facebook,
            "x": self.x,
        }
        return connectors.get(key)

    async def research(self, payload: dict[str, Any]) -> dict[str, Any]:
        brand = payload["brand"]
        filters = payload.get("filters") or {}
        context = BrandContext.from_payload(brand)
        queries = generate_queries(context)
        selected_sources = filters.get("sources") or []
        if not selected_sources:
            selected_sources = ["rss"]

        # Resolve and validate RSS feeds from request payload (from Laravel config),
        # fall back to environment variable default.
        raw_rss_feeds: list[str] = filters.get("rss_feeds") or []
        request_rss_feeds: list[str] | None = None
        if raw_rss_feeds:
            request_rss_feeds = [url for url in raw_rss_feeds if validate_feed_url(url)]

        min_relevance = int(filters.get("min_relevance_score", _DEFAULT_MIN_RELEVANCE))
        min_relevance = max(0, min(100, min_relevance))

        # Deduplicate while preserving order
        ordered_sources = list(dict.fromkeys(selected_sources))

        source_status: list[dict[str, Any]] = []
        articles: list[dict[str, Any]] = []

        requested_market = filters.get("geographic_market") or brand.get("region")
        requested_days = int(filters.get("days", 30))
        requested_categories = set(filters.get("categories") or [])
        research_job_id = payload.get("research_id")
        correlation_id = filters.get("correlation_id") or f"research-{research_job_id or 'unknown'}"
        collected_at = datetime.now(timezone.utc).isoformat()

        def _sanitize_error(msg: str | None) -> str | None:
            if not msg:
                return None
            cleaned = re.sub(r"Bearer\s+[A-Za-z0-9._-]+", "Bearer [REDACTED]", msg, flags=re.IGNORECASE)
            cleaned = re.sub(r"([?&](?:key|api_key|access_token)=)[^&\s]+", r"\1[REDACTED]", cleaned, flags=re.IGNORECASE)
            return cleaned[:500]

        def _make_record(
            *,
            source_key: str,
            source_name: str,
            status: str,
            execution_status: str,
            result_count: int,
            execution_attempted: bool,
            live_or_mocked: str,
            config_status: str,
            auth_status: str,
            started_at: str,
            completed_at: str,
            duration_ms: float,
            message: str | None = None,
            error_category: str | None = None,
            feed_outcomes: list[dict[str, Any]] | None = None,
        ) -> dict[str, Any]:
            rec: dict[str, Any] = {
                "research_job_id": research_job_id,
                "provider_id": source_key,
                "source_key": source_key,
                "source_name": source_name,
                "correlation_id": f"{correlation_id}:{source_key}",
                "started_at": started_at,
                "completed_at": completed_at,
                "duration_ms": round(duration_ms, 2),
                "status": status,
                "execution_status": execution_status,
                "execution_attempted": execution_attempted,
                "live_or_mocked": live_or_mocked,
                "configuration_status": config_status,
                "authorization_status": auth_status,
                "result_count": result_count,
                "error_category": error_category,
                "sanitized_error": _sanitize_error(message) if error_category else None,
                "message": _sanitize_error(message),
            }
            if feed_outcomes is not None:
                rec["feed_outcomes"] = feed_outcomes
            return rec

        # Process each selected research source
        for source_key in ordered_sources:
            step_started_dt = datetime.now(timezone.utc).isoformat()
            step_t0 = time.monotonic()
            descriptor = self.source_registry.get(source_key)
            connector = self._get_connector(
                source_key,
                request_rss_feeds=(request_rss_feeds if source_key == "rss" else None),
            )
            if connector is None or descriptor is None:
                source_status.append(_make_record(
                    source_key=source_key,
                    source_name=source_key.replace("_", " ").title(),
                    status="unsupported",
                    execution_status="skipped",
                    result_count=0,
                    execution_attempted=False,
                    live_or_mocked="not_applicable",
                    config_status="not_applicable",
                    auth_status="not_required",
                    started_at=step_started_dt,
                    completed_at=datetime.now(timezone.utc).isoformat(),
                    duration_ms=(time.monotonic() - step_t0) * 1000,
                    message=f"Provider '{source_key}' is not supported.",
                    error_category="unsupported",
                ))
                continue

            if descriptor.availability == AVAILABILITY_RESTRICTED:
                source_status.append(_make_record(
                    source_key=source_key,
                    source_name=descriptor.name,
                    status="restricted",
                    execution_status="skipped",
                    result_count=0,
                    execution_attempted=False,
                    live_or_mocked="not_applicable",
                    config_status=descriptor.configuration_status,
                    auth_status=descriptor.authorization_status,
                    started_at=step_started_dt,
                    completed_at=datetime.now(timezone.utc).isoformat(),
                    duration_ms=(time.monotonic() - step_t0) * 1000,
                    message=descriptor.limitation_message or f"{descriptor.name} is restricted under $0 policy.",
                    error_category="restricted",
                ))
                continue

            # RSS-specific: check that effective feed list is non-empty
            if source_key == "rss":
                effective_feeds = getattr(connector, "feed_urls", None)
                if not effective_feeds:
                    source_status.append(_make_record(
                        source_key="rss",
                        source_name=getattr(connector, "source_name", "Configured RSS feeds"),
                        status="configuration_required",
                        execution_status="skipped",
                        result_count=0,
                        execution_attempted=False,
                        live_or_mocked="not_applicable",
                        config_status="configuration_required",
                        auth_status="not_required",
                        started_at=step_started_dt,
                        completed_at=datetime.now(timezone.utc).isoformat(),
                        duration_ms=(time.monotonic() - step_t0) * 1000,
                        message="Configure one or more permitted RSS feed URLs in TREND_RSS_FEEDS.",
                        error_category="configuration_required",
                    ))
                    continue

            # Check general provider configuration / authorization
            is_configured = getattr(connector, "is_configured", True)
            if not is_configured:
                source_name = getattr(connector, "source_name", source_key)
                limitation_msg = (
                    descriptor.limitation_message
                    if descriptor and descriptor.limitation_message
                    else f"{source_name} is awaiting credentials or configuration."
                )
                status_val = (
                    "authorization_required"
                    if descriptor.availability == AVAILABILITY_AUTH_REQUIRED
                    else "configuration_required"
                )
                source_status.append(_make_record(
                    source_key=source_key,
                    source_name=source_name,
                    status=status_val,
                    execution_status="skipped",
                    result_count=0,
                    execution_attempted=False,
                    live_or_mocked="not_applicable",
                    config_status=descriptor.configuration_status,
                    auth_status=descriptor.authorization_status,
                    started_at=step_started_dt,
                    completed_at=datetime.now(timezone.utc).isoformat(),
                    duration_ms=(time.monotonic() - step_t0) * 1000,
                    message=limitation_msg,
                    error_category=status_val,
                ))
                continue

            # Execute discovery with bounded provider timeout
            provider_mode = getattr(connector, "execution_mode", "live")
            provider_timeout = max(1.0, min(30.0, float(descriptor.timeout_seconds or 10)))
            try:
                src_articles, successful_count, errors = await asyncio.wait_for(
                    connector.discover(
                        queries=queries,
                        days=requested_days,
                        market=requested_market,
                    ),
                    timeout=provider_timeout,
                )
                source_name = getattr(connector, "source_name", source_key)
                is_timed_out = any("timed out" in str(err).lower() for err in errors)
                is_rate_limited = any("rate limit" in str(err).lower() or "quota" in str(err).lower() or "429" in str(err) for err in errors)
                error_cat: str | None = None
                if successful_count == 0:
                    status = "timed_out" if is_timed_out else "failed"
                    execution_status = status
                    error_cat = "timeout" if is_timed_out else ("rate_limited" if is_rate_limited else "provider_error")
                    message = " ".join(errors) if errors else f"No results returned from {source_name}."
                elif errors:
                    # Google Trends RSS appends a non-fatal window notice when days > 1; do not treat that alone as failure.
                    non_notice_errors = [
                        e for e in errors
                        if "reflects current search interest only" not in str(e)
                    ]
                    if non_notice_errors:
                        status = "partial"
                        execution_status = "succeeded"
                        error_cat = "partial_warning"
                        message = f"Some {source_name} requests completed with warnings: {' '.join(errors)}"
                    else:
                        status = "succeeded" if len(src_articles) > 0 else "succeeded_empty"
                        execution_status = status
                        message = " ".join(errors)
                elif len(src_articles) == 0:
                    status = "succeeded_empty"
                    execution_status = "succeeded_empty"
                    message = None
                else:
                    status = "succeeded"
                    execution_status = "succeeded"
                    message = None

                for item in src_articles:
                    item.setdefault("collected_at", collected_at)
                    item.setdefault("provider_execution_id", f"{correlation_id}:{source_key}")
                    if requested_market and descriptor.supports_geographic_market:
                        item.setdefault("geographic_market", requested_market)

                feed_outcomes = (
                    getattr(connector, "last_feed_outcomes", [])
                    if source_key == "rss" and hasattr(connector, "last_feed_outcomes")
                    else None
                )
                source_status.append(_make_record(
                    source_key=source_key,
                    source_name=source_name,
                    status=status,
                    execution_status=execution_status,
                    result_count=len(src_articles),
                    execution_attempted=True,
                    live_or_mocked=provider_mode,
                    config_status="configured" if source_key != "google_trends" else "not_applicable",
                    auth_status="authorized" if descriptor.requires_auth else "not_required",
                    started_at=step_started_dt,
                    completed_at=datetime.now(timezone.utc).isoformat(),
                    duration_ms=(time.monotonic() - step_t0) * 1000,
                    message=message,
                    error_category=error_cat,
                    feed_outcomes=feed_outcomes,
                ))
                articles.extend(src_articles)
            except (httpx.TimeoutException, asyncio.TimeoutError):
                source_status.append(_make_record(
                    source_key=source_key,
                    source_name=getattr(connector, "source_name", source_key),
                    status="timed_out",
                    execution_status="timed_out",
                    result_count=0,
                    execution_attempted=True,
                    live_or_mocked=provider_mode,
                    config_status=descriptor.configuration_status,
                    auth_status=descriptor.authorization_status,
                    started_at=step_started_dt,
                    completed_at=datetime.now(timezone.utc).isoformat(),
                    duration_ms=(time.monotonic() - step_t0) * 1000,
                    message=f"{getattr(connector, 'source_name', source_key)} request timed out.",
                    error_category="timeout",
                ))
            except httpx.HTTPError as error:
                source_status.append(_make_record(
                    source_key=source_key,
                    source_name=getattr(connector, "source_name", source_key),
                    status="failed",
                    execution_status="failed",
                    result_count=0,
                    execution_attempted=True,
                    live_or_mocked=provider_mode,
                    config_status=descriptor.configuration_status,
                    auth_status=descriptor.authorization_status,
                    started_at=step_started_dt,
                    completed_at=datetime.now(timezone.utc).isoformat(),
                    duration_ms=(time.monotonic() - step_t0) * 1000,
                    message=f"Provider request failed: {str(error)[:200]}",
                    error_category="http_error",
                ))
            except Exception as ex:
                source_status.append(_make_record(
                    source_key=source_key,
                    source_name=getattr(connector, "source_name", source_key),
                    status="failed",
                    execution_status="failed",
                    result_count=0,
                    execution_attempted=True,
                    live_or_mocked=provider_mode,
                    config_status=descriptor.configuration_status,
                    auth_status=descriptor.authorization_status,
                    started_at=step_started_dt,
                    completed_at=datetime.now(timezone.utc).isoformat(),
                    duration_ms=(time.monotonic() - step_t0) * 1000,
                    message=f"Unexpected provider error: {str(ex)[:200]}",
                    error_category="unexpected_error",
                ))

        # Historical observations for reconciliation & momentum calculation
        historical_observations = (
            brand.get("historical_topics")
            or payload.get("historical_topics")
            or []
        )

        # Cluster articles across platforms into cohesive topic clusters and reconcile with history
        clustering_engine = TrendClusteringEngine()
        clusters = clustering_engine.cluster_articles(
            articles,
            historical_topics=historical_observations,
        )
        now_dt = datetime.now(timezone.utc)

        topics = []
        filtered_out_count = 0
        filtered_out_reasons: list[str] = []

        for cluster in clusters:
            evidence_items = cluster.evidence_items
            primary = evidence_items[0]
            summary_text = cluster.summary or next(
                (item["summary"] for item in evidence_items if item.get("summary")),
                None,
            )

            category = self._category(cluster.cluster_title, context)
            if requested_categories and category not in requested_categories:
                filtered_out_count += 1
                filtered_out_reasons.append(f"category mismatch: '{category}' not in {sorted(requested_categories)}")
                continue

            relevance, explanation = analyze_relevance(
                context,
                cluster.cluster_title,
                summary_text or "",
                primary.get("published_at"),
                requested_market,
            )

            # Momentum & lifecycle calculation
            momentum, momentum_evidence = calculate_momentum(
                title=cluster.cluster_title,
                current_researched_at=now_dt,
                current_sources=evidence_items,
                historical_observations=historical_observations,
            )
            lifecycle_status, lifecycle_evidence = calculate_lifecycle(
                title=cluster.cluster_title,
                current_researched_at=now_dt,
                current_sources=evidence_items,
                historical_observations=historical_observations,
            )
            if cluster.is_cross_platform and cluster.clustering_rationale:
                momentum_evidence = f"{momentum_evidence} ({cluster.clustering_rationale})"

            distinct_source_keys = [
                str(item.get("source_key"))
                for item in evidence_items
                if item.get("source_key")
            ]
            observed_mkt = (
                requested_market
                if requested_market
                and requested_market.casefold() in f"{cluster.cluster_title} {summary_text or ''}".casefold()
                else None
            )
            opportunity, score_breakdown = calculate_explainable_trend_score(
                relevance_score=relevance,
                published_at=cluster.latest_observed or primary.get("published_at"),
                geographic_market=requested_market,
                observed_market=observed_mkt,
                distinct_source_keys=distinct_source_keys,
                participating_platforms=cluster.participating_platforms,
                evidence_items=evidence_items,
                cross_platform_weight=cluster.cross_platform_weight,
                lifecycle_status=lifecycle_status,
                reference_now=now_dt,
            )

            # Apply configurable relevance threshold (replaces the old binary gate)
            if relevance < min_relevance:
                filtered_out_count += 1
                filtered_out_reasons.append(
                    f"'{cluster.cluster_title}' scored {relevance} < threshold {min_relevance}: {explanation}"
                )
                continue

            angles = []
            angle_error = None
            if not self.angle_generator.enabled:
                angle_status = "disabled"
            elif not self.angle_generator.configured:
                angle_status = "configuration_required"
            else:
                try:
                    angles = await self.angle_generator.suggest(
                        cluster.cluster_title,
                        [item.get("evidence") or item["title"] for item in evidence_items],
                        context.niche or context.industry,
                    )
                    angle_status = "completed" if angles else "no_suggestions"
                except (httpx.HTTPError, ValueError, TypeError):
                    angle_status = "failed"
                    angle_error = "Optional Ollama angle generation failed; sourced research is still available."

            topics.append({
                "title": cluster.cluster_title[:255],
                "description": summary_text,
                "summary": summary_text,
                "category": category,
                "relevance_tier": relevance_tier(relevance),
                "content_angles": angles,
                "content_angle_status": angle_status,
                "content_angle_error": angle_error,
                "relevance_score": relevance,
                "relevance_reason": explanation,
                "momentum": momentum,
                "momentum_evidence": momentum_evidence,
                "lifecycle_status": lifecycle_status,
                "lifecycle_evidence": lifecycle_evidence,
                "geographic_market": requested_market,
                "opportunity_score": opportunity,
                "score_breakdown": score_breakdown,
                "cluster_id": cluster.cluster_id,
                "participating_platforms": cluster.participating_platforms,
                "platform_count": len(cluster.participating_platforms),
                "distinct_source_count": cluster.distinct_source_count,
                "is_cross_platform": cluster.is_cross_platform,
                "cluster_confidence": cluster.cluster_confidence,
                "reconciliation_action": cluster.reconciliation_action,
                "reconciliation_rationale": cluster.reconciliation_rationale,
                "merged_from_cluster_ids": cluster.merged_from_cluster_ids,
                "split_from_cluster_id": cluster.split_from_cluster_id,
                "ambiguous_matches": cluster.ambiguous_matches,
                "sources": [
                    {
                        **item,
                        "published_at": (
                            item["published_at"].isoformat()
                            if isinstance(item.get("published_at"), datetime)
                            else (item["published_at"] if item.get("published_at") else None)
                        ),
                    }
                    for item in evidence_items
                ],
            })

        topics.sort(
            key=lambda item: (item["opportunity_score"], item["relevance_score"]),
            reverse=True,
        )

        recommendations = []
        for topic in topics:
            rec = self.recommendation_engine.evaluate_and_recommend(
                context=context,
                topic=topic,
                historical_topics=payload.get("brand", {}).get("historical_topics"),
            )
            if rec is not None:
                rec_dict = rec.to_dict()
                topic["recommendation"] = rec_dict
                recommendations.append(rec_dict)
            else:
                topic["recommendation"] = None

        # Determine result_state
        any_successful = any(
            s["status"] in {"success", "succeeded", "succeeded_empty", "partial"}
            for s in source_status
        )
        all_config_required = all(
            s["status"] in {"configuration_required", "authorization_required", "restricted", "not_implemented", "unsupported"}
            for s in source_status
        ) if source_status else False
        all_error = all(
            s["status"] in {"error", "failed", "timed_out", "configuration_required", "authorization_required", "restricted", "not_implemented", "unsupported"}
            for s in source_status
        ) if source_status else True

        if all_config_required:
            result_state = "configuration_required"
        elif all_error and not any_successful:
            result_state = "all_sources_unavailable"
        elif not topics:
            result_state = "no_relevant_topics"
        else:
            result_state = "success"

        return {
            "topics": topics[:100],
            "recommendations": recommendations,
            "clusters": [c.to_dict() for c in clusters],
            "cross_platform_count": sum(1 for c in clusters if c.is_cross_platform),
            "sources": source_status,
            "queries": queries,
            "result_state": result_state,
            "filtered_out_count": filtered_out_count,
            "min_relevance_score": min_relevance,
            "momentum_available": any(t["momentum"] is not None for t in topics),
            "researched_at": now_dt.isoformat(),
        }

    @staticmethod
    def _category(title: str, context: BrandContext) -> str:
        value = title.casefold()
        category_terms = {
            "educational": ("how to", "guide", "research", "study", "explained"),
            "community": ("community", "local", "people", "customer"),
            "promotional": ("launch", "sale", "product", "brand"),
            "entertaining": ("viral", "meme", "celebrity", "entertainment"),
            "inspirational": ("story", "achievement", "success", "inspiration"),
        }
        for category in context.content_categories:
            for term in category_terms.get(category, ()):
                if term in value:
                    return category
        for category, terms in category_terms.items():
            if any(term in value for term in terms):
                return category
        return "general"
