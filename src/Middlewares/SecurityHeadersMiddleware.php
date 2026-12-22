<?php

namespace Ace\Middlewares;

use Ace\Middleware;

class SecurityHeadersMiddleware extends Middleware
{
    /**
     * Inject standard security response headers to secure application pages
     */
    protected function run(): void
    {
        if (!filter_var(
            \Ace\Application::$app->config['security']['security_headers']['enabled'] ?? true,
            FILTER_VALIDATE_BOOLEAN
        )) {
            return;
        }

        $path = \Ace\Application::$app->request->getPath();
        $isApi = str_starts_with($path, '/api/') || str_starts_with($path, 'api/');
        $isEmbed = str_starts_with($path, '/embed/') || str_starts_with($path, 'embed/');

        // CORS is handled by CorsMiddleware for API routes.
        if ($isApi) {
            header('X-Content-Type-Options: nosniff');
            return;
        }

        // 1. Prevent Clickjacking (allow embedding only on /embed/ routes)
        if (!$isEmbed) {
            header('X-Frame-Options: SAMEORIGIN');
        }

        // 2. Prevent MIME type sniffing
        header('X-Content-Type-Options: nosniff');

        // 3. Referrer Policy
        header('Referrer-Policy: strict-origin-when-cross-origin');

        // 4. Enable Strict Transport Security (HSTS) if HTTPS is enabled
        if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }

        // 5. Content Security Policy (CSP)
        // Configurable via config/security.php; `csp.policy` overrides the default.
        $cspConfig = (array) (\Ace\Application::$app->config['security']['csp'] ?? []);
        if (filter_var($cspConfig['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
            $policy = $this->resolveCspPolicy($cspConfig, $isEmbed);
            if ($policy !== null) {
                header('Content-Security-Policy: ' . $policy);
            }
        }
    }

    /**
     * Resolve the CSP header value: an explicit policy from config when present,
     * otherwise the framework default.
     *
     * @param array<string, mixed> $cspConfig
     */
    protected function resolveCspPolicy(array $cspConfig, bool $isEmbed): ?string
    {
        $customPolicy = $cspConfig['policy'] ?? null;
        if (is_string($customPolicy) && trim($customPolicy) !== '') {
            return trim($customPolicy);
        }

        return $this->defaultCspPolicy($isEmbed);
    }

    /**
     * Default CSP for Ace applications.
     *
     * Includes the CDN origins used by the zero-npm CSS framework directives
     * (@tailwind, @bootstrap, and @css via CSS_FRAMEWORK) so they work without
     * any extra CSP configuration:
     *   - Tailwind Play CDN:   https://cdn.tailwindcss.com (script-src)
     *   - Bootstrap 5 CDN:     https://cdn.jsdelivr.net (script-src + style-src)
     *   - Bootstrap legacy:    https://maxcdn.bootstrapcdn.com (style-src)
     */
    protected function defaultCspPolicy(bool $isEmbed): string
    {
        $frameAncestors = $isEmbed ? "frame-ancestors *;" : "frame-ancestors 'none';";

        return implode(' ', [
            "default-src 'self';",
            "script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://unpkg.com https://code.jquery.com https://cdn.tailwindcss.com https://js.paystack.co https://checkout.flutterwave.com https://js.stripe.com;",
            "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://maxcdn.bootstrapcdn.com https://unpkg.com https://fonts.googleapis.com;",
            "font-src 'self' data: https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://fonts.gstatic.com;",
            "img-src 'self' data: https: blob:;",
            "connect-src 'self' https://api.paystack.co https://api.flutterwave.com https://api.stripe.com;",
            "frame-src 'self' https://checkout.paystack.com https://checkout.flutterwave.com https://js.stripe.com;",
            $frameAncestors,
        ]);
    }
}
