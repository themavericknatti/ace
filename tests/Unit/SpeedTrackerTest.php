<?php

namespace Tests\Unit;

use Ace\Ui\SpeedTracker;
use PHPUnit\Framework\TestCase;

class SpeedTrackerTest extends TestCase
{
    public function testRenderUsesShadowDomAndMascotMoods(): void
    {
        $fast = SpeedTracker::render(42.5, 'get', '/dashboard', 10 * 1048576);
        $this->assertStringContainsString('attachShadow', $fast);
        $this->assertStringContainsString('data-ace-speed-tracker', $fast);
        $this->assertStringContainsString('data-mood=\"happy\"', $fast);
        $this->assertStringContainsString('Blazing! 42.5 ms', $fast);
        $this->assertStringContainsString('10.0 MB', $fast);

        $medium = SpeedTracker::render(420.0, 'post', '/users');
        $this->assertStringContainsString('data-mood=\"curious\"', $medium);
        $this->assertStringContainsString('Warming up: 420.0 ms', $medium);

        $slow = SpeedTracker::render(912.3, 'get', '/reports');
        $this->assertStringContainsString('data-mood=\"error\"', $slow);
        $this->assertStringContainsString('Slow load: 912.3 ms', $slow);
    }

    public function testInjectPlacesTrackerBeforeClosingBodyTag(): void
    {
        $html = '<html><body><h1>Hello</h1></body></html>';
        $output = SpeedTracker::inject($html, 12.34, 'GET', '/');

        $trackerPos = strpos($output, 'data-ace-speed-tracker');
        $bodyClosePos = strpos($output, '</body>');

        $this->assertNotFalse($trackerPos);
        $this->assertNotFalse($bodyClosePos);
        $this->assertLessThan($bodyClosePos, $trackerPos);
    }

    public function testRenderEscapesPathAndMethod(): void
    {
        $output = SpeedTracker::render(5.0, 'GET', '/search?q=<script>alert(1)</script>');
        $this->assertStringNotContainsString('<script>alert(1)</script>', $output);
        $this->assertStringContainsString('\\u0026lt;script\\u0026gt;', $output);
    }

    public function testShouldInjectReturnsFalseInCli(): void
    {
        $this->assertFalse(SpeedTracker::shouldInject('<html><body>hi</body></html>', 'development', false));
    }

    public function testRenderIncludesInteractiveInsightsPanelAndTips(): void
    {
        $output = SpeedTracker::render(820.0, 'GET', '/orders', null, [
            'env' => 'development',
            'status' => 200,
            'cache' => 'file',
            'db' => 'mysql',
            'session' => 'active',
            'opcache' => false,
            'request_id' => 'abcdef1234567890',
        ]);

        $this->assertStringContainsString('data-ace-st-panel', $output);
        $this->assertStringContainsString('Page Insights', $output);
        $this->assertStringContainsString('Click Spark for details', $output);
        $this->assertStringContainsString('Slow response', $output);
        $this->assertStringContainsString('Enable OPcache', $output);
        $this->assertStringContainsString('abcdef123456', $output);
    }

    public function testRenderIncludesSafeRouteFlightTimingsAndMiddleware(): void
    {
        $output = SpeedTracker::render(45.0, 'GET', '/books/secret-slug', null, [
            'route' => 'GET /books/{book}',
            'route_flight' => [
                'matched' => true,
                'method' => 'GET',
                'route' => '/books/{book}',
                'parameters' => ['book'],
                'middleware' => ['AuthMiddleware'],
                'timings' => [
                    'resolution_ms' => 0.1,
                    'binding_ms' => 0.2,
                    'middleware_ms' => 0.3,
                    'handler_ms' => 0.4,
                    'total_ms' => 1.0,
                ],
            ],
        ]);

        $this->assertStringContainsString('Middleware Stack', $output);
        $this->assertStringContainsString('Route Binding', $output);
        $this->assertStringContainsString('AuthMiddleware', $output);
        $this->assertStringContainsString('GET /books/{book}', $output);
    }

    public function testRenderIncludesUnifiedSparkUpgrades(): void
    {
        $output = SpeedTracker::render(45.0, 'GET', '/home', null, [
            'db_queries' => 3,
            'cache_hits' => 2,
            'cache_misses' => 1,
            'compile_errors' => 2,
            'compile_warnings' => 1,
            'request_id' => 'req-123456',
        ]);

        $this->assertStringContainsString('DB: 3q', $output);
        $this->assertStringContainsString('Cache: 2h', $output);
        $this->assertStringContainsString('2 compile errors', $output);
        $this->assertStringContainsString('ace:open-compiler-overlay', $output);
        $this->assertStringContainsString('data-ace-st-mini-toggle', $output);
        $this->assertStringContainsString('data-ace-st-theme-toggle', $output);
        $this->assertStringContainsString('data-ace-st-copy-id', $output);
        $this->assertStringContainsString('data-ace-st-hide-session', $output);
        $this->assertStringContainsString('data-ace-st-drag', $output);
        $this->assertStringContainsString('ace_st_streak', $output);
    }

