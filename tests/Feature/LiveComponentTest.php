<?php

namespace Tests\Feature;

use Ace\Application;
use Ace\LiveComponent;
use PHPUnit\Framework\TestCase;

class LiveComponentTest extends TestCase
{
    private Application $app;
    private mixed $previousScriptName;
    private mixed $previousSession;
    private bool $hadSession;

    protected function setUp(): void
    {
        $this->previousScriptName = $_SERVER['SCRIPT_NAME'] ?? null;
        $this->hadSession = isset($_SESSION);
        $this->previousSession = $_SESSION ?? null;
        $_SESSION = [];
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $this->app = new Application(dirname(__DIR__, 2), [
            'security' => [
                'maintenance' => ['check_enabled' => false],
                'firewall' => ['enabled' => false],
                'security_headers' => ['enabled' => false],
                'rate_limit' => ['enabled' => false],
                'cors' => ['enabled' => false],
                'csrf' => ['enabled' => true],
            ],
            'speed_tracker' => false,
        ]);
        $this->app->router->liveComponent('/live/counter', LiveCounterComponent::class);
        $this->app->router->get('/counter-page', static fn(): string => (string) live_component(
            LiveCounterComponent::class,
            ['startingCount' => 3],
            'counter-main'
        ));
    }

    protected function tearDown(): void
    {
        if ($this->previousScriptName === null) {
            unset($_SERVER['SCRIPT_NAME']);
        } else {
            $_SERVER['SCRIPT_NAME'] = $this->previousScriptName;
        }
        if ($this->hadSession) {
            $_SESSION = $this->previousSession;
        } else {
            unset($_SESSION);
        }
    }

    public function test_component_renders_as_an_opt_in_ace_live_form_with_signed_state(): void
    {
        $response = $this->app->test()->get('/counter-page');

        $response->assertStatus(200);
        $this->assertStringContainsString('action="/live/counter"', $response->body());
        $this->assertStringContainsString('data-ace-post', $response->body());
        $this->assertStringContainsString('data-ace-target="#counter-main"', $response->body());
        $this->assertStringContainsString('name="_ace_live_action" value="increment"', $response->body());
        $this->assertStringContainsString('>3</button>', $response->body());
        $this->assertMatchesRegularExpression('/name="_ace_live_signature" value="[a-f0-9]{64}"/', $response->body());
    }

    public function test_fragment_action_hydrates_signed_state_runs_action_and_renders_updated_component(): void
    {
        $initial = $this->app->test()->get('/counter-page')->body();
        $state = $this->hiddenValue($initial, '_ace_live_state');
        $signature = $this->hiddenValue($initial, '_ace_live_signature');
        $id = $this->hiddenValue($initial, '_ace_live_id');

        $response = $this->app->test()->post('/live/counter', [
            '_ace_live_id' => $id,
            '_ace_live_state' => $state,
            '_ace_live_signature' => $signature,
            '_ace_live_action' => 'increment',
            '_ace_live_fallback' => $this->hiddenValue($initial, '_ace_live_fallback'),
            'csrf_token' => $this->hiddenValue($initial, 'csrf_token'),
        ], ['X-Ace-Request' => 'fragment']);

        $response->assertStatus(200);
        $this->assertStringContainsString('>4</button>', $response->body());
        $this->assertStringContainsString('name="_ace_live_state"', $response->body());
    }

    public function test_tampered_component_state_is_rejected(): void
    {
        $initial = $this->app->test()->get('/counter-page')->body();
        $state = $this->hiddenValue($initial, '_ace_live_state');
        $signature = $this->hiddenValue($initial, '_ace_live_signature');
        $id = $this->hiddenValue($initial, '_ace_live_id');
        $tamperedState = substr($state, 0, -1) . ($state[-1] === 'A' ? 'B' : 'A');

        $response = $this->app->test()->post('/live/counter', [
            '_ace_live_id' => $id,
            '_ace_live_state' => $tamperedState,
            '_ace_live_signature' => $signature,
            '_ace_live_action' => 'increment',
            '_ace_live_fallback' => $this->hiddenValue($initial, '_ace_live_fallback'),
            'csrf_token' => $this->hiddenValue($initial, 'csrf_token'),
        ], ['X-Ace-Request' => 'fragment']);

        $response->assertStatus(400);
    }

