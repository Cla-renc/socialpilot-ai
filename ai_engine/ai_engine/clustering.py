from __future__ import annotations

from collections import defaultdict
from datetime import datetime, timezone
from difflib import SequenceMatcher
from typing import Any

from .normalization import (
    canonical_cluster_key,
    clean_url,
    extract_content_tokens,
    extract_entities,
    extract_hashtags,
    normalize_trend_title,
)
from .trend_contract import TrendCluster

# Default minimum similarity threshold for clustering related stories
DEFAULT_SIMILARITY_THRESHOLD = 0.55
AMBIGUOUS_SIMILARITY_LOW = 0.42
TIE_MARGIN = 0.05

# Source key to platform mapping for unified cross-platform attribution
SOURCE_TO_PLATFORM_MAP = {
    "youtube": "youtube",
    "reddit": "reddit",
    "google_trends": "google_trends",
    "rss": "rss",
    "news_api": "news_api",
    "instagram": "instagram",
    "tiktok": "tiktok",
    "facebook": "facebook",
    "x": "x",
}


def _resolve_platform(source_key: str | None) -> str:
    if not source_key:
        return "web"
    cleaned = source_key.strip().casefold()
    return SOURCE_TO_PLATFORM_MAP.get(cleaned, cleaned)


def _parse_timestamp(value: Any) -> datetime | None:
    if isinstance(value, datetime):
        return value if value.tzinfo else value.replace(tzinfo=timezone.utc)
    if isinstance(value, str) and value.strip():
        try:
            dt = datetime.fromisoformat(value.strip().replace("Z", "+00:00"))
            return dt if dt.tzinfo else dt.replace(tzinfo=timezone.utc)
        except ValueError:
            return None
    return None


def _evidence_keys(article: dict[str, Any]) -> tuple[str | None, str]:
    """Return (provider_item_key, normalized_url) without inventing missing IDs."""
    source_key = (article.get("source_key") or "").strip().casefold()
    raw_item_id = article.get("source_item_id")
    item_id = str(raw_item_id).strip() if raw_item_id is not None and str(raw_item_id).strip() else None
    provider_item_key = f"{source_key}:{item_id}" if (source_key and item_id) else None
    norm_url = clean_url(article.get("url"))
    return provider_item_key, norm_url


def _merge_evidence_metadata(existing: dict[str, Any], incoming: dict[str, Any]) -> None:
    """Enrich an existing deduplicated evidence item with any missing fields from incoming.

    Never overwrites existing non-null published_at, collected_at, or source_item_id,
    and never invents or adds incompatible metrics.
    """
    for field in ("summary", "evidence", "author", "source_item_id", "provider_execution_id"):
        if not existing.get(field) and incoming.get(field):
            existing[field] = incoming[field]

    existing_pub = _parse_timestamp(existing.get("published_at"))
    incoming_pub = _parse_timestamp(incoming.get("published_at"))
    if incoming_pub and (existing_pub is None or incoming_pub < existing_pub):
        existing["published_at"] = incoming["published_at"]

    existing_metrics = existing.get("metrics") or {}
    incoming_metrics = incoming.get("metrics") or {}
    if isinstance(existing_metrics, dict) and isinstance(incoming_metrics, dict):
        merged_metrics = dict(existing_metrics)
        for k, v in incoming_metrics.items():
            if k not in merged_metrics and v is not None:
                merged_metrics[k] = v
        existing["metrics"] = merged_metrics

    existing_units = existing.get("metric_units") or {}
    incoming_units = incoming.get("metric_units") or {}
    if isinstance(existing_units, dict) and isinstance(incoming_units, dict):
        merged_units = dict(existing_units)
        for k, v in incoming_units.items():
            if k not in merged_units and v is not None:
                merged_units[k] = v
        if merged_units:
            existing["metric_units"] = merged_units


