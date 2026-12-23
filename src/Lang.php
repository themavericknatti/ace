<?php

namespace Ace;

/**
 * Lightweight file-based localization.
 *
 * Translation sources:
 *   - lang/{locale}/{file}.php  -> dotted keys such as "messages.welcome"
 *   - lang/{locale}.json        -> flat keys such as "Welcome back"
 */
class Lang
{
    private static string $locale = 'en';
    private static string $fallback = 'en';
    private static ?string $langDir = null;

    /** @var array<string, array<string, array<string, mixed>>> */
    private static array $loaded = [];

    /** @var array<string, array<string, string>> */
    private static array $json = [];

    public static function configure(string $locale = 'en', string $fallback = 'en', ?string $langDir = null): void
    {
        self::$locale = $locale !== '' ? $locale : 'en';
        self::$fallback = $fallback !== '' ? $fallback : self::$locale;
        self::$langDir = $langDir;
        self::$loaded = [];
        self::$json = [];
    }

    public static function flush(): void
    {
        self::$loaded = [];
        self::$json = [];
    }

    public static function langDir(): string
    {
        if (self::$langDir !== null) {
            return rtrim(self::$langDir, '/\\');
        }
        $root = isset(Application::$ROOT_DIR) ? Application::$ROOT_DIR : dirname(__DIR__);
        return rtrim($root, '/\\') . '/lang';
    }

    public static function getLocale(): string
    {
        return self::$locale;
    }

    public static function setLocale(string $locale): void
    {
        if (trim($locale) !== '') {
            self::$locale = $locale;
        }
    }

    public static function getFallbackLocale(): string
    {
        return self::$fallback;
    }

    public static function setFallbackLocale(string $locale): void
    {
        if (trim($locale) !== '') {
            self::$fallback = $locale;
        }
    }

    /**
     * Translate a key, replacing :placeholders with the given values.
     *
     * @param array<string, mixed> $replace
     */
    public static function get(string $key, array $replace = [], ?string $locale = null): string
    {
        $locale = $locale ?: self::$locale;

        $line = self::resolve($key, $locale);
        if ($line === null && $locale !== self::$fallback) {
            $line = self::resolve($key, self::$fallback);
        }

        if ($line === null) {
            // Unknown key: return the key itself so missing translations stay visible.
            return self::replace($key, $replace);
        }

        if (is_array($line)) {
            return self::replace((string) $key, $replace);
        }

        return self::replace((string) $line, $replace);
    }

    public static function has(string $key, ?string $locale = null): bool
    {
        $locale = $locale ?: self::$locale;
        return self::resolve($key, $locale) !== null
            || ($locale !== self::$fallback && self::resolve($key, self::$fallback) !== null);
    }

    protected static function resolve(string $key, string $locale): mixed
    {
        if ($key === '') {
            return null;
        }

        if (!str_contains($key, '.')) {
            $json = self::loadJson($locale);
            return array_key_exists($key, $json) ? $json[$key] : null;
        }

        [$file, $rest] = explode('.', $key, 2);
        $lines = self::loadFile($file, $locale);
        if (!array_key_exists($rest, $lines)) {
            // Support nested arrays using dot notation (e.g. "validation.user.email").
            $value = $lines;
            foreach (explode('.', $rest) as $segment) {
                if (!is_array($value) || !array_key_exists($segment, $value)) {
                    return null;
                }
                $value = $value[$segment];
            }
            return $value;
        }

        return $lines[$rest];
    }

    /**
     * @return array<string, mixed>
     */
    protected static function loadFile(string $file, string $locale): array
    {
        if (isset(self::$loaded[$locale][$file])) {
            return self::$loaded[$locale][$file];
        }

        $path = self::langDir() . '/' . $locale . '/' . $file . '.php';
        $lines = [];
        if (is_file($path)) {
            $loaded = require $path;
            if (is_array($loaded)) {
                $lines = $loaded;
            }
        }

        return self::$loaded[$locale][$file] = $lines;
    }

    /**
     * @return array<string, string>
     */
    protected static function loadJson(string $locale): array
    {
        if (isset(self::$json[$locale])) {
            return self::$json[$locale];
        }

        $path = self::langDir() . '/' . $locale . '.json';
        $lines = [];
        if (is_file($path)) {
            $decoded = json_decode((string) file_get_contents($path), true);
            if (is_array($decoded)) {
                foreach ($decoded as $k => $v) {
                    if (is_string($v)) {
                        $lines[(string) $k] = $v;
                    }
                }
            }
        }

        return self::$json[$locale] = $lines;
    }

    /**
     * @param array<string, mixed> $replace
     */
    protected static function replace(string $line, array $replace): string
    {
        foreach ($replace as $key => $value) {
            $key = (string) $key;
            $line = str_replace(
                [':' . ucfirst($key), ':' . strtoupper($key), ':' . $key],
                [(string) $value, (string) $value, (string) $value],
                $line
            );
        }
        return $line;
    }
}
