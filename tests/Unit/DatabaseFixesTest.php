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
}