    public function test_only_declared_component_actions_can_be_dispatched(): void
    {
        $initial = $this->app->test()->get('/counter-page')->body();
        $response = $this->app->test()->post('/live/counter', [
            '_ace_live_id' => $this->hiddenValue($initial, '_ace_live_id'),
            '_ace_live_state' => $this->hiddenValue($initial, '_ace_live_state'),
            '_ace_live_signature' => $this->hiddenValue($initial, '_ace_live_signature'),
            '_ace_live_action' => 'deleteEverything',
            '_ace_live_fallback' => $this->hiddenValue($initial, '_ace_live_fallback'),
            'csrf_token' => $this->hiddenValue($initial, 'csrf_token'),
        ], ['X-Ace-Request' => 'fragment']);

        $response->assertStatus(403);
    }

    public function test_non_fragment_component_submission_uses_a_regular_post_redirect(): void
    {
        $initial = $this->app->test()->get('/counter-page')->body();

        $response = $this->app->test()->post('/live/counter', [
            '_ace_live_id' => $this->hiddenValue($initial, '_ace_live_id'),
            '_ace_live_state' => $this->hiddenValue($initial, '_ace_live_state'),
            '_ace_live_signature' => $this->hiddenValue($initial, '_ace_live_signature'),
            '_ace_live_action' => 'increment',
            '_ace_live_fallback' => $this->hiddenValue($initial, '_ace_live_fallback'),
            'csrf_token' => $this->hiddenValue($initial, 'csrf_token'),
        ], ['Referer' => '/counter-page']);

        $response->assertStatus(303)->assertHeader('Location', '/counter-page');
        $this->assertStringContainsString('>4</button>', $this->app->test()->get('/counter-page')->body());
    }

    public function test_unregistered_component_and_ordinary_links_are_not_intercepted(): void
    {
        $script = \Ace\Ui\LiveInteractions::script();

        $this->assertStringContainsString('if (!method || methods.indexOf(method) === -1) return;', $script);
        $this->app->router->liveComponent('/live/invalid', \stdClass::class);
        $this->expectException(\InvalidArgumentException::class);
        \Ace\LiveComponentRenderer::render(\stdClass::class, '/live/invalid');
    }

    public function test_registered_component_is_not_initialized_for_an_unrelated_route(): void
    {
        LiveComponentRequestProbe::$instances = 0;
        $this->app->router->liveComponent('/live/probe', LiveComponentRequestProbe::class);
        $this->app->router->get('/ordinary', static fn(): string => 'ordinary response');

        $response = $this->app->test()->get('/ordinary');

        $response->assertStatus(200);
        $this->assertSame('ordinary response', $response->body());
        $this->assertSame(0, LiveComponentRequestProbe::$instances);
    }

    public function test_component_route_registration_does_not_autoload_component_classes(): void
    {
        $className = 'Tests\\Feature\\UnloadedLiveComponentProbe';
        $autoloaded = false;
        $loader = static function (string $class) use (&$autoloaded, $className): void {
            if ($class === $className) {
                $autoloaded = true;
            }
        };
        spl_autoload_register($loader);

        try {
            $this->app->router->liveComponent('/live/unloaded-probe', $className);
            $this->assertFalse($autoloaded);
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    private function hiddenValue(string $html, string $name): string
    {
        $pattern = '/name="' . preg_quote($name, '/') . '" value="([^"]*)"/';
        $this->assertMatchesRegularExpression($pattern, $html);
        preg_match($pattern, $html, $matches);
        return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}

final class LiveCounterComponent extends LiveComponent
{
    protected array $state = ['count' => 0];
    protected array $actions = ['increment'];

    protected function mount(array $props): void
    {
        $this->state['count'] = (int) ($props['startingCount'] ?? 0);
    }

    public function increment(LiveCounterService $counterService): void
    {
        $this->state['count'] = $counterService->increment($this->state['count']);
    }

    public function render(): string
    {
        return '<button type="submit" name="_ace_live_action" value="increment">'
            . (int) $this->state['count']
            . '</button>';
    }
}

final class LiveCounterService
{
    public function increment(int $value): int
    {
        return $value + 1;
    }
}

final class LiveComponentRequestProbe extends LiveComponent
{
    public static int $instances = 0;

    public function __construct()
    {
        self::$instances++;
    }

    public function render(): string
    {
        return 'probe';
    }
}