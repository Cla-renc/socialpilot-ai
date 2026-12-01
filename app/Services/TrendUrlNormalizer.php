<?php

namespace App\Services;

class TrendUrlNormalizer
{
    /**
     * Tracking query parameters stripped to match Python ai_engine.normalization.clean_url().
     *
     * @var array<int, string>
     */
    private const STRIP_QUERY_PARAMS = [
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_term',
        'utm_content',
        'utm_id',
        'ref',
        'ref_src',
        'fbclid',
        'gclid',
        'dclid',
        'msclkid',
        'mc_cid',
        'mc_eid',
        'igshid',
        'si',
        'feature',
    ];

    /**
     * Normalize a source URL with exact behavioral parity to Python clean_url().
     */
    public static function normalize(?string $url): string
    {
        if ($url === null || $url === '') {
            return '';
        }

        $trimmed = trim($url);
        if ($trimmed === '') {
            return '';
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return $trimmed;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }

        $port = $parts['port'] ?? null;
        $portSuffix = '';
        if ($port !== null) {
            $portInt = (int) $port;
            if (! (($scheme === 'http' && $portInt === 80) || ($scheme === 'https' && $portInt === 443))) {
                $portSuffix = ':'.$portInt;
            }
        }

        $auth = '';
        if (! empty($parts['user'])) {
            $auth = strtolower((string) $parts['user']);
            if (isset($parts['pass'])) {
                $auth .= ':'.strtolower((string) $parts['pass']);
            }
            $auth .= '@';
        }

        $path = $parts['path'] ?? '';
        if (strlen($path) > 1) {
            $path = rtrim($path, '/');
        }

        $queryStr = '';
        if (isset($parts['query']) && $parts['query'] !== '') {
            $pairs = [];
            foreach (explode('&', $parts['query']) as $segment) {
                if ($segment === '') {
                    continue;
                }
                $kv = explode('=', $segment, 2);
                $key = urldecode($kv[0]);
                $val = isset($kv[1]) ? urldecode($kv[1]) : '';
                $lk = strtolower($key);
                if (str_starts_with($lk, 'utm_') || in_array($lk, self::STRIP_QUERY_PARAMS, true)) {
                    continue;
                }
                $pairs[] = [$key, $val];
            }

            usort($pairs, static fn (array $a, array $b): int => strcmp($a[0], $b[0]) ?: strcmp($a[1], $b[1]));

            if ($pairs !== []) {
                $queryStr = implode('&', array_map(
                    static fn (array $pair): string => urlencode($pair[0]).'='.urlencode($pair[1]),
                    $pairs,
                ));
            }
        }

        return $scheme.'://'.$auth.$host.$portSuffix.$path.($queryStr !== '' ? '?'.$queryStr : '');
    }
}
