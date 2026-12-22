<?php

namespace Ace\Schema;

use InvalidArgumentException;

/**
 * Compiler — Translates a Schema Blueprint into cross-platform SQL
 * for MySQL/MariaDB, SQLite and PostgreSQL.
 */
class Compiler
{
    public function normalizeDriver(?string $driver): string
    {
        $driver = strtolower(trim((string) $driver));
        return match ($driver) {
            'postgres', 'postgresql', 'pgsql' => 'pgsql',
            'sqlite', 'sqlite3' => 'sqlite',
            default => 'mysql',
        };
    }

    /**
     * Compile a full CREATE TABLE (plus index statements) for a Blueprint.
     *
     * @return string[]
     */
    public function compileCreate(Blueprint $b, string $driver): array
    {
        $driver = $this->normalizeDriver($driver);
        $q = fn(string $id): string => $this->quote($id, $driver);

        $defs = [];
        $hasSqliteAutoIncrementPrimary = false;

        foreach ($b->columns as $column) {
            if ($driver === 'sqlite' && $column->autoIncrement && $column->primary) {
                $hasSqliteAutoIncrementPrimary = true;
            }
            $defs[] = $this->compileColumn($column, $driver);
        }

        // Primary key constraint (skipped when SQLite has inline INTEGER PRIMARY KEY AUTOINCREMENT).
        $primaryColumns = $b->primaryKeyColumns();
        if (!empty($primaryColumns) && !$hasSqliteAutoIncrementPrimary) {
            $defs[] = 'PRIMARY KEY (' . implode(', ', array_map($q, $primaryColumns)) . ')';
        }

        // Foreign keys inline in CREATE TABLE (supported by all three drivers).
        foreach ($b->normalizedForeignKeys() as $foreign) {
            $defs[] = $this->compileForeignKeyConstraint($foreign, $driver);
        }

        $ifNotExists = $b->ifNotExists ? 'IF NOT EXISTS ' : '';
        $sql = "CREATE TABLE {$ifNotExists}{$q($b->table)} (\n    " . implode(",\n    ", $defs) . "\n)";

        if ($driver === 'mysql') {
            $engine = preg_replace('/[^A-Za-z0-9_]/', '', $b->engine) ?: 'InnoDB';
            $charset = preg_replace('/[^A-Za-z0-9_]/', '', $b->charset) ?: 'utf8mb4';
            $sql .= " ENGINE={$engine} DEFAULT CHARSET={$charset}";
        }

        $statements = [$sql];

        foreach ($b->normalizedIndexes() as $index) {
            $statements[] = $this->compileAddIndex($b, $index, $driver);
        }

        return $statements;
    }

    /**
     * Compile a single column definition (without PRIMARY KEY table constraint).
     */
    public function compileColumn(Column $column, string $driver): string
    {
        $driver = $this->normalizeDriver($driver);
        $q = fn(string $id): string => $this->quote($id, $driver);
        $name = $q($column->name);

        if ($driver === 'sqlite' && $column->autoIncrement && $column->primary) {
            return "{$name} INTEGER PRIMARY KEY AUTOINCREMENT";
        }

        $type = $this->columnTypeSql($column, $driver);
        $sql = "{$name} {$type}";

        $notNull = !$column->nullable || $column->primary || $column->autoIncrement;
        if ($notNull && !($driver === 'sqlite' && $column->autoIncrement)) {
            $sql .= ' NOT NULL';
        }

        if ($column->autoIncrement && $driver === 'mysql') {
            $sql .= ' AUTO_INCREMENT';
        }

        if ($column->hasDefault && !$column->autoIncrement) {
            $sql .= ' DEFAULT ' . $this->compileDefault($column, $driver);
        }

        if ($column->type === 'enum' && in_array($driver, ['sqlite', 'pgsql'], true)) {
            $values = array_map(fn(string $v): string => $this->quoteLiteral($v), $column->enumValues);
            $sql .= " CHECK ({$name} IN (" . implode(', ', $values) . '))';
        }

        if ($driver === 'mysql' && $column->comment !== null && $column->comment !== '') {
            $sql .= ' COMMENT ' . $this->quoteLiteral($column->comment);
        }

        return $sql;
    }

