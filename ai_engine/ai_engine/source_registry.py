from __future__ import annotations

from dataclasses import asdict, dataclass, field
import json
import os
from pathlib import Path
from typing import Any

# Standard availability classifications:
# - operational: connector is implemented, credentials/auth are present, service is eligible to query.
# - configuration_required: connector is implemented but awaiting configuration or API credentials in environment.
# - authorization_required: requires end-user OAuth connection (e.g. Instagram Professional account).
# - approval_required: requires third-party platform application/developer review.
# - restricted: platform terms or paywalls prohibit $0 commercial trend discovery (e.g. X $100/mo, Facebook deprecated, TikTok academic-only).
# - unsupported: provider ID is not recognized.
# - temporarily_unavailable: rate limit exceeded or upstream service outage.
# - error: connector encountered an unexpected execution failure.

AVAILABILITY_OPERATIONAL = "operational"
AVAILABILITY_CONFIG_REQUIRED = "configuration_required"
AVAILABILITY_AUTH_REQUIRED = "authorization_required"
AVAILABILITY_APPROVAL_REQUIRED = "approval_required"
AVAILABILITY_RESTRICTED = "restricted"
AVAILABILITY_UNSUPPORTED = "unsupported"
AVAILABILITY_TEMP_UNAVAILABLE = "temporarily_unavailable"
AVAILABILITY_ERROR = "error"

_CANONICAL_CONTRACT_PATH = Path(__file__).resolve().parents[2] / "config" / "trend_providers.json"


@dataclass
class SourceDescriptor:
    source_key: str
    platform: str
    name: str
    source_type: str
    availability: str
    is_operational: bool
    requires_auth: bool
    requires_paid: bool
    supported_discovery: list[str] = field(default_factory=list)
    geographic_limitations: str | None = None
    rate_limit_info: str | None = None
    freshness_characteristics: str = "realtime"
    reliability: float = 0.85
    limitation_message: str | None = None
    required_env_vars: list[str] = field(default_factory=list)
    implementation_status: str = "implemented"
    configuration_status: str = "not_applicable"
    authorization_status: str = "not_required"
    execution_method: str = "official_api"
    timeout_seconds: int = 10
    supports_normalization: bool = True
    supports_geographic_market: bool = False
    is_core_eight: bool = True

    def to_dict(self) -> dict[str, Any]:
        return asdict(self)


def load_canonical_provider_contract() -> list[dict[str, Any]]:
    if not _CANONICAL_CONTRACT_PATH.exists():
        raise FileNotFoundError(f"Canonical provider contract missing at {_CANONICAL_CONTRACT_PATH}")
    with _CANONICAL_CONTRACT_PATH.open("r", encoding="utf-8") as fh:
        data = json.load(fh)
    providers = data.get("providers")
    if not isinstance(providers, list):
        raise ValueError("Invalid canonical provider contract: 'providers' must be a list.")
    return providers


