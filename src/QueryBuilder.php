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
    /** @var array<int, array{sql: string, boolean: string}> Ordered boolean conditions */
    protected array $conditions = [];
    protected array $params = [];
    protected array $groupBys = [];
    protected array $havings = [];
    /** @var string[] */
    protected array $orderBys = [];
    protected ?string $lockMode = null;
    protected ?int $limit = null;
    protected ?int $offset = null;
    protected bool $withTrashed = false;
    protected bool $onlyTrashed = false;
    protected bool $forceDeleting = false;
    protected ?string $connection = null;
    protected array $eagerLoads = [];
    protected bool $distinct = false;
    protected bool $withTimestamps = false;
    protected ?string $tableAlias = null;
    protected bool $allowFullTableMutations = false;
    protected int $subQueryCounter = 0;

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
     * Set target table or partition dynamically (optional alias).
     */
    public function from(string $table, ?string $alias = null): self
    {
        $this->table = $table;
        $this->tableAlias = $alias;
        return $this;
    }

    /**
     * Alias the target table, e.g. ->from('users')->as('u').
     */
    public function as(string $alias): self
    {
        $this->tableAlias = $alias;
        return $this;
    }

    /**
     * Select distinct rows.
     */
    public function distinct(bool $distinct = true): self
    {
        $this->distinct = $distinct;
        return $this;
    }

    /**
     * Explicitly allow update()/delete()/increment()/decrement() without a WHERE clause.
     * Without this, full-table mutations are refused.
     */
    public function allowFullTableMutations(bool $allow = true): self
    {
        $this->allowFullTableMutations = $allow;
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
     * Eager-load one or more relations (e.g. with(['posts', 'profile'])).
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

        $cleaned = array_map([$this, 'wrapSelectColumn'], $columns);
        $this->select = implode(', ', $cleaned);
        return $this;
    }

    /**
     * Add columns to the current SELECT list.
     */
    public function addSelect(string ...$columns): self
    {
        if (empty($columns)) {
            return $this;
        }
        $cleaned = array_map([$this, 'wrapSelectColumn'], $columns);
        $this->select = $this->select === '' ? implode(', ', $cleaned) : $this->select . ', ' . implode(', ', $cleaned);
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
     * Append a raw SELECT expression (keeps existing columns).
     */
    public function addSelectRaw(string $expression, array $bindings = []): self
    {
        $this->appendSelectExpression($expression, $bindings);
        return $this;
    }

    /**
     * Add a subquery column: ->selectSub($subQuery, 'total').
     */
    public function selectSub(QueryBuilder|callable $query, string $alias): self
    {
        $sub = $this->resolveSubQuery($query);
        [$sql, $bindings] = $this->extractSubQuery($sub);
        $this->appendSelectExpression('(' . $sql . ') AS ' . $this->quoteIdentifier($alias), $bindings);
        return $this;
    }

    protected function appendSelectExpression(string $expression, array $bindings = []): void
    {
        $expression = $this->mergeSubQueryBindings($expression, $bindings);
        $this->select = $this->select === '' ? $expression : $this->select . ', ' . $expression;
    }

    /**
     * Re-key placeholders from a subquery so they never collide with outer bindings.
     */
    protected function mergeSubQueryBindings(string $sql, array $bindings): string
    {
        if (empty($bindings)) {
            return $sql;
        }

        $prefix = 'sub' . $this->subQueryCounter++ . '_';
        $map = [];
        foreach ($bindings as $key => $value) {
            $newKey = $prefix . $key;
            $map[$key] = $newKey;
            $this->params[$newKey] = $value;
        }

        return preg_replace_callback('/:([A-Za-z0-9_]+)/', static function (array $m) use ($map): string {
            return isset($map[$m[1]]) ? ':' . $map[$m[1]] : $m[0];
        }, $sql) ?? $sql;
    }

    /**
     * @return array{0: string, 1: array} [sql, bindings]
     */
    protected function extractSubQuery(QueryBuilder $sub): array
    {
        return [$sub->toSql(), $sub->getBindings()];
    }

    protected function resolveSubQuery(QueryBuilder|callable $query): QueryBuilder
    {
        if ($query instanceof QueryBuilder) {
            return $query;
        }

        $sub = new self($this->modelClass);
        $sub->onConnection($this->connection);
        $result = $query($sub);
        return $result instanceof QueryBuilder ? $result : $sub;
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

        $joinType = $this->normalizeJoinType($type);

        $this->joins[] = "{$joinType} JOIN " . $this->quoteIdentifier($cleanTable) . " ON {$firstCol} {$cleanOp} {$secondCol}";
        return $this;
    }

    /**
     * Join a derived table/subquery: ->joinSub($sub, 'alias', 'alias.id', '=', 'users.id').
     */
    public function joinSub(QueryBuilder|callable $query, string $as, string $first, string $operator, string $second, string $type = 'INNER'): self
    {
        $sub = $this->resolveSubQuery($query);
        [$sql, $bindings] = $this->extractSubQuery($sub);
        $sql = $this->mergeSubQueryBindings($sql, $bindings);
        $cleanOp = in_array(strtoupper(trim($operator)), ['=', '!=', '<>', '<', '<=', '>', '>='], true)
            ? strtoupper(trim($operator))
            : '=';
        $joinType = $this->normalizeJoinType($type);
        $alias = preg_replace('/[^A-Za-z0-9_]/', '', $as) ?: 'sub';
        $this->joins[] = "{$joinType} JOIN ({$sql}) AS " . $this->quoteIdentifier($alias)
            . " ON {$this->wrapColumn($first)} {$cleanOp} {$this->wrapColumn($second)}";
        return $this;
    }

    public function crossJoin(string $table): self
    {
        $cleanTable = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
        $this->joins[] = 'CROSS JOIN ' . $this->quoteIdentifier($cleanTable);
        return $this;
    }

    protected function normalizeJoinType(string $type): string
    {
        $joinType = strtoupper(trim($type));
        return in_array($joinType, ['INNER', 'LEFT', 'RIGHT', 'CROSS'], true) ? $joinType : 'INNER';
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
     * - where(function (QueryBuilder $q) { ... }) for grouped conditions
     */
    public function where(string|callable $column, mixed $arg2 = null, mixed $arg3 = null): self
    {
        if (is_callable($column)) {
            return $this->whereGroup($column, 'AND');
        }

        return $this->addColumnCondition($column, $arg2, $arg3, func_num_args(), 'AND');
    }

    /**
     * Add an OR WHERE clause.
     */
    public function orWhere(string $column, mixed $arg2 = null, mixed $arg3 = null): self
    {
        return $this->addColumnCondition($column, $arg2, $arg3, func_num_args(), 'OR');
    }

    protected function addColumnCondition(string $column, mixed $arg2, mixed $arg3, int $numArgs, string $boolean): self
    {
        [$operator, $value] = $this->resolveWhereArgs($numArgs, $arg2, $arg3);

        if ($operator === 'ILIKE') {
            $driver = $this->getDatabase()?->getDriver() ?? 'mysql';
            if (!in_array($driver, ['pgsql', 'postgres', 'postgresql'], true)) {
                $operator = 'LIKE';
            }
        }

        $cleanColumn = preg_replace('/[^a-zA-Z0-9_.]/', '', $column);
        $colRef = $this->wrapColumn($cleanColumn);

        if ($value === null && in_array($operator, ['=', 'IS'], true)) {
            $this->addSqlCondition("{$colRef} IS NULL", $boolean);
            return $this;
        }
        if ($value === null && in_array($operator, ['!=', '<>', 'IS NOT'], true)) {
            $this->addSqlCondition("{$colRef} IS NOT NULL", $boolean);
            return $this;
        }

        $paramName = 'p_' . count($this->params) . '_' . preg_replace('/[^a-zA-Z0-9]/', '', $cleanColumn);
        $this->params[$paramName] = $value;
        $this->addSqlCondition("{$colRef} {$operator} :{$paramName}", $boolean);

        return $this;
    }

    /**
     * Group conditions into a parenthesized sub-expression:
     *   ->where(function ($q) { $q->where('a', 1)->orWhere('b', 2); })
     */
    public function whereGroup(callable $callback, string $boolean = 'AND'): self
    {
        $sub = new static($this->modelClass);
        $sub->onConnection($this->connection);

        $callback($sub);

        $sql = $this->compileConditionSequence($sub->conditions);
        if ($sql === '') {
            return $this;
        }

        $prefix = 'grp' . count($this->params) . '_';
        foreach ($sub->params as $key => $value) {
            $newKey = $prefix . $key;
            $sql = str_replace(':' . $key, ':' . $newKey, $sql);
            $this->params[$newKey] = $value;
        }

        $this->addSqlCondition('(' . $sql . ')', $boolean);
        return $this;
    }

    /**
     * Execute the callback only when the value is truthy.
     */
    public function when(mixed $value, callable $callback, ?callable $default = null): self
    {
        if ($value) {
            $callback($this, $value);
        } elseif ($default !== null) {
            $default($this, $value);
        }
        return $this;
    }

    /**
     * Add a WHERE IN clause.
     */
    public function whereIn(string $column, array $values, string $boolean = 'AND'): self
    {
        $cleanColumn = preg_replace('/[^a-zA-Z0-9_.]/', '', $column);
        $colRef = $this->wrapColumn($cleanColumn);

        if (empty($values)) {
            $this->addSqlCondition($boolean === 'OR' ? '1 = 1' : '0 = 1', $boolean);
            return $this;
        }

        $placeholders = [];
        $prefix = 'in_' . count($this->params) . '_';
        foreach (array_values($values) as $i => $val) {
            $paramName = $prefix . $i;
            $placeholders[] = ":$paramName";
            $this->params[$paramName] = $val;
        }

        $this->addSqlCondition("$colRef IN (" . implode(', ', $placeholders) . ")", $boolean);
        return $this;
    }

    public function orWhereIn(string $column, array $values): self
    {
        return $this->whereIn($column, $values, 'OR');
    }

    public function whereNotIn(string $column, array $values, string $boolean = 'AND'): self
    {
        $colRef = $this->wrapColumn($column);

        if (empty($values)) {
            $this->addSqlCondition('1 = 1', $boolean);
            return $this;
        }

        $placeholders = [];
        $prefix = 'notin_' . count($this->params) . '_';
        foreach (array_values($values) as $i => $val) {
            $paramName = $prefix . $i;
            $placeholders[] = ":$paramName";
            $this->params[$paramName] = $val;
        }

        $this->addSqlCondition("$colRef NOT IN (" . implode(', ', $placeholders) . ")", $boolean);
        return $this;
    }

    public function orWhereNotIn(string $column, array $values): self
    {
        return $this->whereNotIn($column, $values, 'OR');
    }

    /**
     * Add a WHERE column IS NULL clause.
     */
    public function whereNull(string $column, string $boolean = 'AND'): self
    {
        $colRef = $this->wrapColumn($column);
        $this->addSqlCondition("$colRef IS NULL", $boolean);
        return $this;
    }

    public function orWhereNull(string $column): self
    {
        return $this->whereNull($column, 'OR');
    }

    /**
     * Add a WHERE column IS NOT NULL clause.
     */
    public function whereNotNull(string $column, string $boolean = 'AND'): self
    {
        $colRef = $this->wrapColumn($column);
        $this->addSqlCondition("$colRef IS NOT NULL", $boolean);
        return $this;
    }

    public function orWhereNotNull(string $column): self
    {
        return $this->whereNotNull($column, 'OR');
    }

    /**
     * Add a WHERE BETWEEN clause.
     */
    public function whereBetween(string $column, mixed $min, mixed $max, string $boolean = 'AND'): self
    {
        $colRef = $this->wrapColumn($column);
        $paramMin = 'btwn_' . count($this->params) . '_min';
        $paramMax = 'btwn_' . count($this->params) . '_max';

        $this->params[$paramMin] = $min;
        $this->params[$paramMax] = $max;
        $this->addSqlCondition("$colRef BETWEEN :$paramMin AND :$paramMax", $boolean);
        return $this;
    }

    public function orWhereBetween(string $column, mixed $min, mixed $max): self
    {
        return $this->whereBetween($column, $min, $max, 'OR');
    }

    /**
     * Add a LIKE clause with escaped wildcards.
     */
    public function whereLike(string $column, string $term, string $boolean = 'AND', bool $caseInsensitive = false): self
    {
        $colRef = $this->wrapColumn($column);
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
        $pattern = '%' . $escaped . '%';
        $paramName = 'like_' . count($this->params) . '_' . preg_replace('/[^a-zA-Z0-9]/', '', $column);
        $this->params[$paramName] = $pattern;

        if ($caseInsensitive) {
            $this->addSqlCondition("LOWER({$colRef}) LIKE LOWER(:{$paramName}) ESCAPE '!'", $boolean);
        } else {
            $this->addSqlCondition("{$colRef} LIKE :{$paramName} ESCAPE '!'", $boolean);
        }
        return $this;
    }

    public function orWhereLike(string $column, string $term, bool $caseInsensitive = false): self
    {
        return $this->whereLike($column, $term, 'OR', $caseInsensitive);
    }

    /**
     * Search across one or more columns with LIKE, grouped as an OR expression.
     */
    public function search(array $columns, string $term): self
    {
        $term = trim($term);
        $columns = array_values(array_filter(array_map('strval', $columns), static fn($c) => $c !== ''));
        if ($term === '' || empty($columns)) {
            return $this;
        }

        $sub = new static($this->modelClass);
        $sub->onConnection($this->connection);
        foreach ($columns as $i => $column) {
            $sub->whereLike($column, $term, $i === 0 ? 'AND' : 'OR', true);
        }

        $sql = $this->compileConditionSequence($sub->conditions);
        $prefix = 'search' . count($this->params) . '_';
        foreach ($sub->params as $key => $value) {
            $newKey = $prefix . $key;
            $sql = str_replace(':' . $key, ':' . $newKey, $sql);
            $this->params[$newKey] = $value;
        }
        $this->addSqlCondition('(' . $sql . ')', 'AND');
        return $this;
    }

    /**
     * Add a raw WHERE clause.
     */
    public function whereRaw(string $sql, array $bindings = [], string $boolean = 'AND'): self
    {
        foreach ($bindings as $key => $val) {
            $paramName = is_string($key) ? ltrim($key, ':') : 'raw_' . count($this->params) . '_' . $key;
            $this->params[$paramName] = $val;
        }
        $this->addSqlCondition($sql, $boolean);
        return $this;
    }

    public function orWhereRaw(string $sql, array $bindings = []): self
    {
        return $this->whereRaw($sql, $bindings, 'OR');
    }

    public function orWhereGroup(callable $callback): self
    {
        return $this->whereGroup($callback, 'OR');
    }

    /**
     * Compare two columns: whereColumn('posts.user_id', '=', 'users.id').
     */
    public function whereColumn(string $first, string $operator = '=', ?string $second = null, string $boolean = 'AND'): self
    {
        if ($second === null) {
            $second = $operator;
            $operator = '=';
        }

        $op = strtoupper(trim($operator));
        if (!in_array($op, ['=', '!=', '<>', '<', '<=', '>', '>='], true)) {
            throw new \InvalidArgumentException("Unsupported column comparison operator: {$operator}");
        }

        $this->addSqlCondition($this->wrapColumn($first) . " {$op} " . $this->wrapColumn($second), $boolean);
        return $this;
    }

    public function orWhereColumn(string $first, string $operator = '=', ?string $second = null): self
    {
        return $this->whereColumn($first, $operator, $second, 'OR');
    }

    /**
     * Add an EXISTS (subquery) condition.
     */
    public function whereExists(QueryBuilder|callable $query, string $boolean = 'AND'): self
    {
        return $this->addExistsCondition($query, $boolean, false);
    }

    public function whereNotExists(QueryBuilder|callable $query, string $boolean = 'AND'): self
    {
        return $this->addExistsCondition($query, $boolean, true);
    }

    public function orWhereExists(QueryBuilder|callable $query): self
    {
        return $this->addExistsCondition($query, 'OR', false);
    }

    public function orWhereNotExists(QueryBuilder|callable $query): self
    {
        return $this->addExistsCondition($query, 'OR', true);
    }

    protected function addExistsCondition(QueryBuilder|callable $query, string $boolean, bool $not): self
    {
        $sub = $this->resolveSubQuery($query);
        [$sql, $bindings] = $this->extractSubQuery($sub);
        $sql = $this->mergeSubQueryBindings($sql, $bindings);
        $this->addSqlCondition(($not ? 'NOT ' : '') . 'EXISTS (' . $sql . ')', $boolean);
        return $this;
    }

    /**
     * Filter parent rows that have at least one matching related row.
     *
     *   Post::query()->whereHas('comments', fn($q) => $q->where('approved', 1))->get();
     *   Post::query()->whereHas('comments', null, '>=', 3)->get();
     */
    public function whereHas(string $relation, ?callable $callback = null, string $operator = '>=', int $count = 1): self
    {
        return $this->addRelationConstraint($relation, $callback, 'AND', false, $operator, $count);
    }

    public function orWhereHas(string $relation, ?callable $callback = null, string $operator = '>=', int $count = 1): self
    {
        return $this->addRelationConstraint($relation, $callback, 'OR', false, $operator, $count);
    }

    public function whereDoesntHave(string $relation, ?callable $callback = null): self
    {
        return $this->addRelationConstraint($relation, $callback, 'AND', true);
    }

    public function orWhereDoesntHave(string $relation, ?callable $callback = null): self
    {
        return $this->addRelationConstraint($relation, $callback, 'OR', true);
    }

    public function has(string $relation, string $operator = '>=', int $count = 1): self
    {
        return $this->addRelationConstraint($relation, null, 'AND', false, $operator, $count);
    }

    public function doesntHave(string $relation): self
    {
        return $this->addRelationConstraint($relation, null, 'AND', true);
    }

    /**
     * Add "<relation>_count" subselect columns to the result set.
     *
     *   User::query()->withCount('posts')->get();
     *   User::query()->withCount(['posts', 'comments as pending_comments' => fn($q) => $q->where('approved', 0)])->get();
     */
    public function withCount(array|string $relations): self
    {
        $items = is_array($relations) ? $relations : [$relations];

        foreach ($items as $key => $value) {
            if (is_int($key)) {
                $relationSpec = (string) $value;
                $callback = null;
            } else {
                $relationSpec = (string) $key;
                $callback = is_callable($value) ? $value : null;
            }

            $relationName = trim($relationSpec);
            $alias = $relationName . '_count';
            if (preg_match('/^([A-Za-z0-9_]+)\s+as\s+([A-Za-z0-9_]+)$/i', $relationName, $m)) {
                $relationName = $m[1];
                $alias = $m[2];
            }

            [$sub] = $this->buildRelationSubQuery($relationName, $callback);
            $sub->selectRaw('COUNT(*)');
            [$sql, $bindings] = $this->extractSubQuery($sub);
            $this->appendSelectExpression('(' . $sql . ') AS ' . $this->quoteIdentifier($alias), $bindings);
        }

        return $this;
    }

    protected function addRelationConstraint(
        string $relation,
        ?callable $callback,
        string $boolean,
        bool $not,
        string $operator = '>=',
        int $count = 1
    ): self {
        [$sub] = $this->buildRelationSubQuery($relation, $callback);

        $useCount = !($count === 1 && $operator === '>=');

        if (!$useCount) {
            $sub->selectRaw('1');
            [$sql, $bindings] = $this->extractSubQuery($sub);
            $sql = $this->mergeSubQueryBindings($sql, $bindings);
            $this->addSqlCondition(($not ? 'NOT ' : '') . 'EXISTS (' . $sql . ')', $boolean);
            return $this;
        }

        $sub->selectRaw('COUNT(*)');
        [$sql, $bindings] = $this->extractSubQuery($sub);
        $sql = $this->mergeSubQueryBindings($sql, $bindings);
        $op = in_array($operator, ['<', '<=', '>', '>=', '=', '!=', '<>'], true) ? $operator : '>=';
        $paramName = 'has_' . count($this->params);
        $this->params[$paramName] = $count;
        $this->addSqlCondition('(' . $sql . ') ' . $op . ' :' . $paramName, $boolean);
        return $this;
    }

    /**
     * Build a correlated subquery for a relation method on the model.
     *
     * @return array{0: QueryBuilder, 1: string} [subquery, related table reference]
     */
    protected function buildRelationSubQuery(string $relation, ?callable $callback = null): array
    {
        $model = new $this->modelClass();
        if (!method_exists($model, $relation)) {
            throw new \InvalidArgumentException("Relation [{$relation}] is not defined on " . $this->modelClass . '.');
        }

        $relationObject = $model->{$relation}();
        if (!$relationObject instanceof \Ace\Relations\Relation) {
            throw new \InvalidArgumentException("Method [{$relation}] on " . $this->modelClass . ' is not a relation.');
        }

        $parentTable = $this->table;
        $parentRef = $this->tableAlias !== null && $this->tableAlias !== '' ? $this->tableAlias : $parentTable;
        $relatedClass = $relationObject->getRelatedClass();
        $relatedTable = $relatedClass::tableName();

        $sub = new self($relatedClass);
        $sub->onConnection($this->connection);

        $relatedRef = $relatedTable;
        if ($relatedTable === $parentTable) {
            $alias = '__ace_rel_' . $this->subQueryCounter;
            $sub->from($relatedTable, $alias);
            $relatedRef = $alias;
        }

        if ($relationObject instanceof \Ace\Relations\HasOne || $relationObject instanceof \Ace\Relations\HasMany) {
            $sub->whereColumn(
                $relatedRef . '.' . $relationObject->getForeignKey(),
                '=',
                $parentRef . '.' . $relationObject->getLocalKey()
            );
        } elseif ($relationObject instanceof \Ace\Relations\BelongsTo) {
            $sub->whereColumn(
                $relatedRef . '.' . $relationObject->getOwnerKey(),
                '=',
                $parentRef . '.' . $relationObject->getForeignKey()
            );
        } elseif ($relationObject instanceof \Ace\Relations\BelongsToMany) {
            $pivot = $relationObject->getPivotTable();
            $sub->join(
                $pivot,
                $pivot . '.' . $relationObject->getRelatedPivotKey(),
                '=',
                $relatedRef . '.' . $relationObject->getRelatedKey()
            );
            $sub->whereColumn(
                $pivot . '.' . $relationObject->getForeignPivotKey(),
                '=',
                $parentRef . '.' . $relationObject->getParentKey()
            );
        } else {
            throw new \InvalidArgumentException('Unsupported relation type for whereHas: ' . get_class($relationObject));
        }

        if ($callback !== null) {
            $callback($sub);
        }

        return [$sub, $relatedRef];
    }

    protected function addSqlCondition(string $sql, string $boolean = 'AND'): void
    {
        $boolean = strtoupper($boolean) === 'OR' ? 'OR' : 'AND';
        $this->conditions[] = ['sql' => $sql, 'boolean' => $boolean];

        // Keep the legacy arrays populated for backward compatibility.
        if ($boolean === 'OR') {
            $this->orWheres[] = $sql;
        } else {
            $this->wheres[] = $sql;
        }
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
     * Set ORDER BY clause. Multiple calls accumulate additional sort columns.
     */
    public function orderBy(string $column, string $direction = 'ASC'): self
    {
        $direction = strtoupper(trim($direction)) === 'DESC' ? 'DESC' : 'ASC';
        $colRef = $this->wrapColumn($column);
        $this->orderBys[] = "{$colRef} {$direction}";
        return $this;
    }

    /**
     * Add a raw ORDER BY expression (developer-provided SQL only).
     */
    public function orderByRaw(string $expression): self
    {
        $expression = trim($expression);
        if ($expression !== '') {
            $this->orderBys[] = $expression;
        }
        return $this;
    }

    /**
     * Set limit/offset for a page number (1-based).
     */
    public function forPage(int $page, int $perPage = 15): self
    {
        $page = max(1, $page);
        $perPage = max(1, $perPage);
        return $this->limit($perPage)->offset(($page - 1) * $perPage);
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
     * Refuse destructive full-table mutations unless explicitly allowed or a WHERE condition exists.
     */
    protected function assertSafeMutation(string $operation): void
    {
        if ($this->allowFullTableMutations || !empty($this->conditions)) {
            return;
        }

        throw new \LogicException(
            "Refusing to {$operation} all rows in [" . $this->table . "] without a WHERE clause. "
            . 'Add a condition or call ->allowFullTableMutations() to opt in explicitly.'
        );
    }

    /**
     * Include created_at and updated_at columns in default SELECT queries.
     */
    public function withTimestamps(bool $include = true): self
    {
        $this->withTimestamps = $include;
        return $this;
    }

    /**
     * Explicitly exclude created_at and updated_at columns from default SELECT queries.
     */
    public function withoutTimestamps(): self
    {
        $this->withTimestamps = false;
        return $this;
    }

    /**
     * Resolve the SELECT clause, skipping timestamp columns by default when safe.
     */
    protected function resolveSelectClause(): string
    {
        if ($this->select !== '*' || $this->withTimestamps || !empty($this->joins)) {
            return $this->select;
        }

        $modelClass = $this->modelClass;
        $createdAt = defined("{$modelClass}::CREATED_AT") ? $modelClass::CREATED_AT : 'created_at';
        $updatedAt = defined("{$modelClass}::UPDATED_AT") ? $modelClass::UPDATED_AT : 'updated_at';
        $skip = [$createdAt, $updatedAt];

        $columns = [];
        $dummy = new $modelClass();
        if (method_exists($dummy, 'attributes')) {
            $columns = $dummy->attributes();
        }
        if (empty($columns) && method_exists($modelClass, 'schemaColumnNames')) {
            $columns = $modelClass::schemaColumnNames();
        }
        if (empty($columns)) {
            $db = $this->getDatabase();
            if ($db) {
                $columns = $db->getTableColumns($this->table);
            }
        }

        if (empty($columns)) {
            return $this->select;
        }

        $filtered = array_values(array_filter(
            $columns,
            static fn(string $col): bool => !in_array($col, $skip, true)
        ));

        if (empty($filtered) || count($filtered) === count($columns)) {
            return $this->select;
        }

        $driver = $this->getDatabase()?->getDriver() ?? 'mysql';
        return implode(', ', array_map(
            static fn(string $col): string => Database::quoteIdentifier($col, $driver),
            $filtered
        ));
    }

    /**
     * Build the raw SELECT SQL statement.
     */
    public function toSql(): string
    {
        $sql = $this->buildSelectSql($this->resolveSelectClause());
        $sql .= $this->compileOrderLimitOffset();

        $lockClause = $this->compileLockClause();
        if ($lockClause !== '') {
            $sql .= ' ' . $lockClause;
        }

        return $sql;
    }

    /**
     * Compile ORDER BY / LIMIT / OFFSET clauses with driver-safe offset handling.
     */
    protected function compileOrderLimitOffset(): string
    {
        $sql = '';

        if (!empty($this->orderBys)) {
            $sql .= ' ORDER BY ' . implode(', ', $this->orderBys);
        }

        if ($this->limit !== null) {
            $sql .= " LIMIT {$this->limit}";
        }

        if ($this->offset !== null) {
            if ($this->limit === null) {
                // MySQL/MariaDB require LIMIT before OFFSET; SQLite uses LIMIT -1.
                $driver = $this->getDatabase()?->getDriver() ?? 'mysql';
                if ($driver === 'sqlite') {
                    $sql .= ' LIMIT -1';
                } elseif (in_array($driver, ['pgsql', 'postgres', 'postgresql'], true)) {
                    // PostgreSQL supports OFFSET without LIMIT.
                } else {
                    $sql .= ' LIMIT 18446744073709551615';
                }
            }
            $sql .= " OFFSET {$this->offset}";
        }

        return $sql;
    }

    /**
     * Build SELECT ... FROM ... JOIN ... WHERE ... GROUP BY ... HAVING.
     */
    protected function buildSelectSql(string $select): string
    {
        $distinct = $this->distinct ? 'DISTINCT ' : '';
        $from = $this->quoteIdentifier($this->table);
        if ($this->tableAlias !== null && $this->tableAlias !== '') {
            $from .= ' AS ' . $this->quoteIdentifier($this->tableAlias);
        }

        $sql = "SELECT {$distinct}{$select} FROM {$from}";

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
        $sql .= $this->compileOrderLimitOffset();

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
            $setParts[] = $this->quoteIdentifier($cleanCol) . " = :{$paramName}";
            $updateParams[$paramName] = $val;
        }

        $this->assertSafeMutation('update');
        $sql = 'UPDATE ' . $this->quoteIdentifier($this->table) . ' SET ' . implode(', ', $setParts);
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
            $models[] = $this->hydrateRecord($record);
        }

        if (!empty($this->eagerLoads) && !empty($models)) {
            foreach ($this->eagerLoads as $relationName) {
                $this->eagerLoadRelationPath($models, explode('.', $relationName));
            }
        }

        return $models;
    }

    /**
     * Execute the query and return plain associative arrays (skips Model hydration).
     * Ideal for read-only lists, exports, and high-throughput API endpoints.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getArrays(): array
    {
        $db = $this->getDatabase();
        if (!$db) {
            return [];
        }

        $statement = $db->prepare($this->toSql());
        $this->bindQueryParams($statement, $this->params);

        $statement->execute();
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Alias for getArrays() — fast, unhydrated associative row arrays.
     *
     * @return array<int, array<string, mixed>>
     */
    public function raw(): array
    {
        return $this->getArrays();
    }

    /**
     * Convert a raw database row into a model instance.
     */
    protected function hydrateRecord(array $record): Model
    {
        $model = new $this->modelClass();
        if ($this->connection !== null && method_exists($model, 'setConnection')) {
            $model->setConnection($this->connection);
        }
        if (method_exists($model, 'setTable')) {
            $model->setTable($this->table);
        }
        $model->forceFill($record);
        return $model;
    }

    /**
     * Eager load a relation path such as "posts" or "posts.comments".
     *
     * @param Model[] $models
     * @param string[] $segments
     */
    protected function eagerLoadRelationPath(array $models, array $segments): void
    {
        if (empty($models) || empty($segments)) {
            return;
        }

        $relationName = array_shift($segments);
        if ($relationName === null || $relationName === '') {
            return;
        }

        $relation = null;
        foreach ($models as $model) {
            if (method_exists($model, $relationName)) {
                $candidate = $model->{$relationName}();
                if ($candidate instanceof \Ace\Relations\Relation) {
                    $relation = $candidate;
                    break;
                }
            }
        }

        if ($relation === null || !method_exists($relation, 'eagerLoad')) {
            return;
        }

        $relation->eagerLoad($models, $relationName);

        if (empty($segments)) {
            return;
        }

        $nested = [];
        foreach ($models as $model) {
            if (method_exists($model, 'getRelation')) {
                $loaded = $model->getRelation($relationName);
                if ($loaded instanceof Model) {
                    $nested[] = $loaded;
                } elseif (is_array($loaded)) {
                    foreach ($loaded as $item) {
                        if ($item instanceof Model) {
                            $nested[] = $item;
                        }
                    }
                }
            }
        }

        if (!empty($nested)) {
            $this->eagerLoadRelationPath($nested, $segments);
        }
    }

    /**
     * Stream query results one model at a time (low memory for large tables).
     *
     * @return \Generator<int, Model>
     */
    public function cursor(): \Generator
    {
        $db = $this->getDatabase();
        if (!$db) {
            return;
        }

        $statement = $db->prepare($this->toSql());
        $this->bindQueryParams($statement, $this->params);
        $statement->execute();

        while (($record = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            yield $this->hydrateRecord($record);
        }
    }

    /**
     * Chunk results using keyset pagination by primary key (stable for large tables).
     */
    public function chunkById(int $count, callable $callback, ?string $column = null): bool
    {
        if ($count < 1) {
            throw new \InvalidArgumentException('Chunk size must be at least 1.');
        }

        $column = $column ?? (new $this->modelClass())->primaryKey();
        $lastId = null;

        do {
            $query = clone $this;
            $query->orderBys = [];
            $query->limit = $count;
            $query->offset = null;

            if ($lastId !== null) {
                $query->where($column, '>', $lastId);
            }
            $query->orderBy($column, 'ASC');

            $items = $query->get();
            if (empty($items)) {
                return true;
            }

            if ($callback($items) === false) {
                return false;
            }

            $last = end($items);
            $lastId = $last instanceof Model ? ($last->raw($column) ?? $last->{$column}) : ($last[$column] ?? null);
        } while (count($items) === $count);

        return true;
    }

    /**
     * Lazily yield models in keyset-paginated chunks.
     *
     * @return \Generator<int, Model>
     */
    public function lazyById(int $chunkSize = 1000, ?string $column = null): \Generator
    {
        $column = $column ?? (new $this->modelClass())->primaryKey();
        $lastId = null;

        do {
            $query = clone $this;
            $query->orderBys = [];
            $query->limit = $chunkSize;
            $query->offset = null;

            if ($lastId !== null) {
                $query->where($column, '>', $lastId);
            }
            $query->orderBy($column, 'ASC');

            $items = $query->get();
            if (empty($items)) {
                return;
            }

            foreach ($items as $item) {
                yield $item;
            }

            $last = end($items);
            $lastId = $last instanceof Model ? ($last->raw($column) ?? $last->{$column}) : ($last[$column] ?? null);
        } while (count($items) === $chunkSize);
    }

    /**
     * Alias for lazyById() using the model's primary key.
     *
     * @return \Generator<int, Model>
     */
    public function lazy(int $chunkSize = 1000): \Generator
    {
        yield from $this->lazyById($chunkSize);
    }

    /**
     * Paginate the query results across multiple pages.
     *
     * @param int|null $perPage Number of items per page (null uses API configuration and request input)
     * @param int|null $page Current page number (null to auto-detect from request)
     * @param string|null $pageName Query parameter name for page number
     * @return Paginator
     */
    public function paginate(?int $perPage = null, ?int $page = null, ?string $pageName = null, ?int $maxPerPage = null): Paginator
    {
        $apiPagination = isset(Application::$app)
            ? (array) (Application::$app->config['api']['pagination'] ?? [])
            : [];
        $legacyPagination = isset(Application::$app)
            ? (array) (Application::$app->config['pagination'] ?? [])
            : [];
        $pagination = array_replace($legacyPagination, $apiPagination);
        $configuredMax = $pagination['max_per_page'] ?? 100;
        $defaultPerPage = max(1, (int) ($pagination['default_per_page'] ?? 15));
        $pageName ??= (string) ($pagination['page_parameter'] ?? 'page');
        $perPageParameter = (string) ($pagination['per_page_parameter'] ?? 'per_page');

        $request = isset(Application::$app) ? Application::$app->request : null;
        if ($perPage === null) {
            $requestedPerPage = $request?->query($perPageParameter, $_GET[$perPageParameter] ?? null)
                ?? ($_GET[$perPageParameter] ?? null);
            $perPage = is_numeric($requestedPerPage) ? (int) $requestedPerPage : $defaultPerPage;
        }

        $maxPerPage = $maxPerPage ?? (int) $configuredMax;
        $maxPerPage = max(1, $maxPerPage);
        $perPage = max(1, min($perPage, $maxPerPage));

        if ($page === null) {
            $rawPage = $request ? $request->query($pageName, 1) : ($_GET[$pageName] ?? 1);
            $page = is_numeric($rawPage) ? (int)$rawPage : 1;
        }

        // Calculate total count before applying limit/offset
        $total = $this->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $lastPage));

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
        $db = $this->getDatabase();
        if (!$db) {
            return false;
        }

        if (!empty($this->groupBys) || !empty($this->havings)) {
            return $this->count() > 0;
        }

        $sql = $this->buildSelectSql('1') . ' LIMIT 1';
        $statement = $db->prepare($sql);
        $this->bindQueryParams($statement, $this->params);
        $statement->execute();

        return $statement->fetchColumn() !== false;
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
            $sql = 'SELECT COUNT(*) FROM (' . $this->buildSelectSql('1') . ') AS ' . $this->quoteIdentifier('_ace_count');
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

        $this->assertSafeMutation('update');

        $setParts = [];
        foreach ($values as $col => $val) {
            $cleanCol = preg_replace('/[^a-zA-Z0-9_]/', '', $col);
            $paramName = 'upd_' . count($this->params) . '_' . $cleanCol;
            $setParts[] = $this->quoteIdentifier($cleanCol) . " = :$paramName";
            $this->params[$paramName] = $val;
        }

        $sql = 'UPDATE ' . $this->quoteIdentifier($this->table) . ' SET ' . implode(', ', $setParts);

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

        $this->assertSafeMutation('delete');

        if ($this->isModelSoftDelete() && !$this->forceDeleting) {
            $deletedAtCol = defined("{$this->modelClass}::DELETED_AT")
                ? constant("{$this->modelClass}::DELETED_AT")
                : 'deleted_at';
            return $this->update([$deletedAtCol => date('Y-m-d H:i:s')]);
        }

        $sql = 'DELETE FROM ' . $this->quoteIdentifier($this->table);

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
     * Quote a SQL identifier using the active connection's driver.
     */
    protected function quoteIdentifier(string $identifier): string
    {
        $driver = $this->getDatabase()?->getDriver() ?: 'mysql';
        return Database::quoteIdentifier($identifier, $driver);
    }

    /**
     * Wrap column or table.column with driver-safe identifier quotes.
     */
    public function wrapColumn(string $column): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9_.*]/', '', trim($column));
        if ($clean === '*') {
            return '*';
        }
        if (str_contains($clean, '.')) {
            [$tbl, $col] = explode('.', $clean, 2);
            return $col === '*'
                ? $this->quoteIdentifier($tbl) . '.*'
                : $this->quoteIdentifier($tbl) . '.' . $this->quoteIdentifier($col);
        }
        return $this->quoteIdentifier($clean);
    }

    /**
     * Wrap a SELECT column with optional "column AS alias" support.
     */
    protected function wrapSelectColumn(string $column): string
    {
        $trimmed = trim($column);
        if (preg_match('/^([A-Za-z0-9_.*]+)\s+as\s+([A-Za-z_][A-Za-z0-9_]*)$/i', $trimmed, $m)) {
            return $this->wrapColumn($m[1]) . ' AS ' . $this->quoteIdentifier($m[2]);
        }
        return $this->wrapColumn($trimmed);
    }

    /**
     * Compile WHERE and OR WHERE conditions into SQL string.
     */
    protected function compileWheres(): string
    {
        $softDeleteClause = null;
        if ($this->isModelSoftDelete()) {
            $deletedAtCol = defined("{$this->modelClass}::DELETED_AT")
                ? constant("{$this->modelClass}::DELETED_AT")
                : 'deleted_at';
            $tableRef = $this->tableAlias !== null && $this->tableAlias !== '' ? $this->tableAlias : $this->table;
            $wrappedCol = $this->quoteIdentifier($tableRef) . '.' . $this->quoteIdentifier($deletedAtCol);

            if ($this->onlyTrashed) {
                $softDeleteClause = "{$wrappedCol} IS NOT NULL";
            } elseif (!$this->withTrashed) {
                $softDeleteClause = "{$wrappedCol} IS NULL";
            }
        }

        $whereClause = $this->compileConditionSequence($this->conditions);

        if ($softDeleteClause !== null) {
            $whereClause = $whereClause !== ''
                ? '(' . $whereClause . ') AND ' . $softDeleteClause
                : $softDeleteClause;
        }

        return $whereClause;
    }

    /**
     * Compile an ordered list of AND/OR conditions into SQL preserving grouping.
     * Simple "AND block followed by trailing ORs" keeps the compact legacy format.
     */
    protected function compileConditionSequence(array $conditions): string
    {
        if (empty($conditions)) {
            return '';
        }

        $startsWithAnd = $conditions[0]['boolean'] === 'AND';
        $andParts = [];
        $orParts = [];
        $andAfterOr = false;
        $seenOr = false;

        foreach ($conditions as $condition) {
            if ($condition['boolean'] === 'OR') {
                $seenOr = true;
                $orParts[] = $condition['sql'];
            } else {
                if ($seenOr) {
                    $andAfterOr = true;
                }
                $andParts[] = $condition['sql'];
            }
        }

        if ($startsWithAnd && !$andAfterOr) {
            $clause = '(' . implode(' AND ', $andParts) . ')';
            if (!empty($orParts)) {
                $clause .= ' OR ' . implode(' OR ', $orParts);
            }
            return $clause;
        }

        $expr = $conditions[0]['sql'];
        $count = count($conditions);
        for ($i = 1; $i < $count; $i++) {
            $op = $conditions[$i]['boolean'] === 'OR' ? 'OR' : 'AND';
            $expr = '(' . $expr . ' ' . $op . ' ' . $conditions[$i]['sql'] . ')';
        }

        return $expr;
    }

    /**
     * Flexibly parse 2-argument or 3-argument WHERE calls.
     */
    protected function resolveWhereArgs(int $numArgs, mixed $arg2, mixed $arg3): array
    {
        if ($numArgs <= 2) {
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
