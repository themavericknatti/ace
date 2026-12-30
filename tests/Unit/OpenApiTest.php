<?php

namespace Tests\Unit;

use Ace\Application;
use Ace\FormRequest;
use Ace\Middlewares\ApiKeyMiddleware;
use Ace\OpenApi;
use Ace\Request;
use Ace\Response;
use Ace\Router;
use PHPUnit\Framework\TestCase;

class OpenApiStoreRequest extends FormRequest
{
    public function __construct(?Request $request = null)
    {
        throw new \RuntimeException('OpenAPI generation must not run request constructors.');
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|min:2|max:80',
            'email' => ['required', 'email'],
            'age' => 'nullable|integer|min:18',
        ];
    }
}

class OpenApiFixtureController
{
    public static bool $called = false;

    public function store(OpenApiStoreRequest $request): array
    {
        self::$called = true;
        return [];
    }
}

class OpenApiTest extends TestCase
{
    public function test_generates_openapi_document_from_routes_and_form_request_rules(): void
    {
        OpenApiFixtureController::$called = false;
        $router = new Router(new Request(), new Response());
        $router->post('/api/v1/users/{id:\\d+}', [OpenApiFixtureController::class, 'store'])
            ->name('users.store')
            ->middleware(ApiKeyMiddleware::class)
            ->openApi([
                'summary' => 'Create a user',
                'tags' => ['Users'],
                'responses' => [
                    '201' => ['description' => 'User created'],
                ],
            ]);

        $document = (new OpenApi($router, [
            'title' => 'Example API',
            'version' => '2.0.0',
        ]))->generate();

        $paths = (array) $document['paths'];
        $operation = $paths['/api/v1/users/{id}']['post'];
        $schema = $operation['requestBody']['content']['application/json']['schema'];

        $this->assertSame('3.1.0', $document['openapi']);
        $this->assertSame('Example API', $document['info']['title']);
        $this->assertSame('Create a user', $operation['summary']);
        $this->assertSame(['Users'], $operation['tags']);
        $this->assertSame('id', $operation['parameters'][0]['name']);
        $this->assertSame('path', $operation['parameters'][0]['in']);
        $this->assertTrue($operation['parameters'][0]['required']);
        $this->assertSame('\\d+', $operation['parameters'][0]['schema']['pattern']);
        $this->assertSame(['name', 'email'], $schema['required']);
        $this->assertSame('string', $schema['properties']['name']['type']);
        $this->assertSame(2, $schema['properties']['name']['minLength']);
        $this->assertSame('email', $schema['properties']['email']['format']);
        $this->assertContains('null', $schema['properties']['age']['type']);
        $this->assertArrayHasKey('201', $operation['responses']);
        $this->assertArrayHasKey('422', $operation['responses']);
        $this->assertSame([['ApiKeyAuth' => []]], $operation['security']);
        $this->assertSame('X-Api-Key', $document['components']['securitySchemes']['ApiKeyAuth']['name']);
        $this->assertFalse(OpenApiFixtureController::$called);
    }

    public function test_custom_request_body_and_query_parameters_are_preserved(): void
    {
        $router = new Router(new Request(), new Response());
        $router->get('/api/users', static fn() => [])->openApi([
            'parameters' => [
                ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer']],
            ],
            'responses' => [
                '200' => [
                    'description' => 'Users',
                    'content' => ['application/json' => ['schema' => ['type' => 'array']]],
                ],
            ],
        ]);

        $paths = (array) (new OpenApi($router))->generate()['paths'];
        $operation = $paths['/api/users']['get'];

        $this->assertSame('limit', $operation['parameters'][0]['name']);
        $this->assertSame(['type' => 'array'], $operation['responses']['200']['content']['application/json']['schema']);
        $this->assertArrayNotHasKey('requestBody', $operation);
    }

    public function test_only_api_or_explicitly_documented_routes_are_included(): void
    {
        $router = new Router(new Request(), new Response());
        $router->get('/dashboard', static fn() => 'html');
        $router->get('/v1/reports', static fn() => [])->openApi(['summary' => 'Reports']);
        $router->get('/api/health', static fn() => ['status' => 'ok']);

        $paths = (array) (new OpenApi($router))->generate()['paths'];

        $this->assertArrayNotHasKey('/dashboard', $paths);
        $this->assertArrayHasKey('/v1/reports', $paths);
        $this->assertArrayHasKey('/api/health', $paths);
    }

    public function test_generated_operation_ids_remain_unique_after_path_normalization(): void
    {
        $router = new Router(new Request(), new Response());
        $router->get('/api/a-b/c', static fn() => []);
        $router->get('/api/a/b-c', static fn() => []);

        $paths = (array) (new OpenApi($router))->generate()['paths'];
        $operationIds = [
            $paths['/api/a-b/c']['get']['operationId'],
            $paths['/api/a/b-c']['get']['operationId'],
        ];

        $this->assertCount(2, array_unique($operationIds));
    }

    public function test_development_docs_are_opt_in_and_never_registered_in_production(): void
    {
        $productionRouter = new Router(new Request(), new Response());
        $this->assertFalse(OpenApi::registerDevelopmentRoutes($productionRouter, ['enabled' => true], 'production'));
        $this->assertSame([], $productionRouter->getRoutes());

        $developmentRouter = new Router(new Request(), new Response());
        $this->assertTrue(OpenApi::registerDevelopmentRoutes($developmentRouter, ['enabled' => true], 'development'));

        $routes = $developmentRouter->getRoutes();
        $this->assertSame(['/api/docs/openapi.json', '/api/docs'], array_column($routes, 'path'));
        $this->assertSame([], (array) (new OpenApi($developmentRouter))->generate()['paths']);
    }

    public function test_application_registers_docs_only_when_configured_for_development(): void
    {
        $app = new Application(dirname(__DIR__, 2), [
            'env' => 'development',
            'openapi' => [
                'info' => ['title' => 'Development API'],
                'docs' => ['enabled' => true],
            ],
        ], true);

        $this->assertSame(
            ['/api/docs/openapi.json', '/api/docs'],
            array_column($app->router->getRoutes(), 'path')
        );
    }
}