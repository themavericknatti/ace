<?php

declare(strict_types=1);

namespace Ace;

use InvalidArgumentException;
use JsonException;

final class LiveComponentRenderer
{
    private const MAX_STATE_BYTES = 16384;

    public static function render(string $componentClass, string $endpoint, array $props = [], ?string $id = null): HtmlString
    {
        $persistForFallback = $id !== null;
        $id ??= 'ace-live-' . bin2hex(random_bytes(8));
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/', $id)) {
            throw new InvalidArgumentException('A live component ID must start with a letter and contain only letters, numbers, underscores, or hyphens.');
        }

        $component = self::resolveComponent($componentClass);
        $component->initialize($props);
        $flashState = Application::$app->session->getFlash(self::flashKey($componentClass, $id));
        if (is_array($flashState)) {
            $component->hydrate($flashState);
        }
        $fields = self::stateFields($componentClass, $endpoint, $id, $component->snapshot(), $persistForFallback);
        $target = '#' . $id;
        $action = self::escape((string) \route($endpoint));
        $escapedId = self::escape($id);
        $escapedTarget = self::escape($target);

        return new HtmlString(
            '<form id="' . $escapedId . '" action="' . $action . '" method="post"'
            . ' data-ace-post data-ace-target="' . $escapedTarget . '">'
            . $fields . $component->render() . '</form>'
        );
    }

    public static function dispatch(string $componentClass, Request $request): ?string
    {
        if (!$request->isFragmentRequest()) {
            $component = self::dispatchAction($componentClass, $request);
            if ($request->get('_ace_live_fallback') === '1') {
                Application::$app->session->setFlash(
                    self::flashKey($componentClass, (string) $request->get('_ace_live_id', '')),
                    $component->snapshot()
                );
            }
            $referer = self::safeReferer($request);
            Application::$app->response->setStatusCode(303);
            Application::$app->response->setHeader('Location', (string) \route($referer));
            return null;
        }

        $component = self::dispatchAction($componentClass, $request);
        $path = $request->getPath();
        $id = (string) $request->get('_ace_live_id', '');
        $persistForFallback = $request->get('_ace_live_fallback') === '1';
        $fields = self::stateFields($componentClass, $path, $id, $component->snapshot(), $persistForFallback);
        Application::$app->response->setHeader('Content-Type', 'text/html; charset=utf-8');
        Application::$app->response->setHeader('Cache-Control', 'no-store, max-age=0');

        return $fields . $component->render();
    }

    private static function dispatchAction(string $componentClass, Request $request): LiveComponent
    {
        $id = (string) $request->get('_ace_live_id', '');
        $stateToken = (string) $request->get('_ace_live_state', '');
        $signature = (string) $request->get('_ace_live_signature', '');
        $action = (string) $request->get('_ace_live_action', '');
        $fallbackFlag = (string) $request->get('_ace_live_fallback', '');

        if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/', $id)
            || !preg_match('/^[A-Za-z0-9_-]+$/', $stateToken)
            || strlen($stateToken) > self::MAX_STATE_BYTES * 2
            || !in_array($fallbackFlag, ['0', '1'], true)
            || !preg_match('/^[a-f0-9]{64}$/', $signature)) {
            throw ApiException::badRequest('The live component request is incomplete or malformed.');
        }

        $path = $request->getPath();
        $expected = self::signature($componentClass, $path, $id, $stateToken, $fallbackFlag === '1');
        if (!hash_equals($expected, $signature)) {
            throw ApiException::badRequest('The live component state could not be verified. Reload the page and try again.');
        }

        $stateJson = base64_decode(strtr($stateToken, '-_', '+/') . str_repeat('=', (4 - strlen($stateToken) % 4) % 4), true);
        if (!is_string($stateJson) || strlen($stateJson) > self::MAX_STATE_BYTES) {
            throw ApiException::badRequest('The live component state is invalid.');
        }

        try {
            $state = json_decode($stateJson, true, 9, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ApiException::badRequest('The live component state is invalid.');
        }
        if (!is_array($state)) {
            throw ApiException::badRequest('The live component state is invalid.');
        }

        $component = self::resolveComponent($componentClass);
        $component->hydrate($state);
        $input = $request->getBody();
        foreach (['_ace_live_id', '_ace_live_state', '_ace_live_signature', '_ace_live_action', '_ace_live_fallback', 'csrf_token', '_method'] as $reserved) {
            unset($input[$reserved]);
        }
        $component->invokeAction($action, $input);

        return $component;
    }

    private static function resolveComponent(string $componentClass): LiveComponent
    {
        if (!class_exists($componentClass) || !is_subclass_of($componentClass, LiveComponent::class)) {
            throw new InvalidArgumentException('A live component must use a class extending ' . LiveComponent::class . '.');
        }

        $component = Application::$app->container->resolve($componentClass);
        if (!$component instanceof LiveComponent) {
            throw new InvalidArgumentException("Live component [{$componentClass}] must extend " . LiveComponent::class . '.');
        }

        return $component;
    }

    private static function stateFields(string $componentClass, string $endpoint, string $id, array $state, bool $persistForFallback): string
    {
        try {
            $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Live component state could not be encoded.', 0, $exception);
        }
        if (strlen($json) > self::MAX_STATE_BYTES) {
            throw new InvalidArgumentException('Live component state must be no larger than 16 KB.');
        }

        $stateToken = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
        $signature = self::signature($componentClass, $endpoint, $id, $stateToken, $persistForFallback);
        $csrfToken = Application::$app->session->getCsrfToken();

        return '<input type="hidden" name="_ace_live_id" value="' . self::escape($id) . '">'
            . '<input type="hidden" name="_ace_live_state" value="' . self::escape($stateToken) . '">'
            . '<input type="hidden" name="_ace_live_signature" value="' . self::escape($signature) . '">'
            . '<input type="hidden" name="_ace_live_fallback" value="' . ($persistForFallback ? '1' : '0') . '">'
            . '<input type="hidden" name="csrf_token" value="' . self::escape($csrfToken) . '">';
    }

    private static function signature(string $componentClass, string $endpoint, string $id, string $stateToken, bool $persistForFallback): string
    {
        $message = implode("\n", [$componentClass, $endpoint, $id, $stateToken, $persistForFallback ? '1' : '0']);
        return hash_hmac('sha256', $message, Application::$app->session->getCsrfToken());
    }

    private static function flashKey(string $componentClass, string $id): string
    {
        return 'ace_live_component_' . hash('sha256', $componentClass . "\n" . $id);
    }

    private static function safeReferer(Request $request): string
    {
        $referer = $request->header('Referer');
        if (!is_string($referer) || trim($referer) === '') {
            return '/';
        }

        $parts = parse_url($referer);
        if (!is_array($parts)) {
            return '/';
        }
        if (isset($parts['host'])) {
            $appUrl = parse_url((string) (Application::$app->config['url'] ?? ''));
            $requestHost = (string) ($request->header('Host') ?? $_SERVER['HTTP_HOST'] ?? '');
            $expectedHost = $requestHost !== '' ? parse_url('http://' . $requestHost) : $appUrl;
            if (!is_array($expectedHost)
                || !isset($expectedHost['host'])
                || strtolower((string) $parts['host']) !== strtolower((string) $expectedHost['host'])
                || (($parts['port'] ?? null) !== ($expectedHost['port'] ?? null))) {
                return '/';
            }
        } elseif (!str_starts_with((string) ($parts['path'] ?? ''), '/')
            || str_starts_with((string) ($parts['path'] ?? ''), '//')) {
            return '/';
        }

        $path = (string) ($parts['path'] ?? '/');
        if ($path === '' || !str_starts_with($path, '/')) {
            return '/';
        }
        return $path . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}