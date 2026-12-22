<?php

namespace Tests\Unit;

use Ace\Application;
use Ace\Ui\DebugPage;
use Ace\Ui\DumpFormatter;
use Ace\Ui\Mascot;
use Ace\View;
use PHPUnit\Framework\TestCase;

class DebugUiFixture
{
    public string $name = 'Ace';
    protected int $secret = 7;
    private ?DebugUiFixture $child = null;

    public function setChild(DebugUiFixture $child): void
    {
        $this->child = $child;
    }
}

enum DebugUiStatus: string
{
    case Active = 'active';
}

class DebugUiTest extends TestCase
{
    protected function setUp(): void
    {
        $this->resetDebugPageStatics();
    }

    protected function tearDown(): void
    {
        $this->resetDebugPageStatics();
        parent::tearDown();
    }

    private function resetDebugPageStatics(): void
    {
        foreach (['renderCount' => 0, 'embedStylesEmitted' => false, 'embedScriptsEmitted' => false] as $property => $value) {
            $ref = new \ReflectionProperty(DebugPage::class, $property);
            $ref->setValue(null, $value);
        }
    }

    private function renderErrorView(string $view, array $params): string
    {
        $cacheDir = sys_get_temp_dir() . '/ace_ui_view_cache_' . uniqid('', true);
        mkdir($cacheDir, 0755, true);

        try {
            $viewRenderer = new View(dirname(__DIR__, 2) . '/views', $cacheDir);
            return $viewRenderer->render($view, $params);
        } finally {
            foreach (glob($cacheDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($cacheDir);
        }
    }

    public function test_mascot_renders_requested_mood_clamps_size_and_escapes_bubble(): void
    {
        $html = Mascot::render('locked', 999, '<script>alert(1)</script>');

        $this->assertStringContainsString('data-ace-mascot', $html);
        $this->assertStringContainsString('data-mood="locked"', $html);
        $this->assertStringContainsString('--mascot-size:260px', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);

        $fallback = Mascot::render('not-a-mood', 10);
        $this->assertStringContainsString('data-mood="neutral"', $fallback);
        $this->assertStringContainsString('--mascot-size:64px', $fallback);
    }

    public function test_dump_formatter_escapes_strings_and_keys(): void
    {
        $html = DumpFormatter::render(['<script>' => '<b>hi</b>']);

        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('&lt;b&gt;hi&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function test_dump_formatter_renders_objects_visibility_and_recursion(): void
    {
        $fixture = new DebugUiFixture();
        $fixture->setChild($fixture);

        $html = DumpFormatter::render($fixture);

        $this->assertStringContainsString('Tests\\Unit\\DebugUiFixture', $html);
        $this->assertStringContainsString('dd-vis-protected', $html);
        $this->assertStringContainsString('dd-vis-private', $html);
        $this->assertStringContainsString('(recursion detected)', $html);
        $this->assertStringContainsString('"Ace"', $html);
    }

    public function test_dump_formatter_renders_special_scalar_types(): void
    {
        $html = DumpFormatter::render([
            'enum' => DebugUiStatus::Active,
            'date' => new \DateTimeImmutable('2026-01-02 03:04:05'),
            'empty' => [],
            'zero' => 1.0,
        ]);

        $this->assertStringContainsString('Tests\\Unit\\DebugUiStatus::Active', $html);
        $this->assertStringContainsString('DateTimeImmutable', $html);
        $this->assertStringContainsString('2026-01-02 03:04:05', $html);
        $this->assertStringContainsString('[] empty', $html);
        $this->assertStringContainsString('1.0', $html);
    }

    public function test_dump_formatter_truncates_large_strings_and_collections(): void
    {
        $longString = str_repeat('a', DumpFormatter::MAX_STRING_PREVIEW) . 'TAIL-MARKER';
        $stringHtml = DumpFormatter::render($longString);

        $this->assertStringContainsString('dd-str-toggle', $stringHtml);
        $this->assertStringContainsString('dd-str-rest is-hidden', $stringHtml);
        $this->assertStringContainsString('Show all', $stringHtml);

        $many = range(1, DumpFormatter::MAX_CHILDREN + 10);
        $arrayHtml = DumpFormatter::render($many);

        $this->assertStringContainsString('+10 more items', $arrayHtml);
        $this->assertStringContainsString('limit ' . DumpFormatter::MAX_CHILDREN, $arrayHtml);
    }

    public function test_cli_formatter_uses_ansi_and_does_not_html_escape_text(): void
    {
        $out = DumpFormatter::renderCli(['html' => '<b>x</b>', 'empty' => []]);

        $this->assertStringContainsString("\033[", $out);
        $this->assertStringContainsString('"<b>x</b>"', $out);
        $this->assertStringNotContainsString('&lt;b&gt;', $out);
        $this->assertStringContainsString("\033[90m{ }\033[0m", $out);
    }

    public function test_debug_page_renders_standalone_ui_with_escaping_and_controls(): void
    {
        $html = DebugPage::render(
            [['payload' => '<script>alert(1)</script>', 'count' => 3], 42],
            [
                'file' => 'app/Models/User.php',
                'line' => 128,
                'caller' => 'App\\Controllers\\HomeController::index()',
                'is_dev' => false,
            ],
            true
        );

        $this->assertStringContainsString('<!DOCTYPE html>', $html);
        $this->assertStringContainsString('data-ace-mascot', $html);
        $this->assertStringContainsString('data-mood="debug"', $html);
        $this->assertStringContainsString('data-ace-dump-search', $html);
        $this->assertStringContainsString('data-ace-copy', $html);
        $this->assertStringContainsString('data-ace-dd-action="expand"', $html);
        $this->assertStringContainsString('data-ace-dd-action="collapse"', $html);
        $this->assertStringContainsString('app/Models/User.php:128', $html);
        $this->assertStringContainsString('App\\Controllers\\HomeController::index()', $html);
        $this->assertStringContainsString('2 variables', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('visible outside a development environment', $html);
    }

    public function test_debug_page_hides_production_warning_in_development(): void
    {
        $html = DebugPage::render([1], [
            'file' => 'app/Services/UserService.php',
            'line' => 7,
            'is_dev' => true,
        ], true);

        $this->assertStringNotContainsString('visible outside a development environment', $html);
        $this->assertStringContainsString('1 variable', $html);
        $this->assertStringContainsString('app/Services/UserService.php:7', $html);
    }

    public function test_debug_page_relativizes_paths_against_application_root(): void
    {
        $hadRoot = isset(Application::$ROOT_DIR);
        $previousRoot = $hadRoot ? Application::$ROOT_DIR : null;
        $root = dirname(__DIR__, 2);
        Application::$ROOT_DIR = $root;

        try {
            $html = DebugPage::render([1], [
                'file' => $root . '/app/Models/User.php',
                'line' => 9,
                'is_dev' => true,
            ], true);

            $this->assertStringContainsString('app/Models/User.php:9', $html);
            $this->assertStringNotContainsString(str_replace('\\', '/', $root), $html);
        } finally {
            if ($hadRoot && $previousRoot !== null) {
                Application::$ROOT_DIR = $previousRoot;
            }
        }
    }

    public function test_inline_dump_emits_assets_only_once(): void
    {
        $first = DebugPage::render(['a' => 1], ['file' => 'inline.php', 'line' => 3, 'is_dev' => true], false);
        $second = DebugPage::render(['b' => 2], ['file' => 'inline.php', 'line' => 4, 'is_dev' => true], false);

        $this->assertStringContainsString('ace-dump-embed', $first);
        $this->assertStringNotContainsString('<!DOCTYPE html>', $first);
        $this->assertStringContainsString('.ace-dump-embed', $first);
        $this->assertStringContainsString('window.AceUI', $first);

        $this->assertStringContainsString('ace-dump-embed', $second);
        $this->assertStringNotContainsString('.ace-dump-embed', $second);
        $this->assertStringNotContainsString('window.AceUI', $second);
    }

    public function test_cli_dump_outputs_context_vars_and_production_warning(): void
    {
        $out = DebugPage::cliDump([['html' => '<b>x</b>', 'empty' => []]], [
            'file' => 'app/Foo.php',
            'line' => 9,
            'caller' => 'Foo::bar()',
            'is_dev' => true,
        ]);

        $this->assertStringContainsString("\033[", $out);
        $this->assertStringContainsString('Foo::bar()', $out);
        $this->assertStringContainsString('Source:', $out);
        $this->assertStringContainsString('app/Foo.php:9', $out);
        $this->assertStringContainsString('"<b>x</b>"', $out);
        $this->assertStringNotContainsString('WARNING', $out);

        $prodOut = DebugPage::cliDump([1], [
            'file' => 'app/Bar.php',
            'line' => 2,
            'is_dev' => false,
        ]);
        $this->assertStringContainsString('WARNING', $prodOut);
    }

    public function test_403_error_view_renders_mascot_and_respects_debug_flag(): void
    {
        $debugHtml = $this->renderErrorView('errors/403', [
            'code' => 403,
            'message' => '<script>denied</script>',
            'errorId' => 'ERR-FORBID',
            'isDebug' => true,
        ]);

        $this->assertStringContainsString('data-accent="amber"', $debugHtml);
        $this->assertStringContainsString('data-mood="locked"', $debugHtml);
        $this->assertStringContainsString('403', $debugHtml);
        $this->assertStringContainsString('&lt;script&gt;denied&lt;/script&gt;', $debugHtml);
        $this->assertStringNotContainsString('<script>denied</script>', $debugHtml);
        $this->assertStringContainsString('ERR-FORBID', $debugHtml);
        $this->assertStringContainsString('window.AceUI', $debugHtml);

        $prodHtml = $this->renderErrorView('errors/403', [
            'code' => 403,
            'message' => 'secret ability detail',
            'isDebug' => false,
        ]);

        $this->assertStringNotContainsString('secret ability detail', $prodHtml);
        $this->assertStringContainsString('You do not have permission', $prodHtml);
    }

    public function test_404_error_view_renders_mascot_and_escapes_debug_message(): void
    {
        $html = $this->renderErrorView('errors/404', [
            'message' => '<b>missing</b>',
            'isDebug' => true,
        ]);

        $this->assertStringContainsString('data-accent="emerald"', $html);
        $this->assertStringContainsString('data-mood="sad"', $html);
        $this->assertStringContainsString('Lost in deep space', $html);
        $this->assertStringContainsString('&lt;b&gt;missing&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>missing</b>', $html);
    }

    public function test_500_error_view_debug_output_and_production_safety(): void
    {
        $exception = new \RuntimeException('<script>boom</script>');

        $debugHtml = $this->renderErrorView('errors/500', [
            'exception' => $exception,
            'message' => $exception->getMessage(),
            'code' => 500,
            'file' => 'C:/app/Service.php',
            'line' => 42,
            'trace' => "#0 /app/Service.php(42): run()\n#1 {main}",
            'errorId' => 'ERR-TEST1234',
            'hints' => [['title' => 'DB Hint', 'action' => 'Check <env>']],
            'isDebug' => true,
        ]);

        $this->assertStringContainsString('data-accent="rose"', $debugHtml);
        $this->assertStringContainsString('data-mood="error"', $debugHtml);
        $this->assertStringContainsString('ace-error-card-wide', $debugHtml);
        $this->assertStringContainsString('&lt;script&gt;boom&lt;/script&gt;', $debugHtml);
        $this->assertStringNotContainsString('<script>boom</script>', $debugHtml);
        $this->assertStringContainsString('RuntimeException', $debugHtml);
        $this->assertStringContainsString('C:/app/Service.php', $debugHtml);
        $this->assertStringContainsString('ace-trace', $debugHtml);
        $this->assertStringContainsString('data-ace-copy="#ace-stack-trace"', $debugHtml);
        $this->assertStringContainsString('#0 /app/Service.php(42): run()', $debugHtml);
        $this->assertStringContainsString('ERR-TEST1234', $debugHtml);
        $this->assertStringContainsString('Check &lt;env&gt;', $debugHtml);

        $prodHtml = $this->renderErrorView('errors/500', [
            'exception' => new \RuntimeException('secret database crash'),
            'message' => 'secret database crash',
            'code' => 500,
            'file' => 'C:/app/Service.php',
            'line' => 42,
            'trace' => 'SECRET-TRACE-MARKER',
            'errorId' => 'ERR-PROD',
            'hints' => [],
            'isDebug' => false,
        ]);

        $this->assertStringContainsString('An internal server error occurred', $prodHtml);
        $this->assertStringContainsString('ERR-PROD', $prodHtml);
        $this->assertStringNotContainsString('secret database crash', $prodHtml);
        $this->assertStringNotContainsString('SECRET-TRACE-MARKER', $prodHtml);
        $this->assertStringNotContainsString('RuntimeException', $prodHtml);
        $this->assertStringNotContainsString('ace-stack-trace', $prodHtml);
    }

    public function test_503_error_view_renders_sleeping_mascot_and_escaped_message(): void
    {
        $html = $this->renderErrorView('errors/503', [
            'message' => 'Back at <b>noon</b>',
        ]);

        $this->assertStringContainsString('data-accent="amber"', $html);
        $this->assertStringContainsString('data-mood="sleep"', $html);
        $this->assertStringContainsString('503', $html);
        $this->assertStringContainsString('Back at &lt;b&gt;noon&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>noon</b>', $html);
        $this->assertStringContainsString('Refresh page', $html);
    }
}