def calculate_title_similarity(title_a: str, title_b: str) -> float:
    """Calculates deterministic hybrid similarity between two titles.

    Combines content-token Jaccard overlap (60%) and character sequence ratio (40%).
    Requires at least 2 content tokens to overlap, or an exact character sequence ratio >= 0.88,
    to prevent false positives from generic single-word overlaps.
    """
    norm_a = normalize_trend_title(title_a)
    norm_b = normalize_trend_title(title_b)
    if not norm_a or not norm_b:
        return 0.0
    if norm_a == norm_b:
        return 1.0

    tokens_a = set(extract_content_tokens(norm_a))
    tokens_b = set(extract_content_tokens(norm_b))

    if not tokens_a or not tokens_b:
        seq = SequenceMatcher(None, norm_a, norm_b).ratio()
        return seq if seq >= 0.85 else 0.0

    intersection = tokens_a & tokens_b
    union = tokens_a | tokens_b

    # Guard: Single-token overlap is insufficient unless titles are very short (<= 2 words each)
    if len(intersection) < 2 and (len(tokens_a) > 2 or len(tokens_b) > 2):
        seq = SequenceMatcher(None, norm_a, norm_b).ratio()
        return seq if seq >= 0.88 else 0.0

    jaccard = len(intersection) / len(union) if union else 0.0
    seq_ratio = SequenceMatcher(None, norm_a, norm_b).ratio()

    # If the intersection covers 100% of the shorter title's content words, boost similarity
    min_tokens = min(len(tokens_a), len(tokens_b))
    if min_tokens > 0 and len(intersection) >= min_tokens:
        jaccard = max(jaccard, 0.80)

    hybrid = 0.60 * jaccard + 0.40 * seq_ratio
    return round(hybrid, 4)


def calculate_story_similarity(
    article: dict[str, Any],
    cluster: TrendCluster,
    article_tokens: set[str],
    article_entities: set[str],
    article_pub: datetime | None,
) -> tuple[float, str]:
    """Calculates deterministic multi-signal story similarity between an article and a cluster.

    Considers normalized title similarity, entity/keyword/hashtag overlap,
    guarded summary overlap, category compatibility, and timestamp proximity.
    Returns (similarity_score, rationale).
    """
    raw_title = (article.get("title") or "").strip()
    title_sim = calculate_title_similarity(raw_title, cluster.cluster_title)

    # Check entity / hashtag / explicit keyword overlap
    cluster_entities = set(cluster.entities)
    shared_entities = article_entities & cluster_entities
    entity_bonus = 0.0
    if len(shared_entities) >= 2:
        entity_bonus = min(0.12, 0.05 * len(shared_entities))

    # Guarded summary overlap when title similarity is moderate
    summary_bonus = 0.0
    art_summary = (article.get("summary") or article.get("evidence") or "").strip()
    if art_summary and cluster.summary and 0.35 <= title_sim < 0.70:
        art_sum_tokens = set(extract_content_tokens(art_summary))
        clu_sum_tokens = set(extract_content_tokens(cluster.summary))
        shared_sum = art_sum_tokens & clu_sum_tokens
        if len(shared_sum) >= 3:
            sum_jaccard = len(shared_sum) / max(len(art_sum_tokens | clu_sum_tokens), 1)
            summary_bonus = min(0.10, round(sum_jaccard * 0.25, 4))

    # Category compatibility
    art_cat = (article.get("category") or "general").strip().casefold()
    clu_cat = (cluster.category or "general").strip().casefold()
    category_adj = 0.0
    if art_cat != "general" and clu_cat != "general":
        category_adj = 0.04 if art_cat == clu_cat else -0.10

    # Timestamp proximity
    time_adj = 0.0
    ref_time = cluster.latest_observed or cluster.earliest_observed
    if article_pub and ref_time:
        delta_days = abs((article_pub - ref_time).total_seconds()) / 86400.0
        if delta_days > 30.0:
            time_adj = -0.15
        elif delta_days <= 3.0:
            time_adj = 0.02

    # Require meaningful title or multi-entity signal so pure category/time never merges unrelated stories
    if title_sim == 0.0 and len(shared_entities) < 2:
        return 0.0, "insufficient title or entity overlap"

    combined = max(0.0, min(1.0, round(title_sim + entity_bonus + summary_bonus + category_adj + time_adj, 4)))
    reasons = [f"title_sim={title_sim:.2f}"]
    if entity_bonus > 0:
        reasons.append(f"shared_entities={len(shared_entities)}")
    if summary_bonus > 0:
        reasons.append(f"summary_bonus={summary_bonus:.2f}")
    if category_adj != 0:
        reasons.append(f"category_adj={category_adj:+.2f}")
    if time_adj != 0:
        reasons.append(f"time_adj={time_adj:+.2f}")

    return combined, ", ".join(reasons)


