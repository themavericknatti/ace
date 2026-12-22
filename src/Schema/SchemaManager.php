<?php

namespace Ace\Schema;

use Ace\Model;
use InvalidArgumentException;
use PDO;

/**
 * SchemaManager — Creates tables, inspects the live database, diffs against
 * Blueprints, and safely syncs missing tables/columns/indexes across drivers.
 */
class SchemaManager
{
    protected string $driver;
    protected Compiler $compiler;

    public function __construct(protected PDO $pdo, ?string $driver = null)
    {
        $this->compiler = new Compiler();
        if ($driver === null) {
            try {
                $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            } catch (\Throwable) {
                $driver = 'mysql';
            }
        }
        $this->driver = $this->compiler->normalizeDriver($driver);
    }

    public function getDriver(): string
    {
        return $this->driver;
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    // =========================================================================
    // Creation
    // =========================================================================

    /**
     * Execute CREATE TABLE + indexes for a Blueprint or callback definition.
     *
     * @return string[] Executed SQL statements
     */
    public function create(string $table, Blueprint|callable $definition, bool $ifNotExists = false): array
    {
        $blueprint = $this->buildBlueprint($table, $definition);
        if ($ifNotExists) {
            $blueprint->ifNotExists = true;
        }
        return $this->createBlueprint($blueprint);
    }

    /**
     * @return string[]
     */
    public function createBlueprint(Blueprint $blueprint): array
    {
        $statements = $this->compiler->compileCreate($blueprint, $this->driver);
        foreach ($statements as $sql) {
            $this->pdo->exec($sql);
        }
        return $statements;
    }

    public function drop(string $table, bool $ifExists = true): void
    {
        $this->pdo->exec($this->compiler->compileDropTable($table, $this->driver, $ifExists));
    }

    public function dropIfExists(string $table): void
    {
        $this->drop($table, true);
    }

    /**
     * Compile (without executing) the SQL for a definition.
     *
     * @return string[]
     */
    public function toSql(string $table, Blueprint|callable $definition, ?string $driver = null): array
    {
        $blueprint = $this->buildBlueprint($table, $definition);
        return $this->compiler->compileCreate($blueprint, $driver ?? $this->driver);
    }

    public function buildBlueprint(string $table, Blueprint|callable $definition): Blueprint
    {
        if ($definition instanceof Blueprint) {
            return $definition;
        }

        $blueprint = new Blueprint($table);
        $definition($blueprint);
        return $blueprint;
    }

    // =========================================================================
    // Inspection
    // =========================================================================

    public function hasTable(string $table): bool
    {
        try {
            if ($this->driver === 'sqlite') {
                $stmt = $this->pdo->prepare("SELECT name FROM sqlite_master WHERE type IN ('table','view') AND name = :table");
                $stmt->execute(['table' => $table]);
                return $stmt->fetchColumn() !== false;
            }
            if ($this->driver === 'pgsql') {
                $stmt = $this->pdo->prepare(
                    'SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = :table'
                );
                $stmt->execute(['table' => $table]);
                return $stmt->fetchColumn() !== false;
            }
            $stmt = $this->pdo->prepare(
                'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table'
            );
            $stmt->execute(['table' => $table]);
            return $stmt->fetchColumn() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return string[]
     */
    public function getColumnListing(string $table): array
    {
        $described = $this->describeTable($table);
        return $described ? array_keys($described['columns']) : [];
    }

    /**
     * Normalized live database table description.
     *
     * @return array{name: string, columns: array<string, array>, indexes: array<int, array>, foreign_keys: array<int, array>}|null
     */
    public function describeTable(string $table): ?array
    {
        if (!$this->hasTable($table)) {
            return null;
        }

        return [
            'name' => $table,
            'columns' => $this->describeColumns($table),
            'indexes' => $this->describeIndexes($table),
            'foreign_keys' => $this->describeForeignKeys($table),
        ];
    }

    // =========================================================================
    // Diff & Check
    // =========================================================================

    /**
     * Compare a live table against a Blueprint/callback definition.
     */
    public function check(string $table, Blueprint|callable $definition): SchemaDiff
    {
        return $this->checkBlueprint($this->buildBlueprint($table, $definition));
    }

    public function checkBlueprint(Blueprint $blueprint): SchemaDiff
    {
        $diff = new SchemaDiff($blueprint->table);
        $actual = $this->describeTable($blueprint->table);

        if ($actual === null) {
            $diff->tableMissing = true;
            return $diff;
        }

        $expected = $blueprint->toDefinition();
        $expectedPrimary = $expected['primary'];

        // Columns
        foreach ($expected['columns'] as $name => $expectedColumn) {
            if (!isset($actual['columns'][$name])) {
                $diff->missingColumns[$name] = $expectedColumn;
                continue;
            }

            $actualColumn = $actual['columns'][$name];
            $issues = $this->compareColumn($expectedColumn, $actualColumn, $name, $expectedPrimary);

            if (!empty($issues)) {
                $diff->mismatchedColumns[$name] = [
                    'expected' => $expectedColumn,
                    'actual' => $actualColumn,
                    'issues' => $issues,
                ];
            }
        }

        foreach ($actual['columns'] as $name => $actualColumn) {
            if (!isset($expected['columns'][$name])) {
                $diff->extraColumns[$name] = $actualColumn;
            }
        }

        // Indexes (non-primary; primary is compared per-column above)
        $actualSignatures = [];
        foreach ($actual['indexes'] as $index) {
            if (($index['type'] ?? '') === 'primary') {
                continue;
            }
            $sig = $this->indexSignature($index['type'] ?? 'index', $index['columns'] ?? []);
            $actualSignatures[$sig] = $index;
        }

        $expectedSignatures = [];
        foreach ($expected['indexes'] as $index) {
            $sig = $this->indexSignature($index['type'], $index['columns']);
            $expectedSignatures[$sig] = $index;
            if (!isset($actualSignatures[$sig])) {
                $diff->missingIndexes[] = $index;
            }
        }

        foreach ($actualSignatures as $sig => $index) {
            if (isset($expectedSignatures[$sig])) {
                continue;
            }
            // MySQL auto-creates backing indexes for foreign keys; ignore those.
            if ($this->isImplicitForeignKeyIndex($index, $expected['foreign_keys'])) {
                continue;
            }
            $diff->extraIndexes[] = $index;
        }

        // Foreign keys (missing only)
        $actualFkSignatures = [];
        foreach ($actual['foreign_keys'] as $fk) {
            $actualFkSignatures[$this->fkSignature($fk)] = true;
        }
        foreach ($expected['foreign_keys'] as $fk) {
            if (!isset($actualFkSignatures[$this->fkSignature($fk)])) {
                $diff->missingForeignKeys[] = $fk;
            }
        }

        return $diff;
    }

    /**
     * @return array<string, array>
     */
    protected function compareColumn(array $expected, array $actual, string $name, array $expectedPrimary): array
    {
        $issues = [];

        $actualKind = $actual['type'] ?? 'unknown';
        $expectedKind = $expected['type'] ?? 'unknown';

        if (!$this->typesCompatible($expected, $actualKind)) {
            $issues[] = "type (expected {$expectedKind}, got {$actualKind})";
        }

        // String length
        if ($expectedKind === 'string' && $expected['length'] !== null
            && isset($actual['length']) && $actual['length'] !== null
            && (int) $actual['length'] !== (int) $expected['length']) {
            $issues[] = "length (expected {$expected['length']}, got {$actual['length']})";
        }

        // Decimal precision/scale
        if ($expectedKind === 'decimal') {
            if ($expected['precision'] !== null && isset($actual['precision']) && $actual['precision'] !== null
                && (int) $actual['precision'] !== (int) $expected['precision']) {
                $issues[] = "precision (expected {$expected['precision']}, got {$actual['precision']})";
            }
            if ($expected['scale'] !== null && isset($actual['scale']) && $actual['scale'] !== null
                && (int) $actual['scale'] !== (int) $expected['scale']) {
                $issues[] = "scale (expected {$expected['scale']}, got {$actual['scale']})";
            }
        }

        // Enum values on MySQL
        if ($expectedKind === 'enum' && $this->driver === 'mysql'
            && !empty($actual['enum']) && $expected['enum'] !== $actual['enum']) {
            $issues[] = 'enum values';
        }

        // Nullability
        $expectedNullable = (bool) ($expected['nullable'] ?? false);
        $actualNullable = (bool) ($actual['nullable'] ?? false);
        if ($expectedNullable !== $actualNullable) {
            $issues[] = 'nullable (expected ' . ($expectedNullable ? 'YES' : 'NO') . ', got ' . ($actualNullable ? 'YES' : 'NO') . ')';
        }

        // Primary key membership
        $isExpectedPrimary = in_array($name, $expectedPrimary, true);
        $isActualPrimary = (bool) ($actual['primary'] ?? false);
        if ($isExpectedPrimary !== $isActualPrimary) {
            $issues[] = 'primary key';
        }

        // Defaults
        $expectedDefault = null;
        if (!empty($expected['has_default'])) {
            $expectedDefault = $this->normalizeDefaultValue($expected['default']);
        }
        $actualDefault = $actual['default'] ?? null;
        if (!empty($actual['auto_increment'])) {
            $actualDefault = null;
        }
        if ($expectedDefault !== $actualDefault) {
            $numericEquivalent = in_array($expectedKind, ['decimal', 'float', 'integer'], true)
                && is_numeric($expectedDefault)
                && is_numeric($actualDefault)
                && (float) $expectedDefault === (float) $actualDefault;
            if (!$numericEquivalent) {
                $issues[] = 'default (expected ' . var_export($expectedDefault, true) . ', got ' . var_export($actualDefault, true) . ')';
            }
        }

        return $issues;
    }

    protected function typesCompatible(array $expected, string $actualKind): bool
    {
        $expectedKind = $expected['type'] ?? 'unknown';
        if ($expectedKind === $actualKind) {
            return true;
        }

        // Cross-platform semantic equivalences.
        $compatibilities = [
            'boolean' => [
                'mysql' => ['boolean'],
                'sqlite' => ['boolean', 'integer'],
                'pgsql' => ['boolean'],
            ],
            'json' => [
                'sqlite' => ['json', 'text'],
                'mysql' => ['json'],
                'pgsql' => ['json'],
            ],
            'uuid' => [
                'mysql' => ['uuid', 'string'],
                'sqlite' => ['uuid', 'string'],
                'pgsql' => ['uuid'],
            ],
            'enum' => [
                'mysql' => ['enum'],
                'sqlite' => ['enum', 'string'],
                'pgsql' => ['enum', 'string'],
            ],
            'datetime' => [
                'sqlite' => ['datetime', 'string'],
                'mysql' => ['datetime'],
                'pgsql' => ['datetime'],
            ],
            'integer' => [
                'sqlite' => ['integer'],
                'mysql' => ['integer'],
                'pgsql' => ['integer'],
            ],
            'text' => [
                'sqlite' => ['text'],
                'mysql' => ['text'],
                'pgsql' => ['text'],
            ],
        ];

        $allowed = $compatibilities[$expectedKind][$this->driver] ?? [];
        return in_array($actualKind, $allowed, true);
    }

    protected function indexSignature(string $type, array $columns): string
    {
        return $type . ':' . implode(',', $columns);
    }

    protected function fkSignature(array $fk): string
    {
        return ($fk['column'] ?? '') . '->' . ($fk['on'] ?? '') . '.' . ($fk['references'] ?? '');
    }

    protected function isImplicitForeignKeyIndex(array $index, array $expectedForeignKeys): bool
    {
        if (($index['type'] ?? 'index') !== 'index') {
            return false;
        }
        $cols = $index['columns'] ?? [];
        foreach ($expectedForeignKeys as $fk) {
            if ($cols === [$fk['column']]) {
                return true;
            }
        }
        return false;
    }

    // =========================================================================
    // Safe Sync
    // =========================================================================

    /**
     * Sync missing table/columns/indexes. Non-destructive by default.
     *
     * @return array{table: string, created: bool, added_columns: string[], added_indexes: array, dropped_columns: string[], sql: string[], diff: SchemaDiff}
     */
    public function sync(string $table, Blueprint|callable $definition, bool $dropExtra = false): array
    {
        return $this->syncBlueprint($this->buildBlueprint($table, $definition), $dropExtra);
    }

    public function syncBlueprint(Blueprint $blueprint, bool $dropExtra = false): array
    {
        $result = [
            'table' => $blueprint->table,
            'created' => false,
            'added_columns' => [],
            'added_indexes' => [],
            'dropped_columns' => [],
            'sql' => [],
            'diff' => null,
        ];

        if (!$this->hasTable($blueprint->table)) {
            $result['sql'] = $this->createBlueprint($blueprint);
            $result['created'] = true;
            $result['diff'] = $this->checkBlueprint($blueprint);
            return $result;
        }

        $diff = $this->checkBlueprint($blueprint);

        foreach (array_keys($diff->missingColumns) as $columnName) {
            $column = $blueprint->getColumn($columnName);
            if ($column === null) {
                continue;
            }
            $sql = $this->compiler->compileAddColumn($blueprint, $column, $this->driver);
            $this->pdo->exec($sql);
            $result['added_columns'][] = $columnName;
            $result['sql'][] = $sql;
        }

        foreach ($diff->missingIndexes as $index) {
            if (($index['type'] ?? '') === 'primary') {
                continue;
            }
            $sql = $this->compiler->compileAddIndex($blueprint, $index, $this->driver);
            try {
                $this->pdo->exec($sql);
                $result['added_indexes'][] = $index;
                $result['sql'][] = $sql;
            } catch (\PDOException) {
                // Index addition can fail on duplicate data; leave it reported in the diff.
            }
        }

        if (!empty($diff->missingForeignKeys)) {
            foreach ($diff->missingForeignKeys as $foreign) {
                $sql = $this->compiler->compileAddForeignKey($blueprint, $foreign, $this->driver);
                if ($sql !== null) {
                    try {
                        $this->pdo->exec($sql);
                        $result['sql'][] = $sql;
                    } catch (\PDOException) {
                        // Leave unresolved in final diff.
                    }
                }
            }
        }

        if ($dropExtra) {
            foreach (array_keys($diff->extraColumns) as $columnName) {
                $sql = $this->compiler->compileDropColumn($blueprint->table, $columnName, $this->driver);
                try {
                    $this->pdo->exec($sql);
                    $result['dropped_columns'][] = $columnName;
                    $result['sql'][] = $sql;
                } catch (\PDOException) {
                    // Leave extra column in place if driver/constraints prevent dropping.
                }
            }
        }

        $result['diff'] = $this->checkBlueprint($blueprint);
        return $result;
    }

    // =========================================================================
    // Model Integration
    // =========================================================================

    public function blueprintForModel(string $modelClass): ?Blueprint
    {
        if (!class_exists($modelClass) || !is_subclass_of($modelClass, Model::class)) {
            throw new InvalidArgumentException("Class [{$modelClass}] is not an Ace\\Model subclass.");
        }

        if (!method_exists($modelClass, 'defineSchema')) {
            return null;
        }

        $reflection = new \ReflectionMethod($modelClass, 'defineSchema');
        if ($reflection->getDeclaringClass()->getName() === Model::class) {
            return null;
        }

        $blueprint = new Blueprint($modelClass::tableName());
        $modelClass::defineSchema($blueprint);
        return $blueprint;
    }

    public function checkModel(string $modelClass): SchemaDiff
    {
        $blueprint = $this->blueprintForModel($modelClass);
        if ($blueprint === null) {
            throw new InvalidArgumentException("Model [{$modelClass}] does not define a schema (defineSchema).");
        }
        return $this->checkBlueprint($blueprint);
    }

    public function syncModel(string $modelClass, bool $dropExtra = false): array
    {
        $blueprint = $this->blueprintForModel($modelClass);
        if ($blueprint === null) {
            throw new InvalidArgumentException("Model [{$modelClass}] does not define a schema (defineSchema).");
        }
        return $this->syncBlueprint($blueprint, $dropExtra);
    }

    // =========================================================================
    // Driver Introspection
    // =========================================================================

    protected function describeColumns(string $table): array
    {
        return match ($this->driver) {
            'sqlite' => $this->describeColumnsSqlite($table),
            'pgsql' => $this->describeColumnsPgsql($table),
            default => $this->describeColumnsMysql($table),
        };
    }

    protected function describeColumnsMysql(string $table): array
    {
        $safeTable = str_replace('`', '``', $table);
        $stmt = $this->pdo->query("SHOW FULL COLUMNS FROM `{$safeTable}`");
        $columns = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $parsed = $this->parseMysqlType((string) ($row['Type'] ?? ''));
            $hasDefault = $row['Default'] !== null;
            $columns[$row['Field']] = [
                'type' => $parsed['type'],
                'length' => $parsed['length'],
                'precision' => $parsed['precision'],
                'scale' => $parsed['scale'],
                'enum' => $parsed['enum'],
                'nullable' => ($row['Null'] ?? 'YES') === 'YES',
                'default' => $hasDefault ? $this->normalizeDefaultValue($row['Default']) : null,
                'has_default' => $hasDefault,
                'primary' => ($row['Key'] ?? '') === 'PRI',
                'auto_increment' => stripos((string) ($row['Extra'] ?? ''), 'auto_increment') !== false,
            ];
        }
        return $columns;
    }

    protected function describeColumnsSqlite(string $table): array
    {
        $safeTable = str_replace('"', '""', $table);
        $stmt = $this->pdo->query("PRAGMA table_info(\"{$safeTable}\")");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $autoIncrement = false;
        $master = $this->pdo->prepare("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = :table");
        $master->execute(['table' => $table]);
        $createSql = strtoupper((string) $master->fetchColumn());
        if (str_contains($createSql, 'AUTOINCREMENT')) {
            $autoIncrement = true;
        }

        $columns = [];
        foreach ($rows as $row) {
            $parsed = $this->parseGenericType((string) ($row['type'] ?? 'TEXT'));
            $isPrimary = (int) ($row['pk'] ?? 0) > 0;
            $hasDefault = $row['dflt_value'] !== null;
            $columns[$row['name']] = [
                'type' => $parsed['type'],
                'length' => $parsed['length'],
                'precision' => $parsed['precision'],
                'scale' => $parsed['scale'],
                'enum' => $parsed['enum'],
                'nullable' => !$isPrimary && ((int) ($row['notnull'] ?? 0) === 0),
                'default' => $hasDefault ? $this->normalizeDefaultValue($row['dflt_value']) : null,
                'has_default' => $hasDefault,
                'primary' => $isPrimary,
                'auto_increment' => $isPrimary && $autoIncrement && $this->isFirstPrimary($rows, $row['name']),
            ];
        }
        return $columns;
    }

    protected function isFirstPrimary(array $rows, string $name): bool
    {
        foreach ($rows as $row) {
            if ((int) ($row['pk'] ?? 0) === 1 && $row['name'] === $name) {
                return true;
            }
        }
        return false;
    }

    protected function describeColumnsPgsql(string $table): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT column_name, data_type, udt_name, is_nullable, column_default,
                    character_maximum_length, numeric_precision, numeric_scale, is_identity
             FROM information_schema.columns
             WHERE table_schema = current_schema() AND table_name = :table
             ORDER BY ordinal_position"
        );
        $stmt->execute(['table' => $table]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $pkColumns = $this->describePrimaryColumnsPgsql($table);
        $columns = [];

        foreach ($rows as $row) {
            $parsed = $this->parsePgType($row);
            $default = $row['column_default'];
            $isIdentity = strtoupper((string) ($row['is_identity'] ?? 'NO')) === 'YES';
            $autoIncrement = $isIdentity || (is_string($default) && str_starts_with($default, 'nextval('));
            $hasDefault = $default !== null && !$autoIncrement;

            $columns[$row['column_name']] = [
                'type' => $parsed['type'],
                'length' => $parsed['length'],
                'precision' => $parsed['precision'],
                'scale' => $parsed['scale'],
                'enum' => $parsed['enum'],
                'nullable' => ($row['is_nullable'] ?? 'YES') === 'YES',
                'default' => $hasDefault ? $this->normalizeDefaultValue($default) : null,
                'has_default' => $hasDefault,
                'primary' => in_array($row['column_name'], $pkColumns, true),
                'auto_increment' => $autoIncrement,
            ];
        }
        return $columns;
    }

    protected function describePrimaryColumnsPgsql(string $table): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT kcu.column_name
             FROM information_schema.table_constraints tc
             JOIN information_schema.key_column_usage kcu
               ON kcu.constraint_name = tc.constraint_name
              AND kcu.table_schema = tc.table_schema
              AND kcu.table_name = tc.table_name
             WHERE tc.constraint_type = 'PRIMARY KEY'
               AND tc.table_schema = current_schema()
               AND tc.table_name = :table
             ORDER BY kcu.ordinal_position"
        );
        $stmt->execute(['table' => $table]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    protected function describeIndexes(string $table): array
    {
        return match ($this->driver) {
            'sqlite' => $this->describeIndexesSqlite($table),
            'pgsql' => $this->describeIndexesPgsql($table),
            default => $this->describeIndexesMysql($table),
        };
    }

    protected function describeIndexesSqlite(string $table): array
    {
        $safeTable = str_replace('"', '""', $table);
        $list = $this->pdo->query("PRAGMA index_list(\"{$safeTable}\")")->fetchAll(PDO::FETCH_ASSOC);
        $indexes = [];

        foreach ($list as $row) {
            $origin = $row['origin'] ?? 'c';
            if ($origin === 'pk') {
                continue;
            }
            $indexName = (string) $row['name'];
            $safeIndex = str_replace('"', '""', $indexName);
            $cols = $this->pdo->query("PRAGMA index_info(\"{$safeIndex}\")")->fetchAll(PDO::FETCH_ASSOC);
            usort($cols, static fn(array $a, array $b): int => ((int) ($a['seqno'] ?? 0)) <=> ((int) ($b['seqno'] ?? 0)));
            $indexes[] = [
                'name' => $indexName,
                'type' => ((int) ($row['unique'] ?? 0)) === 1 ? 'unique' : 'index',
                'columns' => array_map(static fn(array $c): string => (string) $c['name'], $cols),
            ];
        }
        return $indexes;
    }

    protected function describeIndexesMysql(string $table): array
    {
        $safeTable = str_replace('`', '``', $table);
        $rows = $this->pdo->query("SHOW INDEX FROM `{$safeTable}`")->fetchAll(PDO::FETCH_ASSOC);
        $grouped = [];

        foreach ($rows as $row) {
            $name = (string) $row['Key_name'];
            if ($name === 'PRIMARY') {
                continue;
            }
            if (!isset($grouped[$name])) {
                $grouped[$name] = [
                    'name' => $name,
                    'type' => ((int) $row['Non_unique']) === 0 ? 'unique' : 'index',
                    'columns' => [],
                ];
            }
            $grouped[$name]['columns'][] = ['col' => (string) $row['Column_name'], 'seq' => (int) $row['Seq_in_index']];
        }

        $indexes = [];
        foreach ($grouped as $index) {
            usort($index['columns'], static fn(array $a, array $b): int => $a['seq'] <=> $b['seq']);
            $indexes[] = [
                'name' => $index['name'],
                'type' => $index['type'],
                'columns' => array_map(static fn(array $c): string => $c['col'], $index['columns']),
            ];
        }
        return $indexes;
    }

    protected function describeIndexesPgsql(string $table): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT i.relname AS index_name,
                    ix.indisunique AS is_unique,
                    ix.indisprimary AS is_primary,
                    a.attname AS column_name,
                    a.attnum AS attnum
             FROM pg_class t
             JOIN pg_index ix ON t.oid = ix.indrelid
             JOIN pg_class i ON i.oid = ix.indexrelid
             JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = ANY(ix.indkey)
             JOIN pg_namespace n ON n.oid = t.relnamespace
             WHERE t.relname = :table AND n.nspname = current_schema()
             ORDER BY i.relname, array_position(ix.indkey, a.attnum)"
        );
        $stmt->execute(['table' => $table]);
        $grouped = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (($row['is_primary'] ?? false) === true || ($row['is_primary'] ?? '') === 't' || (int) ($row['is_primary'] ?? 0) === 1) {
                continue;
            }
            $name = (string) $row['index_name'];
            if (!isset($grouped[$name])) {
                $isUnique = ($row['is_unique'] ?? false) === true || ($row['is_unique'] ?? '') === 't' || (int) ($row['is_unique'] ?? 0) === 1;
                $grouped[$name] = [
                    'name' => $name,
                    'type' => $isUnique ? 'unique' : 'index',
                    'columns' => [],
                ];
            }
            $grouped[$name]['columns'][] = (string) $row['column_name'];
        }

        return array_values($grouped);
    }

    protected function describeForeignKeys(string $table): array
    {
        return match ($this->driver) {
            'sqlite' => $this->describeForeignKeysSqlite($table),
            'pgsql' => $this->describeForeignKeysPgsql($table),
            default => $this->describeForeignKeysMysql($table),
        };
    }

    protected function describeForeignKeysSqlite(string $table): array
    {
        $safeTable = str_replace('"', '""', $table);
        $rows = $this->pdo->query("PRAGMA foreign_key_list(\"{$safeTable}\")")->fetchAll(PDO::FETCH_ASSOC);
        $grouped = [];

        foreach ($rows as $row) {
            $id = (string) ($row['id'] ?? 0);
            if (!isset($grouped[$id])) {
                $grouped[$id] = [
                    'column' => (string) $row['from'],
                    'on' => (string) $row['table'],
                    'references' => (string) ($row['to'] ?? 'id'),
                    'onDelete' => isset($row['on_delete']) ? strtoupper((string) $row['on_delete']) : null,
                    'onUpdate' => isset($row['on_update']) ? strtoupper((string) $row['on_update']) : null,
                ];
            }
        }
        return array_values($grouped);
    }

    protected function describeForeignKeysMysql(string $table): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT kcu.CONSTRAINT_NAME, kcu.COLUMN_NAME, kcu.REFERENCED_TABLE_NAME, kcu.REFERENCED_COLUMN_NAME,
                    rc.DELETE_RULE, rc.UPDATE_RULE
             FROM information_schema.KEY_COLUMN_USAGE kcu
             JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
               ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
              AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
             WHERE kcu.TABLE_SCHEMA = DATABASE()
               AND kcu.TABLE_NAME = :table
               AND kcu.REFERENCED_TABLE_NAME IS NOT NULL"
        );
        $stmt->execute(['table' => $table]);
        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $grouped[$row['CONSTRAINT_NAME']] = [
                'column' => (string) $row['COLUMN_NAME'],
                'on' => (string) $row['REFERENCED_TABLE_NAME'],
                'references' => (string) $row['REFERENCED_COLUMN_NAME'],
                'onDelete' => isset($row['DELETE_RULE']) ? strtoupper((string) $row['DELETE_RULE']) : null,
                'onUpdate' => isset($row['UPDATE_RULE']) ? strtoupper((string) $row['UPDATE_RULE']) : null,
            ];
        }
        return array_values($grouped);
    }

    protected function describeForeignKeysPgsql(string $table): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT tc.constraint_name, kcu.column_name, ccu.table_name AS referenced_table, ccu.column_name AS referenced_column
             FROM information_schema.table_constraints tc
             JOIN information_schema.key_column_usage kcu
               ON kcu.constraint_name = tc.constraint_name
              AND kcu.table_schema = tc.table_schema
              AND kcu.table_name = tc.table_name
             JOIN information_schema.constraint_column_usage ccu
               ON ccu.constraint_name = tc.constraint_name
              AND ccu.table_schema = tc.table_schema
             WHERE tc.constraint_type = 'FOREIGN KEY'
               AND tc.table_schema = current_schema()
               AND tc.table_name = :table"
        );
        $stmt->execute(['table' => $table]);
        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $grouped[$row['constraint_name']] = [
                'column' => (string) $row['column_name'],
                'on' => (string) $row['referenced_table'],
                'references' => (string) $row['referenced_column'],
                'onDelete' => null,
                'onUpdate' => null,
            ];
        }
        return array_values($grouped);
    }

    // =========================================================================
    // Type & Default Normalization
    // =========================================================================

    protected function parseMysqlType(string $raw): array
    {
        return $this->parseGenericType($raw);
    }

    protected function parseGenericType(string $raw): array
    {
        $type = strtolower(trim($raw));
        $type = preg_replace('/\s+unsigned\b/i', '', $type) ?? $type;
        $type = trim($type);

        $length = null;
        $precision = null;
        $scale = null;
        $enum = [];

        if (preg_match('/^enum\((.*)\)$/', $type, $m)) {
            preg_match_all("/'((?:[^']|'')*)'/", $m[1], $vals);
            $enum = array_map(static fn(string $v): string => str_replace("''", "'", $v), $vals[1] ?? []);
            return ['type' => 'enum', 'length' => null, 'precision' => null, 'scale' => null, 'enum' => $enum];
        }

        if (preg_match('/^(?:varchar|char)\((\d+)\)/', $type, $m)) {
            return ['type' => 'string', 'length' => (int) $m[1], 'precision' => null, 'scale' => null, 'enum' => []];
        }
        if (preg_match('/^(?:decimal|numeric)\((\d+),(\d+)\)/', $type, $m)) {
            return ['type' => 'decimal', 'length' => null, 'precision' => (int) $m[1], 'scale' => (int) $m[2], 'enum' => []];
        }
        if (preg_match('/^tinyint\(1\)/', $type)) {
            return ['type' => 'boolean', 'length' => null, 'precision' => null, 'scale' => null, 'enum' => []];
        }
        if (preg_match('/^(?:int|integer|bigint|smallint|tinyint|mediumint|serial|bigserial)/', $type)) {
            return ['type' => 'integer', 'length' => null, 'precision' => null, 'scale' => null, 'enum' => []];
        }
        if (preg_match('/^(?:json|jsonb)/', $type)) {
            return ['type' => 'json', 'length' => null, 'precision' => null, 'scale' => null, 'enum' => []];
        }
        if (preg_match('/^(?:boolean|bool)/', $type)) {
            return ['type' => 'boolean', 'length' => null, 'precision' => null, 'scale' => null, 'enum' => []];
        }
        if (str_starts_with($type, 'uuid')) {
            return ['type' => 'uuid', 'length' => null, 'precision' => null, 'scale' => null, 'enum' => []];
        }
        if (preg_match('/^(?:double|float|real|double precision)/', $type)) {
            return ['type' => 'float', 'length' => null, 'precision' => null, 'scale' => null, 'enum' => []];
        }
        if (preg_match('/^(?:text|mediumtext|longtext|tinytext)/', $type)) {
            return ['type' => 'text', 'length' => null, 'precision' => null, 'scale' => null, 'enum' => []];
        }
        if (preg_match('/^(?:datetime|timestamp)/', $type)) {
            return ['type' => 'datetime', 'length' => null, 'precision' => null, 'scale' => null, 'enum' => []];
        }
        if (preg_match('/^date\b/', $type)) {
            return ['type' => 'date', 'length' => null, 'precision' => null, 'scale' => null, 'enum' => []];
        }
        if (preg_match('/^time\b/', $type)) {
            return ['type' => 'time', 'length' => null, 'precision' => null, 'scale' => null, 'enum' => []];
        }
        if (preg_match('/^(?:blob|bytea|binary|varbinary)/', $type)) {
            return ['type' => 'binary', 'length' => null, 'precision' => null, 'scale' => null, 'enum' => []];
        }

        return ['type' => 'text', 'length' => null, 'precision' => null, 'scale' => null, 'enum' => []];
    }

    protected function parsePgType(array $row): array
    {
        $dataType = strtolower((string) ($row['data_type'] ?? ''));
        $udt = strtolower((string) ($row['udt_name'] ?? ''));
        $length = isset($row['character_maximum_length']) && $row['character_maximum_length'] !== null
            ? (int) $row['character_maximum_length'] : null;
        $precision = isset($row['numeric_precision']) && $row['numeric_precision'] !== null
            ? (int) $row['numeric_precision'] : null;
        $scale = isset($row['numeric_scale']) && $row['numeric_scale'] !== null
            ? (int) $row['numeric_scale'] : null;

        $type = match (true) {
            str_contains($dataType, 'character varying'), $udt === 'varchar' => 'string',
            str_contains($dataType, 'character'), $udt === 'bpchar' => 'string',
            $dataType === 'text' => 'text',
            in_array($dataType, ['integer', 'bigint', 'smallint'], true) => 'integer',
            $dataType === 'boolean' => 'boolean',
            in_array($dataType, ['numeric', 'decimal'], true) => 'decimal',
            in_array($dataType, ['double precision', 'real'], true) => 'float',
            in_array($dataType, ['json', 'jsonb'], true) => 'json',
            $dataType === 'uuid' => 'uuid',
            $dataType === 'date' => 'date',
            str_starts_with($dataType, 'timestamp') => 'datetime',
            str_starts_with($dataType, 'time') => 'time',
            $dataType === 'bytea' => 'binary',
            $dataType === 'user-defined' => 'enum',
            default => 'text',
        };

        return [
            'type' => $type,
            'length' => $type === 'string' ? ($length ?? 255) : null,
            'precision' => $type === 'decimal' ? $precision : null,
            'scale' => $type === 'decimal' ? $scale : null,
            'enum' => [],
        ];
    }

    protected function normalizeDefaultValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $s = trim((string) $value);
        if ($s === '') {
            return '';
        }

        if (preg_match('/^nextval\(/i', $s)) {
            return null;
        }

        $s = preg_replace('/::[A-Za-z0-9_ ]+$/', '', $s) ?? $s;

        if (strlen($s) >= 2) {
            $first = $s[0];
            $last = $s[strlen($s) - 1];
            if (($first === "'" && $last === "'") || ($first === '"' && $last === '"')) {
                $s = substr($s, 1, -1);
                $s = str_replace("''", "'", $s);
            }
        }

        $upper = strtoupper($s);
        if ($upper === 'TRUE') {
            return '1';
        }
        if ($upper === 'FALSE') {
            return '0';
        }
        if ($upper === 'NULL') {
            return 'NULL';
        }
        if (in_array($upper, ['CURRENT_TIMESTAMP', 'CURRENT_TIMESTAMP()', 'NOW()'], true)) {
            return 'CURRENT_TIMESTAMP';
        }

        return $s;
    }
}
