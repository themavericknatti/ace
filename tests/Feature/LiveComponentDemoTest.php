<?php

namespace Tests\Feature;

use Ace\Application;
use PHPUnit\Framework\TestCase;

class LiveComponentDemoTest extends TestCase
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

        $root = dirname(__DIR__, 2);
        $this->app = new Application($root, [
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
        $router = $this->app->router;
        require $root . '/routes/web.php';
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

    public function test_home_and_dedicated_page_render_the_opt_in_component(): void
    {
        $home = $this->app->test()->get('/');
        $demo = $this->app->test()->get('/live-demo');

        $home->assertStatus(200);
        $this->assertStringContainsString('home-live-counter', $home->body());
        $this->assertStringContainsString('href="/live-demo"', $home->body());
        $this->assertStringContainsString('ace-live.js', $home->body());

        $demo->assertStatus(200);
        $this->assertStringContainsString('live-demo-counter', $demo->body());
        $this->assertStringContainsString('data-ace-live-count', $demo->body());
        $this->assertStringContainsString('value="decrement"', $demo->body());
        $this->assertStringContainsString('value="increment"', $demo->body());
        $this->assertStringContainsString('value="reset"', $demo->body());
    }

    public function test_demo_component_hydrates_each_allowlisted_counter_action(): void
    {
        $initial = $this->app->test()->get('/live-demo')->body();
        $this->assertCountIs($initial, 7);

        $incremented = $this->postAction($initial, 'increment')->assertStatus(200)->body();
        $this->assertCountIs($incremented, 8);

        $decremented = $this->postAction($incremented, 'decrement')->assertStatus(200)->body();
        $this->assertCountIs($decremented, 7);

        $reset = $this->postAction($decremented, 'reset')->assertStatus(200)->body();
        $this->assertCountIs($reset, 0);
    }

    public function test_demo_component_keeps_the_standard_post_redirect_fallback(): void
    {
        $initial = $this->app->test()->get('/live-demo')->body();
        $fields = $this->stateFields($initial);
        $fields['_ace_live_action'] = 'increment';

        $response = $this->app->test()->post('/live/counter', $fields, ['Referer' => '/live-demo']);

        $response->assertStatus(303)->assertHeader('Location', '/live-demo');
        $this->assertCountIs($this->app->test()->get('/live-demo')->body(), 8);
    }

    private function postAction(string $html, string $action): \Ace\HttpTestResponse
    {
        $fields = $this->stateFields($html);
        $fields['_ace_live_action'] = $action;

        return $this->app->test()->post('/live/counter', $fields, ['X-Ace-Request' => 'fragment']);
    }

    private function stateFields(string $html): array
    {
        return [
            '_ace_live_id' => $this->hiddenValue($html, '_ace_live_id'),
            '_ace_live_state' => $this->hiddenValue($html, '_ace_live_state'),
            '_ace_live_signature' => $this->hiddenValue($html, '_ace_live_signature'),
            '_ace_live_fallback' => $this->hiddenValue($html, '_ace_live_fallback'),
            'csrf_token' => $this->hiddenValue($html, 'csrf_token'),
        ];
    }

    private function hiddenValue(string $html, string $name): string
    {
        $pattern = '/name="' . preg_quote($name, '/') . '" value="([^"]*)"/';
        $this->assertMatchesRegularExpression($pattern, $html);
        preg_match($pattern, $html, $matches);

        return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function assertCountIs(string $html, int $count): void
    {
        $this->assertStringContainsString('data-ace-live-count aria-live="polite" aria-atomic="true"', $html);
        $this->assertMatchesRegularExpression('/<output[^>]*data-ace-live-count[^>]*>' . $count . '<\/output>/', $html);
    }
}