<?php

namespace Tests\Unit;

use Ace\Application;
use Ace\HtmlString;
use Ace\View;
use PHPUnit\Framework\TestCase;

class ViewEngineTest extends TestCase
{
    private string $viewsDir;
    private string $cacheDir;
    private View $view;
    private ?Application $previousApp = null;
    private ?string $previousRootDir = null;
    private bool $hadRootDir = false;

    protected function setUp(): void
    {
        $this->viewsDir = sys_get_temp_dir() . '/ace_views_' . uniqid('', true);
        $this->cacheDir = sys_get_temp_dir() . '/ace_view_cache_' . uniqid('', true);
        mkdir($this->viewsDir, 0755, true);
        mkdir($this->cacheDir, 0755, true);

        $this->view = new View($this->viewsDir, $this->cacheDir);

        $this->previousApp = isset(Application::$app) ? Application::$app : null;
        $this->hadRootDir = isset(Application::$ROOT_DIR);
        $this->previousRootDir = $this->hadRootDir ? Application::$ROOT_DIR : null;

        View::resetShared();
    }

    protected function tearDown(): void
    {
        View::resetShared();

        if ($this->previousApp !== null) {
            Application::$app = $this->previousApp;
        }
        if ($this->hadRootDir && $this->previousRootDir !== null) {
            Application::$ROOT_DIR = $this->previousRootDir;
        }

        $this->cleanup($this->viewsDir);
        $this->cleanup($this->cacheDir);
        $_SESSION = [];
        $_GET = [];
        $_POST = [];
        $_SERVER = [];
        parent::tearDown();
    }