    public function testRenderIncludes_development_diagnostics_tools_and_real_cache_counts(): void
    {
        $output = SpeedTracker::render(45.0, 'GET', '/home', null, [
            'cache_hits' => 0,
            'cache_misses' => 2,
            'request_timings' => ['Firewall' => 0.15],
            'queries' => [['sql' => 'SELECT * FROM books WHERE id = ?', 'duration_ms' => 125.4]],
            'live_reload' => true,
            'live_fingerprint' => 'abc123',
            'project_root' => dirname(__DIR__, 2),
            'compile_warnings' => 1,
            'compile_issues' => [[
                'severity' => 'warning',
                'file' => __FILE__,
                'line' => 10,
                'message' => 'Test source link',
            ]],
        ]);

        $this->assertStringContainsString('Cache: 0h/2m', $output);
        $this->assertStringContainsString('Request timeline', $output);
        $this->assertStringContainsString('Slow queries', $output);
        $this->assertStringContainsString('Browser errors and API calls', $output);
        $this->assertStringContainsString('Copy diagnostic report', $output);
        $this->assertStringContainsString('Recent requests', $output);
        $this->assertStringContainsString('vscode://file/', $output);
        $this->assertStringContainsString('ace:open-compiler-overlay', $output);
        $this->assertStringContainsString('/.ace/live-reload', $output);
    }

    public function testRenderShowsCompilerWarningDetailsInSparkInsights(): void
    {
        $output = SpeedTracker::render(320.0, 'GET', '/home', null, [
            'compile_warnings' => 1,
            'compile_issues' => [[
                'severity' => 'warning',
                'category' => 'unused_var',
                'file' => 'app/Controllers/HomeController.php',
                'line' => 12,
                'message' => 'Variable $unused is assigned but never used.',
                'hint' => 'Remove this variable or use it.',
            ]],
        ]);

        $this->assertStringContainsString('1 compiler warning', $output);
        $this->assertStringContainsString('data-mood=\"warning\"', $output);
        $this->assertStringContainsString('"isFast":false', $output);
        $this->assertStringContainsString('Compiler diagnostics', $output);
        $this->assertStringContainsString('app/Controllers/HomeController.php:12', $output);
        $this->assertStringContainsString('Variable $unused is assigned but never used.', $output);
        $this->assertStringContainsString('Remove this variable or use it.', $output);
        $this->assertStringContainsString('data-ace-st-open-compiler', $output);
    }

    public function testRenderExplainsWhenCompilerCountsHaveNoIssueDetails(): void
    {
        $output = SpeedTracker::render(45.0, 'GET', '/', null, [
            'compile_warnings' => 1,
        ]);

        $this->assertStringContainsString('The compiler report lists ', $output);
        $this->assertStringContainsString(', but has no source details.', $output);
        $this->assertStringContainsString('Reload the page to refresh it.', $output);
    }

    public function testRenderEscapesCompilerDiagnosticDetails(): void
    {
        $output = SpeedTracker::render(45.0, 'GET', '/', null, [
            'compile_warnings' => 1,
            'compile_issues' => [[
                'severity' => 'warning',
                'category' => 'unsafe',
                'file' => 'app/<img src=x onerror=alert(1)>.php',
                'line' => 1,
                'message' => '<script>alert(1)</script>',
                'hint' => 'Use &lt;safe&gt; output.',
            ]],
        ]);

        $this->assertStringNotContainsString('<script>alert(1)</script>', $output);
        $this->assertStringNotContainsString('<img src=x onerror=alert(1)>', $output);
        $this->assertStringContainsString('\\u0026lt;script\\u0026gt;alert(1)\\u0026lt;/script\\u0026gt;', $output);
    }

    public function testRenderDistinguishesDisconnectedAndPersistentDatabaseStates(): void
    {
        $disconnected = SpeedTracker::render(12.0, 'GET', '/', null, [
            'db' => 'none',
            'db_connected' => false,
            'db_queries' => 0,
            'query_tracking_enabled' => false,
        ]);
        $this->assertStringContainsString('"dbConnected":false', $disconnected);
        $this->assertStringContainsString('No database connection was opened on this request.', $disconnected);
        $this->assertStringContainsString('DB: 0q', $disconnected);

        $persistent = SpeedTracker::render(12.0, 'GET', '/', null, [
            'db' => 'mysql',
            'db_connected' => true,
            'db_queries' => 0,
            'query_tracking_enabled' => false,
        ]);
        $this->assertStringContainsString('DB: untracked', $persistent);
        $this->assertStringContainsString('Unavailable (persistent PDO)', $persistent);
        $this->assertStringContainsString('Query timing is unavailable while persistent PDO connections are enabled.', $persistent);

        $partial = SpeedTracker::render(12.0, 'GET', '/', null, [
            'db' => 'sqlite, mysql',
            'db_connected' => true,
            'db_queries' => 2,
            'query_tracking_enabled' => false,
        ]);
        $this->assertStringContainsString('DB: 2q+', $partial);
        $this->assertStringContainsString('2+ (partial)', $partial);
    }

    public function testRenderShowsSlowQueryBadgeTipAndDatabaseQueriesAndHandlesInvalidUtf8(): void
    {
        $output = SpeedTracker::render(180.0, 'GET', '/orders', null, [
            'db' => 'mysql',
            'db_connected' => true,
            'db_queries' => 2,
            'query_tracking_enabled' => true,
            'queries' => [
                ['sql' => "SELECT * FROM orders WHERE note = '\xC3'", 'duration_ms' => 145.6, 'success' => true],
                ['sql' => 'SELECT 1', 'duration_ms' => 1.2, 'success' => true],
            ],
        ]);

        $this->assertStringContainsString('var data = {', $output);
        $this->assertStringContainsString('"slowBadgeCount":1', $output);
        $this->assertStringContainsString('1 slow database query exceeded 100 ms', $output);
        $this->assertStringContainsString('Database queries', $output);
        $this->assertStringContainsString('data-ace-st-db-queries', $output);
        $this->assertStringContainsString('data-ace-st-open-insights', $output);
        $this->assertStringContainsString('database: {', $output);
    }
}
