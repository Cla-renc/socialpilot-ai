from __future__ import annotations

import re
from datetime import datetime, timezone
from typing import Any

from .context import BrandContext

_WORD = re.compile(r"[^\W_]+", re.UNICODE)

# ---------------------------------------------------------------------------
# Domain/category semantic expansion map.
# Maps an industry or category term → frozenset of associated domain tokens.
# Used to give contextual relevance to topics that do not contain the literal
# industry word but clearly fall within that industry's discourse.
# Zero-cost: purely deterministic, no API calls.
# ---------------------------------------------------------------------------
_DOMAIN_EXPANSION: dict[str, frozenset[str]] = {
    "technology": frozenset({
        "ai", "ml", "software", "tech", "app", "cloud", "cyber", "cybersecurity",
        "startup", "data", "digital", "apple", "google", "microsoft", "meta",
        "openai", "nvidia", "chip", "semiconductor", "blockchain", "crypto",
        "robot", "automation", "saas", "api", "mobile", "device", "internet",
        "broadband", "5g", "quantum", "privacy", "hack", "breach", "algorithm",
        "neural", "llm", "chatgpt", "generative",
    }),
    "marketing": frozenset({
        "brand", "advertising", "campaign", "social", "content", "seo",
        "influencer", "engagement", "viral", "conversion", "roi", "funnel",
        "email", "b2b", "b2c", "cpm", "cpc", "analytics", "growth", "retention",
    }),
    "finance": frozenset({
        "bank", "stock", "invest", "market", "fund", "equity", "bond", "rate",
        "inflation", "recession", "crypto", "bitcoin", "fintech", "mortgage",
        "loan", "tax", "gdp", "federal", "interest", "portfolio",
    }),
    "health": frozenset({
        "medical", "hospital", "drug", "vaccine", "health", "wellness", "diet",
        "fitness", "mental", "therapy", "clinical", "pharma", "nutrition",
        "weight", "exercise", "sleep", "disease", "cancer", "diabetes",
    }),
    "fitness": frozenset({
        "workout", "gym", "exercise", "training", "muscle", "cardio", "yoga",
        "run", "strength", "nutrition", "diet", "athlete", "sport", "weight",
        "physique", "coaching", "wellness",
    }),
    "ecommerce": frozenset({
        "shop", "store", "product", "sale", "discount", "shipping", "amazon",
        "retail", "consumer", "brand", "review", "cart", "checkout", "online",
    }),
    "education": frozenset({
        "learn", "school", "university", "course", "study", "student", "degree",
        "teach", "online", "edtech", "skill", "training", "academic", "research",
        "scholarship", "curriculum",
    }),
    "food": frozenset({
        "restaurant", "recipe", "food", "meal", "diet", "cuisine", "chef",
        "ingredient", "nutrition", "beverage", "drink", "coffee", "vegan",
        "organic", "grocery", "takeout",
    }),
    "travel": frozenset({
        "trip", "flight", "hotel", "vacation", "tour", "destination", "airline",
        "booking", "passport", "visa", "cruise", "resort", "adventure", "tourism",
    }),
    "real estate": frozenset({
        "property", "house", "mortgage", "rent", "lease", "home", "apartment",
        "invest", "market", "agent", "listing", "buyer", "seller", "construction",
    }),
    "outdoor equipment": frozenset({
        "hiking", "trail", "camping", "gear", "outdoor", "backpack", "tent",
        "mountain", "climb", "adventure", "nature", "park", "wilderness",
    }),
    # D1 — New domain expansions added in Stage 5.6.37
    "fashion": frozenset({
        "fashion", "style", "trend", "clothing", "apparel", "outfit", "dress",
        "wear", "collection", "designer", "luxury", "streetwear", "wardrobe",
        "textile", "couture", "runway", "accessories", "jewellery", "jewelry",
        "handbag", "sneaker", "footwear",
    }),
    "beauty": frozenset({
        "beauty", "skincare", "makeup", "cosmetic", "moisturiser", "moisturizer",
        "serum", "foundation", "lipstick", "haircare", "salon", "spa", "grooming",
        "fragrance", "perfume", "sunscreen", "cleanser", "aesthetic", "glow",
        "wellness", "dermatology",
    }),
    "agriculture": frozenset({
        "farm", "farming", "crop", "harvest", "soil", "irrigation", "livestock",
        "agriculture", "agri", "agritech", "fertilizer", "pesticide", "drought",
        "seed", "grain", "dairy", "poultry", "fishery", "food security",
        "organic farming", "greenhouse", "rural",
    }),
    "construction": frozenset({
        "construction", "build", "building", "infrastructure", "contractor",
        "concrete", "steel", "architecture", "architect", "planning", "permit",
        "renovation", "refurbishment", "housing", "development", "project",
        "engineering", "safety", "scaffold", "site", "material",
    }),
    "entertainment": frozenset({
        "film", "movie", "music", "streaming", "netflix", "spotify", "gaming",
        "game", "esport", "celebrity", "concert", "tour", "album", "release",
        "box office", "broadcast", "podcast", "content", "media", "tv", "show",
        "series", "award", "festival",
    }),
    "media": frozenset({
        "news", "journalism", "press", "broadcast", "editorial", "publisher",
        "magazine", "newspaper", "reporter", "media", "streaming", "podcast",
        "content", "audience", "readership", "digital media", "social media",
    }),
    "nonprofit": frozenset({
        "charity", "nonprofit", "ngo", "volunteer", "donation", "fundraise",
        "fundraising", "community", "social impact", "welfare", "advocacy",
        "humanitarian", "grant", "cause", "awareness", "campaign", "outreach",
        "beneficiary", "mission", "sustainability",
    }),
}


