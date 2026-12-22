<?php

namespace Ace\Schema;

/**
 * Blueprint — Fluent table schema definition.
 *
 * Used inside Schema::create() / Schema::table() and Model::defineSchema().
 */
class Blueprint
{
    /** @var Column[] */
    public array $columns = [];

    /** @var ForeignKeyDefinition[] */
    public array $foreignKeys = [];

    /** @var array<int, array{type: string, columns: string[], name: ?string}> */
    protected array $indexes = [];

    public bool $ifNotExists = false;
    public string $engine = 'InnoDB';
    public string $charset = 'utf8mb4';

    public function __construct(public string $table)
    {
    }

    // =========================================================================
    // Column Types
    // =========================================================================

    public function id(string $name = 'id'): Column
    {
        return $this->bigIncrements($name);
    }

    public function bigIncrements(string $name = 'id'): Column
    {
        $column = new Column($name, 'bigInteger');
        $column->autoIncrement()->primary()->unsigned();
        return $this->addColumn($column);
    }

    public function increments(string $name = 'id'): Column
    {
        $column = new Column($name, 'integer');
        $column->autoIncrement()->primary()->unsigned();
        return $this->addColumn($column);
    }

    public function string(string $name, int $length = 255): Column
    {
        return $this->addColumn(new Column($name, 'string', length: $length));
    }

    public function char(string $name, int $length = 255): Column
    {
        return $this->addColumn(new Column($name, 'char', length: $length));
    }

    public function text(string $name): Column
    {
        return $this->addColumn(new Column($name, 'text'));
    }

    public function mediumText(string $name): Column
    {
        return $this->addColumn(new Column($name, 'mediumText'));
    }

    public function longText(string $name): Column
    {
        return $this->addColumn(new Column($name, 'longText'));
    }

    public function integer(string $name): Column
    {
        return $this->addColumn(new Column($name, 'integer'));
    }

    public function bigInteger(string $name): Column
    {
        return $this->addColumn(new Column($name, 'bigInteger'));
    }

    public function smallInteger(string $name): Column
    {
        return $this->addColumn(new Column($name, 'smallInteger'));
    }

    public function tinyInteger(string $name): Column
    {
        return $this->addColumn(new Column($name, 'tinyInteger'));
    }

    public function float(string $name, int $precision = 8, int $scale = 2): Column
    {
        return $this->addColumn(new Column($name, 'float', precision: $precision, scale: $scale));
    }

    public function double(string $name, int $precision = 16, int $scale = 2): Column
    {
        return $this->addColumn(new Column($name, 'double', precision: $precision, scale: $scale));
    }

    public function decimal(string $name, int $precision = 10, int $scale = 2): Column
    {
        return $this->addColumn(new Column($name, 'decimal', precision: $precision, scale: $scale));
    }

    public function boolean(string $name): Column
    {
        return $this->addColumn(new Column($name, 'boolean'));
    }

    public function json(string $name): Column
    {
        return $this->addColumn(new Column($name, 'json'));
    }

    public function jsonb(string $name): Column
    {
        return $this->addColumn(new Column($name, 'jsonb'));
    }

    public function uuid(string $name = 'uuid'): Column
    {
        return $this->addColumn(new Column($name, 'uuid', length: 36));
    }

    public function date(string $name): Column
    {
        return $this->addColumn(new Column($name, 'date'));
    }

    public function dateTime(string $name): Column
    {
        return $this->addColumn(new Column($name, 'dateTime'));
    }

    public function timestamp(string $name): Column
    {
        return $this->addColumn(new Column($name, 'timestamp'));
    }

    public function time(string $name): Column
    {
        return $this->addColumn(new Column($name, 'time'));
    }

    public function binary(string $name): Column
    {
        return $this->addColumn(new Column($name, 'binary'));
    }

    public function enum(string $name, array $values): Column
    {
        return $this->addColumn(new Column($name, 'enum', enumValues: array_values(array_map('strval', $values))));
    }

    public function foreignId(string $name): Column
    {
        $column = new Column($name, 'bigInteger');
        $column->unsigned();
        return $this->addColumn($column);
    }

    /**
     * Adds nullable created_at and updated_at timestamp columns.
     */
    public function timestamps(bool $nullable = true): void
    {
        $this->timestamp('created_at')->nullable($nullable);
        $this->timestamp('updated_at')->nullable($nullable);
    }

    public function softDeletes(string $name = 'deleted_at'): Column
    {
        return $this->timestamp($name)->nullable();
    }

    public function rememberToken(): Column
    {
        return $this->string('remember_token', 100)->nullable();
    }

    // =========================================================================
    // Indexes & Foreign Keys
    // =========================================================================

    public function primary(string|array $columns): self
    {
        $this->indexes[] = [
            'type' => 'primary',
            'columns' => array_values((array) $columns),
            'name' => null,
        ];
        return $this;
    }

