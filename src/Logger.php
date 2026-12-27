<?php

namespace Ace;

class Logger
{
    private static ?string $logFile = null;
    private static ?string $requestId = null;
    private static ?array $configuration = null;

    private const LEVELS = [
        'debug' => 0,
        'info' => 1,
        'notice' => 2,
        'warning' => 3,
        'error' => 4,
        'exception' => 4,
        'critical' => 5,
        'alert' => 5,
        'emergency' => 5,
    ];

    /**
     * Configure logging from config/logging.php (called automatically by Application).
     */
    public static function configure(array $config): void
    {
        self::$configuration = array_merge([
            'enabled' => true,
            'format' => 'text',
            'level' => 'debug',
            'file' => null,
        ], $config);

        if (!empty(self::$configuration['file'])) {
            self::$logFile = self::resolvePath((string) self::$configuration['file']);
        }
    }

    protected static function resolvePath(string $path): string
    {
        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\\/]/', $path)) {
            return $path;
        }
        $rootDir = isset(Application::$ROOT_DIR) ? Application::$ROOT_DIR : dirname(__DIR__);
        return rtrim($rootDir, '/\\') . '/' . ltrim($path, '/\\');
    }

    protected static function isEnabled(): bool
    {
        if (self::$configuration !== null) {
            return (bool) (self::$configuration['enabled'] ?? true);
        }
        return filter_var($_ENV['LOG_ENABLED'] ?? true, FILTER_VALIDATE_BOOLEAN);
    }

    protected static function setting(string $key, mixed $default): mixed
    {
        if (self::$configuration !== null && array_key_exists($key, self::$configuration)) {
            return self::$configuration[$key];
        }
        return $default;
    }

    protected static function shouldLog(string $level): bool
    {
        $minimum = strtolower((string) self::setting('level', $_ENV['LOG_LEVEL'] ?? 'debug'));
        $minRank = self::LEVELS[$minimum] ?? 0;
        $rank = self::LEVELS[strtolower($level)] ?? 0;
        return $rank >= $minRank;
    }

    /**
     * Get the log file path.
     */
    private static function getLogFile(): string
    {
        if (self::$logFile === null) {
            $rootDir = isset(Application::$ROOT_DIR) ? Application::$ROOT_DIR : dirname(__DIR__);
            $logDir = $rootDir . '/storage/logs';
            if (!is_dir($logDir)) {
                mkdir($logDir, 0755, true);
            }
            self::$logFile = $logDir . '/app.log';
        }
        return self::$logFile;
    }

    /**
     * Override the log file path (useful for custom channels and testing).
     */
    public static function setLogFile(?string $path): void
    {
        self::$logFile = $path;
    }

    /**
     * Associate all subsequent log entries with a request/correlation ID.
     */
    public static function setRequestId(?string $requestId): void
    {
        self::$requestId = $requestId;
    }

    public static function getRequestId(): ?string
    {
        return self::$requestId;
    }

    /**
     * Write a message to the log.
     * Set LOG_FORMAT=json in .env for newline-delimited JSON logs.
     *
     * @param array<string, mixed> $context Additional structured fields
     */
    public static function log(string $level, string $message, array $context = []): void
    {
        if (!self::isEnabled() || !self::shouldLog($level)) {
            return;
        }

        $format = strtolower((string) self::setting(
            'format',
            $_ENV['LOG_FORMAT'] ?? getenv('LOG_FORMAT') ?: 'text'
        ));

        if ($format === 'json') {
            $record = [
                'timestamp' => date(DATE_ATOM),
                'level' => strtolower($level),
                'message' => $message,
            ];
            if (self::$requestId !== null && self::$requestId !== '') {
                $record['request_id'] = self::$requestId;
            }
            if (!empty($context)) {
                $record['context'] = $context;
            }
            $encoded = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($encoded === false) {
                $encoded = json_encode(['timestamp' => date(DATE_ATOM), 'level' => strtolower($level), 'message' => $message]);
            }
            $formattedMessage = $encoded . PHP_EOL;
        } else {
            $date = date('Y-m-d H:i:s');
            $requestPrefix = (self::$requestId !== null && self::$requestId !== '')
                ? ' [' . self::$requestId . ']'
                : '';
            $contextSuffix = !empty($context)
                ? ' ' . json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                : '';
            $formattedMessage = sprintf(
                "[%s] [%s]%s %s%s%s",
                $date,
                strtoupper($level),
                $requestPrefix,
                $message,
                $contextSuffix,
                PHP_EOL
            );
        }

        $logFile = self::getLogFile();
        $logDir = dirname($logFile);
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        file_put_contents($logFile, $formattedMessage, FILE_APPEND | LOCK_EX);
    }

    /**
     * Log an informational message.
     */
    public static function info(string $message, array $context = []): void
    {
        self::log('info', $message, $context);
    }

    public static function debug(string $message, array $context = []): void
    {
        self::log('debug', $message, $context);
    }

    /**
     * Log a warning message.
     */
    public static function warning(string $message, array $context = []): void
    {
        self::log('warning', $message, $context);
    }

    /**
     * Log an error message.
     */
    public static function error(string $message, array $context = []): void
    {
        self::log('error', $message, $context);
    }

    /**
     * Log an Exception detail with stack trace.
     */
    public static function exception(\Throwable $exception, ?string $errorId = null): void
    {
        $prefix = $errorId ? "[{$errorId}] " : '';
        $message = sprintf(
            "%sException: %s | Message: %s | File: %s:%d | Trace:%s%s",
            $prefix,
            get_class($exception),
            $exception->getMessage(),
            $exception->getFile(),
            $exception->getLine(),
            PHP_EOL,
            $exception->getTraceAsString()
        );
        $context = [
            'class' => get_class($exception),
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'error_id' => $errorId,
        ];
        $solution = \Ace\Ui\ErrorExplainer::explain($exception);
        if ($solution !== null) {
            $context['solution'] = $solution;
        }
        self::log('exception', $message, $context);
    }
}

