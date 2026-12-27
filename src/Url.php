<?php

namespace Ace;

/**
 * Url — Safe URL building, query manipulation, validation, and signed URL helpers.
 */
class Url
{
    public static function build(string $base, array $query = [], ?string $fragment = null): string
    {
        $url = $base;
        if (!empty($query)) {
            $qs = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            $url .= (str_contains($url, '?') ? '&' : '?') . $qs;
        }
        if ($fragment !== null && $fragment !== '') {
            $url .= '#' . ltrim($fragment, '#');
        }
        return $url;
    }

    public static function withQuery(string $url, array $params): string
    {
        $parts = parse_url($url) ?: [];
        $existing = [];
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $existing);
        }
        $merged = array_merge($existing, $params);
        $parts['query'] = http_build_query($merged, '', '&', PHP_QUERY_RFC3986);
        return self::assemble($parts);
    }

    public static function withoutQuery(string $url, array $keys): string
    {
        $parts = parse_url($url) ?: [];
        $existing = [];
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $existing);
        }
        foreach ($keys as $key) {
            unset($existing[$key]);
        }
        $parts['query'] = http_build_query($existing, '', '&', PHP_QUERY_RFC3986);
        return self::assemble($parts);
    }

    public static function isAbsolute(string $url): bool
    {
        return (bool) preg_match('#^https?://#i', $url);
    }

    public static function isSameHost(string $url, string $referenceUrl): bool
    {
        $a = strtolower((string) parse_url($url, PHP_URL_HOST));
        $b = strtolower((string) parse_url($referenceUrl, PHP_URL_HOST));
        return $a !== '' && $a === $b;
    }

    public static function sanitize(string $url, array $allowedSchemes = ['http', 'https', 'mailto']): string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return '';
        }
        $scheme = parse_url($trimmed, PHP_URL_SCHEME);
        if ($scheme !== null && $scheme !== false) {
            if (!in_array(strtolower($scheme), array_map('strtolower', $allowedSchemes), true)) {
                return '';
            }
        }
        return $trimmed;
    }

    public static function signed(string $url, string $secret, int $expiresInSeconds = 3600): string
    {
        $expires = time() + max(1, $expiresInSeconds);
        $unsigned = self::withQuery($url, ['expires' => $expires]);
        $signature = hash_hmac('sha256', $unsigned, $secret);
        return self::withQuery($unsigned, ['signature' => $signature]);
    }

    public static function verifySigned(string $signedUrl, string $secret): bool
    {
        $parts = parse_url($signedUrl) ?: [];
        if (empty($parts['query'])) {
            return false;
        }
        parse_str($parts['query'], $query);
        $signature = $query['signature'] ?? '';
        $expires = isset($query['expires']) ? (int) $query['expires'] : 0;

        if (!is_string($signature) || $signature === '' || $expires < time()) {
            return false;
        }

        $unsigned = self::withoutQuery($signedUrl, ['signature']);
        $expected = hash_hmac('sha256', $unsigned, $secret);
        return hash_equals($expected, $signature);
    }

    private static function assemble(array $parts): string
    {
        $url = '';
        if (!empty($parts['scheme'])) {
            $url .= $parts['scheme'] . '://';
        }
        if (!empty($parts['user'])) {
            $url .= $parts['user'];
            if (!empty($parts['pass'])) {
                $url .= ':' . $parts['pass'];
            }
            $url .= '@';
        }
        $url .= $parts['host'] ?? '';
        if (!empty($parts['port'])) {
            $url .= ':' . $parts['port'];
        }
        $url .= $parts['path'] ?? '';
        if (!empty($parts['query'])) {
            $url .= '?' . $parts['query'];
        }
        if (!empty($parts['fragment'])) {
            $url .= '#' . $parts['fragment'];
        }
        return $url;
    }
}
