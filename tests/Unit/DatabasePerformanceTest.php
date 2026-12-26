<?php

namespace Tests\Unit;

use Ace\Application;
use Ace\Database;
use Ace\Model;
use PHPUnit\Framework\TestCase;

class PerfUserModel extends Model
{
    protected array $fillable = ['name', 'email'];

    public static function tableName(): string
    {
        return 'perf_users';
    }

    public function primaryKey(): string
    {
        return 'id';
    }

    public function rules(): array
    {
        return [];
    }

    public function attributes(): array
    {
        return ['id', 'name', 'email', 'created_at', 'updated_at'];
    }
}

class DatabasePerformanceTest extends TestCase
{
    private Database $db;
    private ?Application $previousApp = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousApp = isset(Application::$app) ? Application::$app : null;
        $app = new Application(dirname(__DIR__, 2), [
            'db' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
            ],
        ]);
        $this->db = $app->db;
        $this->db->pdo->exec(
            'CREATE TABLE perf_users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                email TEXT NOT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )'
        );
    }

    protected function tearDown(): void
    {
        if ($this->previousApp !== null) {
            Application::$app = $this->previousApp;
        }
        parent::tearDown();
    }

    public function testPrepareCachesStatementsPerSql(): void
    {
        $sql = 'SELECT 1 FROM perf_users WHERE id = :id';
        $stmt1 = $this->db->prepare($sql);
        $stmt2 = $this->db->prepare($sql);

        $this->assertSame($stmt1, $stmt2);

        $this->db->clearStatementCache();
        $stmt3 = $this->db->prepare($sql);

        $this->assertNotSame($stmt1, $stmt3);
    }

    public function testDefaultSelectSkipsTimestampsAndWithTimestampsIncludesThem(): void
    {
        $defaultSql = PerfUserModel::query()->toSql();
        $this->assertStringNotContainsString('created_at', $defaultSql);
        $this->assertStringNotContainsString('updated_at', $defaultSql);
        $this->assertStringContainsString('`name`', $defaultSql);

        $withTsSql = PerfUserModel::query()->withTimestamps()->toSql();
        $this->assertSame('SELECT * FROM `perf_users`', $withTsSql);

        $withoutAgainSql = PerfUserModel::query()->withTimestamps()->withoutTimestamps()->toSql();
        $this->assertStringNotContainsString('created_at', $withoutAgainSql);
    }

    public function testInsertManyAndGetArrays(): void
    {
        $count = PerfUserModel::insertMany([
            ['name' => 'Ada', 'email' => 'ada@example.com'],
            ['name' => 'Linus', 'email' => 'linus@example.com'],
            ['name' => 'Grace', 'email' => 'grace@example.com'],
        ], chunkSize: 2);

        $this->assertSame(3, $count);

        $rows = PerfUserModel::query()->orderBy('id', 'ASC')->getArrays();
        $this->assertCount(3, $rows);
        $this->assertIsArray($rows[0]);
        $this->assertSame('Ada', $rows[0]['name']);
        $this->assertArrayNotHasKey('created_at', $rows[0]);
        $this->assertArrayNotHasKey('updated_at', $rows[0]);

        $rawWithTs = PerfUserModel::query()->withTimestamps()->orderBy('id', 'ASC')->raw();
        $this->assertArrayHasKey('created_at', $rawWithTs[0]);
        $this->assertNotEmpty($rawWithTs[0]['created_at']);
    }

    public function testUpdateDoesNotRewriteCreatedAt(): void
    {
        $this->db->pdo->exec(
            "INSERT INTO perf_users (name, email, created_at, updated_at)
             VALUES ('Ada', 'ada@example.com', '2020-01-01 00:00:00', '2020-01-01 00:00:00')"
        );

        $user = PerfUserModel::query()->withTimestamps()->first();
        $this->assertNotNull($user);

        // Simulate stale/different in-memory created_at — update must not overwrite DB value
        $user->name = 'Ada Lovelace';
        $this->assertTrue($user->save());

        $fresh = PerfUserModel::query()->withTimestamps()->where('id', $user->id)->first();
        $this->assertSame('Ada Lovelace', $fresh->name);
        $this->assertSame('2020-01-01 00:00:00', $fresh->created_at);
        $this->assertNotSame('2020-01-01 00:00:00', $fresh->updated_at);
    }
}