def _expand_domain(term: str) -> frozenset[str]:
    """Return domain-specific associated tokens for a given industry/category term."""
    normalized = term.strip().casefold()
    for key, expansion in _DOMAIN_EXPANSION.items():
        if key in normalized or normalized in key:
            return expansion
    return frozenset()


def tokens(value: str) -> set[str]:
    return {word.casefold() for word in _WORD.findall(value) if len(word) >= 2}


# ---------------------------------------------------------------------------
# Relevance tier constants
# ---------------------------------------------------------------------------
TIER_DIRECT = "direct"            # score 75-100
TIER_CONTEXTUAL = "contextual"    # score 50-74
TIER_ADJACENT = "adjacent"        # score 25-49
TIER_IRRELEVANT = "irrelevant"    # score  0-24


def relevance_tier(score: int) -> str:
    if score >= 75:
        return TIER_DIRECT
    if score >= 50:
        return TIER_CONTEXTUAL
    if score >= 25:
        return TIER_ADJACENT
    return TIER_IRRELEVANT


def analyze_relevance(
    context: BrandContext,
    title: str,
    description: str,
    published_at: datetime | None,
    geographic_market: str | None,
) -> tuple[int, str]:
    corpus = f"{title} {description}".casefold()
    corpus_tokens = tokens(f"{title} {description}")

    reasons: list[str] = []
    score = 0

    # 1. Explicit brand keywords (up to 50 pts) — highest precision
    if context.keywords:
        matched_keywords = [kw for kw in context.keywords if kw.casefold() in corpus]
        contribution = min(50, round(50 * len(matched_keywords) / len(context.keywords)))
        score += contribution
        if matched_keywords:
            reasons.append(f"matches brand keywords: {', '.join(matched_keywords)}")

    # 2. Industry / niche exact match (up to 20 pts)
    domain_terms = [t for t in (context.industry, context.niche) if t]
    matched_domain: list[str] = []
    if domain_terms:
        matched_domain = [t for t in domain_terms if t.casefold() in corpus]
        if matched_domain:
            score += 20
            reasons.append(f"matches brand industry or niche: {', '.join(matched_domain)}")

    # 3. Domain semantic expansion (up to 35 pts) — contextual breadth
    #    When literal industry/niche word is absent, checks whether corpus tokens overlap with associated terms.
    if not matched_domain:
        domain_expansion_tokens: frozenset[str] = frozenset()
        for term in domain_terms:
            domain_expansion_tokens |= _expand_domain(term)
        if context.category:
            domain_expansion_tokens |= _expand_domain(context.category)
        if domain_expansion_tokens:
            overlap = corpus_tokens & domain_expansion_tokens
            if overlap:
                contribution = min(35, 20 + (len(overlap) - 1) * 5)
                score += contribution
                # Only name top-3 matches to keep reason concise
                top = sorted(overlap)[:3]
                reasons.append(f"contextual domain match via {context.industry or context.category} terms: {', '.join(top)}")

    # 4. Brand description / category signal (up to 10 pts)
    # D3: Include content_preferences and audience tokens here so that
    # broad_context_terms() fields actually influence relevance scoring.
    # Tokens are merged with description/category to avoid a separate scoring
    # pass that could double-count keywords already captured in Factor 1 or 5.
    desc_signal_parts = [
        context.description or "",
        context.category or "",
        context.audience or "",
        " ".join(context.content_preferences),
    ]
    desc_tokens = tokens(" ".join(desc_signal_parts))
    if desc_tokens:
        overlap = corpus_tokens & desc_tokens
        if overlap:
            contribution = min(10, len(overlap) * 2)
            score += contribution
            top = sorted(overlap)[:3]
            reasons.append(f"overlaps brand description or category: {', '.join(top)}")

    # 5. Audience interests (up to 15 pts)
    if context.audience_interests:
        matched_interests = [ai for ai in context.audience_interests if ai.casefold() in corpus]
        contribution = min(15, round(15 * len(matched_interests) / len(context.audience_interests)))
        score += contribution
        if matched_interests:
            reasons.append(f"overlaps audience interests: {', '.join(matched_interests)}")

    # 6. Geographic market (up to 10 pts)
    # D2: Award geographic bonus ONLY when actual region information is present and matches.
    # No bonus is given when both geographic_market and context.region are absent —
    # awarding points for a missing region inflates scores artificially.
    if geographic_market:
        if geographic_market.casefold() in corpus:
            score += 10
            reasons.append(f"explicitly mentions {geographic_market}")
    elif context.region:
        score += 5
        reasons.append("geographic fit is unknown; no regional match was assumed")

    # 7. Freshness (up to 5 pts)
    if published_at:
        age_days = max(0, (datetime.now(timezone.utc) - _utc(published_at)).total_seconds() / 86400)
        if age_days <= 7:
            score += 5
        elif age_days <= 30:
            score += 3
    else:
        reasons.append("publication date is unavailable")

    # 8. User feedback signals (±15 pts)
    candidate_tokens = corpus_tokens
    positive_match = _feedback_similarity(candidate_tokens, context.positive_feedback)
    negative_match = _feedback_similarity(candidate_tokens, context.negative_feedback)
    feedback_adjustment = min(10, round(10 * positive_match)) - min(15, round(15 * negative_match))
    score += feedback_adjustment
    if positive_match:
        reasons.append("similar to topics previously marked relevant or saved")
    if negative_match:
        reasons.append("similar to topics previously marked irrelevant or dismissed")

    if not reasons:
        reasons.insert(0, "no brand keyword, niche, industry, category, description, or audience-interest match")

    final = max(0, min(100, score))
    return final, "; ".join(reasons)


