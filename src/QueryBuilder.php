<?php

namespace Ace;

use PDO;
use Exception;
use Ace\Exceptions\ModelNotFoundException;

class QueryBuilder
{
    protected string $modelClass;
    protected string $table;
    protected string $select = '*';
    protected array $joins = [];
    protected array $wheres = [];
    protected array $orWheres = [];
    protected array $params = [];
    protected array $groupBys = [];
    protected array $havings = [];
    protected ?string $orderBy = null;
    protected ?string $lockMode = null;
    protected ?int $limit = null;
    protected ?int $offset = null;
    protected bool $withTrashed = false;
    protected bool $onlyTrashed = false;
    protected bool $forceDeleting = false;
    protected ?string $connection = null;
    protected array $eagerLoads = [];

    protected static array $allowedOperators = [
        '=', '!=', '<>', '<', '<=', '>', '>=', 'LIKE', 'NOT LIKE', 'ILIKE', 'IS', 'IS NOT'
    ];

    public function __construct(string $modelClass)
    {
        $this->modelClass = $modelClass;
        $this->table = $modelClass::tableName();
    }

    /**
     * Set the database connection partition for this query.
     */
    public function onConnection(?string $name): self
    {
        $this->connection = $name;
        return $this;
    }

    /**
     * Get the current database connection name.
     */
    public function getConnectionName(): ?string
    {
        return $this->connection;
    }

    /**
     * Set target table or partition dynamically.
     */
    public function from(string $table): self
    {
        $this->table = $table;
        return $this;
    }

    /**
     * Set target partitioned table dynamically.
     */
    public function partition(string $partition): self
    {
        $base = $this->table;
        $targetTable = str_contains($partition, $base) ? $partition : "{$base}_{$partition}";
        $this->table = $targetTable;
        return $this;
    }

    /**
     * Get the target table name.
     */
    public function getTable(): string
    {
        return $this->table;
    }

    /**
     * Resolve the Database instance for this query.
     */
    public function getDatabase(): ?Database
    {
        return Database::connection($this->connection);
    }

    /**
     * Set specific columns to select.
     * Supports 'id', 'table.column', 'table.*', etc.
     */
    public function with(array|string $relations): self
    {
        foreach ((array)$relations as $relation) {
            if (is_string($relation) && $relation !== '') {
                $this->eagerLoads[] = $relation;
            }
        }
        return $this;
    }

    /**
     * Set specific columns to select.
     * Supports 'id', 'table.column', 'table.*', etc.
     */
    public function select(string ...$columns): self
    {
        if (empty($columns)) {
            $this->select = '*';
            return $this;
        }

        $cleaned = array_map([$this, 'wrapColumn'], $columns);
        $this->select = implode(', ', $cleaned);
        return $this;
    }

    /**
     * Set a raw SELECT expression (useful for aggregates, aliases, and SQL functions).
     * Supports named bindings, e.g. selectRaw('COALESCE(SUM(amount), 0) AS total').
     */
    public function selectRaw(string $expression, array $bindings = []): self
    {
        $this->select = $expression;
        foreach ($bindings as $key => $value) {
            $paramName = is_string($key)
                ? ltrim($key, ':')
                : 'selraw_' . count($this->params) . '_' . $key;
            $this->params[$paramName] = $value;
        }
        return $this;
    }

    /**
     * Add GROUP BY columns.
     */
    public function groupBy(string ...$columns): self
    {
        foreach ($columns as $column) {
            if ($column !== '') {
                $this->groupBys[] = $this->wrapColumn($column);
            }
        }
        return $this;
    }

    /**
     * Add a raw GROUP BY expression.
     */
    public function groupByRaw(string $expression): self
    {
        $this->groupBys[] = $expression;
        return $this;
    }

    /**
     * Add a HAVING clause for grouped queries.
     */
    public function having(string $column, mixed $arg2, mixed $arg3 = null): self
    {
        [$operator, $value] = $this->resolveWhereArgs(func_num_args(), $arg2, $arg3);
        $colRef = $this->wrapColumn($column);
        $paramName = 'having_' . count($this->params);
        $this->havings[] = "{$colRef} {$operator} :{$paramName}";
        $this->params[$paramName] = $value;
        return $this;
    }

    /**
     * Add a raw HAVING clause with named bindings.
     */
    public function havingRaw(string $sql, array $bindings = []): self
    {
        $this->havings[] = $sql;
        foreach ($bindings as $key => $value) {
            $paramName = is_string($key)
                ? ltrim($key, ':')
                : 'havingraw_' . count($this->params) . '_' . $key;
            $this->params[$paramName] = $value;
        }
        return $this;
    }

