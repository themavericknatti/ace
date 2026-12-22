<?php

namespace Tests\Unit;

use Ace\Middleware;
use Ace\Request;
use Ace\Response;
use Ace\RouteList;
use Ace\Router;
use PHPUnit\Framework\TestCase;

class RouteListDummyController
{
    public function index(): string
    {
        return 'index';
    }

    public function show(): string
    {
        return 'show';
    }
}

class RouteListDummyMiddleware extends Middleware
{
    protected function run(): void
    {
    }
}

class RouteListTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        $this->router = new Router(new Request(), new Response());
    }

    protected function tearDown(): void
    {
        $_SERVER = [];
    }

    public function test_get_routes_uses_implicit_head_and_exposes_route_metadata(): void
    {
        $this->router->get('/users', [RouteListDummyController::class, 'index'])
            ->name('users.index')
            ->middleware(RouteListDummyMiddleware::class)
            ->public();
        $this->router->post('/users', fn() => 'created');

        $routes = $this->router->getRoutes();

        $this->assertCount(2, $routes);

        $get = $routes[0];
        $this->assertSame('GET', $get['method']);
        $this->assertSame(['GET', 'HEAD'], $get['methods']);
        $this->assertSame('/users', $get['path']);
        $this->assertSame('users.index', $get['name']);
        $this->assertSame(RouteListDummyController::class . '@index', $get['action']);
        $this->assertSame([RouteListDummyMiddleware::class], $get['middleware']);
        $this->assertTrue($get['public']);

        $post = $routes[1];
        $this->assertSame('POST', $post['method']);
        $this->assertSame(['POST'], $post['methods']);
        $this->assertSame('/users', $post['path']);
        $this->assertSame('Closure', $post['action']);
        $this->assertFalse($post['public']);
    }

    public function test_get_routes_separates_explicit_head_routes_and_keeps_fallback_behavior(): void
    {
        $this->router->get('/widgets', fn() => 'get-widgets');
        $this->router->head('/widgets', fn() => 'head-widgets');

        $routes = $this->router->getRoutes();

        $this->assertCount(2, $routes);
        $this->assertSame('GET', $routes[0]['method']);
        $this->assertSame(['GET'], $routes[0]['methods']);
        $this->assertSame('HEAD', $routes[1]['method']);
        $this->assertSame(['HEAD'], $routes[1]['methods']);

        $_SERVER['REQUEST_METHOD'] = 'HEAD';
        $_SERVER['REQUEST_URI'] = '/widgets';
        $this->assertSame('head-widgets', $this->router->resolve());
    }

    public function test_explicit_head_route_can_be_registered_directly(): void
    {
        $this->router->head('/ping', fn() => 'pong');

        $routes = $this->router->getRoutes();
        $this->assertCount(1, $routes);
        $this->assertSame('HEAD', $routes[0]['method']);
        $this->assertSame(['HEAD'], $routes[0]['methods']);

        $_SERVER['REQUEST_METHOD'] = 'HEAD';
        $_SERVER['REQUEST_URI'] = '/ping';
        $this->assertSame('pong', $this->router->resolve());
    }

    public function test_route_filter_matches_implicit_and_explicit_heads(): void
    {
        $this->router->get('/users', fn() => 'users');
        $this->router->post('/users', fn() => 'create');
        $this->router->head('/ping', fn() => 'pong');

        $routes = $this->router->getRoutes();

        $heads = RouteList::filter($routes, 'HEAD');
        $this->assertCount(2, $heads);
        $this->assertSame('/users', $heads[0]['path']);
        $this->assertSame('/ping', $heads[1]['path']);

        $apiOnly = RouteList::filter($this->routerWithApiRoutes()->getRoutes(), null, '/API');
        $this->assertCount(1, $apiOnly);
        $this->assertSame('/api/health', $apiOnly[0]['path']);
    }

    public function test_router_getroutes_describes_auto_names_and_invokable_actions(): void
    {
        $this->router->get('/api/health', new class {
            public function __invoke(): string
            {
                return 'ok';
            }
        });

        $routes = $this->router->getRoutes();

        $this->assertSame('api.health', $routes[0]['name']);
        $this->assertStringEndsWith('@__invoke', $routes[0]['action']);
    }

    public function test_route_list_render_includes_head_methods_middleware_and_flags(): void
    {
        $this->router->get('/users', [RouteListDummyController::class, 'index'])
            ->name('users.index')
            ->middleware(RouteListDummyMiddleware::class)
            ->public();

        $output = RouteList::render($this->router->getRoutes());

        $this->assertStringContainsString('Method', $output);
        $this->assertStringContainsString('GET|HEAD', $output);
        $this->assertStringContainsString('/users', $output);
        $this->assertStringContainsString('users.index', $output);
        $this->assertStringContainsString(RouteListDummyController::class . '@index', $output);
        $this->assertStringContainsString(RouteListDummyMiddleware::class, $output);
        $this->assertStringContainsString('yes', $output);
    }

    public function test_route_list_render_empty_and_json_output(): void
    {
        $this->assertSame("No routes found.\n", RouteList::render([]));

        $this->router->get('/users', fn() => 'users');
        $json = RouteList::toJson($this->router->getRoutes());
        $decoded = json_decode($json, true);

        $this->assertIsArray($decoded);
        $this->assertCount(1, $decoded);
        $this->assertSame(['GET', 'HEAD'], $decoded[0]['methods']);
        $this->assertSame('/users', $decoded[0]['path']);
    }

    private function routerWithApiRoutes(): Router
    {
        $router = new Router(new Request(), new Response());
        $router->group('/api', function (Router $router): void {
            $router->get('/health', fn() => 'ok')->public();
        }, [RouteListDummyMiddleware::class]);

        return $router;
    }
}
