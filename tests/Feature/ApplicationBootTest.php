<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use Ace\Application;
use Ace\ApiException;
use Ace\ProblemDetails;
use Ace\RequestContext;
use Ace\Cache;
use Ace\FrameworkCompiler;

class ApplicationBootTest extends TestCase
{
    protected Application $app;

    protected function setUp(): void
    {
        $this->app = new Application(dirname(__DIR__, 2));
    }

    public function test_application_boots_and_core_singletons_registered(): void
    {
        $this->assertInstanceOf(Application::class, Application::$app);
        $this->assertSame($this->app, app());
        $this->assertNotNull($this->app->router);
        $this->assertNotNull($this->app->request);
        $this->assertNotNull($this->app->response);
        $this->assertNotNull($this->app->session);
        $this->assertNotNull($this->app->view);
        $this->assertSame($this->app->requestId, $this->app->requestContext->requestId);
        $this->assertSame($this->app->requestContext, $this->app->container->resolve(RequestContext::class));
        $this->assertSame($this->app->requestContext, RequestContext::current());
    }

    public function test_application_sends_returned_json_responses(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/response';
        $_SERVER['SCRIPT_NAME'] = '/index.php';

        $app = new Application(dirname(__DIR__, 2), [
            'security' => [
                'maintenance' => ['check_enabled' => false],
                'firewall' => ['enabled' => false],
                'security_headers' => ['enabled' => false],
                'rate_limit' => ['enabled' => false],
                'cors' => ['enabled' => false],
                'csrf' => ['enabled' => false],
            ],
            'speed_tracker' => false,
        ]);
        $app->router->get('/api/response', fn() => $app->response->jsonResponse(
            ['status' => 'created'],
            201,
            ['X-Resource' => 'article']
        ));

        ob_start();
        $app->run();
        $output = ob_get_clean();

        $this->assertSame('{"status":"created"}', $output);
        $this->assertSame(201, http_response_code());
    }

    public function test_application_dispatches_problem_details_json_responses(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/books/42';
        $_SERVER['SCRIPT_NAME'] = '/index.php';

        $app = new Application(dirname(__DIR__, 2), [
            'security' => [
                'maintenance' => ['check_enabled' => false],
                'firewall' => ['enabled' => false],
                'security_headers' => ['enabled' => false],
                'rate_limit' => ['enabled' => false],
                'cors' => ['enabled' => false],
                'csrf' => ['enabled' => false],
            ],
            'speed_tracker' => false,
        ]);
        $app->router->get('/api/books/{id}', fn() => ProblemDetails::send(new ApiException(
            404,
            'BOOK_NOT_FOUND',
            'The requested book was not found.',
        )));

        ob_start();
        $app->run();
        $output = ob_get_clean();
        $payload = json_decode($output, true);

        $this->assertSame(404, http_response_code());
        $this->assertSame('BOOK_NOT_FOUND', $payload['code']);
        $this->assertSame('/api/books/42', $payload['instance']);
        $this->assertSame($app->requestId, $payload['meta']['request_id']);
    }

    public function test_application_resets_cache_stats_then_counts_real_route_hits_and_misses(): void
    {
        $cacheDir = sys_get_temp_dir() . '/ace_app_cache_stats_' . bin2hex(random_bytes(4));
        mkdir($cacheDir, 0755, true);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/cache-stats';
        $_SERVER['SCRIPT_NAME'] = '/index.php';

        try {
            $app = new Application(dirname(__DIR__, 2), [
                'cache' => ['path' => $cacheDir],
                'speed_tracker' => false,
                'security' => [
                    'maintenance' => ['check_enabled' => false],
                    'firewall' => ['enabled' => false],
                    'security_headers' => ['enabled' => false],
                    'rate_limit' => ['enabled' => false],
                    'cors' => ['enabled' => false],
                    'csrf' => ['enabled' => false],
                ],
            ]);
            Cache::get('outside-request');
            $app->router->get('/cache-stats', static function (): string {
                Cache::get('route-miss');
                Cache::put('route-hit', 'cached');
                Cache::get('route-hit');
                return '<html><body>ok</body></html>';
            });

            $app->runForTest();

            $this->assertSame(['hits' => 1, 'misses' => 1], Cache::getStats());
        } finally {
            Cache::setPath(null);
            foreach (glob($cacheDir . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($cacheDir);
        }
    }

    public function test_development_live_reload_probe_returns_only_a_source_fingerprint(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/.ace/live-reload';
        $_SERVER['SCRIPT_NAME'] = '/index.php';

        $app = new Application(dirname(__DIR__, 2), [
            'env' => 'development',
            'devtools' => ['live_reload' => true],
            'speed_tracker' => false,
        ]);

        $payload = json_decode($app->runForTest(), true);

        $this->assertIsArray($payload);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) ($payload['fingerprint'] ?? ''));
        $this->assertArrayNotHasKey('files', $payload);
        $this->assertArrayNotHasKey('source', $payload);
    }

