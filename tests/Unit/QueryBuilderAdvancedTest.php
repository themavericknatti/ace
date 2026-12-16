<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ace\Application;
use Ace\Database;
use Ace\Model;
use PDO;

class AdvancedOrderModel extends Model
{
    public static function tableName(): string { return 'orders'; }
    public function primaryKey(): string { return 'id'; }
    public function rules(): array { return []; }
    protected array $fillable = ['customer', 'category', 'amount', 'qty'];
}

class QueryBuilderAdvancedTest extends TestCase
{
    private PDO $pdo;
    private Database $db;
    private ?Database $previousAppDb = null;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec(
            'CREATE TABLE orders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                customer TEXT NOT NULL,
                category TEXT NOT NULL,
                amount REAL NOT NULL,
                qty INTEGER NOT NULL DEFAULT 0
            )'
        );
        $this->pdo->exec(
            "INSERT INTO orders (customer, category, amount, qty) VALUES
                ('Alice', 'books', 10, 2),
                ('Bob', 'books', 30, 1),
                ('Alice', 'games', 70, 3),
                ('Carol', 'games', 5, 1)"
        );

        $this->db = new class extends Database {
            public function __construct() {}
        };
        $this->db->pdo = $this->pdo;

        if (isset(Application::$app)) {
            $this->previousAppDb = Application::$app->db;
            Application::$app->db = $this->db;
        }
        Database::addConnection('default', $this->db);
    }

    protected function tearDown(): void
    {
        if (isset(Application::$app)) {
            Application::$app->db = $this->previousAppDb;
        }
        Database::disconnect('default');
    }

    public function test_group_by_and_having_return_aggregated_rows(): void
    {
        $rows = AdvancedOrderModel::query()
            ->selectRaw('category, SUM(amount) AS total')
            ->groupBy('category')
            ->havingRaw('SUM(amount) > :min_total', ['min_total' => 50])
            ->orderBy('category')
            ->get();

        $this->assertCount(1, $rows);
        $this->assertEquals('games', $rows[0]->category);
        $this->assertEquals(75, (float) $rows[0]->total);
    }

    public function test_grouped_count_returns_group_count(): void
    {
        $count = AdvancedOrderModel::query()->groupBy('category')->count();
        $this->assertEquals(2, $count);
    }

    public function test_aggregate_helpers(): void
    {
        $query = AdvancedOrderModel::query()->where('category', 'books');
        $this->assertEquals(40, (float) $query->sum('amount'));
        $this->assertEquals(28.75, (float) AdvancedOrderModel::query()->avg('amount'));
        $this->assertEquals(5, (float) AdvancedOrderModel::query()->min('amount'));
        $this->assertEquals(70, (float) AdvancedOrderModel::query()->max('amount'));
    }

    public function test_pluck_with_and_without_key(): void
    {
        $ids = AdvancedOrderModel::query()->orderBy('id')->pluck('id');
        $this->assertEquals([1, 2, 3, 4], array_map('intval', $ids));

        $byId = AdvancedOrderModel::query()->orderBy('id')->pluck('amount', 'id');
        $this->assertEquals(10, (float) $byId[1]);
        $this->assertEquals(5, (float) $byId[4]);
    }

    public function test_increment_and_decrement_are_atomic_sql_updates(): void
    {
        $affected = AdvancedOrderModel::query()->where('customer', 'Alice')->increment('qty', 5);
        $this->assertEquals(2, $affected);

        $aliceQty = AdvancedOrderModel::query()->where('customer', 'Alice')->sum('qty');
        $this->assertEquals(15, (int) $aliceQty);

        AdvancedOrderModel::query()->where('id', 1)->decrement('qty', 2, ['category' => 'sale']);
        $row = AdvancedOrderModel::query()->where('id', 1)->first();
        $this->assertEquals(5, (int) $row->qty);
        $this->assertEquals('sale', $row->category);
    }

    public function test_lock_clause_is_omitted_for_sqlite(): void
    {
        $sql = AdvancedOrderModel::query()->where('id', 1)->lockForUpdate()->toSql();
        $this->assertStringNotContainsString('FOR UPDATE', $sql);
    }
}
