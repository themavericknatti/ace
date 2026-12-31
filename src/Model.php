<?php

namespace Ace;

use Ace\Exceptions\ModelNotFoundException;
use Ace\Schema\Blueprint;
use Ace\Schema\SchemaDiff;

#[\AllowDynamicProperties]
abstract class Model implements \ArrayAccess, \IteratorAggregate, \JsonSerializable
{
    public const RULE_REQUIRED = 'required';
    public const RULE_EMAIL = 'email';
    public const RULE_MIN = 'min';
    public const RULE_MAX = 'max';
    public const RULE_MATCH = 'match';
    public const RULE_UNIQUE = 'unique';
    public const RULE_EXISTS = 'exists';
    public const RULE_DATE = 'date';
    public const RULE_NUMERIC = 'numeric';
    public const RULE_INTEGER = 'integer';
    public const RULE_DECIMAL = 'decimal';
    public const RULE_IN = 'in';
    public const RULE_BOOLEAN = 'boolean';
    public const RULE_URL = 'url';
    public const RULE_CONFIRMED = 'confirmed';

    protected array $attributes = [];
    protected array $originalAttributes = [];
    protected bool $exists = false;
    protected array $relationCache = [];
    public array $errors = [];

    /**
     * Named database connection partition for this model (null for default).
     */
    protected ?string $connection = null;

    /**
     * Dynamic table name or partition for this model instance (null to use static tableName()).
     */
    protected ?string $table = null;

    // =========================================================================
    // Guard Configuration — Override in child models
    // =========================================================================

    /**
     * Fields that ARE allowed for mass assignment.
     * If non-empty, only these fields pass through loadData/fill/create.
     * Leave empty to allow all fields (except $guarded).
     */
    protected array $fillable = [];

    /**
     * Fields that are NEVER mass-assignable.
     * Always blocked from loadData/fill/create even if $fillable is empty.
     */
    protected array $guarded = [];

    /**
     * Fields that skip input sanitization on save.
     * Use for rich-text / HTML editor columns (e.g. 'body', 'bio_html').
     */
    protected array $rawFields = [];

    /**
     * Whether the input guard is enabled (auto-sanitize on save).
     * Set to false in a model to disable automatic sanitization.
     */
    protected bool $inputGuarded = true;

    /**
     * Indicates if the model should be automatically timestamped (created_at, updated_at).
     */
    public bool $timestamps = true;

    /**
     * The name of the "created at" column.
     */
    public const CREATED_AT = 'created_at';

    /**
     * The name of the "updated at" column.
     */
    public const UPDATED_AT = 'updated_at';

    /**
     * Whether soft deletes are enabled for this model.
     */
    protected bool $softDelete = false;

    /**
     * The name of the "deleted at" column.
     */
    public const DELETED_AT = 'deleted_at';

    /**
     * Attributes that should be hidden for serialization (e.g. password, remember_token).
     */
    protected array $hidden = [];

    /**
     * Attributes that should be visible for serialization.
     */
    protected array $visible = [];

    /**
     * Attribute type casts, e.g. ['id' => 'int', 'is_active' => 'bool', 'meta' => 'json'].
     */
    protected array $casts = [];

    /** @var array<string, Blueprint|false> cached model schema blueprints */
    protected static array $schemaBlueprintCache = [];

    /**
     * Execute a callback within a database transaction.
     */
    public static function transaction(callable $callback): mixed
    {
        $db = Application::$app->db;
        if (!$db) {
            throw new \Exception("Database connection not established.");
        }
        return $db->transaction($callback);
    }

    /**
     * Start a new fluent query builder instance for the model
     */
    public static function query(): QueryBuilder
    {
        $qb = new QueryBuilder(static::class);
        $dummy = new static();
        if ($dummy->connection !== null) {
            $qb->onConnection($dummy->connection);
        }
        if ($dummy->table !== null) {
            $qb->from($dummy->table);
        }
        return $qb;
    }

    /**
     * Start a query on a specific database connection partition.
     *
     * Example:
     *   User::onConnection('tenant_db')->where('active', 1)->get();
     */
    public static function onConnection(string $connection): QueryBuilder
    {
        return static::query()->onConnection($connection);
    }

    /**
     * Start a query on a dynamically partitioned table.
     *
     * Example:
     *   Log::partition('2026_q1')->where('level', 'error')->get();
     */
    public static function partition(string $partition): QueryBuilder
    {
        $base = static::tableName();
        $targetTable = str_contains($partition, $base) ? $partition : "{$base}_{$partition}";
        return static::query()->from($targetTable);
    }

    /**
     * Start a query explicitly targeting a custom or legacy table name.
     */
    public static function onTable(string $table): QueryBuilder
    {
        return static::query()->from($table);
    }

    /**
     * Get the database connection partition name for this model instance.
     */
    public function getConnection(): ?string
    {
        return $this->connection;
    }

    /**
     * Set the database connection partition for this model instance.
     */
    public function setConnection(?string $connection): static
    {
        $this->connection = $connection;
        return $this;
    }

    /**
     * Get the resolved table name for this model instance.
     */
    public function getTable(): string
    {
        return $this->table ?? static::tableName();
    }

    /**
     * Set the dynamic table name for this model instance.
     */
    public function setTable(string $table): static
    {
        $this->table = $table;
        return $this;
    }

    /**
     * Start a query builder including soft-deleted records.
     */
    public static function withTrashed(): QueryBuilder
    {
        return static::query()->withTrashed();
    }

    /**
     * Start a query builder only returning soft-deleted records.
     */
    public static function onlyTrashed(): QueryBuilder
    {
        return static::query()->onlyTrashed();
    }

    abstract public static function tableName(): string;
    abstract public function primaryKey(): string;
    abstract public function rules(): array;

    /**
     * Get class attributes dynamically mapping to DB table columns if not overridden
     */
    public function attributes(): array
    {
        return [];
    }

    public function __get(string $name): mixed
    {
        if (array_key_exists($name, $this->relationCache)) {
            return $this->relationCache[$name];
        }
        if (array_key_exists($name, $this->attributes)) {
            return $this->castValue($name, $this->attributes[$name]);
        }

        // Dynamically resolve relationship methods if defined (e.g. $user->posts)
        if (method_exists($this, $name)) {
            $relation = $this->{$name}();
            if ($relation instanceof \Ace\Relations\Relation) {
                $results = $relation->getResults();
                $this->relationCache[$name] = $results;
                return $results;
            }
            $this->relationCache[$name] = $relation;
            return $relation;
        }

        return null;

    }

