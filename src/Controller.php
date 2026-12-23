<?php

namespace Ace;

class Controller
{
    public string $layout = 'main';
    public string $action = '';
    
    /**
     * @var Middleware[]
     */
    protected array $middlewares = [];

    /**
     * Active visual template override for this controller
     */
    protected ?string $template = null;

    /**
     * Set layout template for the controller
     */
    public function setLayout(string $layout): void
    {
        $this->layout = $layout;
    }

    /**
     * Set explicit visual template override for this controller
     */
    public function setTemplate(?string $template): self
    {
        $this->template = $template;
        if (isset(Application::$app->templates)) {
            Application::$app->templates->setOverride($template);
        }
        return $this;
    }

    /**
     * Render a view from the controller
     *
     * @param string $view View name
     * @param array $params Data parameters
     * @param string|null $template Optional explicit template override for this view render
     */
    public function render(string $view, array $params = [], ?string $template = null): string
    {
        if ($template !== null && isset(Application::$app->templates)) {
            Application::$app->templates->setOverride($template);
        }
        return Application::$app->router->renderView($view, $params);
    }


    /**
     * Register route middleware on the controller
     */
    public function registerMiddleware(Middleware $middleware): void
    {
        $this->middlewares[] = $middleware;
    }

    /**
     * Get all registered middlewares for this controller
     * 
     * @return Middleware[]
     */
    public function getMiddlewares(): array
    {
        return $this->middlewares;
    }

    /**
     * Get the active application locale.
     */
    public function getLocale(): string
    {
        return Lang::getLocale();
    }

