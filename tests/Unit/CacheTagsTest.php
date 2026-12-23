<?php

namespace Tests\Unit;

use Ace\Cache;
use PHPUnit\Framework\TestCase;

class CacheTagsTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/ace_cache_tags_test_' . bin2hex(random_bytes(4));
        mkdir($this->cacheDir, 0755, true);
        Cache::setPath($this->cacheDir);
    }

    protected function tearDown(): void
    {
        Cache::setPath(null);
        foreach (glob($this->cacheDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->cacheDir);
    }

    public function test_tagged_flush_only_invalidates_associated_keys(): void
    {
        Cache::put('untagged', 'keep-me');

        Cache::tags('users')->put('users.all', ['a', 'b']);
        Cache::tags(['users', 'dashboard'])->put('dashboard.stats', ['count' => 2]);
        Cache::tags('posts')->put('posts.all', ['p1']);

        Cache::tags('users')->flush();

        $this->assertFalse(Cache::has('users.all'));
        $this->assertFalse(Cache::has('dashboard.stats'));
        $this->assertTrue(Cache::has('posts.all'));
        $this->assertTrue(Cache::has('untagged'));
    }

    public function test_tagged_remember_records_tags_and_caches_value(): void
    {
        $calls = 0;
        $value1 = Cache::tags('reports')->remember('reports.monthly', 60, function () use (&$calls) {
            $calls++;
            return ['total' => 42];
        });
        $value2 = Cache::tags('reports')->remember('reports.monthly', 60, function () use (&$calls) {
            $calls++;
            return ['total' => 99];
        });

        $this->assertSame(['total' => 42], $value1);
        $this->assertSame(['total' => 42], $value2);
        $this->assertSame(1, $calls);
        $this->assertContains('reports.monthly', Cache::taggedKeys('reports'));

        Cache::tags('reports')->flush();
        $this->assertFalse(Cache::has('reports.monthly'));
    }

    public function test_tagged_forget_removes_key_from_tag_index(): void
    {
        $cache = Cache::tags('sessions');
        $cache->put('sessions.1', 'x');
        $this->assertContains('sessions.1', Cache::taggedKeys('sessions'));

        $cache->forget('sessions.1');
        $this->assertFalse(Cache::has('sessions.1'));
        $this->assertNotContains('sessions.1', Cache::taggedKeys('sessions'));
    }

    public function test_tags_requires_at_least_one_non_empty_tag(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Cache::tags(['', '  ']);
    }

    public function test_global_flush_also_removes_tag_indexes(): void
    {
        Cache::tags('users')->put('users.1', 'one');
        Cache::flush();

        $this->assertFalse(Cache::has('users.1'));
        $this->assertSame([], Cache::taggedKeys('users'));
        $this->assertSame([], glob($this->cacheDir . '/ace_tags_*.json') ?: []);
    }
}
