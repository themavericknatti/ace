<?php

namespace Ace;

use PDO;
use Exception;

class Database
{
    public PDO $pdo;
    protected int $transactionLevel = 0;
    protected static array $connections = [];
    protected array $tableColumnsCache = [];
    protected array|false|null $fileSchemaCache = null;
    /** @var array<string, \PDOStatement> Per-connection prepared statement cache */
    protected array $statementCache = [];
    protected int $statementCacheLimit = 128;
    protected int $queryCount = 0;
    protected bool $queryTrackingEnabled = true;
    /** @var array<int, array{sql: string, duration_ms: float, success: bool}> */
    protected array $queryLog = [];
    public const SLOW_QUERY_THRESHOLD_MS = 100.0;
    public const QUERY_LOG_LIMIT = 20;

    /**
     * Persistent schema cache file path.
     */
    protected static function schemaCacheFile(): string
    {
        $rootDir = Application::$ROOT_DIR ?? dirname(__DIR__);
        return rtrim($rootDir, '/\\') . '/storage/framework/schema_cache.php';
    }

    /**
     * Whether cross-request schema caching is enabled (defaults on outside testing).
     */
    protected function schemaCacheEnabled(): bool
    {
        $env = strtolower((string) ($_ENV['APP_ENV'] ?? 'production'));
        $default = $env !== 'testing';
        $value = $_ENV['DB_SCHEMA_CACHE'] ?? null;
        return $value === null ? $default : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Clear the persistent schema cache (call after migrations).
     */
    public static function clearSchemaCache(): void
    {
        $file = self::schemaCacheFile();
        if (is_file($file)) {
            @unlink($file);
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
    }

    protected function loadFileSchemaCache(): array
    {
        if ($this->fileSchemaCache === false) {
            return [];
        }
        if ($this->fileSchemaCache === null) {
            $file = self::schemaCacheFile();
            if (is_file($file)) {
                $data = @include $file;
                $this->fileSchemaCache = is_array($data) ? $data : [];
            } else {
                $this->fileSchemaCache = [];
            }
        }
        return $this->fileSchemaCache;
    }

    protected function saveFileSchemaCache(array $cache): void
    {
        $this->fileSchemaCache = $cache;
        $file = self::schemaCacheFile();
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, "<?php\nreturn " . var_export($cache, true) . ";\n", LOCK_EX) !== false) {
            @rename($tmp, $file);
        }
    }

