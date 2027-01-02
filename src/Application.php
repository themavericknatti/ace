<?php

namespace Ace;

use Exception;

class Application
{
    public const VERSION = '1.4.3';

    public static string $ROOT_DIR;
    public static Application $app;
    
    public string $layout = 'main';
    public Request $request;
    public Response $response;
    public Controller $controller;
    public Router $router;
    public Session $session;
    public View $view;
    public TemplateManager $templates;
    public ?Database $db = null;
    protected array $dbConfig = [];
    protected bool $lazyDb = false;
    public ?Model $user = null;
    public array $config = [];
    public Container $container;
    public string $requestId;
    public RequestContext $requestContext;
    private static array $settingsFileCache = [];
    private mixed $previousExceptionHandler = null;
    private mixed $previousErrorHandler = null;
    private bool $errorHandlersRegistered = false;
    private int $startTime = 0;
    private ?int $testOutputBufferLevel = null;
    private array $requestTimings = [];

    public function __construct(string $rootDir, array $config = [], bool $configLoaded = false)
    {
        $this->startTime = defined('ACE_START_TIME') ? (int) ACE_START_TIME : hrtime(true);
        self::$ROOT_DIR = $rootDir;
        self::$app = $this;

        // Avoid calling Config::load() twice when caller (e.g. public/index.php) already loaded it.
        $this->config = $configLoaded
            ? $config
            : array_replace_recursive(Config::load($rootDir), $config);

        // Initialize authorization policies from config (Gate starts clean per app boot).
        Gate::reset();
        $policiesConfig = (array) ($this->config['policies'] ?? []);
        Gate::policies((array) ($policiesConfig['map'] ?? []));
        if (!empty($policiesConfig['namespace'])) {
            Gate::policyNamespace((string) $policiesConfig['namespace']);
        }

        Logger::configure((array) ($this->config['logging'] ?? []));
        Cache::configure((array) ($this->config['cache'] ?? []));
        Lang::configure(
            (string) ($this->config['locale'] ?? 'en'),
            (string) ($this->config['fallback_locale'] ?? 'en')
        );
        $securityConfig = (array) ($this->config['security'] ?? []);
        if (!empty($securityConfig['firewall']) && is_array($securityConfig['firewall'])) {
            Firewall::configure($securityConfig['firewall']);
        }

        // Request correlation ID for logs and distributed tracing.
        $requestIdEnabled = filter_var($this->config['request_id'] ?? true, FILTER_VALIDATE_BOOLEAN);
        if ($requestIdEnabled) {
            $incomingRequestId = $_SERVER['HTTP_X_REQUEST_ID'] ?? null;
            if (is_string($incomingRequestId) && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $incomingRequestId)) {
                $this->requestId = $incomingRequestId;
            } else {
                $this->requestId = bin2hex(random_bytes(16));
            }
            Logger::setRequestId($this->requestId);
            if (PHP_SAPI !== 'cli' && !headers_sent()) {
                header('X-Request-Id: ' . $this->requestId);
            }
        } else {
            $this->requestId = '';
            Logger::setRequestId(null);
        }

        // Set system default timezone (settings.json overrides config/app.php, cached by mtime)
        $timezone = $this->config['timezone'] ?? 'UTC';
        $settingsFile = $rootDir . '/config/settings.json';
        if (is_file($settingsFile)) {
            $mtime = @filemtime($settingsFile) ?: 0;
            $cached = self::$settingsFileCache[$settingsFile] ?? null;
            if ($cached === null || $cached['mtime'] !== $mtime) {
                $decoded = json_decode((string) @file_get_contents($settingsFile), true);
                $cached = ['mtime' => $mtime, 'data' => is_array($decoded) ? $decoded : []];
                self::$settingsFileCache[$settingsFile] = $cached;
            }
            if (!empty($cached['data']['timezone'])) {
                $timezone = $cached['data']['timezone'];
            }
        }
        date_default_timezone_set($timezone);

        // Initialize the Dependency Injection Container
        $this->container = new Container();

        // Template configuration
        $templatesConfig = $this->config['templates'] ?? [];
        $this->templates = new TemplateManager($templatesConfig);