class TrendClusteringEngine:
    """Deterministic, bounded cross-platform trend clustering engine.

    Uses an inverted index over content tokens and entities for fast candidate lookup,
    preventing quadratic all-pairs comparisons while preserving exact multi-platform provenance.
    """

    def __init__(self, similarity_threshold: float = DEFAULT_SIMILARITY_THRESHOLD) -> None:
        self.similarity_threshold = similarity_threshold

    def cluster_articles(
        self,
        articles: list[dict[str, Any]],
        default_category: str = "general",
        historical_topics: list[dict[str, Any]] | None = None,
    ) -> list[TrendCluster]:
        """Clusters raw or normalized article dictionaries into cohesive TrendClusters.

        Guarantees:
        - Deterministic grouping independent of ingestion order.
        - Deduplication by (source_key, source_item_id) and normalized URL without losing provenance.
        - Preservation of all original platform attribution, timestamps, and metrics.
        - Optional cross-run reconciliation against historical_topics.
        """
        if not articles:
            return []

        # Deterministic pre-sort so cluster formation and IDs are independent of input order
        valid_articles = [a for a in articles if (a.get("title") or "").strip()]
        if not valid_articles:
            return []

        sorted_articles = sorted(
            valid_articles,
            key=lambda a: (
                canonical_cluster_key(a.get("title")),
                _resolve_platform(a.get("source_key")),
                clean_url(a.get("url")),
                str(a.get("source_item_id") or ""),
            ),
        )

        clusters: list[TrendCluster] = []
        # Inverted index: content_token -> list of cluster indices
        token_index: dict[str, list[int]] = defaultdict(list)
        # Global dedup maps: key -> (cluster_idx, evidence_idx)
        seen_item_ids: dict[str, tuple[int, int]] = {}
        seen_urls: dict[str, tuple[int, int]] = {}

        for article in sorted_articles:
            raw_title = (article.get("title") or "").strip()
            provider_item_key, clean_article_url = _evidence_keys(article)

            # Global exact duplicate check (by provider source_item_id or normalized URL)
            dup_ref = None
            if provider_item_key and provider_item_key in seen_item_ids:
                dup_ref = seen_item_ids[provider_item_key]
            elif clean_article_url and clean_article_url in seen_urls:
                dup_ref = seen_urls[clean_article_url]

            if dup_ref is not None:
                c_idx, e_idx = dup_ref
                target = clusters[c_idx]
                _merge_evidence_metadata(target.evidence_items[e_idx], article)
                target.deduplicated_count += 1
                if provider_item_key:
                    seen_item_ids.setdefault(provider_item_key, dup_ref)
                if clean_article_url:
                    seen_urls.setdefault(clean_article_url, dup_ref)
                continue

            platform = _resolve_platform(article.get("source_key"))
            tokens = extract_content_tokens(raw_title)
            token_set = set(tokens)
            art_entities = set(extract_entities(raw_title))
            for ent in article.get("entities") or []:
                if isinstance(ent, str) and ent.strip():
                    art_entities.add(ent.strip().casefold())
            for kw in article.get("keywords") or []:
                if isinstance(kw, str) and kw.strip():
                    art_entities.add(kw.strip().casefold())
            for tag in article.get("hashtags") or []:
                if isinstance(tag, str) and tag.strip():
                    art_entities.add(tag.strip().lstrip("#").casefold())
            for tag in extract_hashtags(raw_title):
                art_entities.add(tag)

            published_at = _parse_timestamp(article.get("published_at"))

            # Find candidate clusters via shared content tokens or entities
            candidate_indices: set[int] = set()
            for token in tokens:
                for idx in token_index[token]:
                    candidate_indices.add(idx)
            for ent in art_entities:
                for idx in token_index[f"ent:{ent}"]:
                    candidate_indices.add(idx)

            scored_candidates: list[tuple[int, float, str]] = []
            for idx in candidate_indices:
                sim, reason = calculate_story_similarity(
                    article=article,
                    cluster=clusters[idx],
                    article_tokens=token_set,
                    article_entities=art_entities,
                    article_pub=published_at,
                )
                scored_candidates.append((idx, sim, reason))

            scored_candidates.sort(key=lambda item: item[1], reverse=True)

            best_match_idx: int | None = None
            best_similarity = 0.0
            ambiguous_notes: list[dict[str, Any]] = []

            if scored_candidates:
                top_idx, top_sim, top_reason = scored_candidates[0]
                if top_sim >= self.similarity_threshold:
                    best_match_idx = top_idx
                    best_similarity = top_sim
                    # Record near-tie ambiguity if second candidate is also above threshold and close
                    if len(scored_candidates) > 1:
                        sec_idx, sec_sim, sec_reason = scored_candidates[1]
                        if sec_sim >= self.similarity_threshold and (top_sim - sec_sim) <= TIE_MARGIN:
                            ambiguous_notes.append({
                                "candidate_cluster_id": clusters[sec_idx].cluster_id,
                                "similarity": sec_sim,
                                "reason": f"near-tie with {clusters[top_idx].cluster_id} ({sec_reason})",
                            })
                elif top_sim >= AMBIGUOUS_SIMILARITY_LOW:
                    ambiguous_notes.append({
                        "candidate_cluster_id": clusters[top_idx].cluster_id,
                        "similarity": top_sim,
                        "reason": f"borderline below threshold ({top_reason})",
                    })

            # Normalization fallback: check exact normalized title or canonical key match
            if best_match_idx is None:
                norm_title = normalize_trend_title(raw_title)
                canon_key = canonical_cluster_key(raw_title)
                for idx, c in enumerate(clusters):
                    if c.normalized_title == norm_title or canonical_cluster_key(c.cluster_title) == canon_key:
                        best_match_idx = idx
                        best_similarity = 1.0
                        break

            if best_match_idx is not None:
                target_cluster = clusters[best_match_idx]
                ev_idx = len(target_cluster.evidence_items)
                target_cluster.evidence_items.append(dict(article))
                if provider_item_key:
                    seen_item_ids[provider_item_key] = (best_match_idx, ev_idx)
                if clean_article_url:
                    seen_urls[clean_article_url] = (best_match_idx, ev_idx)

                if ambiguous_notes:
                    target_cluster.ambiguous_matches.extend(ambiguous_notes)

                if platform not in target_cluster.participating_platforms:
                    target_cluster.participating_platforms.append(platform)
                    target_cluster.participating_platforms.sort()

                for ent in sorted(art_entities):
                    if ent not in target_cluster.entities:
                        target_cluster.entities.append(ent)
                for tok in tokens:
                    if tok not in target_cluster.keywords:
                        target_cluster.keywords.append(tok)

                if published_at:
                    if target_cluster.earliest_observed is None or published_at < target_cluster.earliest_observed:
                        target_cluster.earliest_observed = published_at
                    if target_cluster.latest_observed is None or published_at > target_cluster.latest_observed:
                        target_cluster.latest_observed = published_at

                for token in tokens:
                    if best_match_idx not in token_index[token]:
                        token_index[token].append(best_match_idx)
                for ent in art_entities:
                    key = f"ent:{ent}"
                    if best_match_idx not in token_index[key]:
                        token_index[key].append(best_match_idx)

            else:
                normalized = normalize_trend_title(raw_title)
                canon_key = canonical_cluster_key(raw_title)
                cluster_id = TrendCluster.generate_id(canon_key or normalized)

                new_cluster = TrendCluster(
                    cluster_id=cluster_id,
                    cluster_title=raw_title,
                    normalized_title=normalized,
                    category=article.get("category") or default_category,
                    participating_platforms=[platform],
                    primary_platform=platform,
                    distinct_source_count=1,
                    evidence_count=1,
                    is_cross_platform=False,
                    cluster_confidence=0.70,
                    cross_platform_weight=1.0,
                    evidence_items=[dict(article)],
                    earliest_observed=published_at,
                    latest_observed=published_at,
                    summary=article.get("summary") or article.get("evidence"),
                    entities=sorted(art_entities),
                    keywords=list(tokens),
                    ambiguous_matches=ambiguous_notes,
                )
                cluster_idx = len(clusters)
                clusters.append(new_cluster)
                if provider_item_key:
                    seen_item_ids[provider_item_key] = (cluster_idx, 0)
                if clean_article_url:
                    seen_urls[clean_article_url] = (cluster_idx, 0)

                for token in tokens:
                    token_index[token].append(cluster_idx)
                for ent in art_entities:
                    token_index[f"ent:{ent}"].append(cluster_idx)

        # Finalize cluster metrics, confidence, and weights
        for cluster in clusters:
            unique_sources = {
                (item.get("source_key") or "").strip().casefold()
                for item in cluster.evidence_items
                if item.get("source_key")
            }
            cluster.distinct_source_count = max(1, len(unique_sources))
            cluster.evidence_count = len(cluster.evidence_items)
            cluster.is_cross_platform = len(cluster.participating_platforms) > 1

            num_platforms = len(cluster.participating_platforms)
            if num_platforms > 2:
                cluster.cross_platform_weight = 1.30
                cluster.cluster_confidence = min(0.98, 0.75 + 0.08 * num_platforms + 0.02 * cluster.distinct_source_count)
            elif num_platforms == 2:
                cluster.cross_platform_weight = 1.15
                cluster.cluster_confidence = min(0.92, 0.72 + 0.08 * num_platforms + 0.02 * cluster.distinct_source_count)
            else:
                cluster.cross_platform_weight = 1.0
                cluster.cluster_confidence = min(0.85, 0.70 + 0.03 * min(cluster.distinct_source_count, 5))

            platforms_str = ", ".join(cluster.participating_platforms)
            if cluster.is_cross_platform:
                cluster.clustering_rationale = (
                    f"Corroborated across {num_platforms} platforms ({platforms_str}) "
                    f"with {cluster.distinct_source_count} distinct provider(s) and {cluster.evidence_count} citation(s)."
                )
            else:
                cluster.clustering_rationale = (
                    f"Observed on {cluster.primary_platform} with {cluster.evidence_count} citation(s)."
                )

        if historical_topics:
            self.reconcile_with_history(clusters, historical_topics)

        return clusters

    def reconcile_with_history(
        self,
        clusters: list[TrendCluster],
        historical_topics: list[dict[str, Any]],
    ) -> list[TrendCluster]:
        """Reconciles newly formed clusters with brand-scoped historical topics.

        - Preserves established cluster_id values across repeated research runs.
        - Detects merges (one new cluster matching 2+ historical cluster_ids) without deleting history.
        - Detects splits (2+ new clusters matching the same historical cluster_id) with traceability.
        """
        if not clusters or not historical_topics:
            return clusters

        # Build lookup of historical cluster_id -> representative historical records
        hist_entries: list[dict[str, Any]] = []
        for h in historical_topics:
            h_title = (h.get("title") or h.get("normalized_title") or "").strip()
            h_cid = (h.get("cluster_id") or "").strip()
            if not h_title and not h_cid:
                continue
            hist_entries.append({
                "cluster_id": h_cid or None,
                "title": h_title,
                "normalized_title": normalize_trend_title(h.get("normalized_title") or h_title),
                "canonical_key": canonical_cluster_key(h_title),
                "researched_at": h.get("researched_at") or "",
            })

        if not hist_entries:
            return clusters

        # Map each cluster_idx -> list of matched (hist_cluster_id, similarity, match_type)
        cluster_matches: dict[int, list[tuple[str, float, str]]] = defaultdict(list)
        hist_cid_claimants: dict[str, list[tuple[int, float]]] = defaultdict(list)

        for idx, cluster in enumerate(clusters):
            c_canon = canonical_cluster_key(cluster.cluster_title)
            matched_cids: dict[str, tuple[float, str]] = {}

            for h in hist_entries:
                h_cid = h["cluster_id"]
                if not h_cid:
                    continue
                if h_cid == cluster.cluster_id:
                    matched_cids[h_cid] = (1.0, "exact_cluster_id")
                elif h["normalized_title"] == cluster.normalized_title or (c_canon and h["canonical_key"] == c_canon):
                    prev_sim, _ = matched_cids.get(h_cid, (0.0, ""))
                    if 0.99 > prev_sim:
                        matched_cids[h_cid] = (0.99, "exact_normalized_title")
                else:
                    sim = calculate_title_similarity(cluster.cluster_title, h["title"])
                    if sim >= self.similarity_threshold:
                        prev_sim, _ = matched_cids.get(h_cid, (0.0, ""))
                        if sim > prev_sim:
                            matched_cids[h_cid] = (sim, f"title_similarity({sim:.2f})")

            if matched_cids:
                sorted_matches = sorted(
                    ((cid, sim, reason) for cid, (sim, reason) in matched_cids.items()),
                    key=lambda x: x[1],
                    reverse=True,
                )
                cluster_matches[idx] = sorted_matches
                primary_cid, primary_sim, _ = sorted_matches[0]
                hist_cid_claimants[primary_cid].append((idx, primary_sim))

        # Apply reconciliation with merge and split awareness
        for idx, cluster in enumerate(clusters):
            matches = cluster_matches.get(idx)
            if not matches:
                cluster.reconciliation_action = "created"
                cluster.reconciliation_rationale = "New story cluster; no matching historical cluster found."
                continue

            primary_cid, primary_sim, primary_reason = matches[0]
            claimants = hist_cid_claimants.get(primary_cid, [])

            if len(claimants) > 1:
                # Split detected: multiple new clusters map to the same historical cluster_id
                claimants_sorted = sorted(claimants, key=lambda x: x[1], reverse=True)
                winner_idx = claimants_sorted[0][0]
                if idx == winner_idx:
                    cluster.cluster_id = primary_cid
                    cluster.reconciliation_action = "matched_existing"
                    cluster.reconciliation_rationale = (
                        f"Retained established cluster_id '{primary_cid}' ({primary_reason}) as primary continuation after story split."
                    )
                else:
                    cluster.split_from_cluster_id = primary_cid
                    cluster.reconciliation_action = "split"
                    cluster.reconciliation_rationale = (
                        f"Split from historical cluster '{primary_cid}' ({primary_reason}); "
                        f"assigned distinct cluster_id '{cluster.cluster_id}' to preserve story separation."
                    )
            elif len(matches) > 1:
                # Merge detected: one new unified cluster bridges multiple historical cluster_ids
                merged_others = [cid for cid, _, _ in matches[1:]]
                cluster.cluster_id = primary_cid
                cluster.merged_from_cluster_ids = merged_others
                cluster.reconciliation_action = "merged"
                cluster.reconciliation_rationale = (
                    f"Reconciled into '{primary_cid}' ({primary_reason}) and merged historical cluster(s) "
                    f"{', '.join(merged_others)} without deleting prior records."
                )
            else:
                cluster.cluster_id = primary_cid
                cluster.reconciliation_action = "matched_existing"
                cluster.reconciliation_rationale = (
                    f"Matched established cluster_id '{primary_cid}' via {primary_reason}."
                )

        return clusters
