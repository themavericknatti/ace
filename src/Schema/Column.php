<?php

namespace Ace\Schema;

/**
 * Column definition inside a Schema Blueprint.
 *
 * Fluent modifiers: nullable(), default(), defaultRaw(), useCurrent(),
 * unique(), index(), primary(), autoIncrement(), unsigned(), references(),
 * constrained(), onDelete(), onUpdate().
 */
class Column
{
    public bool $nullable = false;
    public mixed $default = null;
    public bool $hasDefault = false;
    public bool $rawDefault = false;
    public bool $autoIncrement = false;
    public bool $unsigned = false;
    public bool $primary = false;
    public bool $unique = false;
    public bool $index = false;
    public ?string $uniqueName = null;
    public ?string $indexName = null;
    public ?string $comment = null;

    public string $referencesColumn = '';
    public string $referencesTable = '';
    public ?string $onDelete = null;
    public ?string $onUpdate = null;
    public ?string $foreignName = null;

    public function __construct(
        public string $name,
        public string $type,
        public ?int $length = null,
        public ?int $precision = null,
        public ?int $scale = null,
        public array $enumValues = []
    ) {
    }

    public function nullable(bool $value = true): static
    {
        $this->nullable = $value;
        return $this;
    }

    public function default(mixed $value): static
    {
        $this->default = $value;
        $this->hasDefault = true;
        $this->rawDefault = false;
        return $this;
    }

    public function defaultRaw(string $expression): static
    {
        $this->default = $expression;
        $this->hasDefault = true;
        $this->rawDefault = true;
        return $this;
    }

    public function useCurrent(): static
    {
        return $this->defaultRaw('CURRENT_TIMESTAMP');
    }

    public function unique(?string $name = null): static
    {
        $this->unique = true;
        $this->uniqueName = $name;
        return $this;
    }

    public function index(?string $name = null): static
    {
        $this->index = true;
        $this->indexName = $name;
        return $this;
    }

    public function primary(): static
    {
        $this->primary = true;
        return $this;
    }

    public function autoIncrement(): static
    {
        $this->autoIncrement = true;
        return $this;
    }

    public function unsigned(): static
    {
        $this->unsigned = true;
        return $this;
    }

    public function comment(string $comment): static
    {
        $this->comment = $comment;
        return $this;
    }

    public function references(string $column): static
    {
        $this->referencesColumn = $column;
        return $this;
    }

    public function on(string $table): static
    {
        $this->referencesTable = $table;
        return $this;
    }

    /**
     * Reference column on another table.
     *
     *   $table->foreignId('user_id')->constrained();          // users(id)
     *   $table->foreignId('user_id')->constrained('users');
     *   $table->foreignId('user_id')->constrained('users', 'id');
     */
    public function constrained(?string $table = null, string $column = 'id'): static
    {
        $this->referencesColumn = $column;
        if ($table !== null) {
            $this->referencesTable = $table;
        } elseif ($this->referencesTable === '') {
            $this->referencesTable = $this->guessReferencedTable();
        }
        return $this;
    }

    public function onDelete(string $action): static
    {
        $this->onDelete = strtoupper(trim($action));
        return $this;
    }

    public function onUpdate(string $action): static
    {
        $this->onUpdate = strtoupper(trim($action));
        return $this;
    }

    public function cascadeOnDelete(): static
    {
        return $this->onDelete('CASCADE');
    }

    public function nullOnDelete(): static
    {
        $this->nullable(true);
        return $this->onDelete('SET NULL');
    }

    public function hasForeignKey(): bool
    {
        return $this->referencesColumn !== '' && $this->referencesTable !== '';
    }

    /**
     * Canonical comparable type kind used by schema diffing.
     */
    public function kind(): string
    {
        $type = strtolower($this->type);
        return match ($type) {
            'string', 'char' => 'string',
            'text', 'mediumtext', 'longtext' => 'text',
            'integer', 'biginteger', 'smallinteger', 'tinyinteger' => 'integer',
            'decimal' => 'decimal',
            'float', 'double' => 'float',
            'boolean' => 'boolean',
            'json', 'jsonb' => 'json',
            'uuid' => 'uuid',
            'enum' => 'enum',
            'date' => 'date',
            'datetime', 'timestamp' => 'datetime',
            'time' => 'time',
            'binary' => 'binary',
            default => $type,
        };
    }

    /**
     * Canonical schema representation for diffing.
     */
    public function toDefinition(): array
    {
        return [
            'name' => $this->name,
            'type' => $this->kind(),
            'length' => $this->length,
            'precision' => $this->precision,
            'scale' => $this->scale,
            'enum' => $this->enumValues,
            'nullable' => $this->nullable && !$this->primary && !$this->autoIncrement,
            'default' => $this->hasDefault ? $this->default : null,
            'has_default' => $this->hasDefault,
            'raw_default' => $this->rawDefault,
            'primary' => $this->primary,
            'auto_increment' => $this->autoIncrement,
        ];
    }

    protected function guessReferencedTable(): string
    {
        $name = $this->name;
        if (str_ends_with($name, '_id')) {
            $base = substr($name, 0, -3);
        } else {
            $base = $name;
        }
        if ($base === '') {
            return $this->name;
        }
        if (str_ends_with($base, 'y') && strlen($base) > 1) {
            return substr($base, 0, -1) . 'ies';
        }
        if (str_ends_with($base, 's')) {
            return $base;
        }
        return $base . 's';
    }
}
