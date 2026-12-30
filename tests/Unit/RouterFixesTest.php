<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ace\Router;
use Ace\Request;
use Ace\Response;

class RouterFixesTest extends TestCase
{
    protected Router $router;

    protected function setUp(): void
    {
        $this->router = new Router(new Request(), new Response());
    }

    protected function tearDown(): void
    {
        $_SERVER = [];
    }

    public function test_scalar_route_parameters_are_cast(): void
    {
        $this->router->get('/typed/{id}', function (int $id) {
            return get_debug_type($id) . ':' . $id;
        });

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/typed/42';
        $this->assertEquals('int:42', $this->router->resolve());
    }

    public function test_more_specific_dynamic_route_wins(): void
    {
        $this->router->get('/{a}/{b}', fn() => 'catch-all');
        $this->router->get('/users/{id}', fn() => 'users-route');

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/users/42';
        $this->assertEquals('users-route', $this->router->resolve());
    }

    public function test_callable_reflection_is_reused_between_dispatches(): void
    {
        $this->router->get('/cached', fn() => 'ok');
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/cached';

        $this->assertSame('ok', $this->router->resolve());
        $this->assertSame('ok', $this->router->resolve());

        $cache = (new \ReflectionProperty(Router::class, 'callableReflectionCache'))
            ->getValue($this->router);
        $this->assertCount(1, $cache);
    }

    public function test_public_route_flag_is_visible_to_middleware(): void
    {
        $isPublic = null;
        $router = $this->router;
        $router->get('/api/health', fn() => 'ok')->public()->middleware(function () use (&$isPublic, $router) {
            $isPublic = $router->isCurrentRoutePublic();
        });

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/health';
        $this->assertEquals('ok', $router->resolve());
        $this->assertTrue($isPublic);
    }

    public function test_resource_routes_register_conventional_paths(): void
    {
        $this->router->resource('/articles', \Tests\Unit\DummyResourceController::class);
        $routes = (new \ReflectionProperty($this->router, 'routes'))->getValue($this->router);

        $this->assertArrayHasKey('/articles', $routes['get']);
        $this->assertArrayHasKey('/articles', $routes['post']);
        $this->assertArrayHasKey('/articles/{id}', $routes['get']);
        $this->assertArrayHasKey('/articles/{id}', $routes['put']);
        $this->assertArrayHasKey('/articles/{id}', $routes['patch']);
        $this->assertArrayHasKey('/articles/{id}', $routes['delete']);
        $this->assertArrayHasKey('/articles/create', $routes['get']);
        $this->assertArrayHasKey('/articles/{id}/edit', $routes['get']);

        $router2 = new Router(new Request(), new Response());
        $router2->apiResource('/articles', \Tests\Unit\DummyResourceController::class, ['only' => ['index', 'show']]);
        $routes2 = (new \ReflectionProperty($router2, 'routes'))->getValue($router2);
        $this->assertArrayHasKey('/articles', $routes2['get']);
        $this->assertArrayHasKey('/articles/{id}', $routes2['get']);
        $this->assertArrayNotHasKey('/articles/create', $routes2['get']);
        $this->assertArrayNotHasKey('/articles', $routes2['post'] ?? []);
    }
}

class DummyResourceController
{
    public function index() {}
    public function create() {}
    public function store() {}
    public function show() {}
    public function edit() {}
    public function update() {}
    public function destroy() {}
}