    /**
     * Acquire exclusive row locks for matching rows (SELECT ... FOR UPDATE).
     */
    public function lockForUpdate(): self
    {
        $this->lockMode = 'update';
        return $this;
    }

    /**
     * Acquire shared row locks for matching rows.
     */
    public function lockShared(): self
    {
        $this->lockMode = 'shared';
        return $this;
    }

    /**
     * Add an INNER, LEFT, or RIGHT JOIN clause.
     */
    public function join(string $table, string $first, string $operator, string $second, string $type = 'INNER'): self
    {
        $cleanTable = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
        $cleanOp = in_array(strtoupper(trim($operator)), ['=', '!=', '<>', '<', '<=', '>', '>='], true)
            ? strtoupper(trim($operator))
            : '=';

        $firstCol = $this->wrapColumn($first);
        $secondCol = $this->wrapColumn($second);

        $joinType = strtoupper(trim($type));
        if (!in_array($joinType, ['INNER', 'LEFT', 'RIGHT', 'CROSS'], true)) {
            $joinType = 'INNER';
        }

        $this->joins[] = "{$joinType} JOIN `{$cleanTable}` ON {$firstCol} {$cleanOp} {$secondCol}";
        return $this;
    }

    /**
     * Add a LEFT JOIN clause.
     */
    public function leftJoin(string $table, string $first, string $operator, string $second): self
    {
        return $this->join($table, $first, $operator, $second, 'LEFT');
    }

    /**
     * Add a RIGHT JOIN clause.
     */
    public function rightJoin(string $table, string $first, string $operator, string $second): self
    {
        return $this->join($table, $first, $operator, $second, 'RIGHT');
    }

    /**
     * Add a WHERE clause. Supports both:
     * - where('status', 'active')
     * - where('age', '>', 21)
     * - where('age', 21, '>') (backward-compatible)
     */
    public function where(string $column, mixed $arg2, mixed $arg3 = null): self
    {
        [$operator, $value] = $this->resolveWhereArgs(func_num_args(), $arg2, $arg3);

        $cleanColumn = preg_replace('/[^a-zA-Z0-9_.]/', '', $column);
        $paramName = 'p_' . count($this->params) . '_' . preg_replace('/[^a-zA-Z0-9]/', '', $cleanColumn);

        $colRef = $this->wrapColumn($cleanColumn);
        $this->wheres[] = "{$colRef} {$operator} :{$paramName}";
        $this->params[$paramName] = $value;

        return $this;
    }

    /**
     * Add an OR WHERE clause.
     */
    public function orWhere(string $column, mixed $arg2, mixed $arg3 = null): self
    {
        [$operator, $value] = $this->resolveWhereArgs(func_num_args(), $arg2, $arg3);

        $cleanColumn = preg_replace('/[^a-zA-Z0-9_.]/', '', $column);
        $paramName = 'p_' . count($this->params) . '_' . preg_replace('/[^a-zA-Z0-9]/', '', $cleanColumn);

        $colRef = $this->wrapColumn($cleanColumn);
        $this->orWheres[] = "{$colRef} {$operator} :{$paramName}";
        $this->params[$paramName] = $value;

        return $this;
    }

    /**
     * Add a WHERE IN clause.
     */
    public function whereIn(string $column, array $values): self
    {
        if (empty($values)) {
            $this->wheres[] = '0 = 1';
            return $this;
        }

        $cleanColumn = preg_replace('/[^a-zA-Z0-9_.]/', '', $column);
        $placeholders = [];
        $prefix = 'in_' . count($this->params) . '_';
        foreach (array_values($values) as $i => $val) {
            $paramName = $prefix . $i;
            $placeholders[] = ":$paramName";
            $this->params[$paramName] = $val;
        }

        $colRef = $this->wrapColumn($cleanColumn);
        $this->wheres[] = "$colRef IN (" . implode(', ', $placeholders) . ")";
        return $this;
    }

    /**
     * Add a WHERE column IS NULL clause.
     */
    public function whereNull(string $column): self
    {
        $colRef = $this->wrapColumn($column);
        $this->wheres[] = "$colRef IS NULL";
        return $this;
    }

    /**
     * Add a WHERE column IS NOT NULL clause.
     */
    public function whereNotNull(string $column): self
    {
        $colRef = $this->wrapColumn($column);
        $this->wheres[] = "$colRef IS NOT NULL";
        return $this;
    }

