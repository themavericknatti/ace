<?php

namespace Tests\Unit;

use Ace\Middlewares\SecurityHeadersMiddleware;
use Ace\View;
use PHPUnit\Framework\TestCase;

class TestableSecurityHeadersMiddleware extends SecurityHeadersMiddleware
{
    public function policy(array $cspConfig = [], bool $isEmbed = false): ?string
    {
        return $this->resolveCspPolicy($cspConfig, $isEmbed);
    }

    public function defaultPolicy(bool $isEmbed = false): string
    {
        return $this->defaultCspPolicy($isEmbed);
    }
}

class SecurityHeadersMiddlewareTest extends TestCase
{
    private TestableSecurityHeadersMiddleware $middleware;

    protected function setUp(): void
    {
        $this->middleware = new TestableSecurityHeadersMiddleware();
    }

    public function test_default_csp_allows_css_framework_cdn_origins(): void
    {
        $policy = $this->middleware->defaultPolicy();

        $this->assertMatchesRegularExpression('/script-src[^;]*https:\/\/cdn\.tailwindcss\.com/', $policy);
        $this->assertMatchesRegularExpression('/script-src[^;]*https:\/\/cdn\.jsdelivr\.net/', $policy);
        $this->assertMatchesRegularExpression('/style-src[^;]*https:\/\/cdn\.jsdelivr\.net/', $policy);
        $this->assertMatchesRegularExpression('/style-src[^;]*https:\/\/maxcdn\.bootstrapcdn\.com/', $policy);
        $this->assertStringContainsString("default-src 'self';", $policy);
        $this->assertStringContainsString("frame-ancestors 'none';", $policy);
    }

    public function test_default_csp_matches_urls_rendered_by_css_directives(): void
    {
        $policy = $this->middleware->defaultPolicy();

        $tailwindHtml = View::renderCssFramework('tailwind');
        $this->assertMatchesRegularExpression('/src="(https:\/\/cdn\.tailwindcss\.com)[^"]*"/', $tailwindHtml);
        preg_match('/src="(https:\/\/cdn\.tailwindcss\.com)[^"]*"/', $tailwindHtml, $tailwindMatch);
        $this->assertStringContainsString($tailwindMatch[1], $policy);

        $bootstrapHtml = View::renderCssFramework('bootstrap');
        $this->assertStringContainsString('https://cdn.jsdelivr.net', $bootstrapHtml);
        $this->assertMatchesRegularExpression('/style-src[^;]*https:\/\/cdn\.jsdelivr\.net/', $policy);
        $this->assertMatchesRegularExpression('/script-src[^;]*https:\/\/cdn\.jsdelivr\.net/', $policy);

        $this->assertSame('', View::renderCssFramework('none'));
    }

    public function test_embed_routes_allow_frame_ancestors_anywhere(): void
    {
        $policy = $this->middleware->defaultPolicy(true);

        $this->assertStringContainsString('frame-ancestors *;', $policy);
        $this->assertStringNotContainsString("frame-ancestors 'none';", $policy);
    }

    public function test_custom_policy_overrides_default_and_blank_policy_falls_back(): void
    {
        $custom = "default-src 'self'; script-src 'self';";
        $this->assertSame($custom, $this->middleware->policy(['policy' => "  {$custom}  "]));

        $blank = $this->middleware->policy(['policy' => '   ']);
        $this->assertStringContainsString('https://cdn.tailwindcss.com', (string) $blank);

        $nullPolicy = $this->middleware->policy(['policy' => null]);
        $this->assertStringContainsString('https://cdn.tailwindcss.com', (string) $nullPolicy);
    }
}
