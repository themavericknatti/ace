<?php

namespace Ace;

/**
 * Lightweight, dependency-free file cache with TTL, remember(), and atomic writes.
 * Suitable for shared hosting and single-server deployments; can be paired with
 * a custom adapter by setting a cache directory on fast local storage.
 */
class Cache
{
    private static ?string $path = null;
    /** @var array<string, array{0: int, 1: mixed}> */
    private static array $memory = [];

    /**
     * Configure cache from config/cache.php (called automatically by Application).
     */
    public static function configure(array $config): void
    {
        if (isset($config['path']) && is_string($config['path']) && $config['path'] !== '') {
            $path = $config['path'];
            if (!str_starts_with($path, '/') && !preg_match('/^[A-Za-z]:[\\\\\\/]/', $path)) {
                $rootDir = isset(Application::$ROOT_DIR) ? Application::$ROOT_DIR : dirname(__DIR__);
                $path = rtrim($rootDir, '/\\') . '/' . ltrim($path, '/\\');
            }
            self::$path = rtrim($path, '/\\');
        }
        self::$memory = [];
    }

    /**
     * Override the cache directory (primarily for tests or custom storage).
     */
    public static function setPath(?string $path): void
    {
        self::$path = $path;
        self::$memory = [];
    }

    protected static function directory(): string
    {
        if (self::$path !== null) {
            return rtrim(self::$path, '/\\');
        }

        $rootDir = isset(Application::$ROOT_DIR) ? Application::$ROOT_DIR : dirname(__DIR__);
        return $rootDir . '/storage/cache';
    }

    protected static function ensureDirectory(): string
    {
        $dir = self::directory();
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return $dir;
    }

    protected static function fileFor(string $key): string
    {
        return self::directory() . '/ace_cache_' . sha1($key) . '.cache';
    }

    protected static function memoryKey(string $key): string
    {
        return self::directory() . '|' . $key;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $memoryKey = self::memoryKey($key);
        if (array_key_exists($memoryKey, self::$memory)) {
            [$expiresAt, $value] = self::$memory[$memoryKey];
            if ($expiresAt === 0 || $expiresAt >= time()) {
                return $value;
            }
            unset(self::$memory[$memoryKey]);
        }

        $file = self::fileFor($key);
        if (!is_file($file)) {
            return $default;
        }

        $raw = @file_get_contents($file);
        if ($raw === false) {
            return $default;
        }

        $payload = @unserialize($raw);
        if (!is_array($payload) || !array_key_exists('expires_at', $payload) || !array_key_exists('value', $payload)) {
            @unlink($file);
            return $default;
        }

        if ($payload['expires_at'] !== 0 && $payload['expires_at'] < time()) {
            @unlink($file);
            return $default;
        }

        self::$memory[$memoryKey] = [$payload['expires_at'], $payload['value']];
        return $payload['value'];
    }

    public static function has(string $key): bool
    {
        $marker = new \stdClass();
        return self::get($key, $marker) !== $marker;
    }

    public static function put(string $key, mixed $value, int $ttlSeconds = 0): bool
    {
        self::ensureDirectory();
        $expiresAt = $ttlSeconds > 0 ? time() + $ttlSeconds : 0;
        $file = self::fileFor($key);
        $payload = serialize(['expires_at' => $expiresAt, 'value' => $value]);
        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';

        if (@file_put_contents($tmp, $payload, LOCK_EX) === false) {
            return false;
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            return false;
        }

        self::$memory[self::memoryKey($key)] = [$expiresAt, $value];
        return true;
    }

    public static function remember(string $key, int $ttlSeconds, callable $callback): mixed
    {
        $marker = new \stdClass();
        $value = self::get($key, $marker);
        if ($value !== $marker) {
            return $value;
        }

        $value = $callback();
        self::put($key, $value, $ttlSeconds);
        return $value;
    }

    public static function forget(string $key): bool
    {
        unset(self::$memory[self::memoryKey($key)]);
        $file = self::fileFor($key);
        return is_file($file) ? @unlink($file) : true;
    }

    public static function flush(): bool
    {
        self::$memory = [];
        $files = glob(self::directory() . '/ace_cache_*.cache') ?: [];
        $ok = true;
        foreach ($files as $file) {
            if (is_file($file) && !@unlink($file)) {
                $ok = false;
            }
        }
        return $ok;
    }

    public static function increment(string $key, int $step = 1, int $ttlSeconds = 0): int
    {
        $dir = self::ensureDirectory();
        $lockFile = $dir . '/ace_cache_' . sha1($key) . '.lock';
        $lock = @fopen($lockFile, 'c');
        if ($lock !== false) {
            @flock($lock, LOCK_EX);
        }

        try {
            unset(self::$memory[self::memoryKey($key)]);
            $value = (int) self::get($key, 0) + $step;
            self::put($key, $value, $ttlSeconds);
            return $value;
        } finally {
            if ($lock !== false) {
                @flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }
}
