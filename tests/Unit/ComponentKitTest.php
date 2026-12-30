<?php

namespace Tests\Unit;

use Ace\Ui\ComponentKit;
use Ace\View;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ComponentKitTest extends TestCase
{
    private string $projectRoot;

    protected function setUp(): void
    {
        $this->projectRoot = sys_get_temp_dir() . '/ace_ui_kit_' . uniqid('', true);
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

    public function test_install_presets_and_does_not_replace_project_files_by_default(): void
    {
        $installed = ComponentKit::install($this->projectRoot, 'ace');

        $this->assertCount(10, $installed['installed']);
        $this->assertSame([], $installed['skipped']);
        $this->assertFileExists($this->projectRoot . '/views/components/ui/button.php');
        $this->assertFileExists($this->projectRoot . '/public/assets/css/ace-ui.css');

        $buttonPath = $this->projectRoot . '/views/components/ui/button.php';
        file_put_contents($buttonPath, 'project custom button');
        $secondInstall = ComponentKit::install($this->projectRoot, 'ace');

        $this->assertSame('project custom button', file_get_contents($buttonPath));
        $this->assertContains('views/components/ui/button.php', $secondInstall['skipped']);

        ComponentKit::install($this->projectRoot, 'ace', true);
        $this->assertStringContainsString('ace-ui-button--primary', (string) file_get_contents($buttonPath));
    }

    public function test_ace_stylesheet_has_a_distinct_palette_interactions_and_reduced_motion_support(): void
    {
        ComponentKit::install($this->projectRoot, 'ace');
        $css = (string) file_get_contents($this->projectRoot . '/public/assets/css/ace-ui.css');

        $this->assertStringContainsString('--ace-accent: #d9f36a', $css);
        $this->assertStringContainsString('--ace-primary: #124f55', $css);
        $this->assertStringContainsString('.ace-ui-button:hover:not(:disabled)', $css);
        $this->assertStringContainsString('.ace-ui-card:hover', $css);
        $this->assertStringContainsString('@media (prefers-reduced-motion: reduce)', $css);
    }

    public function test_all_presets_render_the_same_component_api_and_escape_user_values(): void
    {
        $expectedButtonClasses = [
            'ace' => 'ace-ui-button--primary',
            'bootstrap' => 'btn-primary',
            'tailwind' => 'bg-indigo-600',
        ];
        $expectedBadgeClasses = [
            'ace' => 'ace-ui-badge--success',
            'bootstrap' => 'bg-success text-white',
            'tailwind' => 'bg-emerald-100',
        ];
        $template = <<<'VIEW'
@component("components/ui/button", ["variant" => "primary"])Continue@endcomponent
@component("components/ui/badge", ["tone" => "success"])Ready@endcomponent
@component("components/ui/alert", ["type" => "warning", "title" => "Heads up"])Please wait@endcomponent
@component("components/ui/card", ["title" => "Profile", "subtitle" => "Your details"])Content@slot("footer")Save@endslot@endcomponent
@component("components/ui/input", ["name" => "email", "label" => "Email <script>", "error" => "Required <value>"])@endcomponent
@component("components/ui/textarea", ["name" => "bio", "label" => "Biography"])A note@endcomponent
@component("components/ui/nav-link", ["href" => "/dashboard", "active" => true])Dashboard@endcomponent
@component("components/ui/navbar", ["brand" => "Demo", "href" => "/"])@component("components/ui/nav-link", ["href" => "/dashboard"])Dashboard@endcomponent@slot("actions")Sign in@endslot@endcomponent
@component("components/ui/footer", ["text" => "Copyright 2026"])About@endcomponent
VIEW;

        foreach (ComponentKit::variants() as $variant) {
            $root = $this->projectRoot . '/' . $variant;
            mkdir($root, 0755, true);
            ComponentKit::install($root, $variant);

            $viewsDir = $root . '/views';
            $cacheDir = $root . '/storage/views';
            if (!is_dir($viewsDir)) {
                mkdir($viewsDir, 0755, true);
            }
            mkdir($cacheDir, 0755, true);
            file_put_contents($viewsDir . '/showcase.php', $template);

            $html = (new View($viewsDir, $cacheDir))->render('showcase');

            $this->assertStringContainsString($expectedButtonClasses[$variant], $html);
            $this->assertStringContainsString($expectedBadgeClasses[$variant], $html);
            $this->assertStringContainsString('Heads up', $html);
            $this->assertStringContainsString('Save', $html);
            $this->assertStringContainsString('name="email"', $html);
            $this->assertStringContainsString('Email &lt;script&gt;', $html);
            $this->assertStringContainsString('Required &lt;value&gt;', $html);
            $this->assertStringContainsString('aria-describedby="email-error"', $html);
            $this->assertStringContainsString('aria-current="page"', $html);
            $this->assertStringContainsString('Copyright 2026', $html);
            $this->assertStringContainsString('Sign in', $html);
        }
    }

    public function test_unknown_variant_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ComponentKit::install($this->projectRoot, 'foundation');
    }

    public function test_framework_cli_installs_a_preset_and_shows_command_help(): void
    {
        $root = $this->projectRoot . '/cli';
        mkdir($root . '/vendor', 0755, true);
        copy(dirname(__DIR__, 2) . '/ace', $root . '/ace');
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        file_put_contents(
            $root . '/vendor/autoload.php',
            '<?php require_once ' . var_export($autoload, true) . ';'
        );

        [$helpExitCode, $helpOutput, $helpError] = $this->runCli($root, ['ui:install', '--help']);
        $this->assertSame(0, $helpExitCode, $helpError);
        $this->assertStringContainsString('Usage: php ace ui:install [ace|bootstrap|tailwind] [--force]', $helpOutput);

        [$exitCode, $output, $error] = $this->runCli($root, ['ui:install', 'tailwind']);

        $this->assertSame(0, $exitCode, (string) $error);
        $this->assertStringContainsString('Installed views/components/ui/navbar.php', (string) $output);
        $this->assertFileExists($root . '/views/components/ui/navbar.php');
        $this->assertFileDoesNotExist($root . '/public/assets/css/ace-ui.css');
    }

    /**
     * @param string[] $arguments
     * @return array{int, string, string}
     */
    private function runCli(string $root, array $arguments): array
    {
        $command = array_merge([PHP_BINARY, $root . '/ace'], $arguments);
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = proc_open($command, $descriptors, $pipes, $root);
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), (string) $output, (string) $error];
    }
}