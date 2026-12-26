<?php

namespace Tests\Unit;

use Ace\Application;
use Ace\Cache;
use Ace\HealthCheck;
use Ace\Session;
use PHPUnit\Framework\TestCase;

class RuntimePerformanceTest extends TestCase
{
    private string $tempCacheDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempCacheDir = sys_get_temp_dir() . '/ace_perf_cache_' . bin2hex(random_bytes(4));
        mkdir($this->tempCacheDir, 0755, true);
        Cache::configure([
            'driver' => 'file',
            'path' => $this->tempCacheDir,
            'max_files' => 50,
            'gc_interval' => 10,
            'gc_probability' => 0,
        ]);
    }

    protected function tearDown(): void
    {
        Cache::configure(['driver' => 'file', 'path' => $this->tempCacheDir]);
        Cache::flush();
        if (is_dir($this->tempCacheDir)) {
            foreach (glob($this->tempCacheDir . '/.ace_gc_marker') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->tempCacheDir);
        }
        Cache::configure(['driver' => 'file']);
        parent::tearDown();
    }

    public function testOpcacheStatusReturnsExpectedKeys(): void
    {
        $status = HealthCheck::opcacheStatus();
        $this->assertArrayHasKey('enabled', $status);
        $this->assertArrayHasKey('validate_timestamps', $status);
        $this->assertArrayHasKey('jit', $status);
        $this->assertArrayHasKey('recommended_ok', $status);
        $this->assertIsBool($status['enabled']);
        $this->assertIsBool($status['recommended_ok']);
    }

    public function testSessionDoesNotStartEagerlyWhenLazy(): void
    {
        $session = new Session(true, lazy: true);
        $this->assertFalse($session->isStarted());
        $session->set('lazy_key', 'lazy_value');
        $this->assertSame('lazy_value', $session->get('lazy_key'));
        $session->remove('lazy_key');
    }

    public function testApplicationAcceptsPreloadedConfigAndLazyDb(): void
    {
        $previousApp = isset(Application::$app) ? Application::$app : null;
        try {
            $app = new Application(dirname(__DIR__, 2), [
                'timezone' => 'UTC',
                'db' => [
                    'driver' => 'sqlite',
                    'database' => ':memory:',
                    'lazy' => true,
                ],
            ], true);

            $this->assertNull($app->db);
            $db = $app->getDb();
            $this->assertNotNull($db);
            $this->assertSame($db, $app->db);
        } finally {
            if ($previousApp !== null) {
                Application::$app = $previousApp;
            }
        }
    }

    public function testCachePruneRemovesExpiredFilesAndSupportsDriverConfig(): void
    {
        $this->assertSame('file', Cache::getDriver());

        // Write one already-expired cache file and one valid cache file
        $expiredFile = $this->tempCacheDir . '/ace_cache_expired.cache';
        file_put_contents($expiredFile, serialize(['expires_at' => time() - 10, 'value' => 'old']));

        Cache::put('fresh_key', 'fresh_value', 300);

        $deleted = Cache::prune(true);
        $this->assertGreaterThanOrEqual(1, $deleted);
        $this->assertFileDoesNotExist($expiredFile);
        $this->assertSame('fresh_value', Cache::get('fresh_key'));

        Cache::configure(['driver' => 'redis', 'redis' => ['host' => '127.0.0.1']]);
        $this->assertSame('redis', Cache::getDriver());
    }
}
