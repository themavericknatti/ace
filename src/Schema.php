<?php

namespace Ace;

use Ace\Schema\Blueprint;
use Ace\Schema\SchemaDiff;
use Ace\Schema\SchemaManager;
use RuntimeException;

/**
 * Schema — Facade for cross-platform schema creation, inspection and syncing.
 *
 * Quick usage:
 *
 *   Schema::create('posts', function (Blueprint $table) {
 *       $table->id();
 *       $table->string('title', 200);
 *       $table->text('body')->nullable();
 *       $table->boolean('published')->default(false);
 *       $table->foreignId('user_id')->constrained()->cascadeOnDelete();
 *       $table->timestamps();
 *       $table->index('published');
 *   });
 *
 *   Schema::checkModel(Post::class);   // SchemaDiff
 *   Schema::syncModel(Post::class);    // create missing table/columns/indexes
 *   Schema::toSql('posts', fn($t) => ...); // preview SQL for current driver
 */
class Schema
{
    public static function manager(?\PDO $pdo = null, ?string $driver = null): SchemaManager
    {
        return new SchemaManager(self::resolvePdo($pdo), $driver);
    }

    public static function create(string $table, Blueprint|callable $definition, bool $ifNotExists = false, ?\PDO $pdo = null): array
    {
        return self::manager($pdo)->create($table, $definition, $ifNotExists);
    }

    public static function drop(string $table, bool $ifExists = true, ?\PDO $pdo = null): void
    {
        self::manager($pdo)->drop($table, $ifExists);
    }

    public static function hasTable(string $table, ?\PDO $pdo = null): bool
    {
        return self::manager($pdo)->hasTable($table);
    }

    public static function getColumnListing(string $table, ?\PDO $pdo = null): array
    {
        return self::manager($pdo)->getColumnListing($table);
    }

    public static function describe(string $table, ?\PDO $pdo = null): ?array
    {
        return self::manager($pdo)->describeTable($table);
    }

    /**
     * Compile SQL without executing.
     *
     * @return string[]
     */
    public static function toSql(string $table, Blueprint|callable $definition, ?string $driver = null, ?\PDO $pdo = null): array
    {
        $driver = $driver ?? self::currentDriver();

        if ($pdo === null && (!isset(Application::$app) || !Application::$app->db)) {
            return (new Schema\Compiler())->compileCreate(self::buildBlueprint($table, $definition), $driver);
        }

        return self::manager($pdo, $driver)->toSql($table, $definition, $driver);
    }

    public static function check(string $table, Blueprint|callable $definition, ?\PDO $pdo = null): SchemaDiff
    {
        return self::manager($pdo)->check($table, $definition);
    }

    public static function sync(string $table, Blueprint|callable $definition, bool $dropExtra = false, ?\PDO $pdo = null): array
    {
        return self::manager($pdo)->sync($table, $definition, $dropExtra);
    }

    // =========================================================================
    // Model Integration
    // =========================================================================

    public static function fromModel(string $modelClass): ?Blueprint
    {
        if (!class_exists($modelClass) || !is_subclass_of($modelClass, Model::class)) {
            throw new RuntimeException("Class [{$modelClass}] is not an Ace\\Model subclass.");
        }
        if (!$modelClass::hasSchemaDefinition()) {
            return null;
        }
        $blueprint = new Blueprint($modelClass::tableName());
        $modelClass::defineSchema($blueprint);
        return $blueprint;
    }

    public static function checkModel(string $modelClass, ?\PDO $pdo = null): SchemaDiff
    {
        return self::manager($pdo)->checkModel($modelClass);
    }

    public static function syncModel(string $modelClass, bool $dropExtra = false, ?\PDO $pdo = null): array
    {
        return self::manager($pdo)->syncModel($modelClass, $dropExtra);
    }

    /**
     * Compile CREATE SQL for a model's schema.
     *
     * @return string[]
     */
    public static function sqlForModel(string $modelClass, ?string $driver = null): array
    {
        $driver = $driver ?? self::currentDriver();
        if (!class_exists($modelClass) || !is_subclass_of($modelClass, Model::class)) {
            throw new RuntimeException("Class [{$modelClass}] is not an Ace\\Model subclass.");
        }
        if (!$modelClass::hasSchemaDefinition()) {
            throw new RuntimeException("Model [{$modelClass}] does not define a schema (defineSchema).");
        }
        $blueprint = new Blueprint($modelClass::tableName());
        $modelClass::defineSchema($blueprint);
        return (new Schema\Compiler())->compileCreate($blueprint, $driver);
    }

    protected static function buildBlueprint(string $table, Blueprint|callable $definition): Blueprint
    {
        if ($definition instanceof Blueprint) {
            return $definition;
        }
        $blueprint = new Blueprint($table);
        $definition($blueprint);
        return $blueprint;
    }

    protected static function resolvePdo(?\PDO $pdo): \PDO
    {
        if ($pdo !== null) {
            return $pdo;
        }

        $app = Application::$app ?? null;
        $db = $app?->db;
        if ($db && isset($db->pdo) && $db->pdo instanceof \PDO) {
            return $db->pdo;
        }

        throw new RuntimeException('No database PDO connection available for Schema operations.');
    }

    protected static function currentDriver(): string
    {
        try {
            $pdo = self::resolvePdo(null);
            return (string) $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        } catch (\Throwable) {
            return 'mysql';
        }
    }
}
