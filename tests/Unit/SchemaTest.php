<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ace\Application;
use Ace\Model;
use Ace\Migration;
use Ace\Schema;
use Ace\Schema\Blueprint;
use Ace\Schema\SchemaManager;
use PDO;

class SchemaWidget extends Model
{
    protected array $fillable = [
        'name', 'slug', 'price', 'is_active', 'status', 'meta',
        'published_at', 'user_id', 'created_at', 'updated_at',
    ];

    public static function tableName(): string
    {
        return 'schema_widgets';
    }

    public function primaryKey(): string
    {
        return 'id';
    }

    public function rules(): array
    {
        return [];
    }

    public static function defineSchema(Blueprint $table): void
    {
        $table->id();
        $table->string('name', 120);
        $table->string('slug', 80)->unique();
        $table->decimal('price', 10, 2)->default(0);
        $table->boolean('is_active')->default(true);
        $table->enum('status', ['draft', 'published'])->default('draft');
        $table->json('meta')->nullable();
        $table->timestamp('published_at')->nullable();
        $table->foreignId('user_id')->nullable()->constrained('schema_users')->cascadeOnDelete();
        $table->timestamps();
        $table->index(['status', 'is_active']);
    }
}

class SchemaTestMigration extends Migration
{
    public function up(): void
    {
        $this->createTable('migration_products', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->decimal('price', 10, 2)->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        $this->dropTable('migration_products');
    }
}

class SchemaTest extends TestCase
{
    protected ?Application $previousApp = null;

    protected function tearDown(): void
    {
        if ($this->previousApp !== null) {
            Application::$app = $this->previousApp;
        }
        parent::tearDown();
    }

    protected function memoryPdo(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        return $pdo;
    }

    protected function widgetDefinition(): callable
    {
        return static function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 80)->unique();
            $table->decimal('price', 10, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->enum('status', ['draft', 'published'])->default('draft');
            $table->json('meta')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('schema_users')->cascadeOnDelete();
            $table->timestamps();
            $table->index(['status', 'is_active']);
        };
    }

    public function test_blueprint_compiles_cross_platform_sql(): void
    {
        $compiler = new \Ace\Schema\Compiler();
        $blueprint = new Blueprint('widgets');
        ($this->widgetDefinition())($blueprint);
        $blueprint->uuid('external_id')->nullable();

        $mysql = $this->joinSql($compiler->compileCreate($blueprint, 'mysql'));
        $this->assertStringContainsString('CREATE TABLE `widgets`', $mysql);
        $this->assertStringContainsString('`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT', $mysql);
        $this->assertStringContainsString('PRIMARY KEY (`id`)', $mysql);
        $this->assertStringContainsString('`is_active` TINYINT(1) NOT NULL DEFAULT 1', $mysql);
        $this->assertStringContainsString("`status` ENUM('draft', 'published') NOT NULL DEFAULT 'draft'", $mysql);
        $this->assertStringContainsString('`meta` JSON,', $mysql);
        $this->assertStringNotContainsString('`meta` JSON NOT NULL', $mysql);
        $this->assertStringContainsString('`external_id` CHAR(36),', $mysql);
        $this->assertStringContainsString('ENGINE=InnoDB DEFAULT CHARSET=utf8mb4', $mysql);
        $this->assertStringContainsString('CREATE UNIQUE INDEX `widgets_slug_unique` ON `widgets` (`slug`)', $mysql);
        $this->assertStringContainsString('FOREIGN KEY (`user_id`) REFERENCES `schema_users` (`id`) ON DELETE CASCADE', $mysql);

        $sqlite = $this->joinSql($compiler->compileCreate($blueprint, 'sqlite'));
        $this->assertStringContainsString('CREATE TABLE "widgets"', $sqlite);
        $this->assertStringContainsString('"id" INTEGER PRIMARY KEY AUTOINCREMENT', $sqlite);
        $this->assertStringContainsString('"is_active" INTEGER NOT NULL DEFAULT 1', $sqlite);
        $this->assertStringContainsString('CHECK ("status" IN (\'draft\', \'published\'))', $sqlite);
        $this->assertStringContainsString('"meta" TEXT,', $sqlite);
        $this->assertStringNotContainsString('"meta" TEXT NOT NULL', $sqlite);
        $this->assertStringContainsString('"external_id" CHAR(36),', $sqlite);
        $this->assertStringContainsString('CREATE UNIQUE INDEX "widgets_slug_unique" ON "widgets" ("slug")', $sqlite);

        $pgsql = $this->joinSql($compiler->compileCreate($blueprint, 'pgsql'));
        $this->assertStringContainsString('CREATE TABLE "widgets"', $pgsql);
        $this->assertStringContainsString('"id" BIGSERIAL NOT NULL', $pgsql);
        $this->assertStringContainsString('PRIMARY KEY ("id")', $pgsql);
        $this->assertStringContainsString('"is_active" BOOLEAN NOT NULL DEFAULT TRUE', $pgsql);
        $this->assertStringContainsString('"meta" JSONB,', $pgsql);
        $this->assertStringNotContainsString('"meta" JSONB NOT NULL', $pgsql);
        $this->assertStringContainsString('"external_id" UUID,', $pgsql);
        $this->assertStringContainsString('CHECK ("status" IN (\'draft\', \'published\'))', $pgsql);
    }