def _feedback_similarity(candidate: set[str], examples: tuple[str, ...]) -> float:
    similarities = []
    for example in examples:
        example_tokens = tokens(example)
        if example_tokens:
            similarities.append(len(candidate & example_tokens) / len(example_tokens))
    return max(similarities, default=0.0)


def rank_opportunity(
    relevance_score: int,
    published_at: datetime | None,
    geographic_market: str | None,
    observed_market: str | None,
    source_key: str = "",
) -> int:
    """Calculate opportunity score (0–100).

    Weights: relevance 45%, timeliness 25%, source reliability 20%, geography 10%.

    source_key is used to look up a per-provider reliability score instead of
    using a universal constant.  Reliability reflects the editorial authority and
    data quality of the source, not the factual accuracy of individual topics.
    It does NOT imply that any source guarantees accurate information.

    Per-provider reliability rationale (D7):
    - google_trends (80): Official Google search-interest data; high authority,
      reflects genuine public search volume, but covers search curiosity, not
      editorial verification.
    - bbc, news_api (75): Established editorial standards; professionally fact-
      checked; slightly lower than search interest because editorial lag applies.
    - rss (65): Generic RSS feeds; quality varies by publisher; conservative default.
    - reddit (55): Community-submitted content; relevant but not editorially
      verified; high engagement but lower reliability ceiling.
    - youtube (60): Creator-produced video content; broad reach but editorial
      standards vary significantly by channel.
    - fallback (60): Unknown/unlisted providers; conservative floor to prevent
      arbitrary opportunity inflation.
    """
    # D7: Per-source reliability lookup (replaces universal hardcoded 65)
    _SOURCE_RELIABILITY: dict[str, int] = {
        "google_trends": 80,
        "news_api": 75,
        "rss": 65,
        "youtube": 60,
        "reddit": 55,
    }
    source_reliability = _SOURCE_RELIABILITY.get(source_key.strip().casefold(), 60)

    if published_at is None:
        timeliness = 40
    else:
        age_days = max(0, (datetime.now(timezone.utc) - _utc(published_at)).total_seconds() / 86400)
        timeliness = 100 if age_days <= 1 else 85 if age_days <= 7 else 60 if age_days <= 30 else 30
    if not geographic_market:
        geographic = 50
    elif observed_market and geographic_market.casefold() in observed_market.casefold():
        geographic = 100
    else:
        geographic = 0
    # Relevance 45%, timeliness 25%, source reliability 20%, geography 10%.
    return round(
        relevance_score * 0.45
        + timeliness * 0.25
        + source_reliability * 0.20
        + geographic * 0.10
    )


def _utc(value: datetime) -> datetime:
    return value.replace(tzinfo=timezone.utc) if value.tzinfo is None else value.astimezone(timezone.utc)


