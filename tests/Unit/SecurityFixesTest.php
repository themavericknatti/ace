<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ace\Model;
use Ace\Request;
use Ace\Response;
use Ace\UploadService;
use Ace\Firewall;
use Ace\JsonResource;
use Ace\Paginator;
use Ace\Middlewares\CorsMiddleware;

class UnguardedModel extends Model
{
    public static function tableName(): string { return 'unguarded'; }
    public function primaryKey(): string { return 'id'; }
    public function rules(): array { return []; }
}

class PartiallyGuardedModel extends Model
{
    public static function tableName(): string { return 'partially_guarded'; }
    public function primaryKey(): string { return 'id'; }
    public function rules(): array { return []; }
    protected array $guarded = ['is_admin'];
}

class TestableCorsFixMiddleware extends CorsMiddleware
{
    public function resolve(string $origin, array $allowed): string
    {
        return $this->resolveAllowedOrigin($origin, $allowed);
    }
}

class TestableFirewall extends Firewall
{
    public function render(string $id, string $message, int $code): string
    {
        return $this->renderBlockPage($id, $message, $code);
    }
}

class TestableResponse extends Response
{
    public function sanitize(string $name): string
    {
        return $this->sanitizeDownloadFilename($name);
    }
}

class JsonRequestStub extends Request
{
    public string $raw = '';

    public function getRawRequestContent(): string
    {
        return $this->raw;
    }
}

class SecurityFixesTest extends TestCase
{
    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        $_SERVER = [];
        $_FILES = [];
    }

    public function test_cors_wildcard_does_not_match_lookalike_domain(): void
    {
        $middleware = new TestableCorsFixMiddleware();
        $this->assertEquals('', $middleware->resolve('https://evil-example.com', ['*.example.com']));
        $this->assertEquals('', $middleware->resolve('https://example.com', ['*.example.com']));
        $this->assertEquals('https://api.example.com', $middleware->resolve('https://api.example.com', ['*.example.com']));
    }

    public function test_mass_assignment_defaults_to_deny_all(): void
    {
        $model = new UnguardedModel();
        $model->loadData(['name' => 'Hacker', 'is_admin' => 1]);
        $this->assertNull($model->name);
        $this->assertNull($model->is_admin);

        $partial = new PartiallyGuardedModel();
        $partial->loadData(['name' => 'Jane', 'is_admin' => 1]);
        $this->assertEquals('Jane', $partial->name);
        $this->assertNull($partial->is_admin);
    }

    public function test_user_model_hides_password_and_uses_fillable(): void
    {
        $user = new \App\Models\User();
        $user->forceFill(['id' => 1, 'name' => 'Jane', 'email' => 'jane@example.com', 'password' => 'secret-hash', 'is_admin' => 1]);
        $array = $user->toArray();

        $this->assertArrayNotHasKey('password', $array);
        $this->assertArrayHasKey('name', $array);
    }

    public function test_model_casts_convert_api_values(): void
    {
        $model = new class extends Model {
            protected array $casts = ['id' => 'int', 'active' => 'bool', 'meta' => 'json'];
            public static function tableName(): string { return 'casted'; }
            public function primaryKey(): string { return 'id'; }
            public function rules(): array { return []; }
        };
        $model->forceFill(['id' => '42', 'active' => '1', 'meta' => '{"a":1}']);

        $this->assertSame(42, $model->id);
        $this->assertTrue($model->active);
        $array = $model->toArray();
        $this->assertSame(42, $array['id']);
        $this->assertTrue($array['active']);
        $this->assertSame(['a' => 1], $array['meta']);
    }

    public function test_upload_service_blocks_svg_and_deep_php_payloads(): void
    {
        $svg = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ace_test_' . uniqid() . '.tmp';
        file_put_contents($svg, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $service = new UploadService();
        $result = $service->uploadFile([
            'name' => 'logo.svg',
            'tmp_name' => $svg,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($svg),
        ], sys_get_temp_dir());
        @unlink($svg);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Executable', $result['error']);

        $deep = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ace_test_' . uniqid() . '.tmp';
        file_put_contents($deep, str_repeat('A', 10000) . '<?php system("id"); ?>');
        $result2 = $service->uploadFile([
            'name' => 'notes.txt',
            'tmp_name' => $deep,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($deep),
        ], sys_get_temp_dir());
        @unlink($deep);
        $this->assertFalse($result2['success']);
        $this->assertStringContainsString('Embedded executable code', $result2['error']);
    }

    public function test_firewall_block_page_escapes_message(): void
    {
        $firewall = new TestableFirewall();
        $html = $firewall->render('ACE-1', '<img src=x onerror=alert(1)>', 403);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('&lt;img', $html);
    }

    public function test_download_filename_is_sanitized(): void
    {
        $response = new TestableResponse();
        $this->assertEquals('evilLocation: evil.pdf', $response->sanitize("evil\r\nLocation: evil.pdf"));
        $this->assertEquals('report.pdf', $response->sanitize('../../report.pdf'));
        $this->assertEquals('download', $response->sanitize("\r\n"));
    }

    public function test_request_query_is_api_aware_and_malformed_json_is_400(): void
    {
        $_GET = ['page' => '2', 'search' => '<script>x</script>hello'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/articles';

        $request = new Request();
        $this->assertTrue($request->isApi());
        $this->assertTrue($request->isAjax());
        $this->assertEquals('2', $request->query('page'));
        $this->assertEquals('hello', $request->query('search'));

        $_SERVER['CONTENT_TYPE'] = 'application/json';
        $jsonRequest = new JsonRequestStub();
        $jsonRequest->raw = '{bad json';
        try {
            $jsonRequest->getBody();
            $this->fail('Expected 400 exception');
        } catch (\Exception $e) {
            $this->assertEquals(400, $e->getCode());
        }

        $valid = new JsonRequestStub();
        $valid->raw = '{"title":"Hello"}';
        $this->assertEquals(['title' => 'Hello'], $valid->getBody());
    }

    public function test_request_body_is_cached(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['name' => 'First'];
        $request = new Request();
        $this->assertEquals(['name' => 'First'], $request->getBody());

        $_POST = ['name' => 'Changed'];
        $this->assertEquals(['name' => 'First'], $request->getBody());
        $request->resetInputCache();
        $this->assertEquals(['name' => 'Changed'], $request->getBody());
    }

    public function test_json_resource_supports_paginator_meta_and_links(): void
    {
        $items = [
            ['id' => 1, 'name' => 'A'],
            ['id' => 2, 'name' => 'B'],
        ];
        $paginator = new Paginator($items, 10, 2, 1, ['path' => '/api/items', 'query' => []]);
        $encoded = JsonResource::collectionResponse($paginator);
        $decoded = json_decode($encoded, true);

        $this->assertCount(2, $decoded['data']);
        $this->assertEquals(10, $decoded['meta']['total']);
        $this->assertEquals(2, $decoded['meta']['per_page']);
        $this->assertArrayHasKey('next', $decoded['links']);
    }
}