    public function test_create_describe_check_and_sync_on_sqlite(): void
    {
        $pdo = $this->memoryPdo();
        $manager = new SchemaManager($pdo, 'sqlite');

        $manager->create('schema_users', function (Blueprint $t) {
            $t->id();
        });

        $manager->create('schema_widgets', $this->widgetDefinition());

        $this->assertTrue($manager->hasTable('schema_widgets'));
        $description = $manager->describeTable('schema_widgets');
        $this->assertNotNull($description);
        $this->assertArrayHasKey('id', $description['columns']);
        $this->assertArrayHasKey('slug', $description['columns']);
        $this->assertTrue($description['columns']['id']['primary']);
        $this->assertTrue($description['columns']['is_active']['type'] === 'integer'); // SQLite boolean affinity
        $this->assertEquals('decimal', $description['columns']['price']['type']);

        $diff = $manager->checkBlueprint($manager->buildBlueprint('schema_widgets', $this->widgetDefinition()));
        $this->assertTrue($diff->isEmpty(), implode("\n", $diff->summary()));

        // Minimal table missing columns and one index
        $pdo2 = $this->memoryPdo();
        $manager2 = new SchemaManager($pdo2, 'sqlite');
        $manager2->create('schema_widgets', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120);
        });
        $diffBefore = $manager2->checkBlueprint($manager2->buildBlueprint('schema_widgets', $this->widgetDefinition()));
        $this->assertFalse($diffBefore->isEmpty());
        $this->assertArrayHasKey('slug', $diffBefore->missingColumns);
        $this->assertNotEmpty($diffBefore->missingIndexes);

        $sync = $manager2->syncBlueprint($manager2->buildBlueprint('schema_widgets', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120);
            $t->string('email', 190)->nullable();
            $t->boolean('active')->default(true);
            $t->index('active');
        }));
        $this->assertContains('email', $sync['added_columns']);
        $this->assertContains('active', $sync['added_columns']);
        $this->assertNotEmpty($sync['added_indexes']);
        $this->assertTrue($sync['diff']->isEmpty(), implode("\n", $sync['diff']->summary()));
    }

    public function test_check_detects_type_extra_column_and_mismatches(): void
    {
        $pdo = $this->memoryPdo();
        $manager = new SchemaManager($pdo, 'sqlite');
        $pdo->exec('CREATE TABLE drift (id INTEGER PRIMARY KEY, name TEXT, legacy TEXT)');

        $definition = function (Blueprint $t) {
            $t->id();
            $t->string('name', 100);
            $t->boolean('active');
        };

        $diff = $manager->check('drift', $definition);
        $this->assertFalse($diff->isEmpty());
        $this->assertArrayHasKey('active', $diff->missingColumns);
        $this->assertArrayHasKey('legacy', $diff->extraColumns);
        $this->assertArrayHasKey('name', $diff->mismatchedColumns);
        $this->assertNotEmpty($diff->mismatchedColumns['name']['issues']);
        $this->assertTrue($diff->isRepairable()); // missing active column can be added
    }

    public function test_model_schema_auto_creates_table_casts_and_validates(): void
    {
        $this->previousApp = isset(Application::$app) ? Application::$app : null;
        $app = new Application(dirname(__DIR__, 2), [
            'db' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);

        $this->assertTrue(SchemaWidget::hasSchemaDefinition());
        $this->assertInstanceOf(Blueprint::class, SchemaWidget::schemaBlueprint());
        $this->assertContains('slug', SchemaWidget::schemaColumnNames());

        // Parent table for the FK
        $app->db->pdo->exec('CREATE TABLE schema_users (id INTEGER PRIMARY KEY AUTOINCREMENT)');

        $sync = SchemaWidget::ensureSchema();
        $this->assertTrue($sync['created']);
        $this->assertTrue(SchemaWidget::checkSchema()->isEmpty(), implode("\n", SchemaWidget::checkSchema()->summary()));

        // Schema-derived casts
        $casts = SchemaWidget::schemaCasts();
        $this->assertSame('int', $casts['id']);
        $this->assertSame('float', $casts['price']);
        $this->assertSame('bool', $casts['is_active']);
        $this->assertSame('array', $casts['meta']);

        // Save using schema columns + casts
        $widget = new SchemaWidget();
        $widget->loadData([
            'name' => 'My Widget',
            'slug' => 'my-widget',
            'price' => '19.95',
            'is_active' => '1',
            'status' => 'draft',
            'meta' => ['color' => 'blue'],
            'user_id' => 1,
        ]);
        $this->assertTrue($widget->save());
        $this->assertGreaterThan(0, (int) $widget->id);

        $row = $app->db->pdo->query('SELECT is_active, meta, price FROM schema_widgets WHERE id = ' . (int) $widget->id)->fetch(PDO::FETCH_ASSOC);
        $this->assertEquals(1, (int) $row['is_active']);
        $this->assertEquals('{"color":"blue"}', $row['meta']);
        $this->assertEquals('19.95', $row['price']);

        $fresh = SchemaWidget::findOne(['id' => $widget->id]);
        $this->assertInstanceOf(SchemaWidget::class, $fresh);
        $this->assertSame(1, $fresh->id);
        $this->assertSame(19.95, $fresh->price);
        $this->assertTrue($fresh->is_active);
        $this->assertSame(['color' => 'blue'], $fresh->meta);

        // Validation derived from schema: required, max length, enum, unique
        $invalid = new SchemaWidget();
        $invalid->loadData(['slug' => 'my-widget', 'status' => 'invalid']);
        $this->assertFalse($invalid->validate());
        $this->assertTrue($invalid->hasError('name'));
        $this->assertTrue($invalid->hasError('status'));
        $this->assertTrue($invalid->hasError('slug')); // unique already exists

        $tooLong = new SchemaWidget();
        $tooLong->loadData(['name' => str_repeat('a', 121), 'slug' => 'unique-slug']);
        $this->assertFalse($tooLong->validate());
        $this->assertTrue($tooLong->hasError('name'));
    }

    public function test_migration_helpers_create_and_drop_table(): void
    {
        $pdo = $this->memoryPdo();
        $migration = new SchemaTestMigration($pdo);

        $migration->up();
        $manager = new SchemaManager($pdo, 'sqlite');
        $this->assertTrue($manager->hasTable('migration_products'));
        $columns = $manager->getColumnListing('migration_products');
        $this->assertContains('created_at', $columns);
        $this->assertContains('price', $columns);

        $migration->down();
        $this->assertFalse($manager->hasTable('migration_products'));
    }

    public function test_sql_for_model_supports_explicit_driver(): void
    {
        $sql = Schema::sqlForModel(SchemaWidget::class, 'pgsql');
        $joined = $this->joinSql($sql);
        $this->assertStringContainsString('CREATE TABLE "schema_widgets"', $joined);
        $this->assertStringContainsString('"id" BIGSERIAL NOT NULL', $joined);
        $this->assertStringContainsString('CREATE UNIQUE INDEX', $joined);
    }

    protected function joinSql(array $statements): string
    {
        return implode(";\n", $statements);
    }
}