    public function __set(string $name, mixed $value): void
    {
        $this->attributes[$name] = $value;
    }

    public function __isset(string $name): bool
    {
        return isset($this->relationCache[$name]) || isset($this->attributes[$name]) || method_exists($this, $name);
    }

    /**
     * Whether an attribute exists, including attributes whose value is null.
     */
    public function hasAttribute(string $name): bool
    {
        return array_key_exists($name, $this->attributes);
    }

    /**
     * Get a cached relation value if it was eager-loaded, otherwise the default.
     */
    public function getRelation(string $name, mixed $default = null): mixed
    {
        return array_key_exists($name, $this->relationCache) ? $this->relationCache[$name] : $default;
    }

    /**
     * Whether a relation has been loaded into this model instance.
     */
    public function relationLoaded(string $name): bool
    {
        return array_key_exists($name, $this->relationCache);
    }

    public function __unset(string $name): void
    {
        unset($this->attributes[$name]);
        unset($this->relationCache[$name]);
    }

    public function setRelation(string $name, mixed $value): static
    {
        $this->relationCache[$name] = $value;
        return $this;
    }

    // =========================================================================
    // ArrayAccess, Countable, IteratorAggregate & JsonSerializable Implementation
    // Allows $model['property'] syntax alongside $model->property
    // =========================================================================

    public function offsetExists(mixed $offset): bool
    {
        return $this->__isset((string) $offset) || isset($this->{(string) $offset});
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->__get((string) $offset);
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->__set((string) $offset, $value);
    }

