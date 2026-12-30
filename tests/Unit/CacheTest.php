<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ace\Cache;

class CacheTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/ace_cache_test_' . bin2hex(random_bytes(4));
        mkdir($this->cacheDir, 0755, true);
        Cache::setPath($this->cacheDir);
        Cache::resetStats();
    }

    protected function tearDown(): void
    {
        Cache::setPath(null);
        $files = glob($this->cacheDir . '/*') ?: [];
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        @rmdir($this->cacheDir);
    }

    public function test_put_get_has_and_forget(): void
    {
        $value = ['users' => [1, 2, 3], 'nested' => ['ok' => true]];
        $this->assertTrue(Cache::put('report', $value));
        $this->assertTrue(Cache::has('report'));
        $this->assertEquals($value, Cache::get('report'));
        $this->assertEquals('fallback', Cache::get('missing', 'fallback'));

        $this->assertTrue(Cache::forget('report'));
        $this->assertFalse(Cache::has('report'));
    }

    public function test_remember_only_executes_callback_when_missing(): void
    {
        $calls = 0;
        $value1 = Cache::remember('expensive', 60, function () use (&$calls) {
            $calls++;
            return 'computed';
        });
        $value2 = Cache::remember('expensive', 60, function () use (&$calls) {
            $calls++;
            return 'computed-again';
        });

        $this->assertEquals('computed', $value1);
        $this->assertEquals('computed', $value2);
        $this->assertEquals(1, $calls);
    }

    public function test_stats_count_real_misses_and_hits_and_reset_independently_of_values(): void
    {
        $this->assertSame('fallback', Cache::get('first-read', 'fallback'));
        $this->assertTrue(Cache::put('first-read', 'stored'));
        $this->assertSame('stored', Cache::get('first-read'));

        $this->assertSame(['hits' => 1, 'misses' => 1], Cache::getStats());

        Cache::resetStats();
        $this->assertSame('stored', Cache::get('first-read'));
        $this->assertSame(['hits' => 1, 'misses' => 0], Cache::getStats());
    }

    public function test_increment_and_flush_leave_unrelated_files_alone(): void
    {
        $this->assertEquals(1, Cache::increment('hits'));
        $this->assertEquals(2, Cache::increment('hits'));
        $this->assertEquals(10, Cache::increment('hits', 8));

        $unrelated = $this->cacheDir . '/rate_limits.json';
        file_put_contents($unrelated, '{}');

        $this->assertTrue(Cache::flush());
        $this->assertFileExists($unrelated);
        $this->assertFalse(Cache::has('hits'));
    }
}
