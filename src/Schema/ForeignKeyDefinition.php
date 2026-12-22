<?php

namespace Ace\Schema;

/**
 * Table-level foreign key definition:
 *
 *   $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
 */
class ForeignKeyDefinition
{
    public string $column;
    public string $referencesColumn = 'id';
    public string $onTable = '';
    public ?string $onDelete = null;
    public ?string $onUpdate = null;
    public ?string $name = null;

    public function __construct(string $column, ?string $name = null)
    {
        $this->column = $column;
        $this->name = $name;
    }

    public function references(string $column): static
    {
        $this->referencesColumn = $column;
        return $this;
    }

    public function on(string $table): static
    {
        $this->onTable = $table;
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
        return $this->onDelete('SET NULL');
    }

    public function name(string $name): static
    {
        $this->name = $name;
        return $this;
    }
}
