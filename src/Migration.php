<?php

namespace Ace;

abstract class Migration
{
    protected \PDO $pdo;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    abstract public function up(): void;
    abstract public function down(): void;

    /**
     * Schema manager bound to this migration's PDO connection.
     */
    protected function schema(): \Ace\Schema\SchemaManager
    {
        return new \Ace\Schema\SchemaManager($this->pdo);
    }

    /**
     * Create a table using the cross-platform Schema Blueprint:
     *
     *   $this->createTable('posts', function (\Ace\Schema\Blueprint $table) {
     *       $table->id();
     *       $table->string('title');
     *       $table->timestamps();
     *   });
     *
     * @return string[]
     */
    protected function createTable(string $table, callable $definition, bool $ifNotExists = false): array
    {
        return $this->schema()->create($table, $definition, $ifNotExists);
    }

    /**
     * Drop a table if it exists.
     */
    protected function dropTable(string $table): void
    {
        $this->schema()->dropIfExists($table);
    }

    /**
     * Safely sync a table's schema (adds missing columns/indexes).
     */
    protected function syncTable(string $table, callable $definition, bool $dropExtra = false): array
    {
        return $this->schema()->sync($table, $definition, $dropExtra);
    }
}

