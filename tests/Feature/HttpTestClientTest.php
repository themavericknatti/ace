<?php

namespace Tests\Feature;

use Ace\Application;
use Ace\ApiException;
use Ace\Request;
use PHPUnit\Framework\TestCase;

class HttpTestClientTest extends TestCase
{
    protected Application $app;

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

    public function test_json_request_runs_through_application_and_supports_assertions(): void
    {
        $this->app->router->post('/api/test-client', function (Request $request): array {
            return [
                'query' => $request->query(),
                'body' => $request->getBody(),
                'expects_json' => $request->expectsJson(),
            ];
        });

        $response = $this->app->test()->postJson('/api/test-client?source=unit', ['title' => 'Ace']);

        $response
            ->assertStatus(200)
            ->assertJsonPath('query.source', 'unit')
            ->assertJsonPath('body.title', 'Ace')
            ->assertJsonPath('expects_json', true);
        $this->assertSame('application/json; charset=utf-8', $response->header('Content-Type'));
    }

    public function test_json_response_status_and_custom_headers_are_captured(): void
    {
        $this->app->router->get('/api/test-client-response', fn() => $this->app->response->jsonResponse(
            ['created' => true],
            201,
            ['X-Resource' => 'book'],
        ));

        $response = $this->app->test()->getJson('/api/test-client-response');

        $response->assertStatus(201)->assertHeader('X-Resource', 'book')->assertJsonPath('created', true);
        $this->assertSame(201, $response->statusCode());
    }

    public function test_api_exception_response_is_captured_without_terminating_the_test_process(): void
    {
        $this->app->router->get('/api/test-client-error', function (): never {
            throw ApiException::badRequest('The example request is malformed.');
        });

        $response = $this->app->test()->getJson('/api/test-client-error');

        $response->assertStatus(400)->assertJsonPath('code', 'BAD_REQUEST');
        $this->assertStringContainsString('application/problem+json', (string) $response->header('Content-Type'));
        $this->assertSame('The example request is malformed.', $response->json()['detail']);
    }
}