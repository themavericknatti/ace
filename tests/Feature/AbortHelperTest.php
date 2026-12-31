<?php

namespace Tests\Feature;

use Ace\Application;
use Ace\Exceptions\HttpException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class AbortHelperTest extends TestCase
{
    private Application $app;

    protected function setUp(): void
    {
        $this->app = new Application(dirname(__DIR__, 2), [
            'security' => [
                'maintenance' => ['check_enabled' => false],
                'firewall' => ['enabled' => false],
                'security_headers' => ['enabled' => false],
                'rate_limit' => ['enabled' => false],
                'cors' => ['enabled' => false],
                'csrf' => ['enabled' => false],
            ],
            'speed_tracker' => false,
        ]);
    }

    public function test_abort_throws_an_http_exception_with_status_message_and_headers(): void
    {
        try {
            abort(404, 'The requested book was not found.', ['X-Error-Source' => 'catalog']);
            $this->fail('abort() should throw an HTTP exception.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->statusCode);
            $this->assertSame('The requested book was not found.', $exception->getMessage());
            $this->assertSame(['X-Error-Source' => 'catalog'], $exception->headers);
        }
    }

    public function test_abort_returns_a_web_error_with_custom_headers(): void
    {
        $this->app->router->get('/abort-web', static function (): never {
            abort(404, 'The requested book was not found.', ['X-Error-Source' => 'catalog']);
        });

        $response = $this->app->test()->get('/abort-web');

        $response->assertStatus(404)->assertHeader('X-Error-Source', 'catalog');
        $this->assertStringContainsString('The requested book was not found.', $response->body());
    }

    public function test_abort_returns_json_for_api_requests(): void
    {
        $this->app->router->get('/api/abort', static function (): never {
            abort(403, 'This action is restricted.', ['X-Error-Source' => 'authorization']);
        });

        $response = $this->app->test()->getJson('/api/abort');

        $response->assertStatus(403)->assertHeader('X-Error-Source', 'authorization');
        $this->assertSame('This action is restricted.', $response->json()['message']);
    }

    public function test_abort_rejects_success_status_codes(): void
    {
        $this->expectException(InvalidArgumentException::class);

        abort(200);
    }

    public function test_abort_rejects_header_line_injection(): void
    {
        $this->expectException(InvalidArgumentException::class);

        abort(403, 'Forbidden.', ['X-Info' => "safe\r\nX-Injected: yes"]);
    }
}