    /**
     * Compile ALTER TABLE ... ADD COLUMN.
     */
    public function compileAddColumn(Blueprint $b, Column $column, string $driver): string
    {
        $driver = $this->normalizeDriver($driver);

        if ($driver === 'sqlite' && ($column->autoIncrement || $column->primary)) {
            throw new InvalidArgumentException(
                "SQLite cannot add primary/auto-increment column [{$column->name}] to existing table [{$b->table}] via sync."
            );
        }

        if ($driver === 'sqlite' && !$column->nullable && !$column->hasDefault && !$column->autoIncrement) {
            throw new InvalidArgumentException(
                "SQLite cannot add NOT NULL column [{$column->name}] without a default value to existing table [{$b->table}]. Give it a default or make it nullable."
            );
        }

        return 'ALTER TABLE ' . $this->quote($b->table, $driver)
            . ' ADD COLUMN ' . $this->compileColumn($column, $driver);
    }

    /**
     * Compile CREATE [UNIQUE] INDEX for an index definition.
     */
    public function compileAddIndex(Blueprint $b, array $index, string $driver): string
    {
        $driver = $this->normalizeDriver($driver);
        $unique = ($index['type'] ?? 'index') === 'unique' ? 'UNIQUE ' : '';
        $name = $this->quote($index['name'] ?? ($b->table . '_' . implode('_', $index['columns']) . '_index'), $driver);
        $table = $this->quote($b->table, $driver);
        $columns = implode(', ', array_map(fn(string $c): string => $this->quote($c, $driver), $index['columns']));

        return "CREATE {$unique}INDEX {$name} ON {$table} ({$columns})";
    }

    /**
     * Compile ALTER TABLE ... ADD CONSTRAINT ... FOREIGN KEY (null for unsupported drivers).
     */
    public function compileAddForeignKey(Blueprint $b, array $foreign, string $driver): ?string
    {
        $driver = $this->normalizeDriver($driver);
        if ($driver === 'sqlite') {
            return null;
        }

        return 'ALTER TABLE ' . $this->quote($b->table, $driver)
            . ' ADD ' . $this->compileForeignKeyConstraint($foreign, $driver);
    }

    public function compileDropColumn(string $table, string $column, string $driver): string
    {
        $driver = $this->normalizeDriver($driver);
        return 'ALTER TABLE ' . $this->quote($table, $driver)
            . ' DROP COLUMN ' . $this->quote($column, $driver);
    }

    public function compileDropTable(string $table, string $driver, bool $ifExists = true): string
    {
        $driver = $this->normalizeDriver($driver);
        return 'DROP TABLE ' . ($ifExists ? 'IF EXISTS ' : '') . $this->quote($table, $driver);
    }

