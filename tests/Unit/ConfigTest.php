<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ace\Config;

class ConfigTest extends TestCase
{
    private string $rootDir;

    protected function setUp(): void
    {
        $this->rootDir = sys_get_temp_dir() . '/ace_config_test_' . bin2hex(random_bytes(4));
        mkdir($this->rootDir . '/config', 0755, true);
        file_put_contents(
            $this->rootDir . '/config/app.php',
            "<?php return ['name' => \$_ENV['ACE_TEST_APP_NAME'] ?? 'default', 'env' => 'testing'];"
        );
        file_put_contents(
            $this->rootDir . '/config/database.php',
            "<?php return ['database' => 'test_db'];"
        );
        file_put_contents(
            $this->rootDir . '/config/templates.php',
            "<?php return ['enabled' => false];"
        );
        file_put_contents(
            $this->rootDir . '/config/feature.php',
            "<?php return ['enabled' => true, 'limit' => 5];"
        );
        file_put_contents(
            $this->rootDir . '/config/events.php',
            "<?php return ['reserved' => true];"
        );
        file_put_contents($this->rootDir . '/.env', "ACE_TEST_APP_NAME=FromEnv\n");
    }

    protected function tearDown(): void
    {
        unset($_ENV['ACE_TEST_APP_NAME']);
        $this->removeDir($this->rootDir);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($dir);
    }

    public function test_build_loads_app_database_and_templates_config(): void
    {
        Config::loadEnv($this->rootDir . '/.env');
        $config = Config::build($this->rootDir);

        $this->assertEquals('FromEnv', $config['name']);
        $this->assertEquals('test_db', $config['db']['database']);
        $this->assertFalse($config['templates']['enabled']);
        $this->assertEquals(5, $config['feature']['limit']);
        $this->assertArrayNotHasKey('events', $config);
    }

    public function test_cached_config_is_used_until_cleared(): void
    {
        Config::loadEnv($this->rootDir . '/.env');
        $cacheFile = Config::cache($this->rootDir);

        $this->assertTrue(is_file($cacheFile));
        $this->assertTrue(Config::isCached($this->rootDir));

        file_put_contents(
            $this->rootDir . '/config/app.php',
            "<?php return ['name' => 'Changed', 'env' => 'testing'];"
        );

        $cached = Config::load($this->rootDir);
        $this->assertEquals('FromEnv', $cached['name']);

        Config::clear($this->rootDir);
        $this->assertFalse(Config::isCached($this->rootDir));

        $fresh = Config::load($this->rootDir);
        $this->assertEquals('Changed', $fresh['name']);
    }
}
