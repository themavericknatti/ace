<?php

namespace Ace\Schema;

/**
 * SchemaDiff — Result of comparing a Blueprint against the live database.
 */
class SchemaDiff
{
    public bool $tableMissing = false;

    /** @var array<string, array> columns expected but missing */
    public array $missingColumns = [];

    /** @var array<string, array> columns present in DB but not in blueprint */
    public array $extraColumns = [];

    /** @var array<string, array{expected: array, actual: array, issues: string[]}> */
    public array $mismatchedColumns = [];

    /** @var array<int, array> indexes expected but missing */
    public array $missingIndexes = [];

    /** @var array<int, array> indexes present in DB but not in blueprint */
    public array $extraIndexes = [];

    /** @var array<int, array> foreign keys expected but missing */
    public array $missingForeignKeys = [];

    public function __construct(public string $table)
    {
    }

    public function isEmpty(): bool
    {
        return !$this->tableMissing
            && empty($this->missingColumns)
            && empty($this->extraColumns)
            && empty($this->mismatchedColumns)
            && empty($this->missingIndexes)
            && empty($this->extraIndexes)
            && empty($this->missingForeignKeys);
    }

    /**
     * Whether safe sync can partially repair this diff (missing table/columns/indexes).
     */
    public function isRepairable(): bool
    {
        return $this->tableMissing || !empty($this->missingColumns) || !empty($this->missingIndexes);
    }

    /**
     * Unresolved differences that sync without force cannot repair.
     */
    public function unresolvedIssues(): array
    {
        $issues = [];
        if (!empty($this->extraColumns)) {
            $issues['extra_columns'] = array_keys($this->extraColumns);
        }
        if (!empty($this->mismatchedColumns)) {
            $issues['mismatched_columns'] = $this->mismatchedColumns;
        }
        if (!empty($this->extraIndexes)) {
            $issues['extra_indexes'] = $this->extraIndexes;
        }
        if (!empty($this->missingForeignKeys)) {
            $issues['missing_foreign_keys'] = $this->missingForeignKeys;
        }
        return $issues;
    }

    public function toArray(): array
    {
        return [
            'table' => $this->table,
            'table_missing' => $this->tableMissing,
            'missing_columns' => $this->missingColumns,
            'extra_columns' => $this->extraColumns,
            'mismatched_columns' => $this->mismatchedColumns,
            'missing_indexes' => $this->missingIndexes,
            'extra_indexes' => $this->extraIndexes,
            'missing_foreign_keys' => $this->missingForeignKeys,
            'matches' => $this->isEmpty(),
        ];
    }

    /**
     * Human-readable one-line summary per issue.
     *
     * @return string[]
     */
    public function summary(): array
    {
        if ($this->isEmpty()) {
            return ["Table [{$this->table}] matches schema."];
        }

        $lines = [];
        if ($this->tableMissing) {
            $lines[] = "Table [{$this->table}] is missing.";
            return $lines;
        }
        foreach ($this->missingColumns as $name => $def) {
            $lines[] = "Missing column: {$name} ({$def['type']})";
        }
        foreach ($this->extraColumns as $name => $def) {
            $lines[] = "Extra column in database (not in schema): {$name}";
        }
        foreach ($this->mismatchedColumns as $name => $mismatch) {
            $issues = implode(', ', $mismatch['issues'] ?? []);
            $lines[] = "Column mismatch: {$name} ({$issues})";
        }
        foreach ($this->missingIndexes as $index) {
            $lines[] = 'Missing index: ' . implode(', ', $index['columns']) . " ({$index['type']})";
        }
        foreach ($this->extraIndexes as $index) {
            $lines[] = 'Extra index in database: ' . implode(', ', $index['columns']) . " ({$index['type']})";
        }
        foreach ($this->missingForeignKeys as $fk) {
            $lines[] = "Missing foreign key: {$fk['column']} -> {$fk['on']}({$fk['references']})";
        }

        return $lines;
    }
}