    private function cleanup(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($path) ? $this->cleanup($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function viewFile(string $name, string $content): void
    {
        $path = $this->viewsDir . '/' . $name . '.php';
        @mkdir(dirname($path), 0755, true);
        file_put_contents($path, $content);
    }

    private function bootApp(array $config = []): Application
    {
        $app = new Application(dirname(__DIR__, 2), array_merge(['env' => 'testing'], $config));
        Application::$app = $app;
        return $app;
    }

    public function test_top_level_render_duration_accumulates_and_can_be_reset(): void
    {
        $this->viewFile('timed', '<?php usleep(1000); ?>Rendered');

        $this->assertSame('Rendered', $this->view->render('timed'));
        $firstDuration = $this->view->getRenderDurationMs();
        $this->assertGreaterThan(0.0, $firstDuration);

        $this->view->render('timed');
        $this->assertGreaterThanOrEqual($firstDuration, $this->view->getRenderDurationMs());

        $this->view->resetRenderDuration();
        $this->assertSame(0.0, $this->view->getRenderDurationMs());
    }

    // =========================================================================
    // Echoes, comments & raw regions
    // =========================================================================

    public function test_escaped_and_raw_echoes_and_html_string(): void
    {
        $this->viewFile('echo', '{{ $unsafe }}|{!! $unsafe !!}|{{ $safe }}|{{ $missing ?? "fallback" }}');

        $html = $this->view->render('echo', [
            'unsafe' => '<script>alert(1)</script>',
            'safe' => new HtmlString('<strong>ok</strong>'),
        ]);

        $this->assertSame(
            '&lt;script&gt;alert(1)&lt;/script&gt;|<script>alert(1)</script>|<strong>ok</strong>|fallback',
            $html
        );
    }

    public function test_comments_escapes_verbatim_php_and_unknown_at_rules(): void
    {
        $template = '{{-- hidden comment --}}'
            . '@@if($x)'
            . '@{{ $x }}'
            . '@verbatim @if($x) {{ $x }} @endverbatim'
            . '<?php echo "@if(1)"; ?>'
            . '@media (max-width: 640px) { .a { color: red; } }'
            . '@click="open = true"';

        $this->assertSame('<?php echo "@if(1)"; ?>', $this->view->compileString('<?php echo "@if(1)"; ?>'));

        $this->viewFile('raw', $template);
        $html = $this->view->render('raw');

        $this->assertStringContainsString('@if($x)', $html);
        $this->assertStringNotContainsString('hidden comment', $html);
        $this->assertStringContainsString('{{ $x }}', $html);
        $this->assertStringContainsString('@if($x) {{ $x }}', $html);
        $this->assertStringContainsString('@if(1)', $html);
        $this->assertStringContainsString('@media (max-width: 640px)', $html);
        $this->assertStringContainsString('@click="open = true"', $html);
    }

    public function test_compiled_cache_recompiles_when_source_changes_without_timestamp_change(): void
    {
        $this->viewFile('freshness', 'first');
        $source = $this->viewsDir . '/freshness.php';
        $sourceTime = time() - 60;
        touch($source, $sourceTime);

        $this->assertSame('first', $this->view->render('freshness'));

        file_put_contents($source, 'updated');
        touch($source, $sourceTime);

        $freshView = new View($this->viewsDir, $this->cacheDir);
        $this->assertSame('updated', $freshView->render('freshness'));
    }

    public function test_custom_compiler_directive_renders_generated_php(): void
    {
        $this->view->directive('upper', static fn(string $expression): string =>
            'echo strtoupper(' . $expression . ');'
        );
        $this->viewFile('custom_directive', '@upper($name)');

        $this->assertSame('ACE', $this->view->render('custom_directive', ['name' => 'Ace']));

        $freshView = (new View($this->viewsDir, $this->cacheDir))->directive(
            'upper',
            static fn(string $expression): string => 'echo strtolower(' . $expression . ');'
        );
        $this->assertSame('ace', $freshView->render('custom_directive', ['name' => 'Ace']));
    }

    public function test_custom_directive_cache_tracks_captured_compiler_values(): void
    {
        $this->viewFile('captured_directive', '@prefix($name)');
        $makeCompiler = static fn(string $prefix): callable => static fn(string $expression): string =>
            'echo ' . var_export($prefix, true) . ' . ' . $expression . ';';

        $firstView = (new View($this->viewsDir, $this->cacheDir))->directive('prefix', $makeCompiler('A'));
        $secondView = (new View($this->viewsDir, $this->cacheDir))->directive('prefix', $makeCompiler('B'));

        $this->assertSame('AAce', $firstView->render('captured_directive', ['name' => 'Ace']));
        $this->assertSame('BAce', $secondView->render('captured_directive', ['name' => 'Ace']));
    }

    public function test_php_directives_inline_and_block(): void
    {
        $this->viewFile('php', '@php($a = 2; $b = 3;)@php $sum = $a + $b; @endphp{{ $sum }}');

        $this->assertSame('5', $this->view->render('php'));
    }

    // =========================================================================
    // Control flow
    // =========================================================================

    public function test_conditionals_with_nested_parens_and_quotes(): void
    {
        $this->viewFile('cond', '@if($a === ")" || (strlen($b) > 2 && $c))yes@elseif($d)maybe@else no@endif');
        $this->viewFile('unless', '@unless($hidden)shown@endunless');
        $this->viewFile('isset', '@isset($name)set@endisset @empty($items)none@endempty');

        $this->assertSame('yes', $this->view->render('cond', ['a' => ')', 'b' => 'ab', 'c' => false, 'd' => false]));
        $this->assertSame('maybe', $this->view->render('cond', ['a' => 'x', 'b' => 'ab', 'c' => true, 'd' => true]));
        $this->assertSame(' no', $this->view->render('cond', ['a' => 'x', 'b' => 'ab', 'c' => true, 'd' => false]));
        $this->assertSame('shown', $this->view->render('unless', ['hidden' => false]));
        $this->assertSame('set none', $this->view->render('isset', ['name' => 'Ace', 'items' => []]));
    }

    public function test_switch_for_and_while_directives(): void
    {
        $this->viewFile('switch', '@switch($role)@case("admin")Admin@break@case("editor")Editor@break@default Guest@endswitch');
        $this->viewFile('for', '@for($i = 0; $i < 3; $i++){{ $i }}@endfor');
        $this->viewFile('while', '@php($n = 0;)@while($n < 2){{ $n }}@php($n++;)@endwhile');

        $this->assertSame('Admin', $this->view->render('switch', ['role' => 'admin']));
        $this->assertSame('Editor', $this->view->render('switch', ['role' => 'editor']));
        $this->assertSame(' Guest', $this->view->render('switch', ['role' => 'guest']));
        $this->assertSame('012', $this->view->render('for'));
        $this->assertSame('01', $this->view->render('while'));
    }

    public function test_forelse_renders_items_or_empty_branch(): void
    {
        $this->viewFile('forelse', '@forelse($items as $item){{ $item }}@empty none @endforelse');

        $this->assertSame('ab', $this->view->render('forelse', ['items' => ['a', 'b']]));
        $this->assertSame(' none ', $this->view->render('forelse', ['items' => []]));
    }

    public function test_empty_array_is_falsy_in_view_conditions(): void
    {
        $this->viewFile('empty_check', '@if($items)has@else none@endif');

        $this->assertSame(' none', $this->view->render('empty_check', ['items' => []]));
        $this->assertSame('has', $this->view->render('empty_check', ['items' => ['x']]));
    }

    // =========================================================================
    // Loops & $loop metadata
    // =========================================================================

    public function test_loop_metadata_and_nested_loop_restoration(): void
    {
        $this->viewFile('loop', '@foreach($groups as $group)'
            . '[{{ $loop->iteration }}/{{ $loop->count }}|first={{ $loop->first ? "1" : "0" }}|last={{ $loop->last ? "1" : "0" }}|even={{ $loop->even ? "1" : "0" }}|rem={{ $loop->remaining }}:'
            . '@foreach($group as $item){{ $loop->index }}:{{ $loop->parent->index }}:{{ $item }},@endforeach'
            . '|after={{ $loop->index }}]@endforeach');

        $html = $this->view->render('loop', ['groups' => [['a', 'b'], ['c']]]);

        $this->assertStringContainsString('[1/2|first=1|last=0|even=0|rem=1:0:0:a,1:0:b,|after=0]', $html);
        $this->assertStringContainsString('[2/2|first=0|last=1|even=1|rem=0:0:1:c,|after=1]', $html);
    }

    public function test_loop_works_with_generator_and_break(): void
    {
        $this->viewFile('gen', '@foreach($items as $item)@if($item === "b")@break @endif{{ $item }}@endforeach|done');
        $generator = (static function () {
            yield 'a';
            yield 'b';
            yield 'c';
        })();

        $this->assertSame('a|done', $this->view->render('gen', ['items' => $generator]));
    }

    // =========================================================================
    // Layouts, sections, stacks & once
    // =========================================================================

    public function test_layout_sections_inline_and_expressions(): void
    {
        $this->viewFile('layouts/base', '<title>@yield("title", "Default")</title><main>@yield("content")</main><aside>@yield("side")</aside>');
        $this->viewFile('page', '@extends("layouts/base")@section("title", $pageTitle)@section("content")Hello {{ $name }}@endsection@section("side")Side@endsection');

        $html = $this->view->render('page', ['pageTitle' => 'My Page', 'name' => '<Ace>']);

        $this->assertSame('<title>My Page</title><main>Hello &lt;Ace&gt;</main><aside>Side</aside>', $html);
    }

    public function test_section_show_and_append_overwrite(): void
    {
        $this->viewFile('layouts/app', '[@yield("content")]');
        $this->viewFile('show', '@extends("layouts/app")@section("content")A@show');
        $this->viewFile('append', '@section("content", "A")@section("content")B@append{!! $this->yieldSection("content") !!}');

        $this->assertSame('[A]', $this->view->render('show'));
        $this->assertSame('AB', $this->view->render('append'));
    }

    public function test_push_stack_prepend_and_once(): void
    {
        $this->viewFile('layouts/stack', '<head>@stack("scripts")</head><body>@yield("content")@stack("styles")</body>');
        $this->viewFile('partial', '@once@push("scripts")<script>once()</script>@endpush@endonce');
        $this->viewFile('stackpage', '@extends("layouts/stack")@push("styles")<link rel="a">@endpush@prepend("styles")<link rel="z">@endprepend@push("scripts")<script>custom()</script>@endpush@section("content")@include("partial")@include("partial")@endsection');

        $html = $this->view->render('stackpage');

        $this->assertSame('<head><script>custom()</script><script>once()</script></head><body><link rel="z"><link rel="a"></body>', $html);
    }

    public function test_nested_render_calls_preserve_outer_layout_state(): void
    {
        $this->viewFile('layouts/nested', '<wrap>@yield("content")</wrap>');
        $this->viewFile('partials/box', '<box>{{ $value }}</box>');
        $this->viewFile('nestedpage', '@extends("layouts/nested")@section("content")A@php echo $this->render("partials/box", ["value" => "B"]) @endphpC@endsection');

        $this->assertSame('<wrap>A<box>B</box>C</wrap>', $this->view->render('nestedpage'));
    }

    // =========================================================================
    // Components, slots, includes
    // =========================================================================

    public function test_components_with_props_defaults_and_named_slots(): void
    {
        $this->viewFile('components/alert', '@props(["type" => "info", "title" => "Notice"])<div class="alert-{{ $type }}"><h4>{{ $title }}</h4><em>{!! $header ?? "" !!}</em><p>{{ $slot }}</p></div>');
        $this->viewFile('comp', '@component("components/alert", ["type" => "warning"])@slot("header")<b>Head</b>@endslot Hi {{ $name }}@endcomponent');

        $html = $this->view->render('comp', ['name' => 'Ada']);

        $this->assertStringContainsString('<div class="alert-warning">', $html);
        $this->assertStringContainsString('<h4>Notice</h4>', $html);
        $this->assertStringContainsString('<em><b>Head</b></em>', $html);
        $this->assertStringContainsString('<p> Hi Ada</p>', $html);
    }

    public function test_include_variants_and_each(): void
    {
        $this->viewFile('partials/item', '[{{ $key }}={{ $item }}]');
        $this->viewFile('partials/empty', 'EMPTY');
        $this->viewFile('partials/hello', 'Hello {{ $who }}');
        $this->viewFile('includes', '@include("partials/hello", ["who" => "Ace"])|@includeIf("partials/missing")|@includeIf("partials/hello", ["who" => "X"])|@includeWhen($yes, "partials/hello", ["who" => "Yes"])|@includeUnless($yes, "partials/hello", ["who" => "No"])|@each("partials/item", $items, "item", "partials/empty")');

        $html = $this->view->render('includes', ['yes' => true, 'items' => ['a' => 1, 'b' => 2], 'who' => 'Parent']);

        $this->assertStringContainsString('Hello Ace', $html);
        $this->assertStringContainsString('Hello X', $html);
        $this->assertStringContainsString('Hello Yes', $html);
        $this->assertStringNotContainsString('Hello No', $html);
        $this->assertStringContainsString('[a=1][b=2]', $html);

        $emptyHtml = $this->view->render('includes', ['yes' => false, 'items' => []]);
        $this->assertStringContainsString('EMPTY', $emptyHtml);
    }

    public function test_include_does_not_leak_renderer_internals(): void
    {
        $this->viewFile('partials/vars', '{{ (isset($view) || isset($params) || isset($compiledViewFile)) ? "leak" : "clean" }}|{{ isset($vendor) ? "leak" : "clean" }}');
        $this->viewFile('parent', '@include("partials/vars")');

        $this->assertSame('clean|clean', $this->view->render('parent'));
    }

    // =========================================================================
    // Attribute helpers & JSON
    // =========================================================================

    public function test_class_style_json_and_form_directives(): void
    {
        $this->viewFile('attrs', '<div class="@class(["p-4", "font-bold" => $bold, "hidden" => $hidden])" style="@style(["color" => $color, "display" => $block ? "block" : false])"></div>'
            . '<input @checked($checked) @disabled($disabled)>'
            . '<script>var data = @json($data);</script>');

        $html = $this->view->render('attrs', [
            'bold' => true,
            'hidden' => false,
            'color' => 'red',
            'block' => true,
            'checked' => true,
            'disabled' => false,
            'data' => ['html' => '</script><script>alert(1)</script>'],
        ]);

        $this->assertStringContainsString('class="p-4 font-bold"', $html);
        $this->assertStringContainsString('style="color: red; display: block;"', $html);
        $this->assertStringContainsString('<input checked >', $html);
        $this->assertStringNotContainsString('disabled', $html);
        $this->assertStringNotContainsString('</script><script>alert(1)', $html);
        $this->assertStringContainsString('\u003C/script\u003E', $html);
    }

    // =========================================================================
    // Environment, shared data, composers, errors, old()
    // =========================================================================

    public function test_env_and_production_directives(): void
    {
        $this->bootApp(['env' => 'testing']);
        $this->viewFile('env', '@env("testing")T@endenv@env("production")P@endenv@production@else NP@endproduction');

        $this->assertSame('T NP', trim($this->view->render('env')));
    }

    public function test_shared_data_and_view_composers(): void
    {
        View::share('siteName', 'Ace');
        View::composer('partials/*', function (array $data, string $view): array {
            return ['viewName' => $view, 'fromComposer' => $data['siteName'] . '!'];
        });

        $this->viewFile('partials/child', '{{ $siteName }}|{{ $viewName }}|{{ $fromComposer }}|{{ $local }}');
        $this->viewFile('shared', '@include("partials/child", ["local" => "L"])');

        $this->assertSame('Ace|partials/child|Ace!|L', $this->view->render('shared'));
    }

    public function test_error_directive_reads_model_bag_and_session_errors(): void
    {
        $app = $this->bootApp();
        $this->viewFile('errors', '@error("email"){{ $message }}@enderror|@error("user.name"){{ $message }}@enderror');

        $fromBag = $this->view->render('errors', [
            'errors' => ['email' => ['Email is required'], 'user' => ['name' => ['Name is required']]],
        ]);
        $this->assertSame('Email is required|Name is required', $fromBag);

        $app->session->setFlash('errors', ['email' => ['From session']]);
        $fromSession = $this->view->render('errors');
        $this->assertSame('From session|', $fromSession);
    }

    public function test_old_helper_reads_both_flash_bags_and_dot_notation(): void
    {
        $app = $this->bootApp();
        $app->session->setFlash('old', ['name' => 'Ada', 'user' => ['email' => 'ada@example.com']]);

        $this->assertSame('Ada', old('name', 'fallback'));
        $this->assertSame('ada@example.com', old('user.email'));
        $this->assertSame('fallback', old('missing', 'fallback'));

        $app->session->setFlash('_old_input', ['name' => 'Grace']);
        $this->assertSame('Grace', old('name'));
    }

    // =========================================================================
    // Performance & caching
    // =========================================================================

    public function test_compiled_cache_is_versioned_reused_and_cleared(): void
    {
        $this->viewFile('cache', 'Hello {{ $name }}');
        $this->assertSame('Hello Ace', $this->view->render('cache', ['name' => 'Ace']));

        $files = glob($this->cacheDir . '/*.php') ?: [];
        $this->assertCount(1, $files);
        $compiled = (string) file_get_contents($files[0]);
        $this->assertStringContainsString('AceViewCompiler: ' . View::COMPILER_VERSION, $compiled);
        $this->assertStringContainsString('View::escape($name)', $compiled);

        $this->assertSame('Hello Ace', $this->view->render('cache', ['name' => 'Ace']));
        $this->assertCount(1, glob($this->cacheDir . '/*.php') ?: []);

        $cachedView = new class($this->viewsDir, $this->cacheDir) extends View {
            public int $compileCalls = 0;

            public function compileString(string $content, string $salt = ''): string
            {
                $this->compileCalls++;
                return parent::compileString($content, $salt);
            }
        };
        $this->assertSame('Hello Ace', $cachedView->render('cache', ['name' => 'Ace']));
        $this->assertSame(0, $cachedView->compileCalls);

        $this->assertSame(1, $this->view->clearCache());
        $this->assertCount(0, glob($this->cacheDir . '/*.php') ?: []);
    }

    public function test_garbage_collection_removes_older_compiler_artifacts(): void
    {
        $this->viewFile('versioned_cache', 'current');
        $this->view->render('versioned_cache');

        $legacyCache = $this->cacheDir . '/legacy.php';
        $source = str_replace('\\', '/', $this->viewsDir . '/versioned_cache.php');
        file_put_contents(
            $legacyCache,
            "<?php // Source: {$source} ?>\n<?php // AceViewCompiler: 2.1 ?>\n"
        );

        $this->view->garbageCollectCache();

        $this->assertFileDoesNotExist($legacyCache);
        $this->assertCount(1, glob($this->cacheDir . '/*.php') ?: []);
    }
}
