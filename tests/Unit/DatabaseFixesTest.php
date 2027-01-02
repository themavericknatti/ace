<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ace\Application;
use Ace\Model;

class DbFixArticle extends Model
{
    protected array $fillable = ['name', 'note', 'active', 'meta'];
    protected array $casts = ['active' => 'bool', 'meta' => 'array'];
    public bool $timestamps = false;

    public static function tableName(): string { return 'fix_articles'; }
    public function primaryKey(): string { return 'id'; }
    public function rules(): array { return []; }
}

class DatabaseFixesTest extends TestCase
{
    protected ?Application $previousApp = null;
    protected Application $app;

    protected function setUp(): void
    {
        $this->previousApp = isset(Application::$app) ? Application::$app : null;
        $this->app = new Application(dirname(__DIR__, 2), [
            'db' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
            ],
        ]);

        $this->app->db->pdo->exec(
            "CREATE TABLE fix_articles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT,
                note TEXT,
                active INTEGER DEFAULT 1,
                meta TEXT
            )"
        );

        $stmt = $this->app->db->pdo->prepare(
            "INSERT INTO fix_articles (name, note, active, meta) VALUES (:name, :note, 1, :meta)"
        );
        for ($i = 1; $i <= 25; $i++) {
            $stmt->execute([
                'name' => 'Article ' . $i,
                'note' => 'note-' . $i,
                'meta' => '{"index":' . $i . '}',
            ]);
        }
    }

    protected function tearDown(): void
    {
        if ($this->previousApp !== null) {
            Application::$app = $this->previousApp;
        }
    }

    public function test_paginate_clamps_page_and_per_page(): void
    {
        $paginator = DbFixArticle::query()->paginate(10, 99);
        $this->assertEquals(3, $paginator->currentPage());
        $this->assertEquals(3, $paginator->lastPage());
        $this->assertEquals(5, count($paginator->items()));

        $huge = DbFixArticle::query()->paginate(9999, 1);
        $this->assertEquals(100, $huge->perPage());
        $this->assertEquals(25, count($huge->items()));

        $zero = DbFixArticle::query()->paginate(0, 1);
        $this->assertEquals(1, $zero->perPage());
    }

    public function test_model_can_save_null_values(): void
    {
        $model = DbFixArticle::create([
            'name' => 'Null test',
            'note' => 'initial',
            'active' => true,
            'meta' => ['a' => 1],
        ]);

        $id = (int) $model->id;
        $this->assertGreaterThan(0, $id);

        $row = $this->app->db->pdo->query("SELECT note, meta FROM fix_articles WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC);
        $this->assertEquals('initial', $row['note']);
        $this->assertEquals('{"a":1}', $row['meta']);

        $model->note = null;
        $this->assertTrue($model->save());

        $row = $this->app->db->pdo->query("SELECT note FROM fix_articles WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC);
        $this->assertNull($row['note']);
    }

    public function test_model_casts_applied_when_reading(): void
    {
        $article = DbFixArticle::query()->where('name', 'Article 1')->first();
        $this->assertEquals(1, $article->id);
        $this->assertTrue($article->active);
        $this->assertSame(['index' => 1], $article->meta);
        $array = $article->toArray();
        $this->assertSame(['index' => 1], $array['meta']);
        $this->assertTrue($array['active']);
    }

    public function test_query_diagnostics_measure_execution_and_redact_bound_values(): void
    {
        $db = $this->app->db;
        $db->resetQueryCount();
        $statement = $db->prepare('SELECT :value AS result');

        $this->assertSame(0, $db->getQueryCount());
        $statement->execute(['value' => 'private-token']);

        $this->assertSame(1, $db->getQueryCount());
        $queries = $db->getQueryLog();
        $this->assertCount(1, $queries);
        $this->assertGreaterThanOrEqual(0, $queries[0]['duration_ms']);
        $this->assertStringNotContainsString('private-token', $queries[0]['sql']);
        $this->assertStringContainsString(':value', $queries[0]['sql']);
    }

    public function test_sqlite_statement_tracking_is_available_even_with_a_persistent_setting(): void
    {
        $db = new \Ace\Database([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'persistent' => true,
        ]);

        $this->assertTrue($db->isQueryTrackingEnabled());
        $this->assertSame(1, (int) $db->pdo->query('SELECT 1')->fetchColumn());
    }

    public function test_query_log_preserves_slow_queries_when_more_than_twenty_fast_queries_follow(): void
    {
        $db = $this->app->db;
        $db->resetQueryCount();

        $db->recordQuery('SELECT * FROM slow_table', 142.5, true);
        for ($i = 0; $i < 25; $i++) {
            $db->recordQuery('SELECT * FROM fast_table', 1.2, true);
        }

        $this->assertSame(26, $db->getQueryCount());
        $log = $db->getQueryLog();
        $this->assertCount(20, $log);

        $slowEntries = array_values(array_filter(
            $log,
            static fn(array $entry): bool => $entry['duration_ms'] >= 100.0
        ));
        $this->assertCount(1, $slowEntries);
        $this->assertSame('SELECT * FROM slow_table', $slowEntries[0]['sql']);
    }

    public function test_table_exists_records_query_timing_and_handles_multibyte_sql_safely(): void
    {
        $db = $this->app->db;
        $db->resetQueryCount();

        $this->assertTrue($db->tableExists('fix_articles'));
        $this->assertFalse($db->tableExists('missing_table_xyz'));
        $this->assertSame(2, $db->getQueryCount());
        $this->assertFalse($db->getQueryLog()[1]['success']);

        $db->recordQuery('SELECT "' . str_repeat('é', 200) . '"', 5.0, true);
        $lastSql = $db->getQueryLog()[array_key_last($db->getQueryLog())]['sql'];
        $this->assertTrue(mb_check_encoding($lastSql, 'UTF-8'));
    }
}
