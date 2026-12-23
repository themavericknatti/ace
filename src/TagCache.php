<?php

namespace Ace;

/**
 * Tag-scoped view over the file cache.
 *
 * Keys written through a tagged cache are tracked so they can be invalidated
 * together via flush().
 */
class TagCache
{
    /**
     * @param string[] $tags
     */
    public function __construct(private array $tags)
    {
    }

    /**
     * @return string[]
     */
    public function tags(): array
    {
        return $this->tags;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return Cache::get($key, $default);
    }

    public function has(string $key): bool
    {
        return Cache::has($key);
    }

    public function put(string $key, mixed $value, int $ttlSeconds = 0): bool
    {
        if (!Cache::put($key, $value, $ttlSeconds)) {
            return false;
        }
        foreach ($this->tags as $tag) {
            Cache::recordTag($tag, $key);
        }
        return true;
    }

    public function remember(string $key, int $ttlSeconds, callable $callback): mixed
    {
        $marker = new \stdClass();
        $value = Cache::get($key, $marker);
        if ($value !== $marker) {
            return $value;
        }

        $value = $callback();
        $this->put($key, $value, $ttlSeconds);
        return $value;
    }

    public function increment(string $key, int $step = 1, int $ttlSeconds = 0): int
    {
        $value = Cache::increment($key, $step, $ttlSeconds);
        foreach ($this->tags as $tag) {
            Cache::recordTag($tag, $key);
        }
        return $value;
    }

    public function forget(string $key): bool
    {
        foreach ($this->tags as $tag) {
            Cache::removeTag($tag, $key);
        }
        return Cache::forget($key);
    }

    /**
     * Invalidate every key recorded under any of this cache's tags.
     */
    public function flush(): bool
    {
        $ok = true;
        foreach ($this->tags as $tag) {
            foreach (Cache::taggedKeys($tag) as $key) {
                Cache::forget($key);
            }
            if (!Cache::forgetTag($tag)) {
                $ok = false;
            }
        }
        return $ok;
    }
}
