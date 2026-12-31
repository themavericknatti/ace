<?php

namespace Tests\Unit;

use Ace\Application;
use PHPUnit\Framework\TestCase;

class AssetUrlTest extends TestCase
{
    private array $originalServer = [];
    private ?Application $originalApp = null;

    protected function setUp(): void
    {
        $this->originalServer = $_SERVER;
        $this->originalApp = Application::$app ?? null;
        new Application(dirname(__DIR__, 2), ['url' => 'https://example.test/production'], true);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->originalServer;
        if ($this->originalApp !== null) {
            Application::$app = $this->originalApp;
        }
    }

    public function test_asset_url_uses_current_root_deployment_path(): void
    {
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SERVER['REQUEST_URI'] = '/';

        $this->assertSame('/assets/css/app.css', asset('css/app.css'));
    }

    public function test_asset_url_preserves_xampp_subdirectory_without_public_segment(): void
    {
        $_SERVER['SCRIPT_NAME'] = '/ace/public/index.php';
        $_SERVER['REQUEST_URI'] = '/ace/';

        $this->assertSame('/ace/assets/css/app.css', asset('css/app.css'));
    }

    public function test_asset_url_supports_a_subdirectory_document_root(): void
    {
        $_SERVER['SCRIPT_NAME'] = '/shop/index.php';
        $_SERVER['REQUEST_URI'] = '/shop/products';

        $this->assertSame('/shop/assets/css/app.css', asset('css/app.css'));
    }

    public function test_asset_url_remains_root_relative_when_script_name_is_unavailable(): void
    {
        unset($_SERVER['SCRIPT_NAME']);
        $_SERVER['REQUEST_URI'] = '/';

        $this->assertSame('/assets/css/app.css', asset('css/app.css'));
    }
}