        // Core component instances
        $this->request = new Request();
        $this->requestContext = RequestContext::reset($this->requestId, $this->request);
        $this->response = new Response();
        $requestPath = $this->request->getPath();
        $this->isApiRequest = $requestPath === '/api' || str_starts_with($requestPath, '/api/');
        // API requests are stateless — avoid starting a PHP session/cookie.
        $sessionLazy = array_key_exists('session_lazy', $this->config)
            ? (bool) $this->config['session_lazy']
            : null;
        $this->session = new Session(!$this->isApiRequest, $sessionLazy);
        $this->view = new View(self::$ROOT_DIR . '/views', self::$ROOT_DIR . '/storage/views', $this->templates);
        $this->router = new Router($this->request, $this->response);
        OpenApi::registerDevelopmentRoutes(
            $this->router,
            (array) ($this->config['openapi'] ?? []),
            (string) ($this->config['env'] ?? $_ENV['APP_ENV'] ?? 'production')
        );
        $this->controller = new Controller($this->request, $this->response);


        // Database connection if configured (set DB_LAZY=true / 'lazy' => true to connect on first use via $app->getDb())
        $this->dbConfig = $this->config['db'] ?? [
            'host' => $_ENV['DB_HOST'] ?? '127.0.0.1',
            'port' => $_ENV['DB_PORT'] ?? '3306',
            'database' => $_ENV['DB_NAME'] ?? '',
            'username' => $_ENV['DB_USER'] ?? 'root',
            'password' => $_ENV['DB_PASS'] ?? '',
        ];

        $this->lazyDb = isset($this->dbConfig['lazy'])
            ? (bool) $this->dbConfig['lazy']
            : filter_var($_ENV['DB_LAZY'] ?? 'false', FILTER_VALIDATE_BOOLEAN);

        $speedTrackerEnabled = filter_var(
            $this->config['speed_tracker'] ?? ($_ENV['SPEED_TRACKER_ENABLED'] ?? 'true'),
            FILTER_VALIDATE_BOOLEAN
        );
        if ($this->isDevelopmentEnvironment() && $speedTrackerEnabled) {
            $this->dbConfig['persistent'] = false;
            foreach ((array) ($this->config['db']['connections'] ?? []) as $name => $connectionConfig) {
                if (is_array($connectionConfig)) {
                    $this->config['db']['connections'][$name]['persistent'] = false;
                }
            }
        }

        if (!$this->lazyDb && !empty($this->dbConfig['database'])) {
            $this->db = new Database($this->dbConfig);
        }

        // Register core singletons in the container
        $this->registerCoreSingletons();

        // Error handling registration
        $this->registerErrorHandlers();

        // Load event listener registrations
        $eventsFile = self::$ROOT_DIR . '/config/events.php';
        if (file_exists($eventsFile)) {
            $events = require $eventsFile;
            if (is_array($events)) {
                foreach ($events as $event => $listeners) {
                    foreach ((array)$listeners as $listener) {
                        Event::listen($event, $listener);
                    }
                }
            }
        }