    /**
     * Add a WHERE BETWEEN clause.
     */
    public function whereBetween(string $column, mixed $min, mixed $max): self
    {
        $colRef = $this->wrapColumn($column);
        $paramMin = 'btwn_' . count($this->params) . '_min';
        $paramMax = 'btwn_' . count($this->params) . '_max';

        $this->wheres[] = "$colRef BETWEEN :$paramMin AND :$paramMax";
        $this->params[$paramMin] = $min;
        $this->params[$paramMax] = $max;
        return $this;
    }

    /**
     * Add a raw WHERE clause.
     */
    public function whereRaw(string $sql, array $bindings = []): self
    {
        $this->wheres[] = $sql;
        foreach ($bindings as $key => $val) {
            $paramName = is_string($key) ? ltrim($key, ':') : 'raw_' . count($this->params) . '_' . $key;
            $this->params[$paramName] = $val;
        }
        return $this;
    }

    /**
     * Set query limit.

     */
    public function limit(int $limit): self
    {
        $this->limit = $limit;
        return $this;
    }

    /**
     * Alias for limit.
     */
    public function take(int $limit): self
    {
        return $this->limit($limit);
    }

    /**
     * Set query offset.
     */
    public function offset(int $offset): self
    {
        $this->offset = $offset;
        return $this;
    }

    /**
     * Alias for offset.
     */
    public function skip(int $offset): self
    {
        return $this->offset($offset);
    }

    /**
     * Set ORDER BY clause.
     */
    public function orderBy(string $column, string $direction = 'ASC'): self
    {
        $direction = strtoupper(trim($direction)) === 'DESC' ? 'DESC' : 'ASC';
        $colRef = $this->wrapColumn($column);
        $this->orderBy = "{$colRef} {$direction}";
        return $this;
    }

    /**
     * Include soft-deleted records in the query.
     */
    public function withTrashed(): self
    {
        $this->withTrashed = true;
        return $this;
    }

    /**
     * Return only soft-deleted records in the query.
     */
    public function onlyTrashed(): self
    {
        $this->onlyTrashed = true;
        return $this;
    }

    /**
     * Permanently delete matching records even if soft deletes are enabled.
     */
    public function forceDelete(): int
    {
        $this->forceDeleting = true;
        return $this->delete();
    }

    /**
     * Check if the target model has soft delete enabled.
     */
    protected function isModelSoftDelete(): bool
    {
        if (!class_exists($this->modelClass)) {
            return false;
        }
        $ref = new \ReflectionClass($this->modelClass);
        if ($ref->hasProperty('softDelete')) {
            $prop = $ref->getProperty('softDelete');
            $instance = $ref->newInstanceWithoutConstructor();
            return (bool)$prop->getValue($instance);
        }
        return false;
    }

    /**
     * Build the raw SELECT SQL statement.
     */
    public function toSql(): string
    {
        $sql = $this->buildSelectSql($this->select);

        if ($this->orderBy) {
            $sql .= " ORDER BY {$this->orderBy}";
        }

        if ($this->limit !== null) {
            $sql .= " LIMIT {$this->limit}";
        }

        if ($this->offset !== null) {
            $sql .= " OFFSET {$this->offset}";
        }

        $lockClause = $this->compileLockClause();
        if ($lockClause !== '') {
            $sql .= ' ' . $lockClause;
        }

        return $sql;
    }

    /**
     * Build SELECT ... FROM ... JOIN ... WHERE ... GROUP BY ... HAVING.
     */
    protected function buildSelectSql(string $select): string
    {
        $sql = "SELECT {$select} FROM `{$this->table}`";

        if (!empty($this->joins)) {
            $sql .= ' ' . implode(' ', $this->joins);
        }

        $whereClause = $this->compileWheres();
        if ($whereClause !== '') {
            $sql .= ' WHERE ' . $whereClause;
        }

        if (!empty($this->groupBys)) {
            $sql .= ' GROUP BY ' . implode(', ', $this->groupBys);
        }

        if (!empty($this->havings)) {
            $sql .= ' HAVING (' . implode(' AND ', $this->havings) . ')';
        }

        return $sql;
    }

    protected function compileLockClause(): string
    {
        if ($this->lockMode === null) {
            return '';
        }

        $driver = $this->getDatabase()?->getDriver() ?? '';

        // SQLite does not support row-level locks; it uses database-level locking.
        if ($driver === 'sqlite') {
            return '';
        }

        if ($this->lockMode === 'shared') {
            return $driver === 'pgsql' ? 'FOR SHARE' : 'LOCK IN SHARE MODE';
        }

        return 'FOR UPDATE';
    }

