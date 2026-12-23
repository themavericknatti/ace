<?php

namespace Tests\Unit;

use Ace\Application;
use Ace\Controller;
use Ace\Lang;
use Ace\Response;
use PHPUnit\Framework\TestCase;

class ControllerLocaleTest extends TestCase
{
    private Application $app;
    private Controller $controller;
    private ?string $originalReferer = null;
    private ?string $originalAppUrl = null;

    protected function setUp(): void
    {
        $this->originalReferer = $_SERVER['HTTP_REFERER'] ?? null;
        $this->originalAppUrl = $_ENV['APP_URL'] ?? null;
        $_GET = [];

        $this->app = new Application(dirname(__DIR__, 2), [
            'url' => 'http://example.test',
            'locale' => 'en',
            'fallback_locale' => 'en',
            'supported_locales' => ['en', 'fr'],
        ]);
        $this->app->session->remove('locale');
        $this->controller = new Controller();
        Lang::configure('en', 'en');
    }

    protected function tearDown(): void
    {
        $_GET = [];
        if ($this->originalReferer === null) {
            unset($_SERVER['HTTP_REFERER']);
        } else {
            $_SERVER['HTTP_REFERER'] = $this->originalReferer;
        }
        if ($this->originalAppUrl === null) {
            unset($_ENV['APP_URL']);
        } else {
            $_ENV['APP_URL'] = $this->originalAppUrl;
        }
        $this->app->session->remove('locale');
        Lang::configure('en', 'en', null);
    }

    public function test_get_and_set_locale_with_session_persistence(): void
    {
        $this->assertSame('en', $this->controller->getLocale());

        $result = $this->controller->setLocale('FR');
        $this->assertSame('fr', $result);
        $this->assertSame('fr', $this->controller->getLocale());
        $this->assertSame('fr', $this->app->session->get('locale'));

        // Unsupported locale is ignored
        $ignored = $this->controller->setLocale('de');
        $this->assertSame('fr', $ignored);
        $this->assertSame('fr', $this->controller->getLocale());
        $this->assertSame('fr', $this->app->session->get('locale'));

        // Unsafe format is rejected even without an allowlist
        $this->assertSame('fr', $this->controller->setLocale('../etc', []));
    }

    public function test_set_locale_without_persistence_does_not_write_session(): void
    {
        $this->controller->setLocale('fr', null, false);
        $this->assertSame('fr', $this->controller->getLocale());
        $this->assertFalse($this->app->session->has('locale'));
    }

    public function test_set_locale_allows_valid_format_when_no_allowlist_configured(): void
    {
        unset($this->app->config['supported_locales']);

        $this->assertSame([], $this->controller->supportedLocales());
        $this->assertSame('es', $this->controller->setLocale('es'));
        $this->assertSame('es', $this->controller->getLocale());
        $this->assertSame('es', $this->controller->setLocale('../../bad'));
    }

    public function test_supported_locales_normalizes_and_deduplicates(): void
    {
        $this->assertSame(['en', 'fr'], $this->controller->supportedLocales());
        $this->assertSame(['en', 'pt_br'], $this->controller->supportedLocales([' EN ', 'pt_BR', 'en', '../bad']));
    }

    public function test_resolve_locale_precedence_query_session_config(): void
    {
        // 1. Falls back to config default
        $this->assertSame('en', $this->controller->resolveLocale());

        // 2. Session overrides config
        $this->app->session->set('locale', 'fr');
        $this->assertSame('fr', $this->controller->resolveLocale());

        // 3. Query param overrides session and persists
        $_GET['lang'] = 'en';
        $this->app->request->resetInputCache();
        $this->assertSame('en', $this->controller->resolveLocale());
        $this->assertSame('en', $this->app->session->get('locale'));

        // 4. Invalid query param falls through to session
        $_GET['lang'] = 'xx';
        $this->app->request->resetInputCache();
        $this->assertSame('en', $this->controller->resolveLocale());
    }

    public function test_switch_locale_persists_and_strips_lang_query_from_safe_referer(): void
    {
        $captured = [];
        $this->app->response = new class($captured) extends Response {
            public array $targets;
            public function __construct(array &$targets)
            {
                $this->targets = &$targets;
            }
            public function redirect(string $url, int $statusCode = 302, array $flashData = []): void
            {
                $this->targets[] = $url;
            }
        };

        $_ENV['APP_URL'] = 'http://example.test';
        $_SERVER['HTTP_REFERER'] = 'http://example.test/products?page=2&lang=en';

        $this->controller->switchLocale('fr');

        $this->assertSame('fr', $this->controller->getLocale());
        $this->assertSame('fr', $this->app->session->get('locale'));
        $this->assertSame(['/products?page=2'], $captured);

        // External referer falls back safely to '/'
        $captured = [];
        $_SERVER['HTTP_REFERER'] = 'https://evil.example/phish?lang=fr';
        $this->controller->switchLocale('en');

        $this->assertSame('en', $this->controller->getLocale());
        $this->assertSame(['/'], $captured);

        // Protocol-relative referer falls back safely to '/'
        $captured = [];
        $_SERVER['HTTP_REFERER'] = '//evil.example/phish';
        $this->controller->switchLocale('fr');

        $this->assertSame(['/'], $captured);
    }

    public function test_controller_trans_shortcut(): void
    {
        $controller = new class extends Controller {
            public function greet(string $key, array $replace = []): string
            {
                return $this->trans($key, $replace);
            }
        };

        $this->controller->setLocale('fr');
        $this->assertSame('Bienvenue sur Ace', $controller->greet('messages.welcome', ['app' => 'Ace']));
    }
}