    public function test_development_fingerprint_changes_when_watched_file_metadata_changes(): void
    {
        $root = sys_get_temp_dir() . '/ace_live_fingerprint_' . bin2hex(random_bytes(4));
        mkdir($root . '/app', 0755, true);
        $file = $root . '/app/Watched.php';
        file_put_contents($file, "<?php\nclass Watched {}\n");
        $previousApp = Application::$app;
        $previousRoot = Application::$ROOT_DIR;

        try {
            $app = new Application($root, ['env' => 'development'], true);
            $fingerprintMethod = new \ReflectionMethod(Application::class, 'developmentFingerprint');
            $before = $fingerprintMethod->invoke($app);

            file_put_contents($file, "<?php\nclass Watched { public function changed(): bool { return true; } }\n");
            clearstatcache(true, $file);
            $after = $fingerprintMethod->invoke($app);

            $this->assertNotSame($before, $after);
        } finally {
            Application::$app = $previousApp;
            Application::$ROOT_DIR = $previousRoot;
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($iterator as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($root);
        }
    }

    public function test_development_compiler_does_not_scan_for_live_fragment_responses(): void
    {
        $root = sys_get_temp_dir() . '/ace_fragment_compiler_' . bin2hex(random_bytes(4));
        mkdir($root . '/app', 0755, true);
        $previousApp = Application::$app;
        $previousRoot = Application::$ROOT_DIR;

        try {
            $compiler = new FrameworkCompiler($root);
            $compiler->compile(fresh: true, writeReport: true);
            $reportFile = $compiler->reportPath();
            $oldTimestamp = time() - 120;
            touch($reportFile, $oldTimestamp);
            clearstatcache(true, $reportFile);

            file_put_contents($root . '/app/FragmentProbe.php', "<?php\nnamespace App;\nclass FragmentProbe {}\n");
            $app = new Application($root, [
                'env' => 'development',
                'speed_tracker' => false,
                'security' => [
                    'maintenance' => ['check_enabled' => false],
                    'firewall' => ['enabled' => false],
                    'security_headers' => ['enabled' => false],
                    'rate_limit' => ['enabled' => false],
                    'csrf' => ['enabled' => false],
                ],
            ], true);
            $app->router->post('/fragment', static fn(): string => '<span>updated</span>');

            $response = $app->test()->post('/fragment', [], ['X-Ace-Request' => 'fragment']);

            $response->assertStatus(200);
            $this->assertSame('<span>updated</span>', $response->body());
            $this->assertSame($oldTimestamp, filemtime($reportFile));
        } finally {
            Application::$app = $previousApp;
            Application::$ROOT_DIR = $previousRoot;
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($iterator as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($root);
        }
    }

    public function test_env_helper_function(): void
    {
        $_ENV['TEST_KEY'] = 'test-value';
        $this->assertEquals('test-value', env('TEST_KEY'));
        $this->assertEquals('default-fallback', env('NON_EXISTENT_KEY', 'default-fallback'));

        $_ENV['TEST_BOOL_TRUE'] = 'true';
        $this->assertTrue(env('TEST_BOOL_TRUE'));

        $_ENV['TEST_BOOL_FALSE'] = 'false';
        $this->assertFalse(env('TEST_BOOL_FALSE'));
    }

    public function test_method_field_helper_function(): void
    {
        $html = method_field('DELETE');
        $this->assertStringContainsString('name="_method"', $html);
        $this->assertStringContainsString('value="DELETE"', $html);
    }

    public function test_development_defaults_db_persistent_to_false_even_when_config_loaded(): void
    {
        $previousPersistent = $_ENV['DB_PERSISTENT'] ?? null;
        unset($_ENV['DB_PERSISTENT']);

        try {
            $app = new Application(dirname(__DIR__, 2), [
                'env' => 'development',
                'db' => [
                    'driver' => 'sqlite',
                    'database' => ':memory:',
                ],
            ], true);

            $prop = new \ReflectionProperty(Application::class, 'dbConfig');
            $dbConfig = $prop->getValue($app);

            $this->assertFalse($dbConfig['persistent'] ?? true);
        } finally {
            if ($previousPersistent !== null) {
                $_ENV['DB_PERSISTENT'] = $previousPersistent;
            }
        }
    }

    public function test_development_speed_tracker_disables_persistent_database_connections(): void
    {
        $previousPersistent = $_ENV['DB_PERSISTENT'] ?? null;
        $_ENV['DB_PERSISTENT'] = 'true';

        try {
            $app = new Application(dirname(__DIR__, 2), [
                'env' => 'development',
                'speed_tracker' => true,
                'db' => [
                    'driver' => 'sqlite',
                    'database' => ':memory:',
                    'persistent' => true,
                    'connections' => [
                        'analytics' => [
                            'driver' => 'sqlite',
                            'database' => ':memory:',
                            'persistent' => true,
                        ],
                    ],
                ],
            ], true);

            $prop = new \ReflectionProperty(Application::class, 'dbConfig');
            $dbConfig = $prop->getValue($app);

            $this->assertFalse($dbConfig['persistent']);
            $this->assertFalse($app->config['db']['connections']['analytics']['persistent']);
        } finally {
            if ($previousPersistent === null) {
                unset($_ENV['DB_PERSISTENT']);
            } else {
                $_ENV['DB_PERSISTENT'] = $previousPersistent;
            }
        }
    }

    public function test_persistent_database_setting_is_preserved_without_development_profiling(): void
    {
        foreach ([
            ['env' => 'production', 'speed_tracker' => true],
            ['env' => 'development', 'speed_tracker' => false],
        ] as $settings) {
            $app = new Application(dirname(__DIR__, 2), $settings + [
                'db' => [
                    'driver' => 'sqlite',
                    'database' => ':memory:',
                    'persistent' => true,
                ],
            ], true);

            $prop = new \ReflectionProperty(Application::class, 'dbConfig');
            $this->assertTrue($prop->getValue($app)['persistent']);
        }
    }

    public function test_collect_database_metrics_aggregates_named_connections_and_handles_no_db(): void
    {
        $previousApp = Application::$app;
        try {
            $noDbApp = new Application(dirname(__DIR__, 2), [
                'env' => 'development',
                'db' => ['database' => ''],
            ], true);
            $method = new \ReflectionMethod(Application::class, 'collectDatabaseMetrics');
            $metrics = $method->invoke($noDbApp);
            $this->assertFalse($metrics['db_connected']);
            $this->assertSame('none', $metrics['db']);
            $this->assertSame(0, $metrics['db_queries']);
            $this->assertFalse($metrics['query_tracking_enabled']);

            $defaultDb = new \Ace\Database(['driver' => 'sqlite', 'database' => ':memory:']);
            $secondaryDb = new \Ace\Database(['driver' => 'sqlite', 'database' => ':memory:']);
            $defaultDb->recordQuery('SELECT 1', 2.0, true);
            $secondaryDb->recordQuery('SELECT * FROM heavy_report', 180.4, true);

            $noDbApp->db = $defaultDb;
            \Ace\Database::addConnection('spark_test_secondary', $secondaryDb);

            $combined = $method->invoke($noDbApp);
            $this->assertTrue($combined['db_connected']);
            $this->assertSame(2, $combined['db_queries']);
            $this->assertTrue($combined['query_tracking_enabled']);
            $this->assertCount(2, $combined['queries']);
            $this->assertSame('SELECT * FROM heavy_report', $combined['queries'][1]['sql']);
        } finally {
            \Ace\Database::disconnect('spark_test_secondary');
            Application::$app = $previousApp;
        }
    }
}