    public function offsetUnset(mixed $offset): void
    {
        $this->__unset((string) $offset);
    }

    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->attributes);
    }

    public function jsonSerialize(): mixed
    {
        return method_exists($this, 'toArray') ? $this->toArray() : $this->attributes;
    }

    // =========================================================================
    // Output Guard — Safe / Raw Access
    // =========================================================================

    /**
     * Get an attribute value escaped for safe HTML output.
     *
     *   <p><?= $user->safe('name') ?></p>
     */
    public function safe(string $key): string
    {
        return Guard::output($this->attributes[$key] ?? null);
    }

    /**
     * Get an attribute value with NO escaping (raw database value).
     * Use only when you explicitly trust the content (e.g. rendering rich HTML).
     *
     *   <div><?= $post->raw('body') ?></div>
     */
    public function raw(string $key): mixed
    {
        return $this->attributes[$key] ?? null;
    }

    // =========================================================================
    // Data Loading with Mass Assignment Guard
    // =========================================================================

    /**
     * Populate model attributes from request/array data.
     * Applies mass-assignment guard ($fillable / $guarded).
     */
    public function loadData(array $data): void
    {
        $data = Guard::filterMassAssignment($data, $this->fillable, $this->guarded);

        foreach ($data as $key => $value) {
            $this->{$key} = $value;
        }
    }

    /**
     * Force-populate model attributes from database records, bypassing mass-assignment guard.
     */
    public function forceFill(array $data): static
    {
        foreach ($data as $key => $value) {
            $this->attributes[$key] = $value;
        }
        $this->originalAttributes = $this->attributes;
        $this->exists = true;
        return $this;
    }

    public function isDirty(array|string|null $attributes = null): bool
    {
        if ($attributes === null) {
            return $this->getDirty() !== [];
        }
        foreach ((array)$attributes as $attribute) {
            if (array_key_exists($attribute, $this->attributes)
                && (!array_key_exists($attribute, $this->originalAttributes)
                    || $this->attributes[$attribute] !== $this->originalAttributes[$attribute])) {
                return true;
            }
        }
        return false;
    }

    public function getDirty(): array
    {
        $dirty = [];
        foreach ($this->attributes as $key => $value) {
            if (!array_key_exists($key, $this->originalAttributes)
                || $value !== $this->originalAttributes[$key]) {
                $dirty[$key] = $value;
            }
        }
        return $dirty;
    }

    public function syncOriginal(): static
    {
        $this->originalAttributes = $this->attributes;
        $this->exists = true;
        return $this;
    }

    /**
     * Perform validations defined in model rules
     */
    public function validate(): bool
    {
        $this->errors = [];

        // Schema-derived rules are merged with explicit model rules
        // (explicit rules per attribute take precedence).
        $allRules = $this->schemaRules();
        foreach ($this->rules() as $attribute => $ruleSet) {
            $allRules[$attribute] = $ruleSet;
        }

        foreach ($allRules as $attribute => $rules) {
            $value = $this->{$attribute} ?? null;

            if (is_string($rules)) {
                $rules = explode('|', $rules);
            }
            
            foreach ($rules as $rule) {
                $ruleName = $rule;
                $ruleData = [];
                
                if (is_string($rule)) {
                    if (str_contains($rule, ':')) {
                        [$name, $paramStr] = explode(':', $rule, 2);
                        $ruleName = $name;
                        
                        if ($ruleName === self::RULE_MIN) {
                            $ruleData = ['min' => (int)$paramStr];
                        } elseif ($ruleName === self::RULE_MAX) {
                            $ruleData = ['max' => (int)$paramStr];
                        } elseif ($ruleName === self::RULE_MATCH) {
                            $ruleData = ['match' => $paramStr];
                        } elseif ($ruleName === self::RULE_UNIQUE) {
                            $parts = explode(',', $paramStr);
                            $ruleData = [
                                'table' => $parts[0],
                                'column' => $parts[1] ?? $attribute
                            ];
                        } elseif ($ruleName === self::RULE_EXISTS) {
                            $parts = explode(',', $paramStr);
                            $ruleData = [
                                'table' => $parts[0],
                                'column' => $parts[1] ?? 'id'
                            ];
                        } elseif ($ruleName === self::RULE_IN) {
                            $ruleData = ['values' => explode(',', $paramStr)];
                        }
                    }
                } elseif (is_array($rule)) {
                    $ruleName = $rule[0];
                    $ruleData = $rule;
                }

                if ($ruleName === self::RULE_REQUIRED && (is_null($value) || $value === '')) {
                    $this->addErrorForRule($attribute, self::RULE_REQUIRED);
                }

                if ($ruleName === self::RULE_EMAIL && !empty($value) && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    $this->addErrorForRule($attribute, self::RULE_EMAIL);
                }

                if ($ruleName === self::RULE_MIN && !empty($value) && strlen((string)$value) < ($ruleData['min'] ?? 0)) {
                    $this->addErrorForRule($attribute, self::RULE_MIN, $ruleData);
                }

                if ($ruleName === self::RULE_MAX && !empty($value) && strlen((string)$value) > ($ruleData['max'] ?? INF)) {
                    $this->addErrorForRule($attribute, self::RULE_MAX, $ruleData);
                }

                if ($ruleName === self::RULE_MATCH && $value !== $this->{$ruleData['match'] ?? ''}) {
                    $ruleData['matchLabel'] = $ruleData['match'] ?? '';
                    $this->addErrorForRule($attribute, self::RULE_MATCH, $ruleData);
                }

                if ($ruleName === self::RULE_UNIQUE && !empty($value)) {
                    $tableName = $ruleData['table'] ?? null;
                    if (!$tableName) {
                        $className = $ruleData['class'] ?? static::class;
                        $tableName = $className::tableName();
                    }
                    $uniqueAttr = $ruleData['column'] ?? $ruleData['attribute'] ?? $attribute;
                    $db = Application::$app->db;

                    if ($db) {
                        $driver = $db->getDriver();
                        $qs = static fn(string $id): string => Database::quoteIdentifier(preg_replace('/[^A-Za-z0-9_]/', '', $id), $driver);
                        $sql = 'SELECT * FROM ' . $qs($tableName) . ' WHERE ' . $qs($uniqueAttr) . " = :{$uniqueAttr}";
                        $params = [":$uniqueAttr" => $value];

                        $pk = $this->primaryKey();
                        $pkValue = $this->{$pk} ?? null;
                        if (!empty($pkValue)) {
                            $sql .= ' AND ' . $qs($pk) . ' != :pk_val';
                            $params[":pk_val"] = $pkValue;
                        }

                        $statement = $db->prepare($sql);
                        $statement->execute($params);
                        if ($statement->fetch()) {
                            $this->addErrorForRule($attribute, self::RULE_UNIQUE, ['field' => $attribute]);
                        }
                    }
                }

                if ($ruleName === self::RULE_EXISTS && !empty($value)) {
                    $existsTable = $ruleData['table'] ?? null;
                    $existsColumn = $ruleData['column'] ?? 'id';
                    $db = Application::$app->db;

                    if ($db && $existsTable) {
                        $driver = $db->getDriver();
                        $qs = static fn(string $id): string => Database::quoteIdentifier(preg_replace('/[^A-Za-z0-9_]/', '', $id), $driver);
                        $stmt = $db->prepare(
                            'SELECT 1 FROM ' . $qs($existsTable) . ' WHERE ' . $qs($existsColumn) . ' = :val LIMIT 1'
                        );
                        $stmt->execute([':val' => $value]);
                        if (!$stmt->fetch()) {
                            $this->addErrorForRule($attribute, self::RULE_EXISTS, [
                                'table' => $existsTable,
                                'column' => $existsColumn
                            ]);
                        }
                    }
                }

                if ($ruleName === self::RULE_DATE && !empty($value)) {
                    if (strtotime($value) === false) {
                        $this->addErrorForRule($attribute, self::RULE_DATE);
                    }
                }

                if ($ruleName === self::RULE_NUMERIC && $value !== null && $value !== '' && !Validator::isNumericValue($value)) {
                    $this->addErrorForRule($attribute, self::RULE_NUMERIC);
                }

                if (($ruleName === self::RULE_INTEGER || $ruleName === 'int') && $value !== null && $value !== '' && !Validator::isIntegerValue($value)) {
                    $this->addErrorForRule($attribute, self::RULE_INTEGER);
                }

                if ($ruleName === self::RULE_DECIMAL && $value !== null && $value !== '' && !Validator::isDecimalValue($value)) {
                    $this->addErrorForRule($attribute, self::RULE_DECIMAL);
                }

                if ($ruleName === self::RULE_IN && !empty($value)) {
                    $allowed = $ruleData['values'] ?? [];
                    if (!in_array($value, $allowed, true)) {
                        $this->addErrorForRule($attribute, self::RULE_IN, [
                            'values' => implode(', ', $allowed)
                        ]);
                    }
                }

                if ($ruleName === self::RULE_BOOLEAN) {
                    $acceptable = [true, false, 0, 1, '0', '1', 'true', 'false'];
                    if (!in_array($value, $acceptable, true)) {
                        $this->addErrorForRule($attribute, self::RULE_BOOLEAN);
                    }
                }

                if ($ruleName === self::RULE_URL && !empty($value) && !filter_var($value, FILTER_VALIDATE_URL)) {
                    $this->addErrorForRule($attribute, self::RULE_URL);
                }

                if ($ruleName === self::RULE_CONFIRMED) {
                    $confirmValue = $this->{$attribute . '_confirmation'} ?? $this->{$attribute . 'Confirm'} ?? null;
                    if ($value !== $confirmValue) {
                        $this->addErrorForRule($attribute, self::RULE_CONFIRMED);
                    }
                }
            }
        }

        return empty($this->errors);
    }

    /**
     * Add standard or custom error messages
     */
    private function addErrorForRule(string $attribute, string $ruleName, array $params = []): void
    {
        $message = $this->errorMessages()[$ruleName] ?? '';
        foreach ($params as $key => $value) {
            $message = str_replace("{{$key}}", $value, $message);
        }
        $this->errors[$attribute][] = $message;
    }

    public function addError(string $attribute, string $message): void
    {
        $this->errors[$attribute][] = $message;
    }

    public function hasError(string $attribute): bool
    {
        return !empty($this->errors[$attribute]);
    }

    public function hasErrors(?string $attribute = null): bool
    {
        if ($attribute !== null) {
            return !empty($this->errors[$attribute]);
        }
        return !empty($this->errors);
    }

    public function getFirstError(string $attribute): string
    {
        return $this->errors[$attribute][0] ?? '';
    }

    /**
     * Get all validation errors grouped by attribute.
     *
     * @return array
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * Get only the first validation error for each attribute.
     *
     * @return array An associative array of [attribute => firstError]
     */
    public function getFirstErrors(): array
    {
        $firstErrors = [];
        foreach ($this->errors as $attribute => $messages) {
            if (!empty($messages)) {
                $firstErrors[$attribute] = $messages[0];
            }
        }
        return $firstErrors;
    }

    /**
     * Get a flat list of all validation error messages.
     *
     * @return array A flat indexed array of all error message strings
     */
    public function getErrorMessages(): array
    {
        $messages = [];
        foreach ($this->errors as $attributeErrors) {
            foreach ($attributeErrors as $message) {
                $messages[] = $message;
            }
        }
        return $messages;
    }

    private function errorMessages(): array
    {
        return [
            self::RULE_REQUIRED => 'This field is required',
            self::RULE_EMAIL => 'This field must be a valid email address',
            self::RULE_MIN => 'Min length of this field must be {min}',
            self::RULE_MAX => 'Max length of this field must be {max}',
            self::RULE_MATCH => 'This field must be the same as {matchLabel}',
            self::RULE_UNIQUE => 'Record with this {field} already exists',
            self::RULE_EXISTS => 'The selected {column} does not exist in {table}',
            self::RULE_DATE => 'This field must be a valid date',
            self::RULE_NUMERIC => 'This field must be a number',
            self::RULE_INTEGER => 'This field must be an integer',
            self::RULE_DECIMAL => 'This field must be a decimal number',
            self::RULE_IN => 'This field must be one of: {values}',
            self::RULE_BOOLEAN => 'This field must be true or false',
            self::RULE_URL => 'This field must be a valid URL',
            self::RULE_CONFIRMED => 'The confirmation does not match',
        ];
    }

    /**
     * Active Record Save (Insert or Update)
     */
    public function save(): bool
    {
        $tableName = $this->getTable();
        $primaryKey = $this->primaryKey();
        $db = Database::connection($this->connection);

        if (!$db) {
            return false;
        }

        // Get table columns to filter attributes (schema > declared > DB introspection)
        $columns = $this->attributes();
        if (empty($columns)) {
            $columns = static::schemaColumnNames();
        }
        if (empty($columns)) {
            $columns = $db->getTableColumns($tableName);
        }

        $pkValue = $this->{$primaryKey} ?? null;
        $isInsert = empty($pkValue);

        if (!$isInsert && !$this->exists) {
            // Only probe the database when a primary key was set manually on a
            // fresh model instance; hydrated models already know they exist.
            $driver = $db->getDriver();
            $qt = Database::quoteIdentifier($tableName, $driver);
            $qpk = Database::quoteIdentifier($primaryKey, $driver);
            $stmtExists = $db->prepare("SELECT 1 FROM {$qt} WHERE {$qpk} = :pk_val LIMIT 1");
            $stmtExists->execute([':pk_val' => $pkValue]);
            if ($stmtExists->fetchColumn() === false) {
                $isInsert = true;
            }
        }

        // Automatic timestamps management (created_at, updated_at)
        if ($this->timestamps) {
            $now = date('Y-m-d H:i:s');
            if ($isInsert && in_array(static::CREATED_AT, $columns) && empty($this->attributes[static::CREATED_AT])) {
                $this->attributes[static::CREATED_AT] = $now;
            }
            if (in_array(static::UPDATED_AT, $columns)) {
                $this->attributes[static::UPDATED_AT] = $now;
            }
        }

        $saveData = [];
        foreach ($columns as $column) {
            if ($column === $primaryKey && empty($this->{$primaryKey})) {
                continue; // Skip primary key on insert
            }
            if (array_key_exists($column, $this->attributes)) {
                if ($isInsert || $this->isDirty($column) || $column === static::UPDATED_AT) {
                    $saveData[$column] = $this->prepareCastForStorage($column, $this->attributes[$column]);
                }
            }
        }

        // Input Guard: sanitize values before storage
        if ($this->inputGuarded) {
            $saveData = Guard::sanitizeAttributes($saveData, $this->rawFields);
        }

        $driver = $db->getDriver();
        $qt = Database::quoteIdentifier($tableName, $driver);

        if ($isInsert) {
            // INSERT record
            $fields = array_keys($saveData);
            $placeholders = array_map(fn($f) => ":$f", $fields);

            $sql = "INSERT INTO {$qt} (" .
                implode(',', array_map(fn($f) => Database::quoteIdentifier($f, $driver), $fields)) .
                ") VALUES (" .
                implode(',', $placeholders) . ")";

            $statement = $db->prepare($sql);
            foreach ($saveData as $key => $value) {
                $statement->bindValue(":$key", $value);
            }

            if ($statement->execute()) {
                $lastId = $db->pdo->lastInsertId();
                if (!empty($lastId) && $lastId != 0) {
                    $this->{$primaryKey} = $lastId;
                }
                $this->syncOriginal();
                return true;
            }
        } else {
            // UPDATE record
            if (empty($saveData)) {
                $this->syncOriginal();
                return true;
            }
            $fields = array_keys($saveData);
            $setStatements = array_map(fn($f) => Database::quoteIdentifier($f, $driver) . " = :$f", $fields);

            $sql = "UPDATE {$qt} SET " .
                implode(',', $setStatements) .
                " WHERE " . Database::quoteIdentifier($primaryKey, $driver) . " = :pk_val";

            $statement = $db->prepare($sql);
            foreach ($saveData as $key => $value) {
                $statement->bindValue(":$key", $value);
            }
            $statement->bindValue(':pk_val', $pkValue);

            $executed = $statement->execute();
            if ($executed) {
                $this->syncOriginal();
            }
            return $executed;
        }

        return false;
    }

    /**
     * Batch-insert multiple rows using multi-row INSERT statements inside a transaction.
     * Much faster than calling create()/save() in a loop.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param int $chunkSize Maximum rows per INSERT statement
     * @return int Total number of inserted rows
     */
    public static function insertMany(array $rows, int $chunkSize = 500): int
    {
        if (empty($rows)) {
            return 0;
        }

        $model = new static();
        $db = Database::connection($model->connection);
        if (!$db) {
            return 0;
        }

        $tableName = $model->getTable();
        $driver = $db->getDriver();
        $qt = Database::quoteIdentifier($tableName, $driver);

        $tableColumns = $model->attributes();
        if (empty($tableColumns)) {
            $tableColumns = static::schemaColumnNames();
        }
        if (empty($tableColumns)) {
            $tableColumns = $db->getTableColumns($tableName);
        }

        $now = date('Y-m-d H:i:s');
        $hasCreatedAt = $model->timestamps && in_array(static::CREATED_AT, $tableColumns, true);
        $hasUpdatedAt = $model->timestamps && in_array(static::UPDATED_AT, $tableColumns, true);

        $preparedRows = [];
        $allFields = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $filtered = Guard::filterMassAssignment($row, $model->fillable, $model->guarded);
            if ($hasCreatedAt && !array_key_exists(static::CREATED_AT, $filtered)) {
                $filtered[static::CREATED_AT] = $now;
            }
            if ($hasUpdatedAt && !array_key_exists(static::UPDATED_AT, $filtered)) {
                $filtered[static::UPDATED_AT] = $now;
            }
            if (!empty($tableColumns)) {
                $filtered = array_intersect_key($filtered, array_flip($tableColumns));
            }
            if ($model->inputGuarded) {
                $filtered = Guard::sanitizeAttributes($filtered, $model->rawFields);
            }
            foreach ($filtered as $col => $val) {
                $filtered[$col] = $model->prepareCastForStorage($col, $val);
                $allFields[$col] = true;
            }
            if (!empty($filtered)) {
                $preparedRows[] = $filtered;
            }
        }

        if (empty($preparedRows) || empty($allFields)) {
            return 0;
        }

        $fields = array_keys($allFields);
        $quotedFields = implode(',', array_map(fn($f) => Database::quoteIdentifier($f, $driver), $fields));
        $rowPlaceholder = '(' . implode(',', array_fill(0, count($fields), '?')) . ')';
        $safeChunk = max(1, $chunkSize);

        return (int) $db->transaction(function () use ($db, $qt, $quotedFields, $rowPlaceholder, $fields, $preparedRows, $safeChunk): int {
            $inserted = 0;
            foreach (array_chunk($preparedRows, $safeChunk) as $chunk) {
                $valuesSql = implode(',', array_fill(0, count($chunk), $rowPlaceholder));
                $sql = "INSERT INTO {$qt} ({$quotedFields}) VALUES {$valuesSql}";
                $params = [];
                foreach ($chunk as $row) {
                    foreach ($fields as $field) {
                        $params[] = $row[$field] ?? null;
                    }
                }
                $statement = $db->prepare($sql);
                $statement->execute($params);
                $inserted += $statement->rowCount();
            }
            return $inserted;
        });
    }

    /**
     * Active Record Find Single Record
     */
    public static function findOne(array $where): ?static
    {
        $query = static::query();
        foreach ($where as $column => $value) {
            $query->where((string)$column, $value);
        }
        $records = $query->limit(1)->get();
        return $records[0] ?? null;
    }

    /**
     * Active Record Find Multiple Records
     */
    public static function find(array $where = [], array $options = []): array
    {
        $query = static::query();
        foreach ($where as $column => $value) {
            $query->where((string)$column, $value);
        }
        if (!empty($options['order_by'])) {
            $orderParts = explode(' ', trim((string)$options['order_by']));
            $orderDir = (isset($orderParts[1]) && strtoupper(trim($orderParts[1])) === 'DESC') ? 'DESC' : 'ASC';
            $query->orderBy($orderParts[0], $orderDir);
        }
        if (isset($options['limit'])) {
            $query->limit((int)$options['limit']);
        }
        if (isset($options['offset'])) {
            $query->offset((int)$options['offset']);
        }
        return $query->get();
    }

    public static function all(): array
    {
        return static::find();
    }

    // =========================================================================
    // Find-or-Fail Methods
    // =========================================================================

    /**
     * Find a record by primary key or throw ModelNotFoundException.
     *
     * @throws ModelNotFoundException
     */
    public static function findOrFail(mixed $id): static
    {
        $model = new static();
        $pk = $model->primaryKey();
        $record = static::findOne([$pk => $id]);

        if (!$record) {
            throw new ModelNotFoundException(static::class, $id);
        }

        return $record;
    }

    /**
     * Find the first record matching conditions or throw ModelNotFoundException.
     *
     * @throws ModelNotFoundException
     */
    public static function firstOrFail(array $where): static
    {
        $record = static::findOne($where);

        if (!$record) {
            throw new ModelNotFoundException(static::class);
        }

        return $record;
    }

    // =========================================================================
    // Convenient Finders
    // =========================================================================

    /**
     * Find records where a single column matches a value.
     *
     *   User::findBy('email', 'john@example.com');
     */
    public static function findBy(string $column, mixed $value): array
    {
        return static::find([$column => $value]);
    }

    /**
     * Check if any record exists matching the given conditions.
     *
     *   if (User::exists(['email' => $email])) { ... }
     */
    public static function exists(array $where): bool
    {
        return static::count($where) > 0;
    }

    /**
     * Get the latest records, ordered by a column (default: primary key).
     *
     *   Post::latest();               // ORDER BY id DESC
     *   Post::latest('created_at');    // ORDER BY created_at DESC
     */
    public static function latest(?string $column = null, ?int $limit = null): array
    {
        $model = new static();
        $col = $column ?? $model->primaryKey();
        $options = ['order_by' => "{$col} DESC"];
        if ($limit !== null) {
            $options['limit'] = $limit;
        }
        return static::find([], $options);
    }

    /**
     * Get the oldest records, ordered by a column ascending.
     *
     *   Post::oldest('created_at');
     */
    public static function oldest(?string $column = null, ?int $limit = null): array
    {
        $model = new static();
        $col = $column ?? $model->primaryKey();
        $options = ['order_by' => "{$col} ASC"];
        if ($limit !== null) {
            $options['limit'] = $limit;
        }
        return static::find([], $options);
    }

    /**
     * Pluck a single column's values from matching records.
     *
     *   $emails = User::pluck('email');                      // ['a@b.com', 'c@d.com']
     *   $map    = User::pluck('email', 'id');                // [1 => 'a@b.com', 2 => 'c@d.com']
     */
    public static function pluck(string $column, ?string $keyColumn = null, array $where = []): array
    {
        $records = static::find($where);
        $result = [];

        foreach ($records as $record) {
            if ($keyColumn !== null) {
                $result[$record->{$keyColumn}] = $record->{$column};
            } else {
                $result[] = $record->{$column};
            }
        }

        return $result;
    }

    // =========================================================================
    // Static Factory Methods
    // =========================================================================

    /**
     * Create a new record and persist it immediately.
     *
     *   $user = User::create(['name' => 'John', 'email' => 'john@example.com']);
     */
    public static function create(array $data): static
    {
        $model = new static();
        $model->loadData($data);
        $model->save();
        return $model;
    }

    /**
     * Find the first record matching attributes, or create it.
     *
     *   $user = User::firstOrCreate(
     *       ['email' => 'john@example.com'],       // search by
     *       ['name' => 'John Doe']                  // extra data for creation
     *   );
     */
    public static function firstOrCreate(array $where, array $extra = []): static
    {
        $existing = static::findOne($where);

        if ($existing) {
            return $existing;
        }

        return static::create(array_merge($where, $extra));
    }

    /**
     * Find and update or create if not found.
     *
     *   $user = User::updateOrCreate(
     *       ['email' => 'john@example.com'],       // search by
     *       ['name' => 'John Doe', 'role' => 'admin']  // data to update/set
     *   );
     */
    public static function updateOrCreate(array $where, array $data): static
    {
        $existing = static::findOne($where);

        if ($existing) {
            $existing->fill($data);
            $existing->save();
            return $existing;
        }

        return static::create(array_merge($where, $data));
    }

    /**
     * Delete record(s) by primary key.
     *
     *   User::destroy(1);
     *   User::destroy(1, 2, 3);
     *   User::destroy([1, 2, 3]);
     */
    public static function destroy(mixed ...$ids): int
    {
        $ids = is_array($ids[0] ?? null) ? $ids[0] : $ids;
        $deleted = 0;

        foreach ($ids as $id) {
            try {
                $model = static::findOrFail($id);
                if ($model->delete()) {
                    $deleted++;
                }
            } catch (ModelNotFoundException) {
                // Skip missing records
            }
        }

        return $deleted;
    }

    // =========================================================================
    // Instance Helpers
    // =========================================================================

    /**
     * Mass-assign attributes (without saving).
     *
     *   $user->fill(['name' => 'Jane', 'email' => 'jane@example.com']);
     */
    public function fill(array $data): static
    {
        $data = Guard::filterMassAssignment($data, $this->fillable, $this->guarded);

        foreach ($data as $key => $value) {
            $this->{$key} = $value;
        }
        return $this;
    }

    /**
     * Mass-assign attributes and save immediately.
     *
     *   $user->update(['name' => 'Updated Name']);
     */
    public function update(array $data): bool
    {
        $this->fill($data);
        return $this->save();
    }

    /**
     * Reload the model's attributes from the database.
     *
     *   $user->fresh();  // Re-fetches from DB
     */
    public function fresh(): ?static
    {
        $pk = $this->primaryKey();
        $pkValue = $this->{$pk} ?? null;

        if (empty($pkValue)) {
            return null;
        }

        return static::findOne([$pk => $pkValue]);
    }

    /**
     * Reload this instance in-place from the database.
     *
     *   $user->refresh();  // Same instance, updated attributes
     */
    public function refresh(): static
    {
        $fresh = $this->fresh();

        if ($fresh) {
            $this->attributes = $fresh->attributes;
        }

        return $this;
    }

    /**
     * Convert the model's attributes to a plain array.
     *
     *   $array = $user->toArray();
     */
    public function toArray(): array
    {
        $attributes = $this->attributes;

        if (!empty($this->visible)) {
            $attributes = array_intersect_key($attributes, array_flip($this->visible));
        }

        if (!empty($this->hidden)) {
            foreach ($this->hidden as $key) {
                unset($attributes[$key]);
            }
        }

        foreach ($attributes as $key => $value) {
            $attributes[$key] = $this->castValue($key, $value);
        }

        return $attributes;
    }

    /**
     * Apply configured casts to an attribute value.
     */
    protected function castValue(string $name, mixed $value): mixed
    {
        $cast = $this->resolveCast($name);
        if ($cast === null || $value === null) {
            return $value;
        }

        $cast = strtolower((string) $cast);
        return match ($cast) {
            'int', 'integer' => (int) $value,
            'float', 'double', 'real' => (float) $value,
            'bool', 'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $value,
            'string' => (string) $value,
            'array', 'json', 'object' => is_array($value) || is_object($value)
                ? $value
                : (json_decode((string) $value, true) ?? []),
            'date', 'datetime', 'timestamp' => is_numeric($value)
                ? date('Y-m-d H:i:s', (int) $value)
                : (string) $value,
            default => $value,
        };
    }

    /**
     * Prepare a cast attribute for database storage.
     */
    protected function prepareCastForStorage(string $name, mixed $value): mixed
    {
        $cast = strtolower((string) ($this->resolveCast($name) ?? ''));
        if (in_array($cast, ['array', 'json', 'object'], true) && (is_array($value) || is_object($value))) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (in_array($cast, ['bool', 'boolean'], true) && is_bool($value)) {
            return $value ? 1 : 0;
        }
        return $value;
    }

    /**
     * Resolve an attribute cast: explicit $casts wins, then schema-derived cast.
     */
    protected function resolveCast(string $name): ?string
    {
        if (isset($this->casts[$name])) {
            return (string) $this->casts[$name];
        }
        $schemaCasts = static::schemaCasts();
        return isset($schemaCasts[$name]) ? $schemaCasts[$name] : null;
    }

    // =========================================================================
    // Schema Definition (optional) — single source of truth for table structure
    // =========================================================================

    /**
     * Override in models to declare the table schema:
     *
     *   public static function defineSchema(Blueprint $table): void
     *   {
     *       $table->id();
     *       $table->string('title', 200);
     *       $table->boolean('published')->default(false);
     *       $table->timestamps();
     *   }
     *
     * The schema is used by `php ace schema:check`, `php ace schema:sync`,
     * casts/validation derivation and `static::ensureSchema()`.
     */
    public static function defineSchema(Blueprint $table): void
    {
    }

    public static function hasSchemaDefinition(): bool
    {
        if (!method_exists(static::class, 'defineSchema')) {
            return false;
        }
        try {
            $method = new \ReflectionMethod(static::class, 'defineSchema');
            return $method->getDeclaringClass()->getName() !== self::class;
        } catch (\ReflectionException) {
            return false;
        }
    }

    /**
     * Build (and cache) the Blueprint declared by this model.
     */
    public static function schemaBlueprint(): ?Blueprint
    {
        if (!static::hasSchemaDefinition()) {
            return null;
        }

        $class = static::class;
        if (array_key_exists($class, static::$schemaBlueprintCache)) {
            $cached = static::$schemaBlueprintCache[$class];
            return $cached instanceof Blueprint ? $cached : null;
        }

        $blueprint = new Blueprint(static::tableName());
        static::defineSchema($blueprint);
        static::$schemaBlueprintCache[$class] = $blueprint;
        return $blueprint;
    }

    /**
     * @return string[]
     */
    public static function schemaColumnNames(): array
    {
        $blueprint = static::schemaBlueprint();
        return $blueprint ? $blueprint->columnNames() : [];
    }

    /**
     * Derive default casts from the model schema.
     *
     * @return array<string, string>
     */
    public static function schemaCasts(): array
    {
        $blueprint = static::schemaBlueprint();
        if (!$blueprint) {
            return [];
        }

        $casts = [];
        foreach ($blueprint->columns as $column) {
            if ($column->autoIncrement && $column->primary) {
                $casts[$column->name] = 'int';
                continue;
            }
            $casts[$column->name] = match ($column->kind()) {
                'integer' => 'int',
                'decimal', 'float' => 'float',
                'boolean' => 'bool',
                'json' => 'array',
                'datetime', 'date' => 'datetime',
                default => 'string',
            };
        }
        return $casts;
    }

    /**
     * Derive validation rules from the model schema.
     * Explicit rules() entries override these per attribute.
     *
     * @return array<string, string>
     */
    public static function schemaRules(): array
    {
        $blueprint = static::schemaBlueprint();
        if (!$blueprint) {
            return [];
        }

        $table = $blueprint->table;
        $pkColumns = $blueprint->primaryKeyColumns();

        // Single-column unique indexes from schema
        $uniqueColumns = [];
        foreach ($blueprint->normalizedIndexes() as $index) {
            if (($index['type'] ?? '') === 'unique' && count($index['columns']) === 1) {
                $uniqueColumns[] = $index['columns'][0];
            }
        }
        foreach ($blueprint->columns as $column) {
            if ($column->unique && !in_array($column->name, $uniqueColumns, true)) {
                $uniqueColumns[] = $column->name;
            }
        }

        $rules = [];
        foreach ($blueprint->columns as $column) {
            if ($column->autoIncrement && $column->primary) {
                continue;
            }

            $parts = [];
            $kind = $column->kind();

            $required = !$column->nullable && !$column->hasDefault && !in_array($column->name, $pkColumns, true);
            if ($required) {
                $parts[] = 'required';
            } else {
                $parts[] = 'nullable';
            }

            $parts[] = match ($kind) {
                'integer' => 'integer',
                'decimal', 'float' => 'numeric',
                'boolean' => 'boolean',
                'date', 'datetime' => 'date',
                'string', 'text', 'uuid' => 'string',
                default => 'string',
            };

            if ($kind === 'string' && $column->length !== null) {
                $parts[] = 'max:' . $column->length;
            }

            if ($kind === 'enum' && !empty($column->enumValues)) {
                $parts[] = 'in:' . implode(',', $column->enumValues);
            }

            if (in_array($column->name, $uniqueColumns, true)) {
                $parts[] = "unique:{$table},{$column->name}";
            }

            $rules[$column->name] = implode('|', $parts);
        }

        return $rules;
    }

    /**
     * Ensure the model's table matches its declared schema (creates missing
     * table/columns/indexes). Requires defineSchema().
     */
    public static function ensureSchema(bool $dropExtra = false): array
    {
        return Schema::syncModel(static::class, $dropExtra);
    }

    /**
     * Compare the live table against this model's declared schema.
     */
    public static function checkSchema(): SchemaDiff
    {
        return Schema::checkModel(static::class);
    }

    /**
     * Temporarily hide attributes from array/JSON serialization.
     */
    public function makeHidden(array|string $attributes): static
    {
        $this->hidden = array_merge($this->hidden, (array)$attributes);
        return $this;
    }

    /**
     * Temporarily make hidden attributes visible in array/JSON serialization.
     */
    public function makeVisible(array|string $attributes): static
    {
        $this->hidden = array_diff($this->hidden, (array)$attributes);
        return $this;
    }

    /**
     * Convert the model's attributes to a JSON string.
     *
     *   echo $user->toJson();
     */
    public function toJson(int $options = 0): string
    {
        return json_encode($this->toArray(), $options);
    }

    /**
     * Determine whether the given user (or current user) can perform an ability on this model.
     *
     *   if ($post->can('update')) { ... }
     *   if ($post->can('update', $otherUser)) { ... }
     */
    public function can(string $ability, ?Model $user = null): bool
    {
        if ($user === null && isset(Application::$app)) {
            $user = Application::$app->user ?? null;
        }
        return Gate::allowsFor($user, $ability, $this);
    }

    /**
     * Determine whether the given user (or current user) cannot perform an ability on this model.
     */
    public function cannot(string $ability, ?Model $user = null): bool
    {
        return !$this->can($ability, $user);
    }

    /**
     * Check if the model has been persisted (has a primary key value).
     *
     *   if ($user->isPersisted()) { ... }
     */
    public function isPersisted(): bool
    {
        $pk = $this->primaryKey();
        return !empty($this->{$pk});
    }

    /**
     * Duplicate the model instance (without the primary key).
     *
     *   $clone = $user->replicate();
     *   $clone->email = 'new@email.com';
     *   $clone->save();
     */
    public function replicate(): static
    {
        $clone = new static();
        $pk = $this->primaryKey();

        foreach ($this->attributes as $key => $value) {
            if ($key !== $pk) {
                $clone->{$key} = $value;
            }
        }

        return $clone;
    }

    /**
     * Get matching records count
     */
    public static function count(array $where = []): int
    {
        $query = static::query();
        foreach ($where as $column => $value) {
            $query->where((string)$column, $value);
        }
        return $query->count();
    }

    /**
     * Paginate queries, returning a responsive Paginator instance (compatible with array access)
     */
    public static function paginate(int $perPage = 15, ?int $page = null, array $where = [], array $options = []): Paginator
    {
        $configuredMax = isset(Application::$app) ? (Application::$app->config['pagination']['max_per_page'] ?? 100) : 100;
        $maxPerPage = (int) ($options['max_per_page'] ?? $configuredMax);
        $perPage = max(1, min($perPage, max(1, $maxPerPage)));

        $pageName = $options['pageName'] ?? $options['page_name'] ?? 'page';
        if ($page === null) {
            $req = Application::$app->request ?? null;
            $rawPage = $req ? $req->query($pageName, 1) : ($_GET[$pageName] ?? 1);
            $page = is_numeric($rawPage) ? (int)$rawPage : 1;
        }

        $total = static::count($where);
        $lastPage = (int) ceil($total / $perPage);
        if ($lastPage < 1) {
            $lastPage = 1;
        }
        $page = max(1, min($page, $lastPage));
        $offset = ($page - 1) * $perPage;

        $options['limit'] = $perPage;
        $options['offset'] = $offset;

        $data = static::find($where, $options);

        return new Paginator($data, $total, $perPage, $page, array_merge($options, [
            'pageName' => $pageName,
        ]));
    }

    /**
     * Chunk queries for large dataset processing
     */
    public static function chunk(int $size, callable $callback, array $where = [], array $options = []): void
    {
        $page = 1;
        do {
            $offset = ($page - 1) * $size;
            $options['limit'] = $size;
            $options['offset'] = $offset;
            
            $records = static::find($where, $options);
            
            if (empty($records)) {
                break;
            }

            if ($callback($records, $page) === false) {
                break;
            }

            $page++;
        } while (count($records) === $size);
    }

    /**
     * Active Record Delete Record (supports soft deletes if $softDelete is enabled)
     */
    public function delete(): bool
    {
        $primaryKey = $this->primaryKey();
        $pkValue = $this->{$primaryKey} ?? null;

        if (empty($pkValue)) {
            return false;
        }

        // Soft delete if enabled
        if ($this->softDelete) {
            $now = date('Y-m-d H:i:s');
            $this->{static::DELETED_AT} = $now;
            return $this->update([static::DELETED_AT => $now]);
        }

        return $this->forceDelete();
    }

    /**
     * Permanently delete a record from the database.
     */
    public function forceDelete(): bool
    {
        $tableName = $this->getTable();
        $primaryKey = $this->primaryKey();
        $pkValue = $this->{$primaryKey} ?? null;

        if (empty($pkValue)) {
            return false;
        }

        $db = Database::connection($this->connection);
        if (!$db) {
            return false;
        }

        $driver = $db->getDriver();
        $qt = Database::quoteIdentifier($tableName, $driver);
        $qpk = Database::quoteIdentifier($primaryKey, $driver);
        $statement = $db->prepare("DELETE FROM {$qt} WHERE {$qpk} = :pk");
        $statement->bindValue(':pk', $pkValue);
        return $statement->execute();
    }

    /**
     * Restore a soft-deleted record.
     */
    public function restore(): bool
    {
        if (!$this->softDelete) {
            return false;
        }

        $this->{static::DELETED_AT} = null;
        return $this->update([static::DELETED_AT => null]);
    }

    /**
     * Check if this model instance has been soft deleted.
     */
    public function isTrashed(): bool
    {
        return !empty($this->{static::DELETED_AT});
    }

    /**
     * Alias for isTrashed().
     */
    public function trashed(): bool
    {
        return $this->isTrashed();
    }

    /**
     * Check if soft delete is enabled on this model.
     */
    public function isSoftDeleteEnabled(): bool
    {
        return $this->softDelete;
    }

    // =========================================================================
    // Model Relationships
    // =========================================================================

    /**
     * Define a one-to-one relationship.
     *
     * Example:
     *   public function profile(): HasOne {
     *       return $this->hasOne(Profile::class);
     *   }
     */
    public function hasOne(string $relatedClass, ?string $foreignKey = null, ?string $localKey = null): \Ace\Relations\HasOne
    {
        return new \Ace\Relations\HasOne($this, $relatedClass, $foreignKey, $localKey);
    }

    /**
     * Define a one-to-many relationship.
     *
     * Example:
     *   public function posts(): HasMany {
     *       return $this->hasMany(Post::class);
     *   }
     */
    public function hasMany(string $relatedClass, ?string $foreignKey = null, ?string $localKey = null): \Ace\Relations\HasMany
    {
        return new \Ace\Relations\HasMany($this, $relatedClass, $foreignKey, $localKey);
    }

    /**
     * Define an inverse one-to-one or one-to-many relationship.
     *
     * Example:
     *   public function user(): BelongsTo {
     *       return $this->belongsTo(User::class);
     *   }
     */
    public function belongsTo(string $relatedClass, ?string $foreignKey = null, ?string $ownerKey = null): \Ace\Relations\BelongsTo
    {
        return new \Ace\Relations\BelongsTo($this, $relatedClass, $foreignKey, $ownerKey);
    }

    /**
     * Define a many-to-many relationship via a pivot table.
     *
     * Example:
     *   public function roles(): BelongsToMany {
     *       return $this->belongsToMany(Role::class, 'role_user');
     *   }
     */
    public function belongsToMany(
        string $relatedClass,
        ?string $pivotTable = null,
        ?string $foreignPivotKey = null,
        ?string $relatedPivotKey = null,
        ?string $parentKey = null,
        ?string $relatedKey = null
    ): \Ace\Relations\BelongsToMany {
        return new \Ace\Relations\BelongsToMany(
            $this,
            $relatedClass,
            $pivotTable,
            $foreignPivotKey,
            $relatedPivotKey,
            $parentKey,
            $relatedKey
        );
    }
}


