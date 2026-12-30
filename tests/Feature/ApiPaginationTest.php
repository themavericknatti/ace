<?php

namespace Tests\Feature;

use Ace\Application;
use Ace\Model;
use PHPUnit\Framework\TestCase;

class ApiPageItem extends Model
{
    public bool $timestamps = false;

    public static function tableName(): string { return 'api_page_items'; }
    public function primaryKey(): string { return 'id'; }
    public function rules(): array { return []; }
}

class ApiPaginationTest extends TestCase
{
    protected ?Application $previousApp = null;
    protected Application $app;

    protected function setUp(): void
    {
        $this->previousApp = isset(Application::$app) ? Application::$app : null;
        $this->app = new Application(dirname(__DIR__, 2), [
            'db' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'api' => ['pagination' => [
                'default_per_page' => 4,
                'max_per_page' => 6,
                'page_parameter' => 'page',
                'per_page_parameter' => 'per_page',
            ]],
        ]);
        $this->app->db->pdo->exec('CREATE TABLE api_page_items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        for ($i = 1; $i <= 11; $i++) {
            $this->app->db->pdo->exec("INSERT INTO api_page_items (name) VALUES ('Item {$i}')");
        }
    }

    protected function tearDown(): void
    {
        if ($this->previousApp !== null) {
            Application::$app = $this->previousApp;
        }
    }

    public function test_api_pagination_uses_configured_default_and_request_page_size_with_a_cap(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/items?per_page=99&page=2';
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_GET = ['per_page' => '99', 'page' => '2'];

        $paginator = ApiPageItem::query()->paginate();

        $this->assertSame(6, $paginator->perPage());
        $this->assertSame(2, $paginator->currentPage());
        $this->assertSame(11, $paginator->total());
        $this->assertCount(5, $paginator->items());

        $_GET = ['page' => '1'];
        $this->app->request->resetInputCache();
        $default = ApiPageItem::query()->paginate();
        $this->assertSame(4, $default->perPage());
    }
}