<?php

namespace App\Services;

use App\Models\TrendSource;
use Illuminate\Support\Collection;
use RuntimeException;

class TrendSourceRegistry
{
    /**
     * Load canonical provider definitions shared with the Python AI engine.
     *
     * @return array<int, array<string, mixed>>
     */
    public function definitions(): array
    {
        $path = base_path('config/trend_providers.json');
        if (! is_file($path)) {
            throw new RuntimeException("Canonical provider contract missing at {$path}");
        }

        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $providers = $decoded['providers'] ?? null;
        if (! is_array($providers)) {
            throw new RuntimeException('Invalid canonical provider contract: providers must be an array.');
        }

        return $providers;
    }

    /**
     * All canonical provider keys (8 core platforms + additional news source).
     *
     * @return array<int, string>
     */
    public function allowedSourceKeys(): array
    {
        return array_values(array_map(
            static fn (array $provider): string => (string) $provider['id'],
            $this->definitions(),
        ));
    }

    /**
     * All provider descriptors with resolved runtime configuration, authorization,
     * and last-known execution status.
     */
    public function all(): Collection
    {
        return collect($this->definitions())->map(function (array $provider): array {
            $key = (string) $provider['id'];
            $name = (string) $provider['name'];
            $type = (string) ($provider['category'] ?? $key);
            $implementationStatus = (string) ($provider['implementation_status'] ?? 'implemented');

            $record = TrendSource::query()->firstOrCreate(
                ['source_key' => $key],
                ['name' => $name, 'type' => $type],
            );

            if ($record->name !== $name || $record->type !== $type) {
                $record->update(['name' => $name, 'type' => $type]);
            }

            [$configStatus, $authStatus, $baseConnectionStatus] = $this->resolveRuntimeState($provider);

            $connectionStatus = match ($baseConnectionStatus) {
                'ready' => $record->connection_status === 'error' ? 'error' : 'ready',
                default => $baseConnectionStatus,
            };

            $executionStatus = match (true) {
                $record->connection_status === 'error' && $record->last_error !== null => 'failed',
                $record->last_successful_research_at !== null => 'succeeded',
                default => 'never_run',
            };

            return [
                'id' => $key,
                'key' => $key,
                'name' => $name,
                'type' => $type,
                'platform' => (string) ($provider['platform'] ?? $key),
                'category' => $type,
                'is_core_eight' => (bool) ($provider['is_core_eight'] ?? true),
                'implementation_status' => $implementationStatus,
                'configuration_status' => $configStatus,
                'authorization_status' => $authStatus,
                'execution_status' => $executionStatus,
                'connection_status' => $connectionStatus,
                'supported_discovery' => $provider['supported_discovery'] ?? [],
                'limitations' => $provider['limitations'] ?? null,
                'execution_method' => $provider['execution_method'] ?? null,
                'timeout_seconds' => (int) ($provider['timeout_seconds'] ?? 10),
                'supports_normalization' => (bool) ($provider['supports_normalization'] ?? true),
                'supports_geographic_market' => (bool) ($provider['supports_geographic_market'] ?? false),
                'requires_paid_tier' => (bool) ($provider['requires_paid_tier'] ?? false),
                'last_successful_research_at' => $record->last_successful_research_at,
                'last_error' => $record->last_error,
                'rate_limit_resets_at' => $record->rate_limit_resets_at,
            ];
        })->values();
    }

    /**
     * Resolve configuration_status, authorization_status, and base connection_status.
     *
     * @param  array<string, mixed>  $provider
     * @return array{0: string, 1: string, 2: string}
     */
    private function resolveRuntimeState(array $provider): array
    {
        $key = (string) $provider['id'];
        $defaultAvailability = (string) ($provider['default_availability'] ?? 'configuration_required');
        $implementationStatus = (string) ($provider['implementation_status'] ?? 'implemented');

        if ($implementationStatus !== 'implemented') {
            return ['not_applicable', 'not_required', 'unsupported'];
        }

        if ($defaultAvailability === 'restricted') {
            return ['not_applicable', 'restricted', 'restricted'];
        }

        return match ($key) {
            'google_trends' => ['not_applicable', 'not_required', 'ready'],
            'rss' => count(config('services.trends.rss_feeds', [])) > 0
                ? ['configured', 'not_required', 'ready']
                : ['configuration_required', 'not_required', 'configuration_required'],
            'news_api' => filled(config('services.trends.news_api_key'))
                ? ['configured', 'not_required', 'ready']
                : ['configuration_required', 'not_required', 'configuration_required'],
            'youtube' => filled(config('services.trends.youtube_api_key'))
                ? ['configured', 'not_required', 'ready']
                : ['configuration_required', 'not_required', 'configuration_required'],
            'reddit' => (filled(config('services.trends.reddit_client_id')) && filled(config('services.trends.reddit_client_secret')))
                ? ['configured', 'authorized', 'ready']
                : ['configuration_required', 'authorization_required', 'configuration_required'],
            'instagram' => (filled(env('INSTAGRAM_ACCESS_TOKEN', env('META_ACCESS_TOKEN'))) && filled(env('INSTAGRAM_ACCOUNT_ID', env('META_INSTAGRAM_ACCOUNT_ID'))))
                ? ['configured', 'authorized', 'ready']
                : ['configuration_required', 'authorization_required', 'authorization_required'],
            default => ['configuration_required', 'not_required', 'unsupported'],
        };
    }
}
