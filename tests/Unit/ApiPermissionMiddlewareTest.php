<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ace\Application;
use Ace\Request;
use Ace\Response;
use Ace\Middlewares\ApiPermissionMiddleware;

class ApiPermissionMiddlewareTest extends TestCase
{
    protected ?Application $previousApp = null;
    protected Application $app;

    protected function setUp(): void
    {
        $this->previousApp = isset(Application::$app) ? Application::$app : null;
        $this->app = new Application(dirname(__DIR__, 2));
        $this->app->request = new Request();
        $this->app->response = new Response();
    }

    protected function tearDown(): void
    {
        if ($this->previousApp !== null) {
            Application::$app = $this->previousApp;
        }
    }

    public function test_allows_key_with_required_permission(): void
    {
        $this->app->request->setApiKey(['name' => 'Test', 'permissions' => ['users:read']]);

        ob_start();
        (new ApiPermissionMiddleware('users:read'))->execute('');
        $output = ob_get_clean();

        $this->assertSame('', $output);
    }

    public function test_denies_key_without_permission(): void
    {
        $this->app->request->setApiKey(['name' => 'Test', 'permissions' => ['users:read']]);

        ob_start();
        (new ApiPermissionMiddleware('users:write'))->execute('');
        $output = ob_get_clean();

        $decoded = json_decode($output, true);
        $this->assertFalse($decoded['success']);
        $this->assertEquals(403, $decoded['code']);
    }

    public function test_requires_api_key_authentication(): void
    {
        ob_start();
        (new ApiPermissionMiddleware('users:read'))->execute('');
        $output = ob_get_clean();

        $decoded = json_decode($output, true);
        $this->assertEquals(401, $decoded['code']);
    }
}