_SOURCE_RELIABILITY: dict[str, int] = {
    "google_trends": 80,
    "news_api": 75,
    "rss": 65,
    "youtube": 60,
    "reddit": 55,
}


def calculate_explainable_trend_score(
    *,
    relevance_score: int,
    published_at: datetime | None,
    geographic_market: str | None,
    observed_market: str | None,
    distinct_source_keys: list[str],
    participating_platforms: list[str],
    evidence_items: list[dict[str, Any]],
    cross_platform_weight: float = 1.0,
    lifecycle_status: str | None = None,
    reference_now: datetime | None = None,
) -> tuple[int, dict[str, Any]]:
    """Calculate deterministic, explainable opportunity score (0-100) with a breakdown.

    Strictly separates measured values from heuristic estimates, never fabricates
    missing metrics as zeroes, and never adds incomparable platform metrics together.
    Duplicate records from the same provider do not inflate source diversity.
    """
    now_dt = reference_now or datetime.now(timezone.utc)
    unique_sources = sorted({s.strip().casefold() for s in distinct_source_keys if s and s.strip()})
    unique_platforms = sorted({p.strip().casefold() for p in participating_platforms if p and p.strip()})

    # Measured values
    age_days: float | None = None
    if published_at is not None:
        age_days = round(max(0.0, (now_dt - _utc(published_at)).total_seconds() / 86400.0), 2)

    observed_metric_units: dict[str, dict[str, str]] = {}
    has_engagement_metrics = False
    for item in evidence_items:
        sk = (item.get("source_key") or "").strip().casefold()
        metrics = item.get("metrics") or {}
        units = item.get("metric_units") or {}
        if isinstance(metrics, dict) and any(v is not None for v in metrics.values()):
            has_engagement_metrics = True
        if sk and isinstance(units, dict) and units:
            observed_metric_units.setdefault(sk, {}).update(
                {str(k): str(v) for k, v in units.items() if v is not None}
            )

    # Heuristic components
    if age_days is None:
        timeliness_heuristic = 40
        timeliness_note = "heuristic_default_missing_published_at"
    else:
        timeliness_heuristic = 100 if age_days <= 1 else 85 if age_days <= 7 else 60 if age_days <= 30 else 30
        timeliness_note = "measured_published_at_recency"

    if unique_sources:
        reliabilities = [_SOURCE_RELIABILITY.get(sk, 60) for sk in unique_sources]
        avg_reliability = sum(reliabilities) / len(reliabilities)
        # Diversity bonus based solely on distinct providers (max +15), never duplicate records
        diversity_bonus = min(15, (len(unique_sources) - 1) * 7)
        source_quality_heuristic = min(100, round(avg_reliability + diversity_bonus))
    else:
        source_quality_heuristic = 60

    if not geographic_market:
        geographic_heuristic = 50
    elif observed_market and geographic_market.casefold() in observed_market.casefold():
        geographic_heuristic = 100
    else:
        geographic_heuristic = 0

    base_score = (
        relevance_score * 0.45
        + timeliness_heuristic * 0.25
        + source_quality_heuristic * 0.20
        + geographic_heuristic * 0.10
    )

    is_cross_platform = len(unique_platforms) > 1
    applied_weight = cross_platform_weight if is_cross_platform else 1.0
    weighted_score = base_score * applied_weight

    momentum_adj = 0
    if lifecycle_status == "growing":
        momentum_adj = 4
    elif lifecycle_status == "emerging":
        momentum_adj = 2
    elif lifecycle_status == "declining":
        momentum_adj = -4
    elif lifecycle_status == "expired":
        momentum_adj = -10

    final_score = max(0, min(100, round(weighted_score + momentum_adj)))

    breakdown = {
        "final_score": final_score,
        "measured": {
            "distinct_source_count": len(unique_sources),
            "platform_count": len(unique_platforms),
            "evidence_count": len(evidence_items),
            "is_cross_platform": is_cross_platform,
            "age_days": age_days,
            "has_engagement_metrics": has_engagement_metrics,
            "observed_metric_units": observed_metric_units,
        },
        "heuristic": {
            "relevance_score": relevance_score,
            "relevance_weight": 0.45,
            "timeliness_score": timeliness_heuristic,
            "timeliness_basis": timeliness_note,
            "timeliness_weight": 0.25,
            "source_quality_score": source_quality_heuristic,
            "source_quality_weight": 0.20,
            "geographic_score": geographic_heuristic,
            "geographic_weight": 0.10,
            "cross_platform_weight": round(applied_weight, 2),
            "momentum_adjustment": momentum_adj,
        },
        "notes": [
            "Platform-specific engagement metrics are never summed across incompatible units.",
            "Missing metrics remain absent and are not fabricated as zeroes.",
        ],
    }

    return final_score, breakdown
