<?php

namespace Tests\Unit;

use Ace\Application;
use Ace\Exceptions\ViteManifestException;
use Ace\View;
use PHPUnit\Framework\TestCase;

class ViewViteAndFormDirectivesTest extends TestCase
{
    protected View $view;
    protected string $tempViewsDir;
    protected string $tempCacheDir;

    private bool $hadPreviousApp = false;
    private ?Application $previousApp = null;
    private bool $hadPreviousRoot = false;
    private ?string $previousRoot = null;
    private ?string $tempProjectRoot = null;

    protected function setUp(): void
    {
        $this->tempViewsDir = sys_get_temp_dir() . '/ace_views_test_' . uniqid();
        $this->tempCacheDir = sys_get_temp_dir() . '/ace_cache_test_' . uniqid();
        mkdir($this->tempViewsDir, 0755, true);
        mkdir($this->tempCacheDir, 0755, true);

        $this->view = new View($this->tempViewsDir, $this->tempCacheDir);
    }

    protected function tearDown(): void
    {
        View::setViteNonce(null);

        if ($this->hadPreviousApp && $this->previousApp !== null) {
            Application::$app = $this->previousApp;
        }
        if ($this->hadPreviousRoot && $this->previousRoot !== null) {
            Application::$ROOT_DIR = $this->previousRoot;
        }

        $this->cleanup($this->tempViewsDir);
        $this->cleanup($this->tempCacheDir);
        if ($this->tempProjectRoot !== null) {
            $this->cleanup($this->tempProjectRoot);
        }
    }

    private function bootProjectRoot(array $viteConfig = []): string
    {
        $this->hadPreviousApp = isset(Application::$app);
        $this->previousApp = $this->hadPreviousApp ? Application::$app : null;
        $this->hadPreviousRoot = isset(Application::$ROOT_DIR);
        $this->previousRoot = $this->hadPreviousRoot ? Application::$ROOT_DIR : null;

        $root = sys_get_temp_dir() . '/ace_vite_root_' . uniqid();
        mkdir($root . '/public', 0755, true);
        $this->tempProjectRoot = $root;

        new Application($root, [
            'locale' => 'en',
            'fallback_locale' => 'en',
            'db' => ['database' => ''],
            'vite' => $viteConfig,
        ]);

        return $root;
    }