    public function unique(string|array $columns, ?string $name = null): self
    {
        $this->indexes[] = [
            'type' => 'unique',
            'columns' => array_values((array) $columns),
            'name' => $name,
        ];
        return $this;
    }

    public function index(string|array $columns, ?string $name = null): self
    {
        $this->indexes[] = [
            'type' => 'index',
            'columns' => array_values((array) $columns),
            'name' => $name,
        ];
        return $this;
    }

    public function foreign(string $column, ?string $name = null): ForeignKeyDefinition
    {
        $foreign = new ForeignKeyDefinition($column, $name);
        $this->foreignKeys[] = $foreign;
        return $foreign;
    }

    // =========================================================================
    // Introspection Helpers
    // =========================================================================

    public function addColumn(Column $column): Column
    {
        $this->columns[] = $column;
        return $column;
    }

    public function getColumn(string $name): ?Column
    {
        foreach ($this->columns as $column) {
            if ($column->name === $name) {
                return $column;
            }
        }
        return null;
    }

    /**
     * @return string[]
     */
    public function columnNames(): array
    {
        return array_map(static fn(Column $c): string => $c->name, $this->columns);
    }

    /**
     * Resolve all primary key columns (inline primary flags + table-level primary indexes).
     *
     * @return string[]
     */
    public function primaryKeyColumns(): array
    {
        $columns = [];
        foreach ($this->columns as $column) {
            if ($column->primary) {
                $columns[] = $column->name;
            }
        }
        foreach ($this->indexes as $index) {
            if ($index['type'] === 'primary') {
                $columns = array_merge($columns, $index['columns']);
            }
        }
        return array_values(array_unique($columns));
    }

    /**
     * All non-primary indexes (unique/index) including column-level flags.
     *
     * @return array<int, array{type: string, columns: string[], name: string}>
     */
    public function normalizedIndexes(): array
    {
        $indexes = [];

        foreach ($this->columns as $column) {
            if ($column->unique) {
                $indexes[] = [
                    'type' => 'unique',
                    'columns' => [$column->name],
                    'name' => $column->uniqueName ?? $this->indexName('unique', [$column->name]),
                ];
            } elseif ($column->index) {
                $indexes[] = [
                    'type' => 'index',
                    'columns' => [$column->name],
                    'name' => $column->indexName ?? $this->indexName('index', [$column->name]),
                ];
            }
        }

        foreach ($this->indexes as $index) {
            if ($index['type'] === 'primary') {
                continue;
            }
            $type = $index['type'] === 'unique' ? 'unique' : 'index';
            $indexes[] = [
                'type' => $type,
                'columns' => $index['columns'],
                'name' => $index['name'] ?? $this->indexName($type, $index['columns']),
            ];
        }

        // De-duplicate by columns + type
        $deduped = [];
        $seen = [];
        foreach ($indexes as $index) {
            $key = $index['type'] . ':' . implode(',', $index['columns']);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $deduped[] = $index;
            }
        }
        return $deduped;
    }

    /**
     * All foreign key definitions (column-level + table-level).
     *
     * @return array<int, array{column: string, references: string, on: string, onDelete: ?string, onUpdate: ?string, name: string}>
     */
    public function normalizedForeignKeys(): array
    {
        $foreignKeys = [];

        foreach ($this->columns as $column) {
            if ($column->hasForeignKey()) {
                $foreignKeys[] = [
                    'column' => $column->name,
                    'references' => $column->referencesColumn,
                    'on' => $column->referencesTable,
                    'onDelete' => $column->onDelete,
                    'onUpdate' => $column->onUpdate,
                    'name' => $column->foreignName ?? $this->indexName('foreign', [$column->name]),
                ];
            }
        }

        foreach ($this->foreignKeys as $foreign) {
            if ($foreign->onTable === '') {
                continue;
            }
            $foreignKeys[] = [
                'column' => $foreign->column,
                'references' => $foreign->referencesColumn,
                'on' => $foreign->onTable,
                'onDelete' => $foreign->onDelete,
                'onUpdate' => $foreign->onUpdate,
                'name' => $foreign->name ?? $this->indexName('foreign', [$foreign->column]),
            ];
        }

        return $foreignKeys;
    }

    /**
     * Normalized expected table definition for schema diffing.
     */
    public function toDefinition(): array
    {
        $columns = [];
        foreach ($this->columns as $column) {
            $columns[$column->name] = $column->toDefinition();
        }

        $indexes = [];
        foreach ($this->normalizedIndexes() as $index) {
            $indexes[] = [
                'type' => $index['type'],
                'columns' => $index['columns'],
                'name' => $index['name'],
            ];
        }

        $foreignKeys = $this->normalizedForeignKeys();

        return [
            'table' => $this->table,
            'columns' => $columns,
            'primary' => $this->primaryKeyColumns(),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    protected function indexName(string $type, array $columns): string
    {
        $suffix = $type === 'unique' ? 'unique' : ($type === 'foreign' ? 'foreign' : 'index');
        return $this->table . '_' . implode('_', $columns) . '_' . $suffix;
    }
}