        // Resolve logged in user from session or remember-me cookie if exists
        $userClass = $this->config['userClass'] ?? null;
        if ($userClass) {
            $primaryKey = $this->session->get('user');
            if ($primaryKey) {
                $userModel = new $userClass();
                $this->user = $userModel::findOne([$userModel->primaryKey() => $primaryKey]);
            }

            if (!$this->user) {
                $this->loginFromRememberMeCookie($userClass);
            }
        }
    }

    /**
     * Resolve the Database connection lazily (creates it on first call when DB_LAZY=true).
     */
    public function getDb(): ?Database
    {
        if ($this->db === null && $this->lazyDb && !empty($this->dbConfig['database'])) {
            $this->db = new Database($this->dbConfig);
        }
        return $this->db;
    }

    /**
     * Global Exception and Error Handlers
     */
    private function registerErrorHandlers(): void
    {
        if (defined('PHPUNIT_COMPOSER_INSTALL') || class_exists(\PHPUnit\Framework\TestCase::class, false)) {
            return;
        }
        $this->errorHandlersRegistered = true;
        // Exception handler
        $this->previousExceptionHandler = set_exception_handler(function ($exception) {
            $this->handleException($exception);
        });

        // Error handler (convert PHP errors to ErrorException)
        $this->previousErrorHandler = set_error_handler(function ($severity, $message, $file, $line) {
            if (!(error_reporting() & $severity)) {
                return;
            }
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
    }

    public function __destruct()
    {
        if (!$this->errorHandlersRegistered) {
            return;
        }
        if ($this->previousExceptionHandler !== null) {
            set_exception_handler($this->previousExceptionHandler);
        } else {
            restore_exception_handler();
        }

        if ($this->previousErrorHandler !== null) {
            set_error_handler($this->previousErrorHandler);
        } else {
            restore_error_handler();
        }
    }

    /**
     * Handle uncaught exceptions
     */
    public function handleException(\Throwable $exception): void
    {
        // Clear all active output buffers to ensure a clean error page response
        $bufferFloor = $this->testOutputBufferLevel ?? 0;
        while (ob_get_level() > $bufferFloor) {
            ob_end_clean();
        }

        $code = (int)$exception->getCode();
        
        // Normalize HTTP status codes
        if ($code < 400 || $code > 599) {
            $code = 500;
        }

        $this->response->setStatusCode($code);
        if ($exception instanceof \Ace\Exceptions\HttpException) {
            foreach ($exception->headers as $name => $value) {
                $this->response->setHeader($name, (string) $value);
            }
        }

		// Generate unique error incident reference ID for easy tracking in logs
        $errorId = 'ERR-' . strtoupper(substr(md5(uniqid('', true)), 0, 8));

        // Only log server errors (5xx) or non-404 client errors with full stack traces.
        // 404 (Page Not Found) is a standard HTTP client response (e.g. bots, mistyped URLs)
        // and should not clutter application logs with full exception stack traces.
        if ($code >= 500) {
            Logger::exception($exception, $errorId);
        }

        // Check if debug mode is active (via APP_DEBUG=true or APP_ENV=development)
        $isDebug = (bool)($this->config['debug'] ?? (
            in_array(strtolower((string)($_ENV['APP_DEBUG'] ?? '')), ['true', '1', 'yes', 'on'], true)
            || ($_ENV['APP_ENV'] ?? 'development') === 'development'
        ));

        $isJson = $exception instanceof ApiException || $this->request->expectsJson() || $this->request->isJson();

        if ($isJson) {
            if ($exception instanceof ApiException) {
                $problem = ProblemDetails::send($exception, $this->request->getPath());
                $this->response->setStatusCode($problem->statusCode());
                foreach ($problem->headers() as $name => $value) {
                    $this->response->setHeader($name, $value);
                }
                echo $problem->body();
                if ($this->testOutputBufferLevel === null) {
                    exit;
                }
                return;
            }

            $this->response->setStatusCode($code);
            $this->response->setHeader('Content-Type', 'application/json; charset=utf-8');

            $message = $this->jsonErrorMessage($exception, $code, $isDebug);
            $payload = [
                'success' => false,
                'status' => 'error',
                'message' => $message,
                'code' => $code,
                'errorId' => $errorId,
            ];

            if ($exception instanceof \Ace\Exceptions\ValidationException && method_exists($exception, 'errors')) {
                $payload['errors'] = $exception->errors();
            }

            if ($isDebug) {
                $solution = \Ace\Ui\ErrorExplainer::explain($exception);
                if ($solution !== null) {
                    $payload['solution'] = $solution;
                }
            }

            echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($this->testOutputBufferLevel === null) {
                exit;
            }
            return;
        }

        // Intelligent runtime error descriptions & actionable fix suggestions
        $hints = \Ace\Ui\ErrorExplainer::hints($exception);

        $errorData = [
            'exception' => $exception,
            'message' => $exception->getMessage(),
            'code' => $code,
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'trace' => $exception->getTraceAsString(),
            'errorId' => $errorId,
            'hints' => $hints,
            'isDebug' => $isDebug
        ];

        // Render appropriate error screen (use errors/{code} when available).
        $errorView = 'errors/' . $code;
        if ($this->view->resolveViewFile($errorView) === null) {
            $errorView = $code === 404 ? 'errors/404' : 'errors/500';
        }

        echo $this->router->renderView($errorView, $errorData);
        if ($this->testOutputBufferLevel === null) {
            exit;
        }
    }

    /**
     * Produce a safe, status-appropriate message for JSON error responses.
     */
    protected function jsonErrorMessage(\Throwable $exception, int $code, bool $isDebug): string
    {
        if ($isDebug) {
            return $exception->getMessage();
        }

        $defaults = [
            400 => 'Bad request.',
            401 => 'Unauthenticated.',
            403 => 'Forbidden.',
            404 => 'Resource not found.',
            405 => 'Method not allowed.',
            409 => 'Conflict.',
            422 => 'The given data was invalid.',
            429 => 'Too many requests. Please try again later.',
            503 => 'Service unavailable.',
        ];

        if ($code >= 500) {
            return 'An internal server error occurred.';
        }

        $message = trim($exception->getMessage());
        if (isset($defaults[$code])) {
            // Keep meaningful application messages for client errors, but avoid
            // leaking internal exception details for generic framework messages.
            if ($message !== '' && $message !== 'Page not found' && $message !== 'Method not allowed' && strlen($message) <= 200) {
                return $message;
            }
            return $defaults[$code];
        }

        return $message !== '' && strlen($message) <= 200 ? $message : 'Request failed.';
    }

    /**
     * Whether the current request is an API request (/api/* path)
     */
    public bool $isApiRequest = false;

    /**
     * Create an in-process HTTP test client for this application instance.
     */
    public function test(): HttpTestClient
    {
        return new HttpTestClient($this);
    }

    /**
     * Run the normal application pipeline while capturing its response body.
     * This is used by HttpTestClient so route and global middleware are exercised.
     */
    public function runForTest(): string
    {
        $baseLevel = ob_get_level();
        ob_start();
        $this->testOutputBufferLevel = ob_get_level();

        try {
            $this->run();
            return (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $baseLevel) {
                ob_end_clean();
            }
            $this->testOutputBufferLevel = null;
        }
    }

    public function run(): void
    {
        ob_start();
        try {
            Cache::resetStats();
            foreach ($this->activeDatabaseConnections() as $connection) {
                $connection->resetQueryCount();
            }
            $this->requestTimings = [];
            $this->view->resetRenderDuration();

            if ($this->isDevelopmentEnvironment() && $this->liveReloadEnabled()
                && $this->request->getPath() === '/.ace/live-reload'
                && $this->request->method() === 'get') {
                http_response_code(200);
                if (!headers_sent()) {
                    header('Content-Type: application/json; charset=utf-8');
                    header('Cache-Control: no-store, max-age=0');
                    header('X-Content-Type-Options: nosniff');
                }
                echo json_encode(['fingerprint' => $this->developmentFingerprint()], JSON_UNESCAPED_SLASHES);
                ob_end_flush();
                return;
            }

            $security = (array) ($this->config['security'] ?? []);

            // Check for maintenance mode
            if (filter_var($security['maintenance']['check_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
                $this->checkMaintenanceMode();
            }

            // Determine if this is an API request
            $path = $this->request->getPath();
            $this->isApiRequest = $path === '/api' || str_starts_with($path, '/api/');

            // Run global middlewares (each can be disabled via config/security.php or .env)
            if (filter_var($security['firewall']['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
                $this->measureRequestStage('Firewall', fn() => (new \Ace\Middlewares\FirewallMiddleware())->execute(''));
            }
            if (filter_var($security['security_headers']['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
                $this->measureRequestStage('Security headers', fn() => (new \Ace\Middlewares\SecurityHeadersMiddleware())->execute(''));
            }
            $rateLimit = (array) ($security['rate_limit'] ?? []);
            if (filter_var($rateLimit['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
                $this->measureRequestStage('Rate limit', fn() => (new \Ace\Middlewares\RateLimitMiddleware(
                    (int) ($rateLimit['limit'] ?? 60),
                    (int) ($rateLimit['window'] ?? 60)
                ))->execute(''));
            }
            if ($this->isApiRequest && filter_var($security['cors']['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
                $this->measureRequestStage('CORS', fn() => (new \Ace\Middlewares\CorsMiddleware())->execute(''));
            }

            // Skip CSRF verification for API routes (they use API key auth instead)
            if (
                !$this->isApiRequest &&
                filter_var($security['csrf']['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN)
            ) {
                $this->measureRequestStage('CSRF', fn() => (new \Ace\Middlewares\CsrfMiddleware())->execute(''));
            }

            $result = $this->router->resolve();
            if ($this->view->getRenderDurationMs() > 0) {
                $this->requestTimings['View rendering'] = $this->view->getRenderDurationMs();
            }
            if ($result instanceof JsonResponse) {
                $this->response->setStatusCode($result->statusCode());
                foreach ($result->headers() as $name => $value) {
                    $this->response->setHeader($name, $value);
                }
                if ($this->request->method() !== 'head') {
                    echo $result->body();
                }
            } elseif ($this->request->method() !== 'head') {
                if ($result instanceof \JsonSerializable || is_array($result)) {
                    $this->response->setHeader('Content-Type', 'application/json; charset=utf-8');
                    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                } elseif ($result !== null) {
                    $output = (string) $result;
                    $env = (string) ($this->config['env'] ?? $_ENV['APP_ENV'] ?? 'production');
                    $isDevEnv = !$this->isApiRequest && in_array(strtolower($env), ['local', 'development', 'dev'], true);
                    $compileReport = null;
                    $hasHtmlDocument = stripos($output, '</body>') !== false || stripos($output, '<html') !== false;
                    if ($isDevEnv && !$this->request->isFragmentRequest() && $hasHtmlDocument) {
                        $compilerStartedAt = hrtime(true);
                        try {
                            $compileReport = (new FrameworkCompiler(self::$ROOT_DIR))->compile();
                        } catch (\Throwable) {
                            $compileReport = FrameworkCompiler::loadReport(self::$ROOT_DIR);
                        } finally {
                            $this->requestTimings['Compiler'] = round((hrtime(true) - $compilerStartedAt) / 1_000_000, 2);
                        }
                    }
                    $trackerEnabled = filter_var($this->config['speed_tracker'] ?? ($_ENV['SPEED_TRACKER_ENABLED'] ?? 'true'), FILTER_VALIDATE_BOOLEAN);

                    if ($trackerEnabled && \Ace\Ui\SpeedTracker::shouldInject($output, $env, $this->isApiRequest)) {
                        $durationMs = (hrtime(true) - $this->startTime) / 1_000_000;
                        $opcache = HealthCheck::opcacheStatus();
                        $cacheStats = Cache::getStats();
                        $dbMetrics = $this->collectDatabaseMetrics();
                        $sessionInfo = $this->session->isStarted() ? 'active' : 'not started';
                        $routeFlight = $this->router->flightRecorder();
                        $routeInfo = !empty($routeFlight['matched'])
                            ? (($routeFlight['method'] ?? '') . ' ' . ($routeFlight['route'] ?? ''))
                            : '';
                        $output = \Ace\Ui\SpeedTracker::inject($output, $durationMs, $this->request->method(), $path, [
                            'env' => $env,
                            'status' => http_response_code() ?: 200,
                            'php' => PHP_VERSION,
                            'opcache' => $opcache['enabled'],
                            'cache' => Cache::getDriver(),
                            'cache_hits' => $cacheStats['hits'],
                            'cache_misses' => $cacheStats['misses'],
                            'db' => $dbMetrics['db'],
                            'db_connected' => $dbMetrics['db_connected'],
                            'db_queries' => $dbMetrics['db_queries'],
                            'session' => $sessionInfo,
                            'request_id' => $this->requestId,
                            'route' => $routeInfo,
                            'route_flight' => $routeFlight,
                            'request_timings' => $this->requestTimings,
                            'queries' => $dbMetrics['queries'],
                            'query_tracking_enabled' => $dbMetrics['query_tracking_enabled'],
                            'project_root' => self::$ROOT_DIR,
                            'live_reload' => $isDevEnv && $this->liveReloadEnabled(),
                            'live_fingerprint' => $isDevEnv && $this->liveReloadEnabled()
                                ? $this->developmentFingerprint()
                                : '',
                            'compile_errors' => (int) ($compileReport['error_count'] ?? 0),
                            'compile_warnings' => (int) ($compileReport['warning_count'] ?? 0),
                            'compile_issues' => (array) ($compileReport['issues'] ?? []),
                            'sound' => filter_var($this->config['speed_tracker_sound'] ?? ($_ENV['SPEED_TRACKER_SOUND'] ?? 'false'), FILTER_VALIDATE_BOOLEAN),
                        ]);
                    }

                    if ($isDevEnv && \Ace\Ui\CompilerOverlay::shouldInject($output, $env, $compileReport, $this->isApiRequest)) {
                        // Start hidden when the SpeedTracker is present; its diagnostic badge opens the full report.
                        $output = \Ace\Ui\CompilerOverlay::inject($output, $compileReport, $trackerEnabled, self::$ROOT_DIR);
                    }
                    echo $output;
                }
            }
            ob_end_flush();
        } catch (\Throwable $e) {
            $this->handleException($e);
        }
    }

    private function measureRequestStage(string $name, callable $callback): mixed
    {
        $startedAt = hrtime(true);
        try {
            return $callback();
        } finally {
            $this->requestTimings[$name] = round(max(0, hrtime(true) - $startedAt) / 1_000_000, 2);
        }
    }

    /**
     * Collect deduplicated active database connections (default + named partitions).
     *
     * @return array<int, Database>
     */
    private function activeDatabaseConnections(): array
    {
        $connections = [];
        if ($this->db !== null) {
            $connections[spl_object_id($this->db)] = $this->db;
        }
        foreach (Database::getConnections() as $connection) {
            if ($connection instanceof Database) {
                $connections[spl_object_id($connection)] = $connection;
            }
        }
        return array_values($connections);
    }

    /**
     * Aggregate database status, query count, and bounded query log across active connections.
     *
     * @return array{db: string, db_connected: bool, db_queries: int, queries: array<int, array{sql: string, duration_ms: float, success: bool}>, query_tracking_enabled: bool}
     */
    private function collectDatabaseMetrics(): array
    {
        $connections = $this->activeDatabaseConnections();
        if ($connections === []) {
            return [
                'db' => $this->lazyDb ? 'lazy (unopened)' : 'none',
                'db_connected' => false,
                'db_queries' => 0,
                'queries' => [],
                'query_tracking_enabled' => false,
            ];
        }

        $drivers = [];
        $queryCount = 0;
        $queries = [];
        $allTracked = true;

        foreach ($connections as $connection) {
            $drivers[] = $connection->getDriver();
            $queryCount += $connection->getQueryCount();
            foreach ($connection->getQueryLog() as $entry) {
                $queries[] = $entry;
            }
            if (!$connection->isQueryTrackingEnabled()) {
                $allTracked = false;
            }
        }

        while (count($queries) > Database::QUERY_LOG_LIMIT) {
            $evictIndex = null;
            foreach ($queries as $index => $entry) {
                if (($entry['duration_ms'] ?? 0.0) < Database::SLOW_QUERY_THRESHOLD_MS) {
                    $evictIndex = $index;
                    break;
                }
            }
            if ($evictIndex === null) {
                $lowestDuration = null;
                foreach ($queries as $index => $entry) {
                    $duration = (float) ($entry['duration_ms'] ?? 0.0);
                    if ($lowestDuration === null || $duration < $lowestDuration) {
                        $lowestDuration = $duration;
                        $evictIndex = $index;
                    }
                }
            }
            array_splice($queries, $evictIndex ?? 0, 1);
        }

        $driverList = implode(', ', array_values(array_unique($drivers)));
        if ($this->db !== null && $this->lazyDb) {
            $driverList .= ' (lazy)';
        }

        return [
            'db' => $driverList,
            'db_connected' => true,
            'db_queries' => $queryCount,
            'queries' => $queries,
            'query_tracking_enabled' => $allTracked,
        ];
    }

    private function isDevelopmentEnvironment(): bool
    {
        return in_array(
            strtolower((string) ($this->config['env'] ?? $_ENV['APP_ENV'] ?? 'production')),
            ['local', 'development', 'dev'],
            true
        );
    }

    private function liveReloadEnabled(): bool
    {
        $devtools = (array) ($this->config['devtools'] ?? []);
        return filter_var($devtools['live_reload'] ?? true, FILTER_VALIDATE_BOOLEAN);
    }

    private function developmentFingerprint(): string
    {
        $root = rtrim(self::$ROOT_DIR, '/\\');
        $files = [];
        foreach (['app', 'config', 'routes', 'src', 'views', 'public/assets'] as $directory) {
            $absoluteDirectory = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $directory);
            if (!is_dir($absoluteDirectory)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($absoluteDirectory, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (!$file->isFile() || $file->isLink()) {
                    continue;
                }
                $extension = strtolower($file->getExtension());
                if (!in_array($extension, ['php', 'js', 'css', 'json', 'html'], true)) {
                    continue;
                }
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                $files[$relative] = $file->getMTime() . ':' . $file->getSize();
            }
        }

        ksort($files);
        return hash('sha256', json_encode($files, JSON_UNESCAPED_SLASHES) ?: '');
    }

    /**
     * Check if application is currently in maintenance mode
     */
    protected function checkMaintenanceMode(): void
    {
        $downFile = self::$ROOT_DIR . '/storage/framework/down';
        if (!file_exists($downFile)) {
            return;
        }

        $data = json_decode(file_get_contents($downFile), true) ?: [];
        $secret = $data['secret'] ?? null;
        $hasSecret = false;

        // Check if bypass secret is provided in query param or cookie
        if ($secret) {
            if (($_GET['secret'] ?? '') === $secret) {
                setcookie('ace_bypass_secret', $secret, time() + 86400, '/');
                $hasSecret = true;
            } elseif (($_COOKIE['ace_bypass_secret'] ?? '') === $secret) {
                $hasSecret = true;
            }
        }

        if (!$hasSecret) {
            http_response_code(503);
            header('Retry-After: ' . ($data['retry'] ?? 60));

            $isJson = $this->isApiRequest
                || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
                || str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json');

            if ($isJson) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'success' => false,
                    'status' => 'error',
                    'message' => $data['message'] ?? 'Service Unavailable for maintenance.',
                    'code' => 503,
                    'retry_after' => (int)($data['retry'] ?? 60)
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                exit;
            }

            echo $this->router->renderView('errors/503', [
                'message' => $data['message'] ?? 'We are performing scheduled maintenance. Please check back shortly.'
            ]);
            exit;
        }
    }

    /**
     * Login helper
     */
    public function login(Model $user, bool $remember = false): bool
    {
        $this->user = $user;
        $primaryKey = $user->primaryKey();
        $value = $user->{$primaryKey};

        // Regenerate the session ID on login to prevent session fixation.
        $this->session->regenerateId();
        $this->session->set('user', $value);

        // Regenerate CSRF token after login to prevent pre-login CSRF fixation
        $this->session->regenerateCsrfToken();

        if ($remember) {
            $this->createRememberMeToken($value);
        }

        return true;
    }

    /**
     * Logout helper
     */
    public function logout(): void
    {
        if ($this->user) {
            $primaryKey = $this->user->primaryKey();
            $userId = $this->user->{$primaryKey};
            $this->clearRememberMeCookie($userId);
        }
        $this->user = null;
        $this->session->remove('user');
    }

    /**
     * Check if current user is guest
     */
    public static function isGuest(): bool
    {
        return !self::$app->user;
    }

    /**
     * Create a new remember me token and set the cookie
     */
    private function createRememberMeToken(int|string $userId): void
    {
        $db = $this->getDb();
        if (!$db) {
            return;
        }

        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $expires = time() + (30 * 24 * 60 * 60); // 30 days
        $expiresAt = date('Y-m-d H:i:s', $expires);

        $stmt = $db->prepare("
            INSERT INTO remember_tokens (user_id, token_hash, expires_at)
            VALUES (:user_id, :token_hash, :expires_at)
        ");
        $stmt->execute([
            'user_id' => $userId,
            'token_hash' => $tokenHash,
            'expires_at' => $expiresAt
        ]);

        // Secure cookie flags
        $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        setcookie(
            'remember_me',
            "$userId:$token",
            [
                'expires' => $expires,
                'path' => '/',
                'domain' => '',
                'secure' => $secure,
                'httponly' => true,
                'samesite' => 'Lax'
            ]
        );
    }

    /**
     * Attempt login using the remember_me cookie
     */
    private function loginFromRememberMeCookie(string $userClass): void
    {
        $cookie = $_COOKIE['remember_me'] ?? null;
        $db = $this->getDb();
        if (!$cookie || !$db) {
            return;
        }

        $parts = explode(':', $cookie, 2);
        if (count($parts) !== 2) {
            $this->clearRememberMeCookie();
            return;
        }

        [$userId, $token] = $parts;
        $tokenHash = hash('sha256', $token);

        // Find token in db
        $stmt = $db->prepare("
            SELECT * FROM remember_tokens
            WHERE user_id = :user_id AND token_hash = :token_hash
            LIMIT 1
        ");
        $stmt->execute(['user_id' => $userId, 'token_hash' => $tokenHash]);
        $record = $stmt->fetch();

        if ($record && strtotime((string)$record['expires_at']) > time()) {
            $userModel = new $userClass();
            $user = $userModel::findOne([$userModel->primaryKey() => $userId]);
            if ($user) {
                $this->user = $user;
                $this->session->set('user', $userId);
                
                // Rotate token
                $this->rotateRememberMeToken($record['id'], $userId);
                return;
            }
        }

        // Token invalid or expired, clear it
        $this->clearRememberMeCookie($userId, $tokenHash);
    }

    /**
     * Rotate remember token on successful auto-login
     */
    private function rotateRememberMeToken(int $tokenId, int|string $userId): void
    {
        if (!$this->db) {
            return;
        }

        $newToken = bin2hex(random_bytes(32));
        $newTokenHash = hash('sha256', $newToken);
        $expires = time() + (30 * 24 * 60 * 60); // 30 days
        $expiresAt = date('Y-m-d H:i:s', $expires);

        // Update database token
        $stmt = $this->db->prepare("
            UPDATE remember_tokens
            SET token_hash = :token_hash, expires_at = :expires_at
            WHERE id = :id
        ");
        $stmt->execute([
            'token_hash' => $newTokenHash,
            'expires_at' => $expiresAt,
            'id' => $tokenId
        ]);

        // Set cookie
        $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        setcookie(
            'remember_me',
            "$userId:$newToken",
            [
                'expires' => $expires,
                'path' => '/',
                'domain' => '',
                'secure' => $secure,
                'httponly' => true,
                'samesite' => 'Lax'
            ]
        );
    }

    /**
     * Clear remember cookie and remove token from db
     */
    private function clearRememberMeCookie(int|string|null $userId = null, ?string $tokenHash = null): void
    {
        // Remove from db if specified
        if ($this->db) {
            if ($userId && $tokenHash) {
                $stmt = $this->db->prepare("DELETE FROM remember_tokens WHERE user_id = :user_id AND token_hash = :token_hash");
                $stmt->execute(['user_id' => $userId, 'token_hash' => $tokenHash]);
            } elseif ($userId) {
                // Delete all tokens for this user on logout
                $stmt = $this->db->prepare("DELETE FROM remember_tokens WHERE user_id = :user_id");
                $stmt->execute(['user_id' => $userId]);
            }
        }

        // Expire cookie
        setcookie('remember_me', '', time() - 3600, '/');
        if (isset($_COOKIE['remember_me'])) {
            unset($_COOKIE['remember_me']);
        }
    }

    /**
     * Bind core components to the Dependency Injection Container.
     */
    private function registerCoreSingletons(): void
    {
        $this->container->singleton(Application::class, fn() => $this);
        $this->container->singleton(Request::class, fn() => $this->request);
        $this->container->singleton(RequestContext::class, fn() => $this->requestContext);
        $this->container->singleton(Response::class, fn() => $this->response);
        $this->container->singleton(Session::class, fn() => $this->session);
        $this->container->singleton(View::class, fn() => $this->view);
        $this->container->singleton(Router::class, fn() => $this->router);
        
        if ($this->db) {
            $this->container->singleton(Database::class, fn() => $this->db);
        }
    }
}