    /**
     * Get the normalized list of supported locale codes.
     * Uses $supported when provided, otherwise reads config('supported_locales').
     * Returns an empty array when no allowlist is configured.
     *
     * @param array<int, string>|null $supported
     * @return array<int, string>
     */
    public function supportedLocales(?array $supported = null): array
    {
        $source = $supported;
        if ($source === null) {
            $configured = Application::$app->config['supported_locales'] ?? [];
            $source = is_array($configured) ? $configured : [];
        }

        $normalized = [];
        foreach ($source as $code) {
            $code = strtolower(trim((string) $code));
            if ($code !== '' && preg_match('/^[a-z]{2,3}(?:[_-][a-z0-9]{2,8})?$/', $code)) {
                $normalized[] = $code;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Set the active application locale, optionally validating against supported
     * locales and persisting the selection in the session.
     *
     * @param array<int, string>|null $supported Allowed locale codes (defaults to config('supported_locales'))
     * @return string The resulting active locale
     */
    public function setLocale(
        string $locale,
        ?array $supported = null,
        bool $persist = true,
        string $sessionKey = 'locale'
    ): string {
        $candidate = strtolower(trim($locale));

        if ($this->isValidLocale($candidate, $supported)) {
            Lang::setLocale($candidate);
            if ($persist && isset(Application::$app->session)) {
                Application::$app->session->set($sessionKey, $candidate);
            }
            return $candidate;
        }

        return Lang::getLocale();
    }

    /**
     * Resolve and apply the active locale from query string, session, or app config.
     * Valid query-string selections are persisted in the session.
     *
     * @param array<int, string>|null $supported Allowed locale codes (defaults to config('supported_locales'))
     * @return string The resolved active locale
     */
    public function resolveLocale(
        ?array $supported = null,
        string $queryKey = 'lang',
        string $sessionKey = 'locale'
    ): string {
        $request = Application::$app->request ?? null;
        $session = Application::$app->session ?? null;

        if ($request !== null) {
            $requested = strtolower(trim((string) $request->query($queryKey, '')));
            if ($requested !== '' && $this->isValidLocale($requested, $supported)) {
                return $this->setLocale($requested, $supported, true, $sessionKey);
            }
        }

        if ($session !== null && $session->has($sessionKey)) {
            $saved = strtolower(trim((string) $session->get($sessionKey)));
            if ($this->isValidLocale($saved, $supported)) {
                Lang::setLocale($saved);
                return $saved;
            }
        }

        $configured = strtolower(trim((string) (Application::$app->config['locale'] ?? Lang::getLocale())));
        if ($this->isValidLocale($configured, $supported)) {
            Lang::setLocale($configured);
            return $configured;
        }

        $allowed = $this->supportedLocales($supported);
        if ($allowed !== []) {
            Lang::setLocale($allowed[0]);
            return $allowed[0];
        }

        return Lang::getLocale();
    }

    /**
     * Route-ready action that switches the locale, persists it in the session,
     * and redirects safely back without carrying over the ?lang query parameter.
     *
     *   $router->get('/lang/{locale}', [HomeController::class, 'switchLocale'])->name('lang.switch');
     *
     * @param array<int, string>|null $supported Allowed locale codes (defaults to config('supported_locales'))
     */
    public function switchLocale(
        string $locale,
        ?string $fallback = null,
        ?array $supported = null,
        string $queryKey = 'lang',
        string $sessionKey = 'locale'
    ): void {
        $this->setLocale($locale, $supported, true, $sessionKey);

        $target = $fallback ?? '/';
        $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');

        if ($referer !== '') {
            $cleanTarget = $this->safeRefererWithoutQueryKey($referer, $queryKey);
            if ($cleanTarget !== null) {
                $target = $cleanTarget;
            }
        }

        $this->redirect($target);
    }

    /**
     * Translate a key using the active or specified locale.
     *
     * @param array<string, mixed> $replace
     */
    protected function trans(string $key, array $replace = [], ?string $locale = null): string
    {
        return Lang::get($key, $replace, $locale);
    }

    /**
     * Check whether a normalized locale code is valid and allowed.
     *
     * @param array<int, string>|null $supported
     */
    protected function isValidLocale(string $locale, ?array $supported = null): bool
    {
        if ($locale === '' || !preg_match('/^[a-z]{2,3}(?:[_-][a-z0-9]{2,8})?$/', $locale)) {
            return false;
        }

        $allowed = $this->supportedLocales($supported);
        return $allowed === [] || in_array($locale, $allowed, true);
    }

    /**
     * Validate a referer URL as same-origin (or relative) and strip a query parameter.
     */
    private function safeRefererWithoutQueryKey(string $referer, string $queryKey): ?string
    {
        $parsed = parse_url($referer);
        if (!is_array($parsed)) {
            return null;
        }

        $isRelative = !isset($parsed['host']) && !isset($parsed['scheme']);
        if ($isRelative) {
            $path = $parsed['path'] ?? '/';
            if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
                return null;
            }
        } else {
            $appUrl = $_ENV['APP_URL'] ?? (Application::$app->config['url'] ?? null);
            if (!$appUrl) {
                return null;
            }
            $base = parse_url((string) $appUrl);
            if (!is_array($base) || !isset($base['host'], $parsed['host'])) {
                return null;
            }
            $sameOrigin = hash_equals(strtolower($base['host']), strtolower($parsed['host']))
                && (($base['port'] ?? null) === ($parsed['port'] ?? null))
                && (($base['scheme'] ?? null) === ($parsed['scheme'] ?? null));
            if (!$sameOrigin) {
                return null;
            }
            $path = $parsed['path'] ?? '/';
        }

        $query = [];
        if (!empty($parsed['query'])) {
            parse_str($parsed['query'], $query);
            unset($query[$queryKey]);
        }

        return $path . ($query !== [] ? '?' . http_build_query($query) : '');
    }

    /**
     * Authorize the current user for an ability, or throw AuthorizationException (403).
     *
     *   $this->authorize('update', $post);
     *   $this->authorize('create', Post::class);
     *   $this->authorize('manage-settings');
     */
    protected function authorize(string $ability, mixed ...$arguments): void
    {
        Gate::authorize($ability, ...$arguments);
    }

    /**
     * Determine whether the current user can perform an ability.
     *
     *   if ($this->can('update', $post)) { ... }
     */
    protected function can(string $ability, mixed ...$arguments): bool
    {
        return Gate::allows($ability, ...$arguments);
    }

    /**
     * Determine whether the current user cannot perform an ability.
     */
    protected function cannot(string $ability, mixed ...$arguments): bool
    {
        return Gate::denies($ability, ...$arguments);
    }

    /**
     * Validate current request input using Ace\Validator.
     * Automatically flashes errors/old input and redirects back on failure (or returns 422 JSON for AJAX/API).
     *
     * @param array $rules Validation rules
     * @param array $messages Custom error messages
     * @param array $attributes Custom attribute names
     * @return array Validated input data
     */
    public function validate(array $rules, array $messages = [], array $attributes = []): array
    {
        $request = Application::$app->request;
        $data = $request ? $request->getBody() : $_POST;

        $validator = Validator::make($data, $rules, $messages, $attributes);

        if ($validator->fails()) {
            $errors = $validator->errors();
            $response = Application::$app->response;
            $session = Application::$app->session;

            if ($request && $request->isAjax()) {
                $response->json([
                    'success' => false,
                    'status'  => 'error',
                    'message' => 'The given data was invalid.',
                    'errors'  => $errors,
                    'code'    => 422,
                ], 422);
            }

            if ($session) {
                $session->setFlash('errors', $errors);
                $session->setFlash('old', $data);
                $session->setFlash('error', $validator->first(array_key_first($errors)) ?? 'Validation error.');
            }

            $response->back(302);
        }

        return $validator->validated();
    }

    /**
     * Return a JSON response.
     */
    public function json(mixed $data, int $statusCode = 200): void
    {
        Application::$app->response->json($data, $statusCode);
    }

    /**
     * Return a standardized success JSON response.
     */
    public function success(string $message = 'Success', mixed $data = [], int $statusCode = 200): void
    {
        $this->json([
            'success' => true,
            'status'  => 'success',
            'message' => $message,
            'data'    => $data,
        ], $statusCode);
    }

    /**
     * Return a standardized error JSON response.
     */
    public function error(string $message = 'Error', int $statusCode = 400, array $errors = []): void
    {
        $payload = [
            'success' => false,
            'status'  => 'error',
            'message' => $message,
            'code'    => $statusCode,
            'errors'  => $errors,
        ];
        $this->json($payload, $statusCode);
    }

    /**
     * Redirect to another URL with optional flash data.
     */
    public function redirect(string $url, int $statusCode = 302, array $flashData = []): void
    {
        Application::$app->response->redirect($url, $statusCode, $flashData);
    }

    /**
     * Redirect back to the previous page.
     */
    public function back(int $statusCode = 302, array $flashData = []): void
    {
        Application::$app->response->back($statusCode, $flashData);
    }
}

