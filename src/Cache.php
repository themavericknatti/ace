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
    private static string $driver = 'file';
    private static array $redisConfig = [];
    private static ?object $redis = null;
    private static int $maxFiles = 1000;
    private static int $gcInterval = 300;
    private static int $gcProbability = 2;
    /** @var array<string, array{0: int, 1: mixed}> */
    private static array $memory = [];
    private static int $hits = 0;
    private static int $misses = 0;

    /**
     * Configure cache from config/cache.php (called automatically by Application).
     */
    public static function configure(array $config): void
    {
        if (isset($config['driver']) && is_string($config['driver'])) {
            $driver = strtolower(trim($config['driver']));
            self::$driver = $driver === 'redis' ? 'redis' : 'file';
        }
        if (isset($config['path']) && is_string($config['path']) && $config['path'] !== '') {
            $path = $config['path'];
            if (!str_starts_with($path, '/') && !preg_match('/^[A-Za-z]:[\\\\\\/]/', $path)) {
                $rootDir = isset(Application::$ROOT_DIR) ? Application::$ROOT_DIR : dirname(__DIR__);
                $path = rtrim($rootDir, '/\\') . '/' . ltrim($path, '/\\');
            }
            self::$path = rtrim($path, '/\\');
        }
        if (isset($config['max_files'])) {
            self::$maxFiles = max(50, (int) $config['max_files']);
        }
        if (isset($config['gc_interval'])) {
            self::$gcInterval = max(10, (int) $config['gc_interval']);
        }
        if (isset($config['gc_probability'])) {
            self::$gcProbability = max(0, min(100, (int) $config['gc_probability']));
        }
        if (isset($config['redis']) && is_array($config['redis'])) {
            self::$redisConfig = $config['redis'];
        }
        self::$redis = null;
        self::$memory = [];
        self::$hits = 0;
        self::$misses = 0;
    }

    /**
     * Get cache hit/miss statistics for the current request.
     *
     * @return array{hits: int, misses: int}
     */
    public static function getStats(): array
    {
        return ['hits' => self::$hits, 'misses' => self::$misses];
    }

    /**
     * Reset cache hit/miss counters.
     */
    public static function resetStats(): void
    {
        self::$hits = 0;
        self::$misses = 0;
    }

    /**
     * Get the active cache driver ('file' or 'redis').
     */
    public static function getDriver(): string
    {
        return self::$driver;
    }

    /**
     * Connect to Redis lazily (requires ext-redis).
     */
    protected static function redis(): object
    {
        if (self::$redis !== null) {
            return self::$redis;
        }
        if (!class_exists(\Redis::class)) {
            throw new \RuntimeException('Redis extension (ext-redis) is required when CACHE_DRIVER=redis.');
        }

        $client = new \Redis();
        $host = (string) (self::$redisConfig['host'] ?? '127.0.0.1');
        $port = (int) (self::$redisConfig['port'] ?? 6379);
        $timeout = (float) (self::$redisConfig['timeout'] ?? 1.5);
        $client->pconnect($host, $port, $timeout);

        $password = self::$redisConfig['password'] ?? null;
        if (is_string($password) && $password !== '') {
            $client->auth($password);
        }
        $db = (int) (self::$redisConfig['database'] ?? 0);
        if ($db > 0) {
            $client->select($db);
        }

        self::$redis = $client;
        return $client;
    }

    protected static function redisKey(string $key): string
    {
        $prefix = (string) (self::$redisConfig['prefix'] ?? 'ace_cache:');
        return $prefix . $key;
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
                self::$hits++;
                return $value;
            }
            unset(self::$memory[$memoryKey]);
        }

        if (self::$driver === 'redis') {
            $raw = self::redis()->get(self::redisKey($key));
            if ($raw === false || $raw === null) {
                self::$misses++;
                return $default;
            }
            self::$hits++;
            $value = @unserialize((string) $raw);
            self::$memory[$memoryKey] = [0, $value];
            return $value;
        }

        $file = self::fileFor($key);
        if (!is_file($file)) {
            self::$misses++;
            return $default;
        }

        $raw = @file_get_contents($file);
        if ($raw === false) {
            self::$misses++;
            return $default;
        }

        $payload = @unserialize($raw);
        if (!is_array($payload) || !array_key_exists('expires_at', $payload) || !array_key_exists('value', $payload)) {
            @unlink($file);
            self::$misses++;
            return $default;
        }

        if ($payload['expires_at'] !== 0 && $payload['expires_at'] < time()) {
            @unlink($file);
            self::$misses++;
            return $default;
        }

        self::$hits++;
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
        if (self::$driver === 'redis') {
            $redisKey = self::redisKey($key);
            $payload = serialize($value);
            $ok = $ttlSeconds > 0
                ? (bool) self::redis()->setex($redisKey, $ttlSeconds, $payload)
                : (bool) self::redis()->set($redisKey, $payload);
            if ($ok) {
                self::$memory[self::memoryKey($key)] = [$ttlSeconds > 0 ? time() + $ttlSeconds : 0, $value];
            }
            return $ok;
        }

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
        self::maybePrune();
        return true;
    }

    /**
     * Probabilistically trigger bounded self-cleaning of the file cache.
     */
    protected static function maybePrune(): void
    {
        if (self::$driver !== 'file' || self::$gcProbability <= 0) {
            return;
        }
        if (mt_rand(1, 100) > self::$gcProbability) {
            return;
        }
        self::prune(false);
    }

    /**
     * Remove expired file cache entries, stale temp files, and oldest entries when over max_files.
     * Rate-limited by a marker file unless $force is true.
     *
     * @return int Number of files deleted
     */
    public static function prune(bool $force = false): int
    {
        if (self::$driver !== 'file') {
            return 0;
        }

        $dir = self::directory();
        if (!is_dir($dir)) {
            return 0;
        }

        $now = time();
        $marker = $dir . '/.ace_gc_marker';
        if (!$force && is_file($marker) && ($now - (int) @filemtime($marker)) < self::$gcInterval) {
            return 0;
        }
        @touch($marker);

        $deleted = 0;

        // 1. Remove orphaned temp files older than 60s
        foreach (glob($dir . '/ace_cache_*.tmp') ?: [] as $tmpFile) {
            if (is_file($tmpFile) && ($now - (int) @filemtime($tmpFile)) > 60 && @unlink($tmpFile)) {
                $deleted++;
            }
        }

        // 2. Remove expired cache files and collect active ones
        $active = [];
        foreach (glob($dir . '/ace_cache_*.cache') ?: [] as $file) {
            if (!is_file($file)) {
                continue;
            }
            $raw = @file_get_contents($file);
            $payload = $raw !== false ? @unserialize($raw) : false;
            if (!is_array($payload) || !array_key_exists('expires_at', $payload)) {
                if (@unlink($file)) {
                    $deleted++;
                }
                continue;
            }
            if ($payload['expires_at'] !== 0 && $payload['expires_at'] < $now) {
                if (@unlink($file)) {
                    $deleted++;
                }
                continue;
            }
            $active[$file] = (int) @filemtime($file);
        }

        // 3. Evict oldest active entries down to 80% of maxFiles to keep directory scans fast
        if (count($active) > self::$maxFiles) {
            asort($active);
            $target = (int) floor(self::$maxFiles * 0.8);
            $toDelete = count($active) - $target;
            foreach (array_keys($active) as $oldFile) {
                if ($toDelete <= 0) {
                    break;
                }
                if (@unlink($oldFile)) {
                    $deleted++;
                }
                $toDelete--;
            }
        }

        return $deleted;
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
        if (self::$driver === 'redis') {
            return (bool) self::redis()->del(self::redisKey($key));
        }
        $file = self::fileFor($key);
        return is_file($file) ? @unlink($file) : true;
    }

    public static function flush(): bool
    {
        self::$memory = [];
        if (self::$driver === 'redis') {
            $client = self::redis();
            $prefix = (string) (self::$redisConfig['prefix'] ?? 'ace_cache:');
            $keys = $client->keys($prefix . '*');
            if (is_array($keys) && !empty($keys)) {
                $client->del($keys);
            }
            return true;
        }
        $files = array_merge(
            glob(self::directory() . '/ace_cache_*.cache') ?: [],
            glob(self::directory() . '/ace_tags_*.json') ?: []
        );
        $ok = true;
        foreach ($files as $file) {
            if (is_file($file) && !@unlink($file)) {
                $ok = false;
            }
        }
        return $ok;
    }

    /**
     * Create a tag-scoped cache handle.
     *
     * @param string|string[] $tags
     */
    public static function tags(string|array $tags): TagCache
    {
        $normalized = [];
        foreach ((array) $tags as $tag) {
            $tag = trim((string) $tag);
            if ($tag !== '') {
                $normalized[] = $tag;
            }
        }
        if (empty($normalized)) {
            throw new \InvalidArgumentException('At least one cache tag is required.');
        }
        return new TagCache(array_values(array_unique($normalized)));
    }

    protected static function tagFile(string $tag): string
    {
        return self::ensureDirectory() . '/ace_tags_' . sha1($tag) . '.json';
    }

    /**
     * Keys currently associated with a tag.
     *
     * @return string[]
     */
    public static function taggedKeys(string $tag): array
    {
        $file = self::tagFile($tag);
        if (!is_file($file)) {
            return [];
        }
        $keys = json_decode((string) @file_get_contents($file), true);
        return is_array($keys) ? array_values(array_filter($keys, 'is_string')) : [];
    }

    /**
     * Record that a cache key belongs to a tag.
     */
    public static function recordTag(string $tag, string $key): void
    {
        self::updateTagIndex($tag, static function (array $keys) use ($key): array {
            if (!in_array($key, $keys, true)) {
                $keys[] = $key;
            }
            return $keys;
        });
    }

    /**
     * Remove a cache key from a tag index.
     */
    public static function removeTag(string $tag, string $key): void
    {
        self::updateTagIndex($tag, static fn(array $keys): array => array_values(array_filter(
            $keys,
            static fn($existing) => $existing !== $key
        )));
    }

    /**
     * Remove a tag index entirely.
     */
    public static function forgetTag(string $tag): bool
    {
        $file = self::tagFile($tag);
        return is_file($file) ? @unlink($file) : true;
    }

    /**
     * @param callable(string[]): string[] $mutator
     */
    protected static function updateTagIndex(string $tag, callable $mutator): void
    {
        $file = self::tagFile($tag);
        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            return;
        }

        try {
            @flock($handle, LOCK_EX);
            rewind($handle);
            $decoded = json_decode((string) stream_get_contents($handle), true);
            $keys = is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
            $keys = $mutator($keys);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, json_encode(array_values(array_unique($keys))));
            fflush($handle);
        } finally {
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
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