    private function cleanup(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $p = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($p) ? $this->cleanup($p) : @unlink($p);
        }
        @rmdir($dir);
    }

    public function test_compile_boolean_form_directives(): void
    {
        $ref = new \ReflectionClass($this->view);
        $method = $ref->getMethod('compileString');

        $template = '<input type="checkbox" @checked($isActive)>' .
                    '<option @selected($role === "admin")>Admin</option>' .
                    '<button @disabled($isDisabled)>Submit</button>' .
                    '<input @readonly($isReadOnly)>' .
                    '<input @required($isRequired)>';

        $compiled = $method->invoke($this->view, $template);

        $this->assertStringContainsString("<?php if(\$isActive): echo 'checked'; endif; ?>", $compiled);
        $this->assertStringContainsString("<?php if(\$role === \"admin\"): echo 'selected'; endif; ?>", $compiled);
        $this->assertStringContainsString("<?php if(\$isDisabled): echo 'disabled'; endif; ?>", $compiled);
        $this->assertStringContainsString("<?php if(\$isReadOnly): echo 'readonly'; endif; ?>", $compiled);
        $this->assertStringContainsString("<?php if(\$isRequired): echo 'required'; endif; ?>", $compiled);
    }

    public function test_compile_vite_directive(): void
    {
        $ref = new \ReflectionClass($this->view);
        $method = $ref->getMethod('compileString');

        $template = "@vite('resources/css/app.css', 'resources/js/app.js')";
        $compiled = $method->invoke($this->view, $template);

        $this->assertStringContainsString("<?php echo \\Ace\\View::renderVite('resources/css/app.css', 'resources/js/app.js'); ?>", $compiled);
    }

    public function test_render_vite_fallback_tags(): void
    {
        $html = View::renderVite('resources/css/app.css', 'resources/js/app.js');

        $this->assertStringContainsString('<link rel="stylesheet" href="/resources/css/app.css">', $html);
        $this->assertStringContainsString('<script type="module" src="/resources/js/app.js"></script>', $html);
    }

    public function test_global_vite_helper(): void
    {
        $this->assertTrue(function_exists('vite'));
        $html = vite('resources/css/app.css');
        $this->assertStringContainsString('<link rel="stylesheet" href="/resources/css/app.css">', $html);
    }

    public function test_compile_lang_react_refresh_and_include_first_directives(): void
    {
        $ref = new \ReflectionClass($this->view);
        $method = $ref->getMethod('compileString');

        $template = "@viteReactRefresh\n@lang('messages.welcome', ['name' => 'Ada'])\n@includeFirst(['admin/nav', 'nav'], ['user' => \$user])";
        $compiled = $method->invoke($this->view, $template);

        $this->assertStringContainsString("<?php echo \\Ace\\View::renderViteReactRefresh(); ?>", $compiled);
        $this->assertStringContainsString("<?php echo trans('messages.welcome', ['name' => 'Ada']); ?>", $compiled);
        $this->assertStringContainsString('$this->includeFirst((array)([\'admin/nav\', \'nav\'])', $compiled);
    }

    public function test_include_first_renders_first_existing_view(): void
    {
        mkdir($this->tempViewsDir . '/partials', 0755, true);
        file_put_contents($this->tempViewsDir . '/partials/nav.php', 'NAV-PARTIAL');

        $this->assertSame('NAV-PARTIAL', $this->view->includeFirst(['partials/missing', 'partials/nav']));
        $this->assertSame('', $this->view->includeFirst(['partials/missing', 'partials/also_missing']));
    }

    public function test_render_vite_uses_manifest_for_configured_build_dir_and_assets_url(): void
    {
        $root = $this->bootProjectRoot([
            'build_directory' => 'dist',
            'assets_url' => 'https://cdn.example.com/assets',
        ]);
        mkdir($root . '/public/dist', 0755, true);
        file_put_contents($root . '/public/dist/manifest.json', json_encode([
            'resources/js/app.js' => [
                'file' => 'assets/app-abc123.js',
                'css' => ['assets/app-def456.css'],
                'isEntry' => true,
            ],
        ]));

        $html = View::renderVite('resources/js/app.js');

        $this->assertStringContainsString('<script type="module" src="https://cdn.example.com/assets/assets/app-abc123.js"></script>', $html);
        $this->assertStringContainsString('<link rel="stylesheet" href="https://cdn.example.com/assets/assets/app-def456.css">', $html);
    }

    public function test_render_vite_uses_default_entries_from_config(): void
    {
        $root = $this->bootProjectRoot(['entries' => ['resources/js/app.js']]);
        mkdir($root . '/public/build/.vite', 0755, true);
        file_put_contents($root . '/public/build/.vite/manifest.json', json_encode([
            'resources/js/app.js' => ['file' => 'assets/app-999.js', 'isEntry' => true],
        ]));

        $html = View::renderVite();

        $this->assertStringContainsString('<script type="module" src="/build/assets/app-999.js"></script>', $html);
    }

    public function test_render_vite_without_entries_or_config_returns_empty_string(): void
    {
        $this->bootProjectRoot();

        $this->assertSame('', View::renderVite());
    }

    public function test_render_vite_throws_when_entry_is_missing_from_manifest(): void
    {
        $root = $this->bootProjectRoot();
        mkdir($root . '/public/build', 0755, true);
        file_put_contents($root . '/public/build/manifest.json', json_encode([
            'resources/js/app.js' => ['file' => 'assets/app-1.js', 'isEntry' => true],
        ]));

        $this->expectException(ViteManifestException::class);
        $this->expectExceptionMessage('resources/js/missing.js');
        View::renderVite('resources/js/missing.js');
    }

    public function test_render_vite_dev_mode_applies_nonce_and_react_refresh_preamble(): void
    {
        $root = $this->bootProjectRoot(['react_refresh' => true]);
        file_put_contents($root . '/public/hot', "http://localhost:5173\n");
        View::setViteNonce('nonce-123');

        $html = View::renderVite('resources/css/app.css', 'resources/js/app.js');

        $this->assertStringContainsString('<script type="module" src="http://localhost:5173/@vite/client" nonce="nonce-123"></script>', $html);
        $this->assertStringContainsString('<link rel="stylesheet" href="http://localhost:5173/resources/css/app.css" nonce="nonce-123">', $html);
        $this->assertStringContainsString('<script type="module" src="http://localhost:5173/resources/js/app.js" nonce="nonce-123"></script>', $html);
        $this->assertStringContainsString('import RefreshRuntime from "http://localhost:5173/@react-refresh";', $html);
        $this->assertStringContainsString('__vite_plugin_react_preamble_installed__', $html);
    }

    public function test_render_vite_react_refresh_is_empty_without_dev_server(): void
    {
        $this->bootProjectRoot();

        $this->assertSame('', View::renderViteReactRefresh());
    }
}
