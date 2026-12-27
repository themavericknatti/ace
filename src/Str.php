<?php

namespace Ace;

/**
 * Str — Zero-dependency string manipulation helpers.
 */
class Str
{
    public static function slug(string $value, string $separator = '-'): string
    {
        $value = mb_strtolower($value, 'UTF-8');
        if (function_exists('iconv')) {
            $trans = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
            if ($trans !== false) {
                $value = $trans;
            }
        }
        $value = preg_replace('/[^a-z0-9\s' . preg_quote($separator, '/') . ']+/', '', $value) ?? '';
        $value = preg_replace('/[\s' . preg_quote($separator, '/') . ']+/', $separator, trim($value)) ?? '';
        return trim($value, $separator);
    }

    public static function limit(string $value, int $limit = 100, string $end = '…'): string
    {
        if (mb_strwidth($value, 'UTF-8') <= $limit) {
            return $value;
        }
        return rtrim(mb_strimwidth($value, 0, $limit, '', 'UTF-8')) . $end;
    }

    public static function words(string $value, int $words = 20, string $end = '…'): string
    {
        preg_match('/^\s*+(?:\S++\s*+){1,' . max(1, $words) . '}/u', $value, $matches);
        if (!isset($matches[0]) || mb_strlen($value, 'UTF-8') === mb_strlen($matches[0], 'UTF-8')) {
            return $value;
        }
        return rtrim($matches[0]) . $end;
    }

    public static function studly(string $value): string
    {
        $words = explode(' ', str_replace(['-', '_'], ' ', $value));
        $studly = array_map(static fn(string $w): string => mb_convert_case($w, MB_CASE_TITLE, 'UTF-8'), $words);
        return implode('', $studly);
    }

    public static function camel(string $value): string
    {
        return lcfirst(self::studly($value));
    }

    public static function snake(string $value, string $delimiter = '_'): string
    {
        if (!ctype_lower($value)) {
            $value = preg_replace('/\s+/u', '', ucwords($value)) ?? $value;
            $value = preg_replace('/(.)(?=[A-Z])/u', '$1' . $delimiter, $value) ?? $value;
            $value = mb_strtolower($value, 'UTF-8');
        }
        return $value;
    }

    public static function mask(string $value, string $char = '*', int $start = 0, ?int $length = null): string
    {
        $len = mb_strlen($value, 'UTF-8');
        if ($len === 0) {
            return '';
        }
        $segment = mb_substr($value, $start, $length, 'UTF-8');
        $segLen = mb_strlen($segment, 'UTF-8');
        if ($segLen === 0) {
            return $value;
        }
        $realStart = $start < 0 ? max(0, $len + $start) : min($start, $len);
        $prefix = mb_substr($value, 0, $realStart, 'UTF-8');
        $suffix = mb_substr($value, $realStart + $segLen, null, 'UTF-8');
        return $prefix . str_repeat($char, $segLen) . $suffix;
    }

    public static function random(int $length = 32): string
    {
        $bytes = max(1, (int) ceil($length / 2));
        return substr(bin2hex(random_bytes($bytes)), 0, max(0, $length));
    }

    public static function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    public static function contains(string $haystack, string|array $needles, bool $ignoreCase = false): bool
    {
        if ($ignoreCase) {
            $haystack = mb_strtolower($haystack, 'UTF-8');
        }
        foreach ((array) $needles as $needle) {
            $n = $ignoreCase ? mb_strtolower((string) $needle, 'UTF-8') : (string) $needle;
            if ($n !== '' && str_contains($haystack, $n)) {
                return true;
            }
        }
        return false;
    }

    public static function startsWith(string $haystack, string|array $needles): bool
    {
        foreach ((array) $needles as $needle) {
            if ((string) $needle !== '' && str_starts_with($haystack, (string) $needle)) {
                return true;
            }
        }
        return false;
    }

    public static function endsWith(string $haystack, string|array $needles): bool
    {
        foreach ((array) $needles as $needle) {
            if ((string) $needle !== '' && str_ends_with($haystack, (string) $needle)) {
                return true;
            }
        }
        return false;
    }

    public static function excerpt(string $htmlOrText, int $length = 140, string $end = '…'): string
    {
        $plain = trim(preg_replace('/\s+/', ' ', strip_tags($htmlOrText)) ?? '');
        return self::limit($plain, $length, $end);
    }
}