    public function getDriver(): string
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) ?: 'mysql';
    }

    public function __construct(array $config)
    {
        $driver = strtolower($config['driver'] ?? 'mysql');

        // SQLite support
        if ($driver === 'sqlite') {
            $dbPath = $config['database'] ?? ':memory:';
            $dsn = "sqlite:{$dbPath}";
            $this->pdo = new PDO($dsn, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $this->trackStatements();
            return;
        }

        $persistent = isset($config['persistent'])
            ? (bool) $config['persistent']
            : (isset($_ENV['DB_PERSISTENT']) ? filter_var($_ENV['DB_PERSISTENT'], FILTER_VALIDATE_BOOLEAN) : true);

        // PostgreSQL support
        if ($driver === 'pgsql' || $driver === 'postgres' || $driver === 'postgresql') {
            $host = $config['host'] ?? '127.0.0.1';
            $port = $config['port'] ?? '5432';
            $dbName = $config['database'] ?? '';
            $username = $config['username'] ?? 'postgres';
            $password = $config['password'] ?? '';
            $dsn = "pgsql:host={$host};port={$port};dbname={$dbName}";
            $this->pdo = new PDO($dsn, $username, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_PERSISTENT => $persistent,
            ]);
            $this->trackStatements($persistent);
            return;
        }

        // MySQL / MariaDB support
        $host = $config['host'] ?? '127.0.0.1';
        $port = $config['port'] ?? '3306';
        $dbName = $config['database'] ?? '';
        $username = $config['username'] ?? 'root';
        $password = $config['password'] ?? '';

        $dsn = "mysql:host=$host;port=$port;dbname=$dbName;charset=utf8mb4";
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_PERSISTENT => $persistent,
        ];

        try {
            $this->pdo = new PDO($dsn, $username, $password, $options);
        } catch (Exception $e) {
            // Check for code 1049 (Unknown database) to auto-create
            if (str_contains($e->getMessage(), 'Unknown database') || $e->getCode() == 1049) {
                try {
                    $tempDsn = "mysql:host=$host;port=$port;charset=utf8mb4";
                    $tempPdo = new PDO($tempDsn, $username, $password, [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
                    ]);
                    $safeDbName = str_replace('`', '``', $dbName);
                    $tempPdo->exec("CREATE DATABASE IF NOT EXISTS `$safeDbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                    
                    // Re-attempt connecting with dbName
                    $this->pdo = new PDO($dsn, $username, $password, $options);
                } catch (Exception $subEx) {
                    throw new Exception("Database Connection Failed (could not auto-create database): " . $subEx->getMessage(), 500);
                }
            } else {
                throw new Exception("Database Connection Failed: " . $e->getMessage(), 500);
            }
        }
        $this->trackStatements($persistent);
    }

    private function trackStatements(bool $persistent = false): void
    {
        if ($persistent) {
            $this->queryTrackingEnabled = false;
            return;
        }

        $this->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [TrackedPDOStatement::class, [$this]]);
    }

    /**
     * Quote a SQL identifier for the given (or active) database driver.
     */
    public static function quoteIdentifier(string $identifier, ?string $driver = null): string
    {
        if ($driver === null) {
            $driver = isset(Application::$app)
                ? (Application::$app->db?->getDriver() ?: 'mysql')
                : 'mysql';
        }

        $driver = strtolower((string) $driver);
        if (in_array($driver, ['pgsql', 'postgres', 'postgresql'], true)) {
            return '"' . str_replace('"', '""', $identifier) . '"';
        }

        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    /**
     * Helper to prepare PDO statement (cached per SQL string on this connection).
     */
    public function prepare(string $sql): \PDOStatement
    {
        if (isset($this->statementCache[$sql])) {
            return $this->statementCache[$sql];
        }

        $statement = $this->pdo->prepare($sql);
        if (count($this->statementCache) >= $this->statementCacheLimit) {
            array_shift($this->statementCache);
        }
        $this->statementCache[$sql] = $statement;
        return $statement;
    }

    /**
     * Get the number of prepared queries executed on this connection in the current request.
     */
    public function getQueryCount(): int
    {
        return $this->queryCount;
    }

    public function isQueryTrackingEnabled(): bool
    {
        return $this->queryTrackingEnabled;
    }

    /**
     * Get a bounded list of executed queries with values redacted from SQL text.
     *
     * @return array<int, array{sql: string, duration_ms: float, success: bool}>
     */
    public function getQueryLog(): array
    {
        return $this->queryLog;
    }

    /** @internal Called by TrackedPDOStatement after each execute attempt. */
    public function recordQuery(string $sql, float $durationMs, bool $success): void
    {
        $this->queryCount++;
        $sql = preg_replace("/'(?:''|\\\\.|[^'])*'/", "'?'", $sql) ?? $sql;
        $sql = preg_replace('/(?<![A-Za-z_])\d+(?:\.\d+)?(?![A-Za-z_])/', '?', $sql) ?? $sql;
        $sql = preg_replace('/\s+/', ' ', trim($sql)) ?? trim($sql);
        $truncatedSql = function_exists('mb_substr')
            ? mb_substr($sql, 0, 240, 'UTF-8')
            : substr($sql, 0, 240);
        $this->queryLog[] = [
            'sql' => $truncatedSql,
            'duration_ms' => round(max(0.0, $durationMs), 2),
            'success' => $success,
        ];
        $this->trimQueryLog();
    }

    /**
     * Keep queryLog bounded while preferring to retain slow queries (>= 100 ms).
     */
    private function trimQueryLog(): void
    {
        while (count($this->queryLog) > self::QUERY_LOG_LIMIT) {
            $evictIndex = null;
            foreach ($this->queryLog as $index => $entry) {
                if (($entry['duration_ms'] ?? 0.0) < self::SLOW_QUERY_THRESHOLD_MS) {
                    $evictIndex = $index;
                    break;
                }
            }

            if ($evictIndex === null) {
                $lowestDuration = null;
                foreach ($this->queryLog as $index => $entry) {
                    $duration = (float) ($entry['duration_ms'] ?? 0.0);
                    if ($lowestDuration === null || $duration < $lowestDuration) {
                        $lowestDuration = $duration;
                        $evictIndex = $index;
                    }
                }
            }

            array_splice($this->queryLog, $evictIndex ?? 0, 1);
        }
    }

    /**
     * Reset the per-request query counter.
     */
    public function resetQueryCount(): void
    {
        $this->queryCount = 0;
        $this->queryLog = [];
    }

    /**
     * Clear cached prepared statements on this connection.
     */
    public function clearStatementCache(): void
    {
        $this->statementCache = [];
    }

    /**
     * Execute a callback within a database transaction.
     * Automatically commits on success, rolls back on exception.
     *
     *   $db->transaction(function($db) {
     *       $user = User::create(['name' => 'John']);
     *       Role::create(['user_id' => $user->id, 'name' => 'admin']);
     *   });
     *
     * @throws \Throwable Re-throws the exception after rollback
     */
    public function transaction(callable $callback): mixed
    {
        $this->beginTransaction();

        try {
            $result = $callback($this);
            $this->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    /**
     * Start a database transaction
     */
    public function beginTransaction(): bool
    {
        $this->transactionLevel++;
        if ($this->transactionLevel === 1) {
            return $this->pdo->beginTransaction();
        }
        $this->pdo->exec("SAVEPOINT trans_{$this->transactionLevel}");
        return true;
    }

    /**
     * Commit the active transaction
     */
    public function commit(): bool
    {
        if ($this->transactionLevel <= 0) {
            return false;
        }
        $level = $this->transactionLevel;
        $this->transactionLevel--;
        if ($level === 1) {
            return $this->pdo->commit();
        }
        $this->pdo->exec("RELEASE SAVEPOINT trans_{$level}");
        return true;
    }

    /**
     * Roll back the active transaction
     */
    public function rollback(): bool
    {
        if ($this->transactionLevel <= 0) {
            return false;
        }
        $level = $this->transactionLevel;
        $this->transactionLevel--;
        if ($level === 1) {
            return $this->pdo->rollBack();
        }
        $this->pdo->exec("ROLLBACK TO SAVEPOINT trans_{$level}");
        return true;
    }

    /**
     * Get the active transaction nesting level.
     */
    public function getTransactionLevel(): int
    {
        return $this->transactionLevel;
    }

    /**
     * Execute a callback in a transaction statically using current application db connection.
     */
    /**
     * Register or attach a named database connection partition.
     */
    public static function addConnection(string $name, array|Database $configOrInstance): void
    {
        if ($configOrInstance instanceof Database) {
            static::$connections[$name] = $configOrInstance;
        } else {
            static::$connections[$name] = new Database($configOrInstance);
        }
    }

    /**
     * Retrieve a named database connection partition, or default if null.
     */
    public static function connection(?string $name = null): ?Database
    {
        if ($name === null || $name === 'default') {
            $appDb = isset(Application::$app) ? Application::$app->getDb() : null;
            return $appDb ?? (static::$connections['default'] ?? null);
        }

        if (isset(static::$connections[$name])) {
            return static::$connections[$name];
        }

        if (isset(Application::$app) && isset(Application::$app->config['db']['connections'][$name])) {
            static::$connections[$name] = new Database(Application::$app->config['db']['connections'][$name]);
            return static::$connections[$name];
        }

        return null;
    }

    /**
     * Check if a named database connection is registered.
     */
    public static function hasConnection(string $name): bool
    {
        return isset(static::$connections[$name]) ||
            (isset(Application::$app) && isset(Application::$app->config['db']['connections'][$name]));
    }

    /**
     * Return all currently instantiated named database connections.
     *
     * @return array<string, Database>
     */
    public static function getConnections(): array
    {
        return static::$connections;
    }

    /**
     * Disconnect and clear one or all cached database connections.
     */
    public static function disconnect(?string $name = null): void
    {
        if ($name === null) {
            static::$connections = [];
        } else {
            unset(static::$connections[$name]);
        }
    }

    /**
     * Execute a callback in a transaction statically using current application db connection or named connection partition.
     */
    public static function run(callable $callback, ?string $connection = null): mixed
    {
        $db = static::connection($connection);
        if (!$db) {
            throw new Exception("Database connection '{$connection}' not established.");
        }
        return $db->transaction($callback);
    }

    /**
     * Inspect MySQL table to retrieve column names dynamically
     */
    public function getTableColumns(string $table): array
    {
        if (isset($this->tableColumnsCache[$table])) {
            return $this->tableColumnsCache[$table];
        }

        $persistent = $this->schemaCacheEnabled();
        $cacheKey = null;
        if ($persistent) {
            $config = Application::$app->config['db'] ?? [];
            $cacheKey = $this->getDriver() . '|' . ($config['database'] ?? '') . '|' . $table;
            $fileCache = $this->loadFileSchemaCache();
            if (isset($fileCache[$cacheKey]) && is_array($fileCache[$cacheKey])) {
                return $this->tableColumnsCache[$table] = $fileCache[$cacheKey];
            }
        }

        try {
            $driver = $this->getDriver();
            if ($driver === 'sqlite') {
                $statement = $this->pdo->prepare('PRAGMA table_info("' . str_replace('"', '""', $table) . '")');
                $statement->execute();
                $columns = array_column($statement->fetchAll(PDO::FETCH_ASSOC), 'name');
            } elseif ($driver === 'pgsql') {
                $statement = $this->pdo->prepare(
                    'SELECT column_name FROM information_schema.columns WHERE table_name = :table ORDER BY ordinal_position'
                );
                $statement->execute(['table' => $table]);
                $columns = $statement->fetchAll(PDO::FETCH_COLUMN);
            } else {
                $safeTable = preg_replace('/[^A-Za-z0-9_]/', '', $table);
                $statement = $this->pdo->prepare("DESCRIBE `{$safeTable}`");
                $statement->execute();
                $columns = $statement->fetchAll(PDO::FETCH_COLUMN);
            }
            $this->tableColumnsCache[$table] = $columns;

            if ($persistent && $cacheKey !== null && !empty($columns)) {
                $fileCache = $this->loadFileSchemaCache();
                $fileCache[$cacheKey] = $columns;
                $this->saveFileSchemaCache($fileCache);
            }

            return $columns;
        } catch (\Throwable $e) {
            // Table might not exist yet or connection stub may not initialize PDO
            return [];
        }
    }

    /**
     * Check if a table exists
     */
    public function tableExists(string $table): bool
    {
        $safeTable = preg_replace('/[^A-Za-z0-9_]/', '', $table);
        $sql = "SELECT 1 FROM `{$safeTable}` LIMIT 1";
        $startedAt = $this->queryTrackingEnabled ? hrtime(true) : 0;
        $success = false;
        try {
            $result = $this->pdo->query($sql);
            $success = $result !== false;
            return $success;
        } catch (Exception $e) {
            return false;
        } finally {
            if ($this->queryTrackingEnabled) {
                $this->recordQuery($sql, max(0, hrtime(true) - $startedAt) / 1_000_000, $success);
            }
        }
    }

    /**
     * Run migration scripts to initialize standard tables
     */
    public function runMigrations(): void
    {
        $manager = new MigrationManager($this->pdo, Application::$ROOT_DIR . '/migrations');
        $manager->applyMigrations();
    }
}

