<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ace\HealthCheck;

class HealthCheckTest extends TestCase
{
    private string $rootDir;

    protected function setUp(): void
    {
        $this->rootDir = sys_get_temp_dir() . '/ace_health_test_' . bin2hex(random_bytes(4));
        foreach (['storage/logs', 'storage/framework', 'storage/cache', 'storage/views'] as $dir) {
            mkdir($this->rootDir . '/' . $dir, 0755, true);
        }
    }

    protected function tearDown(): void
    {
        foreach (['storage/logs', 'storage/framework', 'storage/cache', 'storage/views', 'storage', ''] as $dir) {
            $path = $dir === '' ? $this->rootDir : $this->rootDir . '/' . $dir;
            if (is_dir($path)) {
                @rmdir($path);
            }
        }
    }

    public function test_health_checks_environment_storage_and_database(): void
    {
        $checks = HealthCheck::run(null, $this->rootDir);
        $byName = [];
        foreach ($checks as $check) {
            $byName[$check['name']] = $check;
        }

        $this->assertTrue($byName['php']['ok']);
        $this->assertTrue($byName['ext-pdo']['ok']);
        $this->assertTrue($byName['storage/logs']['ok']);
        $this->assertTrue($byName['storage/views']['ok']);
        $this->assertFalse($byName['database']['ok']);
        $this->assertFalse(HealthCheck::ok($checks));
    }
}