    protected function bindQueryParams(\PDOStatement $statement, array $params): void
    {
        foreach ($params as $key => $value) {
            $name = ':' . $key;
            if ($value === null) {
                $statement->bindValue($name, null, PDO::PARAM_NULL);
            } elseif (is_bool($value)) {
                $statement->bindValue($name, $value, PDO::PARAM_BOOL);
            } elseif (is_int($value)) {
                $statement->bindValue($name, $value, PDO::PARAM_INT);
            } else {
                $statement->bindValue($name, $value);
            }
        }
    }

    protected function executeStatement(string $sql, ?bool $fetchColumn = false): mixed
    {
        $db = $this->getDatabase();
        if (!$db) {
            return $fetchColumn ? null : false;
        }

        $statement = $db->prepare($sql);
        $this->bindQueryParams($statement, $this->params);
        $statement->execute();

        return $fetchColumn ? $statement->fetchColumn() : $statement;
    }

    /**
     * Execute an aggregate function against the current query constraints.
     */
    public function aggregate(string $function, string $column): mixed
    {
        $fn = strtoupper(trim($function));
        if (!in_array($fn, ['SUM', 'AVG', 'MIN', 'MAX', 'COUNT'], true)) {
            throw new Exception("Unsupported aggregate function: {$function}");
        }

        $columnSql = trim($column) === '*' ? '*' : $this->wrapColumn($column);
        $sql = $this->buildSelectSql("{$fn}({$columnSql})");
        return $this->executeStatement($sql, true);
    }

    public function sum(string $column): mixed
    {
        return $this->aggregate('SUM', $column);
    }

    public function avg(string $column): mixed
    {
        return $this->aggregate('AVG', $column);
    }

    public function min(string $column): mixed
    {
        return $this->aggregate('MIN', $column);
    }

    public function max(string $column): mixed
    {
        return $this->aggregate('MAX', $column);
    }

    /**
     * Return a flat key => value array for a single column.
     */
    public function pluck(string $column, ?string $key = null): array
    {
        $columns = $key !== null
            ? $this->wrapColumn($key) . ', ' . $this->wrapColumn($column)
            : $this->wrapColumn($column);

        $sql = $this->buildSelectSql($columns);
        if ($this->orderBy) {
            $sql .= " ORDER BY {$this->orderBy}";
        }
        if ($this->limit !== null) {
            $sql .= " LIMIT {$this->limit}";
        }
        if ($this->offset !== null) {
            $sql .= " OFFSET {$this->offset}";
        }

        $statement = $this->executeStatement($sql);
        if (!$statement) {
            return [];
        }

        $columnKey = str_contains($column, '.') ? substr($column, strrpos($column, '.') + 1) : $column;
        $keyColumn = $key !== null
            ? (str_contains($key, '.') ? substr($key, strrpos($key, '.') + 1) : $key)
            : null;

        $results = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($keyColumn !== null) {
                $results[$row[$keyColumn]] = $row[$columnKey];
            } else {
                $results[] = $row[$columnKey];
            }
        }

