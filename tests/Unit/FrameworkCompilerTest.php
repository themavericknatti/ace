<?php

namespace Tests\Unit;

use Ace\FrameworkCompiler;
use Ace\Ui\CompilerOverlay;
use PHPUnit\Framework\TestCase;

class FrameworkCompilerTest extends TestCase
{
    private string $tempRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempRoot = sys_get_temp_dir() . '/ace_compiler_test_' . bin2hex(random_bytes(4));
        mkdir($this->tempRoot . '/app/Controllers', 0755, true);
        mkdir($this->tempRoot . '/app/Models', 0755, true);
        mkdir($this->tempRoot . '/views', 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempRoot)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tempRoot, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($this->tempRoot);
        }
        parent::tearDown();
    }

    public function testDetectsSyntaxNamespaceViewAndUsageIssues(): void
    {
        file_put_contents($this->tempRoot . '/app/Controllers/BrokenController.php', "<?php\nnamespace App\\Controllers;\nclass BrokenController { public function x( { }\n");
        file_put_contents($this->tempRoot . '/app/Controllers/WrongNsController.php', "<?php\nnamespace App\\Wrong;\nclass WrongNsController {\n    public function index() {\n        dd('hi');\n        return User::all();\n    }\n}\n");
        file_put_contents($this->tempRoot . '/app/Models/BareModel.php', "<?php\nnamespace App\\Models;\nuse Ace\\Model;\nclass BareModel extends Model {}\n");
        file_put_contents($this->tempRoot . '/views/bad.php', "@if(\$a)\n<p>hello</p>\n");

        $compiler = new FrameworkCompiler($this->tempRoot);
        $report = $compiler->compile(fresh: true, writeReport: true);

        $this->assertFalse($report['ok']);
        $this->assertGreaterThanOrEqual(3, $report['error_count']);
        $this->assertGreaterThanOrEqual(3, $report['warning_count']);

        $categories = array_column($report['issues'], 'category');
        $this->assertContains('syntax', $categories);
        $this->assertContains('namespace', $categories);
        $this->assertContains('view', $categories);
        $this->assertContains('debug', $categories);
        $this->assertContains('perf', $categories);
        $this->assertContains('model', $categories);

        // Second incremental run should serve all files from cache
        $cached = $compiler->compile(fresh: false, writeReport: false);
        $this->assertSame(0, $cached['files_scanned']);
        $this->assertSame(4, $cached['files_cached']);

        // Report file should be readable via static helper
        $loaded = FrameworkCompiler::loadReport($this->tempRoot);
        $this->assertIsArray($loaded);
        $this->assertSame($report['error_count'], $loaded['error_count']);
    }

    public function testIncrementalCompileDetectsSameSizeChangesWithUnchangedModificationTime(): void
    {
        $file = $this->tempRoot . '/app/Controllers/QuickEditController.php';
        $original = "<?php\nnamespace App\\Controllers;\nclass QuickEditController { public function index() { \$unused = 1; } }\n";
        $fixed = str_replace('$unused = 1;', 'return 1;   ', $original);
        file_put_contents($file, $original);

        $compiler = new FrameworkCompiler($this->tempRoot);
        $initial = $compiler->compile(fresh: true, writeReport: true);
        $this->assertContains('unused_var', array_column($initial['issues'], 'category'));
        $this->assertSame(strlen($original), strlen($fixed));

        $mtime = filemtime($file);
        file_put_contents($file, $fixed);
        touch($file, $mtime);
        clearstatcache(true, $file);

        $updated = $compiler->compile(fresh: false, writeReport: true);

        $this->assertSame(1, $updated['files_scanned']);
        $this->assertNotContains('unused_var', array_column($updated['issues'], 'category'));
        $this->assertSame(0, FrameworkCompiler::loadReport($this->tempRoot)['warning_count']);
    }

    public function testUnchangedIncrementalCompileReusesTheReportWithoutRewritingIt(): void
    {
        $file = $this->tempRoot . '/app/Controllers/StableController.php';
        file_put_contents($file, "<?php\nnamespace App\\Controllers;\nclass StableController {}\n");

        $compiler = new FrameworkCompiler($this->tempRoot);
        $compiler->compile(fresh: true, writeReport: true);
        $reportFile = $compiler->reportPath();
        $oldTimestamp = time() - 120;
        touch($reportFile, $oldTimestamp);
        clearstatcache(true, $reportFile);

        $cached = $compiler->compile(fresh: false, writeReport: true);

        $this->assertSame(0, $cached['files_scanned']);
        $this->assertSame(1, $cached['files_cached']);
        $this->assertSame($oldTimestamp, filemtime($reportFile));
    }

    public function testDetectsUnusedAndUndefinedVariablesUnreachableCodeAndDuplicateKeys(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Controllers;

class SampleController
{
    public function demo(string $input): array
    {
        $unused = 'never read';
        $data = ['a' => 1, 'a' => 2];
        $used = $missingVar . $input;
        return ['data' => $data, 'used' => $used];
        $afterReturn = 123;
    }
}
PHP;
        file_put_contents($this->tempRoot . '/app/Controllers/SampleController.php', $code);

        $compiler = new FrameworkCompiler($this->tempRoot);
        $report = $compiler->compile(fresh: true, writeReport: false);

        $categories = array_column($report['issues'], 'category');
        $messages = implode("\n", array_column($report['issues'], 'message'));

        $this->assertContains('unused_var', $categories);
        $this->assertContains('undefined_var', $categories);
        $this->assertContains('unreachable', $categories);
        $this->assertContains('duplicate_key', $categories);
        $this->assertStringContainsString('$unused', $messages);
        $this->assertStringContainsString('$missingVar', $messages);
    }

    public function testDetectsRouteViewRefModelAndSecurityIssues(): void
    {
        mkdir($this->tempRoot . '/routes', 0755, true);
        file_put_contents($this->tempRoot . '/routes/web.php', "<?php\nuse App\\Controllers\\HomeController;\n\$router->get('/', [HomeController::class, 'missingAction']);\n");
        file_put_contents($this->tempRoot . '/app/Controllers/HomeController.php', "<?php\nnamespace App\\Controllers;\nclass HomeController {\n    public function index() {\n        unserialize('s:1:\"a\";');\n        return \$this->render('does_not_exist');\n    }\n}\n");
        file_put_contents($this->tempRoot . '/app/Models/NoTableModel.php', "<?php\nnamespace App\\Models;\nuse Ace\\Model;\nclass NoTableModel extends Model { protected array \$fillable = ['name']; }\n");

        $compiler = new FrameworkCompiler($this->tempRoot);
        $report = $compiler->compile(fresh: true, writeReport: false);

        $categories = array_column($report['issues'], 'category');
        $this->assertContains('route', $categories);
        $this->assertContains('view_ref', $categories);
        $this->assertContains('security', $categories);
        $this->assertContains('model', $categories);

        $firstIssue = $report['issues'][0];
        $this->assertArrayHasKey('snippet', $firstIssue);
        $this->assertNotEmpty($firstIssue['snippet']);
        $this->assertArrayHasKey('hint', $firstIssue);
        $this->assertNotEmpty($firstIssue['hint']);

        $cli = FrameworkCompiler::formatCliReport($report);
        $this->assertStringContainsString('>', $cli);
        $this->assertStringContainsString('Fix:', $cli);
    }

    public function testCompilerOverlayRendersIsolatedShadowDomWithMascot(): void
    {
        $report = [
            'error_count' => 1,
            'warning_count' => 2,
            'checked_at' => '2026-12-27T00:00:00+00:00',
            'issues' => [[
                'file' => 'app/Controllers/HomeController.php',
                'line' => 12,
                'severity' => 'error',
                'category' => 'syntax',
                'message' => 'Unexpected token }',
            ]],
        ];

        $html = CompilerOverlay::inject('<html><body><h1>App</h1></body></html>', $report, true, 'C:/xampp/htdocs/ace');
        $this->assertStringContainsString('data-ace-compiler-overlay', $html);
        $this->assertStringContainsString('attachShadow', $html);
        $this->assertStringContainsString('Spark found 1 compile error', $html);
        $this->assertStringContainsString('and 2 compiler warnings', $html);
        $this->assertStringContainsString('HomeController.php:12', $html);
        $this->assertStringContainsString('ace-mascot-svg', $html);
        $this->assertStringContainsString('vscode://file/', $html);
        $this->assertStringContainsString('data-ace-co-copy', $html);
        $this->assertStringContainsString('ace:open-compiler-overlay', $html);
    }

    public function testCompilerOverlayTreatsWarningOnlyReportsAsActionable(): void
    {
        $report = [
            'error_count' => 0,
            'warning_count' => 1,
            'issues' => [[
                'severity' => 'warning',
                'category' => 'unused_var',
                'file' => 'app/Controllers/HomeController.php',
                'line' => 12,
                'message' => 'Variable $unused is assigned but never used.',
            ]],
        ];

        $this->assertTrue(CompilerOverlay::hasDiagnostics($report));
        $this->assertFalse(CompilerOverlay::hasDiagnostics(['error_count' => 0, 'warning_count' => 0, 'issues' => []]));
    }

    public function testCompilerOverlayShowsSpecificWarningAndFixDetails(): void
    {
        $report = [
            'error_count' => 0,
            'warning_count' => 1,
            'checked_at' => '2026-12-27T00:00:00+00:00',
            'issues' => [[
                'file' => 'app/Controllers/HomeController.php',
                'line' => 12,
                'severity' => 'warning',
                'category' => 'unused_var',
                'message' => 'Variable $unused is assigned but never used.',
                'hint' => 'Remove this variable or use it.',
                'snippet' => [['num' => 12, 'code' => '$unused = true;', 'focus' => true]],
            ]],
        ];

        $html = CompilerOverlay::render($report, false, 'C:/xampp/htdocs/ace');

        $this->assertStringContainsString('Spark found 1 compiler warning', $html);
        $this->assertStringContainsString('app/Controllers/HomeController.php:12', $html);
        $this->assertStringContainsString('Variable $unused is assigned but never used.', $html);
        $this->assertStringContainsString('Fix: Remove this variable or use it.', $html);
        $this->assertStringContainsString('$unused = true;', $html);
        $this->assertStringContainsString('This warning will not stop compilation', $html);
    }

    public function testCompilerOverlayExplainsMissingDiagnosticDetails(): void
    {
        $html = CompilerOverlay::render([
            'error_count' => 0,
            'warning_count' => 1,
            'issues' => [],
        ]);

        $this->assertStringContainsString('The compiler report lists 1 diagnostic', $html);
        $this->assertStringContainsString('Reload this page to refresh the development report', $html);
    }
}
