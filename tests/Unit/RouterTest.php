<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ace\Application;
use Ace\Router;
use Ace\Request;
use Ace\Response;

class RouterTest extends TestCase
{
    protected Router $router;

    protected function setUp(): void
    {
        $request = new Request();
        $response = new Response();
        $this->router = new Router($request, $response);
    }

    public function test_route_registration_for_all_verbs(): void
    {
        $this->router->get('/test-get', fn() => 'get');
        $this->router->post('/test-post', fn() => 'post');
        $this->router->put('/test-put', fn() => 'put');
        $this->router->patch('/test-patch', fn() => 'patch');
        $this->router->delete('/test-delete', fn() => 'delete');
        $this->router->match(['GET', 'POST'], '/test-match', fn() => 'match');

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/test-get';
        $this->assertEquals('get', $this->router->resolve());

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/test-post';
        $this->assertEquals('post', $this->router->resolve());

        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_SERVER['REQUEST_URI'] = '/test-put';
        $this->assertEquals('put', $this->router->resolve());

        $_SERVER['REQUEST_METHOD'] = 'PATCH';
        $_SERVER['REQUEST_URI'] = '/test-patch';
        $this->assertEquals('patch', $this->router->resolve());

        $_SERVER['REQUEST_METHOD'] = 'DELETE';
        $_SERVER['REQUEST_URI'] = '/test-delete';
        $this->assertEquals('delete', $this->router->resolve());
    }

    public function test_dynamic_parameters(): void
    {
        $this->router->get('/users/{id}', function($req, $id) {
            return "User: {$id}";
        });

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/users/42';
        $this->assertEquals('User: 42', $this->router->resolve());
    }

    public function test_optional_parameters(): void
    {
        $this->router->get('/archive/{year?}', function($req, $year = null) {
            return $year ? "Year: {$year}" : "All Years";
        });

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/archive/2026';
        $this->assertEquals('Year: 2026', $this->router->resolve());

        $_SERVER['REQUEST_URI'] = '/archive';
        $this->assertEquals('All Years', $this->router->resolve());
    }

    public function test_route_groups_and_nested_groups(): void
    {
        $this->router->group('/api', function($router) {
            $router->get('/health', fn() => 'ok');
            $router->group('/v1', function($router) {
                $router->get('/status', fn() => 'v1-active');
            });
        });

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/health';
        $this->assertEquals('ok', $this->router->resolve());

        $_SERVER['REQUEST_URI'] = '/api/v1/status';
        $this->assertEquals('v1-active', $this->router->resolve());
    }

    public function test_route_middleware_execution(): void
    {
        $ran = false;
        $middleware = function($req, $res) use (&$ran) {
            $ran = true;
        };

        $this->router->get('/guarded', fn() => 'guarded-content')->middleware($middleware);

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/guarded';
        $result = $this->router->resolve();

        $this->assertEquals('guarded-content', $result);
        $this->assertTrue($ran);
    }

    public function test_method_not_allowed_for_registered_path(): void
    {
        $this->router->post('/users', fn() => 'created');

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/users';

        $this->expectException(\Exception::class);
        $this->expectExceptionCode(405);
        $this->router->resolve();
    }

    public function test_inline_parameter_constraints(): void
    {
        $this->router->get('/users/{id:\d+}', fn($req, $id) => "User: {$id}");

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/users/42';
        $this->assertEquals('User: 42', $this->router->resolve());

        $_SERVER['REQUEST_URI'] = '/users/abc';
        try {
            $this->router->resolve();
            $this->fail('Expected invalid route parameter to produce a 404.');
        } catch (\Exception $e) {
            $this->assertEquals(404, $e->getCode());
        }
    }

    public function test_where_parameter_constraints(): void
    {
        $this->router->get('/posts/{slug}', fn($req, $slug) => "Slug: {$slug}")
            ->where('slug', '[a-z0-9-]+');

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/posts/hello-world-2';
        $this->assertEquals('Slug: hello-world-2', $this->router->resolve());

        $_SERVER['REQUEST_URI'] = '/posts/Hello_World';
        try {
            $this->router->resolve();
            $this->fail('Expected invalid route parameter to produce a 404.');
        } catch (\Exception $e) {
            $this->assertEquals(404, $e->getCode());
        }
    }

    public function test_constrained_optional_parameters(): void
    {
        $this->router->get('/files/{name?}', fn($req, $name = null) => $name ?? 'all')
            ->where('name', '[a-z]+');

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/files';
        $this->assertEquals('all', $this->router->resolve());

        $_SERVER['REQUEST_URI'] = '/files/report';
        $this->assertEquals('report', $this->router->resolve());

        $_SERVER['REQUEST_URI'] = '/files/123';
        try {
            $this->router->resolve();
            $this->fail('Expected invalid route parameter to produce a 404.');
        } catch (\Exception $e) {
            $this->assertEquals(404, $e->getCode());
        }
    }

    public function test_prefixed_dynamic_routes_are_indexed_correctly(): void
    {
        $this->router->get('/api/v1/orders/{id}', fn($req, $id) => "order:{$id}");
        $this->router->get('/api/v1/users/{id}', fn($req, $id) => "user:{$id}");
        $this->router->get('/{slug}', fn($req, $slug) => "slug:{$slug}");

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/v1/orders/7';
        $this->assertEquals('order:7', $this->router->resolve());

        $_SERVER['REQUEST_URI'] = '/api/v1/users/8';
        $this->assertEquals('user:8', $this->router->resolve());

        $_SERVER['REQUEST_URI'] = '/about';
        $this->assertEquals('slug:about', $this->router->resolve());
    }

    public function test_head_request_falls_back_to_get_route(): void
    {
        $this->router->get('/health', fn() => 'ok');

        $_SERVER['REQUEST_METHOD'] = 'HEAD';
        $_SERVER['REQUEST_URI'] = '/health';
        $this->assertEquals('ok', $this->router->resolve());
    }

    public function test_route_returning_null_is_not_treated_as_not_found(): void
    {
        $this->router->get('/empty', fn() => null);

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/empty';
        $this->assertNull($this->router->resolve());
    }
}