        return $results;
    }

    /**
     * Atomically increment a numeric column on matching rows.
     */
    public function increment(string $column, int|float $amount = 1, array $extra = []): int
    {
        return $this->adjustColumn($column, $amount, $extra);
    }

    /**
     * Atomically decrement a numeric column on matching rows.
     */
    public function decrement(string $column, int|float $amount = 1, array $extra = []): int
    {
        return $this->adjustColumn($column, -$amount, $extra);
    }

    protected function adjustColumn(string $column, int|float $amount, array $extra = []): int
    {
        $db = $this->getDatabase();
        if (!$db) {
            return 0;
        }

        $wrapped = $this->wrapColumn($column);
        $amountParam = 'inc_' . count($this->params) . '_amount';
        $setParts = ["{$wrapped} = {$wrapped} + :{$amountParam}"];
        $updateParams = $this->params;
        $updateParams[$amountParam] = $amount;

        foreach ($extra as $col => $val) {
            $cleanCol = preg_replace('/[^a-zA-Z0-9_]/', '', $col);
            $paramName = 'inc_' . count($updateParams) . '_' . $cleanCol;
            $setParts[] = "`{$cleanCol}` = :{$paramName}";
            $updateParams[$paramName] = $val;
        }

        $sql = "UPDATE `{$this->table}` SET " . implode(', ', $setParts);
        $whereClause = $this->compileWheres();
        if ($whereClause !== '') {
            $sql .= ' WHERE ' . $whereClause;
        }

        $statement = $db->prepare($sql);
        $this->bindQueryParams($statement, $updateParams);
        $statement->execute();
        return $statement->rowCount();
    }

    /**
     * Get the bound query parameters.
     */
    public function getBindings(): array
    {
        return $this->params;
    }

    /**
     * Compile and execute select statement, returning array of Model instances.
     * Hydrates attributes with forceFill to preserve all columns.
     */
    public function get(): array
    {
        $db = $this->getDatabase();
        if (!$db) {
            return [];
        }

        $statement = $db->prepare($this->toSql());
        $this->bindQueryParams($statement, $this->params);

        $statement->execute();
        $records = $statement->fetchAll(PDO::FETCH_ASSOC);

        $models = [];
        foreach ($records as $record) {
            $model = new $this->modelClass();
            if ($this->connection !== null && method_exists($model, 'setConnection')) {
                $model->setConnection($this->connection);
            }
            if (method_exists($model, 'setTable')) {
                $model->setTable($this->table);
            }
            $model->forceFill($record);
            $models[] = $model;
        }

        if (!empty($this->eagerLoads) && !empty($models)) {
            foreach ($this->eagerLoads as $relationName) {
                $relation = null;
                foreach ($models as $model) {
                    if (method_exists($model, $relationName)) {
                        $relation = $model->{$relationName}();
                        break;
                    }
                }
                if ($relation !== null && method_exists($relation, 'eagerLoad')) {
                    $relation->eagerLoad($models, $relationName);
                }
            }
        }

        return $models;
    }

    /**
     * Paginate the query results across multiple pages.
     *
     * @param int $perPage Number of items per page
     * @param int|null $page Current page number (null to auto-detect from request)
     * @param string $pageName Query parameter name for page number
     * @return Paginator
     */
    public function paginate(int $perPage = 15, ?int $page = null, string $pageName = 'page'): Paginator
    {
        if ($page === null) {
            $req = Application::$app->request ?? null;
            $rawPage = $req ? $req->get($pageName, 1) : ($_GET[$pageName] ?? 1);
            $page = is_numeric($rawPage) ? (int)$rawPage : 1;
        }

        $page = max(1, $page);

        // Calculate total count before applying limit/offset
        $total = $this->count();

        // Apply limit and offset for this page
        $this->limit($perPage)->offset(($page - 1) * $perPage);

        $items = $this->get();

        return new Paginator($items, $total, $perPage, $page, [
            'pageName' => $pageName,
        ]);
    }

    /**
     * Get first matching record or null.
     */
    public function first(): ?Model
    {
        $this->limit(1);
        $results = $this->get();
        return $results[0] ?? null;
    }

    /**
     * Get the first record matching query or throw ModelNotFoundException.
     *
     * @throws ModelNotFoundException
     */
    public function firstOrFail(): Model
    {
        $record = $this->first();
        if (!$record) {
            throw new ModelNotFoundException($this->modelClass);
        }
        return $record;
    }

    /**
     * Find a record by primary key, or throw ModelNotFoundException.
     *
     * @throws ModelNotFoundException
     */
    public function findOrFail(mixed $id): Model
    {
        $tempModel = new $this->modelClass();
        $primaryKey = $tempModel->primaryKey();

        $record = $this->where($primaryKey, $id)->first();
        if (!$record) {
            throw new ModelNotFoundException($this->modelClass, $id);
        }
        return $record;
    }

    /**
     * Check if any matching records exist.
     */
    public function exists(): bool
    {
        return $this->count() > 0;
    }

    /**
     * Get total count matching query criteria.
     */
    public function count(): int
    {
        $db = $this->getDatabase();
        if (!$db) {
            return 0;
        }

        if (!empty($this->groupBys) || !empty($this->havings)) {
            $sql = 'SELECT COUNT(*) FROM (' . $this->buildSelectSql('1') . ') AS `_ace_count`';
        } else {
            $sql = $this->buildSelectSql('COUNT(*)');
        }

        $statement = $db->prepare($sql);
        $this->bindQueryParams($statement, $this->params);

        $statement->execute();
        return (int)$statement->fetchColumn();
    }

    /**
     * Update matching records with the given attributes.
     *
     * @param array $values Column => Value pairs
     * @return int Number of affected rows
     */
    public function update(array $values): int
    {
        $db = $this->getDatabase();
        if (!$db || empty($values)) {
            return 0;
        }

        $setParts = [];
        foreach ($values as $col => $val) {
            $cleanCol = preg_replace('/[^a-zA-Z0-9_]/', '', $col);
            $paramName = 'upd_' . count($this->params) . '_' . $cleanCol;
            $setParts[] = "`$cleanCol` = :$paramName";
            $this->params[$paramName] = $val;
        }

        $sql = "UPDATE `{$this->table}` SET " . implode(', ', $setParts);

        $whereClause = $this->compileWheres();
        if ($whereClause !== '') {
            $sql .= ' WHERE ' . $whereClause;
        }

        $statement = $db->prepare($sql);
        $this->bindQueryParams($statement, $this->params);

        $statement->execute();
        return $statement->rowCount();
    }

    /**
     * Delete matching records.
     *
     * @return int Number of affected rows
     */
    public function delete(): int
    {
        $db = $this->getDatabase();
        if (!$db) {
            return 0;
        }

        if ($this->isModelSoftDelete() && !$this->forceDeleting) {
            $deletedAtCol = defined("{$this->modelClass}::DELETED_AT")
                ? constant("{$this->modelClass}::DELETED_AT")
                : 'deleted_at';
            return $this->update([$deletedAtCol => date('Y-m-d H:i:s')]);
        }

        $sql = "DELETE FROM `{$this->table}`";

        $whereClause = $this->compileWheres();
        if ($whereClause !== '') {
            $sql .= ' WHERE ' . $whereClause;
        }

        $statement = $db->prepare($sql);
        $this->bindQueryParams($statement, $this->params);

        $statement->execute();
        return $statement->rowCount();
    }

    // =========================================================================
    // Internal Helpers
    // =========================================================================

    /**
     * Wrap column or table.column with backticks.
     */
    public function wrapColumn(string $column): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9_.*]/', '', trim($column));
        if ($clean === '*') {
            return '*';
        }
        if (str_contains($clean, '.')) {
            [$tbl, $col] = explode('.', $clean, 2);
            return $col === '*' ? "`$tbl`.*" : "`$tbl`.`$col`";
        }
        return "`$clean`";
    }

    /**
     * Compile WHERE and OR WHERE conditions into SQL string.
     */
    protected function compileWheres(): string
    {
        $wheres = $this->wheres;
        $softDeleteClause = null;
        if ($this->isModelSoftDelete()) {
            $deletedAtCol = defined("{$this->modelClass}::DELETED_AT")
                ? constant("{$this->modelClass}::DELETED_AT")
                : 'deleted_at';
            $wrappedCol = "`{$this->table}`.`{$deletedAtCol}`";

            if ($this->onlyTrashed) {
                $softDeleteClause = "{$wrappedCol} IS NOT NULL";
            } elseif (!$this->withTrashed) {
                $softDeleteClause = "{$wrappedCol} IS NULL";
            }
        }

        $whereClause = '';
        if (!empty($wheres)) {
            $whereClause = '(' . implode(' AND ', $wheres) . ')';
        }
        if (!empty($this->orWheres)) {
            $orParts = implode(' OR ', $this->orWheres);
            $whereClause = $whereClause !== ''
                ? $whereClause . ' OR ' . $orParts
                : $orParts;
        }

        if ($softDeleteClause !== null) {
            $whereClause = $whereClause !== ''
                ? '(' . $whereClause . ') AND ' . $softDeleteClause
                : $softDeleteClause;
        }

        return $whereClause;
    }

    /**
     * Flexibly parse 2-argument or 3-argument WHERE calls.
     */
    protected function resolveWhereArgs(int $numArgs, mixed $arg2, mixed $arg3): array
    {
        if ($numArgs === 2 || $arg3 === null) {
            return ['=', $arg2];
        }

        // 3 arguments provided:
        // Case A: where('age', '>', 21) => arg2 is operator, arg3 is value
        if (is_string($arg2) && in_array(strtoupper(trim($arg2)), self::$allowedOperators, true)) {
            return [strtoupper(trim($arg2)), $arg3];
        }

        // Case B: where('age', 21, '>') (backward-compatibility with older Ace calls)
        if (is_string($arg3) && in_array(strtoupper(trim($arg3)), self::$allowedOperators, true)) {
            return [strtoupper(trim($arg3)), $arg2];
        }

        return ['=', $arg2];
    }
}