    public function quote(string $identifier, string $driver): string
    {
        $driver = $this->normalizeDriver($driver);
        if ($driver === 'mysql') {
            return '`' . str_replace('`', '``', $identifier) . '`';
        }
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    // =========================================================================
    // Type Mapping
    // =========================================================================

    protected function columnTypeSql(Column $column, string $driver): string
    {
        $length = $column->length ?? 255;
        $precision = $column->precision ?? 10;
        $scale = $column->scale ?? 2;

        switch ($column->type) {
            case 'string':
                return "VARCHAR({$length})";

            case 'char':
                return "CHAR({$length})";

            case 'text':
                return 'TEXT';

            case 'mediumText':
                return $driver === 'mysql' ? 'MEDIUMTEXT' : 'TEXT';

            case 'longText':
                return $driver === 'mysql' ? 'LONGTEXT' : 'TEXT';

            case 'integer':
                return match ($driver) {
                    'pgsql' => $column->autoIncrement ? 'SERIAL' : 'INTEGER',
                    'sqlite' => 'INTEGER',
                    default => 'INT' . ($column->unsigned ? ' UNSIGNED' : ''),
                };

            case 'bigInteger':
                return match ($driver) {
                    'pgsql' => $column->autoIncrement ? 'BIGSERIAL' : 'BIGINT',
                    'sqlite' => 'INTEGER',
                    default => 'BIGINT' . ($column->unsigned ? ' UNSIGNED' : ''),
                };

            case 'smallInteger':
                return match ($driver) {
                    'pgsql' => $column->autoIncrement ? 'SMALLSERIAL' : 'SMALLINT',
                    'sqlite' => 'INTEGER',
                    default => 'SMALLINT' . ($column->unsigned ? ' UNSIGNED' : ''),
                };

            case 'tinyInteger':
                return match ($driver) {
                    'pgsql' => 'SMALLINT',
                    'sqlite' => 'INTEGER',
                    default => 'TINYINT' . ($column->unsigned ? ' UNSIGNED' : ''),
                };

            case 'decimal':
                return "DECIMAL({$precision},{$scale})";

            case 'float':
                return match ($driver) {
                    'pgsql' => 'REAL',
                    'sqlite' => 'REAL',
                    default => 'FLOAT',
                };

            case 'double':
                return match ($driver) {
                    'pgsql' => 'DOUBLE PRECISION',
                    'sqlite' => 'REAL',
                    default => 'DOUBLE',
                };

            case 'boolean':
                return match ($driver) {
                    'pgsql' => 'BOOLEAN',
                    'sqlite' => 'INTEGER',
                    default => 'TINYINT(1)',
                };

            case 'json':
            case 'jsonb':
                return match ($driver) {
                    'pgsql' => 'JSONB',
                    'sqlite' => 'TEXT',
                    default => 'JSON',
                };

            case 'uuid':
                return $driver === 'pgsql' ? 'UUID' : 'CHAR(36)';

            case 'date':
                return 'DATE';

            case 'dateTime':
                return match ($driver) {
                    'pgsql' => 'TIMESTAMP',
                    'sqlite' => 'DATETIME',
                    default => 'DATETIME',
                };

            case 'timestamp':
                return match ($driver) {
                    'pgsql' => 'TIMESTAMP',
                    'sqlite' => 'DATETIME',
                    default => 'TIMESTAMP',
                };

            case 'time':
                return 'TIME';

            case 'binary':
                return $driver === 'pgsql' ? 'BYTEA' : 'BLOB';

            case 'enum':
                if ($driver === 'mysql') {
                    $values = array_map(fn(string $v): string => $this->quoteLiteral($v), $column->enumValues);
                    return 'ENUM(' . implode(', ', $values) . ')';
                }
                return 'VARCHAR(255)';

            default:
                return 'TEXT';
        }
    }

    protected function compileDefault(Column $column, string $driver): string
    {
        if ($column->rawDefault) {
            return (string) $column->default;
        }

        $value = $column->default;
        if ($value === null) {
            return 'NULL';
        }

        if (is_bool($value)) {
            if ($driver === 'pgsql') {
                return $value ? 'TRUE' : 'FALSE';
            }
            return $value ? '1' : '0';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if ($value instanceof \DateTimeInterface) {
            $value = $value->format('Y-m-d H:i:s');
        }

        return $this->quoteLiteral((string) $value);
    }

    protected function compileForeignKeyConstraint(array $foreign, string $driver): string
    {
        $q = fn(string $id): string => $this->quote($id, $driver);
        $sql = 'CONSTRAINT ' . $q($foreign['name'])
            . ' FOREIGN KEY (' . $q($foreign['column']) . ')'
            . ' REFERENCES ' . $q($foreign['on']) . ' (' . $q($foreign['references']) . ')';

        if (!empty($foreign['onDelete'])) {
            $sql .= ' ON DELETE ' . $this->normalizeAction($foreign['onDelete']);
        }
        if (!empty($foreign['onUpdate'])) {
            $sql .= ' ON UPDATE ' . $this->normalizeAction($foreign['onUpdate']);
        }

        return $sql;
    }

    protected function normalizeAction(string $action): string
    {
        $action = strtoupper(trim($action));
        return in_array($action, ['CASCADE', 'RESTRICT', 'NO ACTION', 'SET NULL', 'SET DEFAULT'], true)
            ? $action
            : 'RESTRICT';
    }

    protected function quoteLiteral(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }
}