class SourceRegistry:
    """Unified Source Registry backed by config/trend_providers.json.

    Single source of truth describing capability, implementation, configuration,
    authorization, and operational availability across all trend discovery providers.
    """

    def __init__(self) -> None:
        self._descriptors: dict[str, SourceDescriptor] = {}
        self._register_from_canonical_contract()

    def _resolve_runtime_states(self, entry: dict[str, Any]) -> tuple[str, bool, str, str]:
        key = entry["id"]
        default_avail = entry.get("default_availability", AVAILABILITY_CONFIG_REQUIRED)

        if default_avail == AVAILABILITY_RESTRICTED:
            return AVAILABILITY_RESTRICTED, False, "not_applicable", AVAILABILITY_RESTRICTED

        if key == "google_trends":
            return AVAILABILITY_OPERATIONAL, True, "not_applicable", "not_required"

        if key == "rss":
            configured = bool(os.getenv("TREND_RSS_FEEDS", "").strip())
            return (
                (AVAILABILITY_OPERATIONAL, True, "configured", "not_required")
                if configured
                else (AVAILABILITY_CONFIG_REQUIRED, False, "configuration_required", "not_required")
            )

        if key == "youtube":
            configured = bool((os.getenv("YOUTUBE_API_KEY", "") or os.getenv("YOUTUBE_DATA_API_KEY", "")).strip())
            return (
                (AVAILABILITY_OPERATIONAL, True, "configured", "not_required")
                if configured
                else (AVAILABILITY_CONFIG_REQUIRED, False, "configuration_required", "not_required")
            )

        if key == "reddit":
            configured = bool(os.getenv("REDDIT_CLIENT_ID", "").strip() and os.getenv("REDDIT_CLIENT_SECRET", "").strip())
            return (
                (AVAILABILITY_OPERATIONAL, True, "configured", "not_required")
                if configured
                else (AVAILABILITY_CONFIG_REQUIRED, False, "configuration_required", "not_required")
            )

        if key == "instagram":
            token = (os.getenv("INSTAGRAM_ACCESS_TOKEN", "") or os.getenv("META_ACCESS_TOKEN", "")).strip()
            account_id = (os.getenv("INSTAGRAM_ACCOUNT_ID", "") or os.getenv("META_INSTAGRAM_ACCOUNT_ID", "")).strip()
            authorized = bool(token and account_id)
            return (
                (AVAILABILITY_OPERATIONAL, True, "configured", "authorized")
                if authorized
                else (AVAILABILITY_AUTH_REQUIRED, False, "configuration_required" if not account_id else "configured", AVAILABILITY_AUTH_REQUIRED)
            )

        if key == "news_api":
            configured = bool((os.getenv("NEWSAPI_API_KEY", "") or os.getenv("NEWS_API_KEY", "")).strip())
            return (
                (AVAILABILITY_OPERATIONAL, True, "configured", "not_required")
                if configured
                else (AVAILABILITY_CONFIG_REQUIRED, False, "configuration_required", "not_required")
            )

        return AVAILABILITY_UNSUPPORTED, False, "configuration_required", "not_required"

    def _register_from_canonical_contract(self) -> None:
        reliability_map = {
            "google_trends": 0.95,
            "rss": 0.90,
            "youtube": 0.92,
            "reddit": 0.88,
            "instagram": 0.80,
            "news_api": 0.75,
        }

        for entry in load_canonical_provider_contract():
            key = entry["id"]
            availability, is_operational, config_status, auth_status = self._resolve_runtime_states(entry)
            limitations = entry.get("limitations")

            self.register(SourceDescriptor(
                source_key=key,
                platform=entry.get("platform", key),
                name=entry["name"],
                source_type=entry.get("category", key),
                availability=availability,
                is_operational=is_operational,
                requires_auth=bool(entry.get("requires_authorization", False)),
                requires_paid=bool(entry.get("requires_paid_tier", False)),
                supported_discovery=list(entry.get("supported_discovery", [])),
                geographic_limitations=limitations,
                rate_limit_info=limitations,
                reliability=reliability_map.get(key, 0.0 if not is_operational else 0.75),
                limitation_message=None if is_operational and key not in {"google_trends", "news_api"} else limitations,
                required_env_vars=list(entry.get("required_env_vars", [])),
                implementation_status=entry.get("implementation_status", "implemented"),
                configuration_status=config_status,
                authorization_status=auth_status,
                execution_method=entry.get("execution_method", "official_api"),
                timeout_seconds=int(entry.get("timeout_seconds", 10)),
                supports_normalization=bool(entry.get("supports_normalization", True)),
                supports_geographic_market=bool(entry.get("supports_geographic_market", False)),
                is_core_eight=bool(entry.get("is_core_eight", True)),
            ))

    def register(self, descriptor: SourceDescriptor) -> None:
        self._descriptors[descriptor.source_key] = descriptor

    def get(self, source_key: str) -> SourceDescriptor | None:
        return self._descriptors.get(source_key)

    def all(self) -> list[SourceDescriptor]:
        return list(self._descriptors.values())

    def get_operational(self) -> list[SourceDescriptor]:
        return [d for d in self._descriptors.values() if d.is_operational]

    def get_status_payload(self) -> list[dict[str, Any]]:
        return [
            {
                "id": d.source_key,
                "source_key": d.source_key,
                "platform": d.platform,
                "name": d.name,
                "source_type": d.source_type,
                "category": d.source_type,
                "is_core_eight": d.is_core_eight,
                "implementation_status": d.implementation_status,
                "configuration_status": d.configuration_status,
                "authorization_status": d.authorization_status,
                "availability": d.availability,
                "is_operational": d.is_operational,
                "requires_auth": d.requires_auth,
                "requires_paid": d.requires_paid,
                "supported_discovery": d.supported_discovery,
                "execution_method": d.execution_method,
                "timeout_seconds": d.timeout_seconds,
                "supports_normalization": d.supports_normalization,
                "supports_geographic_market": d.supports_geographic_market,
                "limitation_message": d.limitation_message,
            }
            for d in self._descriptors.values()
        ]
