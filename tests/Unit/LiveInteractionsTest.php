<?php

namespace Tests\Unit;

use Ace\Ui\LiveInteractions;
use Ace\Request;
use Ace\View;
use PHPUnit\Framework\TestCase;

class LiveInteractionsTest extends TestCase
{
    private string $projectRoot;

    protected function setUp(): void
    {
        $this->projectRoot = sys_get_temp_dir() . '/ace_live_' . bin2hex(random_bytes(5));
        mkdir($this->projectRoot, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectRoot);
        parent::tearDown();
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $item;
            is_dir($path) ? $this->removeDirectory($path) : @unlink($path);
        }
        @rmdir($directory);
    }

    public function test_install_is_opt_in_and_does_not_replace_project_assets_without_force(): void
    {
        $result = LiveInteractions::install($this->projectRoot);
        $asset = $this->projectRoot . '/public/assets/js/ace-live.js';

        $this->assertSame(['installed' => ['public/assets/js/ace-live.js'], 'skipped' => []], $result);
        $this->assertFileExists($asset);
        $this->assertStringContainsString("var methods = ['get', 'post', 'put', 'patch', 'delete'];", (string) file_get_contents($asset));

        file_put_contents($asset, 'project-owned asset');
        $secondInstall = LiveInteractions::install($this->projectRoot);

        $this->assertSame('project-owned asset', file_get_contents($asset));
        $this->assertSame(['installed' => [], 'skipped' => ['public/assets/js/ace-live.js']], $secondInstall);

        LiveInteractions::install($this->projectRoot, true);
        $this->assertStringContainsString('X-HTTP-Method-Override', (string) file_get_contents($asset));
    }

    public function test_script_supports_targeted_html_requests_and_safe_method_and_csrf_headers(): void
    {
        $script = LiveInteractions::script();

        $this->assertStringContainsString("var methods = ['get', 'post', 'put', 'patch', 'delete'];", $script);
        $this->assertStringContainsString("'data-ace-' + methods[i]", $script);
        $this->assertStringContainsString('data-ace-target', $script);
        $this->assertStringContainsString('X-Ace-Request', $script);
        $this->assertStringContainsString('X-CSRF-Token', $script);
        $this->assertStringContainsString('X-HTTP-Method-Override', $script);
        $this->assertStringContainsString('JSON.parse(body)', $script);
        $this->assertStringContainsString("emit(trigger, 'ace:error'", $script);
        $this->assertStringContainsString('data-ace-navigate', $script);
        $this->assertStringContainsString("response.headers.get('X-Ace-Title')", $script);
        $this->assertStringContainsString('window.history.pushState', $script);
        $this->assertStringContainsString("window.addEventListener('popstate'", $script);
        $this->assertStringContainsString('window.scrollTo(options.scrollX || 0, options.scrollY || 0)', $script);
        $this->assertStringContainsString('window.location.assign(url.href)', $script);
        $this->assertStringContainsString("if (trigger.hasAttribute('formaction') && trigger.formAction) return trigger.formAction;", $script);
        $this->assertStringContainsString('return form ? form.action : window.location.href;', $script);
        $this->assertStringContainsString('data-ace-loading', $script);
        $this->assertStringContainsString('data-ace-poll', $script);
        $this->assertStringContainsString('document.hidden', $script);
    }

    public function test_ace_live_view_directive_compiles_to_the_asset_renderer(): void
    {
        $view = new View(dirname(__DIR__, 2) . '/views', $this->projectRoot . '/compiled');

        $compiled = $view->compileString('@aceLive');

        $this->assertStringContainsString('View::renderAceLive()', $compiled);
    }

    public function test_request_identifies_ace_live_fragment_header(): void
    {
        $previousHeader = $_SERVER['HTTP_X_ACE_REQUEST'] ?? null;

        try {
            $_SERVER['HTTP_X_ACE_REQUEST'] = 'fragment';
            $this->assertTrue((new Request())->isFragmentRequest());

            $_SERVER['HTTP_X_ACE_REQUEST'] = 'other';
            $this->assertFalse((new Request())->isFragmentRequest());
        } finally {
            if ($previousHeader === null) {
                unset($_SERVER['HTTP_X_ACE_REQUEST']);
            } else {
                $_SERVER['HTTP_X_ACE_REQUEST'] = $previousHeader;
            }
        }
    }
}