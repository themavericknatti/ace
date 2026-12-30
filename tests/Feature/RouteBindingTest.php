<?php

namespace Tests\Feature;

use Ace\Application;
use Ace\Model;
use PHPUnit\Framework\TestCase;

class BoundBook extends Model
{
    public bool $timestamps = false;

    public static function tableName(): string { return 'bound_books'; }
    public function primaryKey(): string { return 'id'; }
    public function rules(): array { return []; }
}

class RouteBindingTest extends TestCase
{
    protected ?Application $previousApp = null;
    protected Application $app;

    protected function setUp(): void
    {
        $this->previousApp = isset(Application::$app) ? Application::$app : null;
        $this->app = new Application(dirname(__DIR__, 2), [
            'db' => ['driver' => 'sqlite', 'database' => ':memory:'],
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
        $this->app->db->pdo->exec('CREATE TABLE bound_books (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT, title TEXT)');
        $this->app->db->pdo->exec("INSERT INTO bound_books (slug, title) VALUES ('the-ace-book', 'Ace Book')");
    }

    protected function tearDown(): void
    {
        if ($this->previousApp !== null) {
            Application::$app = $this->previousApp;
        }
    }

    public function test_route_can_explicitly_bind_a_model_using_a_custom_key(): void
    {
        $middlewareRan = false;
        $this->app->router->get('/api/books/{book}', fn(BoundBook $book) => [
            'id' => (int) $book->id,
            'title' => $book->title,
        ])->bind('book', BoundBook::class, 'slug')
            ->middleware(function () use (&$middlewareRan): void {
                $middlewareRan = true;
            });

        $response = $this->app->test()->getJson('/api/books/the-ace-book');

        $response->assertStatus(200)->assertJsonPath('title', 'Ace Book');
        $this->assertSame(1, $response->json()['id']);
        $this->assertTrue($middlewareRan);

        $flight = $this->app->router->flightRecorder();
        $this->assertSame('/api/books/{book}', $flight['route']);
        $this->assertSame(['book'], $flight['parameters']);
        $this->assertSame(['Closure'], $flight['middleware']);
        $this->assertArrayHasKey('handler_ms', $flight['timings']);
        $this->assertStringNotContainsString('the-ace-book', json_encode($flight));
    }

    public function test_route_can_bind_with_a_custom_resolver(): void
    {
        $this->app->router->get('/api/labels/{label}', fn(string $label) => ['label' => $label])
            ->bind('label', fn(string $value): string => strtoupper($value));

        $response = $this->app->test()->getJson('/api/labels/featured');
        $response->assertJsonPath('label', 'FEATURED');
        $this->assertSame('FEATURED', $response->json()['label']);
    }

    public function test_missing_model_binding_becomes_a_json_not_found_response(): void
    {
        $this->app->router->get('/api/books/{book}', fn(BoundBook $book) => ['id' => $book->id])
            ->bind('book', BoundBook::class, 'slug');

        $response = $this->app->test()->getJson('/api/books/missing-book');

        $response->assertStatus(404);
        $this->assertSame(404, $response->statusCode());
        $this->assertStringContainsString('application/json', (string) $response->header('Content-Type'));
    }
}