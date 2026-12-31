<?php

namespace Tests\Unit;

use Ace\Inspector;
use PHPUnit\Framework\TestCase;

class InspectorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = __DIR__ . DIRECTORY_SEPARATOR . '.inspector-' . bin2hex(random_bytes(5));
        foreach (['app/Controllers', 'app/Models', 'app/Services', 'routes', 'views', 'config'] as $directory) {
            mkdir($this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $directory), 0777, true);
        }

        $this->write('app/Controllers/UsedController.php', <<<'PHP'
<?php
namespace App\Controllers;
class UsedController
{
    public function index(): string
    {
        foreach ([1] as $id) {
            $post = \App\Models\Post::query()->find($id);
        }
        return $this->render('missing.page');
    }

    public function unusedAction(): string
    {
        return 'not called';
    }
}
PHP);
        $this->write('app/Controllers/OrphanController.php', <<<'PHP'
<?php
namespace App\Controllers;
class OrphanController
{
    public function index(): string { return 'orphan'; }
}
PHP);
        $this->write('app/Models/Post.php', <<<'PHP'
<?php
namespace App\Models;
class Post
{
    public function category()
    {
        return $this->belongsTo(MissingCategory::class);
    }
}
PHP);
        $this->write('app/Services/AlphaService.php', <<<'PHP'
<?php
namespace App\Services;
use App\Services\BetaService;
class AlphaService { public function __construct(BetaService $service) {} }
PHP);
        $this->write('app/Services/BetaService.php', <<<'PHP'
<?php
namespace App\Services;
use App\Services\AlphaService;
class BetaService { public function __construct(AlphaService $service) {} }
PHP);
        $this->write('app/Services/UnusedService.php', <<<'PHP'
<?php
namespace App\Services;
class UnusedService {}
PHP);
        $this->write('app/Services/FirstService.php', <<<'PHP'
<?php
namespace App\Services;
class FirstService
{
    public function shared(string $value): string
    {
        return str_repeat('exact duplicate business logic body ', 4) . $value . ' and this substantial suffix keeps the shared behavior meaningful';
    }
}
PHP);
        $this->write('app/Services/SecondService.php', <<<'PHP'
<?php
namespace App\Services;
class SecondService
{
    public function shared(string $value): string
    {
        return str_repeat('exact duplicate business logic body ', 4) . $value . ' and this substantial suffix keeps the shared behavior meaningful';
    }
}
PHP);
        $this->write('routes/web.php', <<<'PHP'
<?php
use App\Controllers\UsedController;
$router->get('/posts', [UsedController::class, 'index'])->name('posts.index');
$router->get('/broken', [MissingController::class, 'show']);
$router->get('/invoke', MissingInvokableController::class);
PHP);
        $this->write('views/layout.php', "<?php @include('partials.missing'); ?>\n");
        $this->write('config/dormant.php', "<?php return ['never_read' => true];\n");
        $this->write('config/dormant-json.json', "{\"enabled\": true}\n");
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->root)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function test_inspector_reports_static_application_issues(): void
    {
        $report = (new Inspector($this->root))->inspect();
        $findings = $report['findings'];
        $messages = array_column($findings, 'message');
        $categories = array_column($findings, 'category');

        $this->assertContains('routes', $categories);
        $this->assertContains('relationships', $categories);
        $this->assertContains('views', $categories);
        $this->assertContains('dependencies', $categories);
        $this->assertContains('queries', $categories);
        $this->assertContains('controllers', $categories);
        $this->assertContains('services', $categories);
        $this->assertContains('duplicates', $categories);
        $this->assertContains('configuration', $categories);
        $this->assertContains('Named route [posts.index] has no statically detectable internal reference.', $messages);
        $this->assertContains('Controller [App\\Controllers\\OrphanController] has no statically detectable route or app-code reference.', $messages);
        $this->assertContains('configuration', $categories);
        $this->assertTrue((bool) array_filter($findings, static fn(array $finding): bool => $finding['file'] === 'config/dormant-json.json'));
        $this->assertSame(count($findings), $report['summary']['total']);
    }

    public function test_inspector_can_format_text_and_json_reports(): void
    {
        $report = (new Inspector($this->root))->inspect();
        $json = Inspector::toJson($report);
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame($report, $decoded);
        $this->assertStringContainsString('Ace Inspection', Inspector::format($report));
        $this->assertStringContainsString('Suggestion:', Inspector::format($report));
    }

    private function write(string $relativePath, string $contents): void
    {
        $path = $this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        file_put_contents($path, $contents);
    }
}