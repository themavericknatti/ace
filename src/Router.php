<?php

namespace Ace;

use Exception;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;

class Router
{
    protected array $routes = [];
    protected array $namedRoutes = [];
    protected array $routeMiddlewares = [];
    protected array $routeConstraints = [];
    protected array $routeBindings = [];
    protected array $routeOpenApiMetadata = [];
    protected array $liveComponentPaths = [];
    protected array $compiledRoutes = [];
    protected array $dynamicIndex = [];
    protected ?array $autoNamedRoutes = null;
    protected ?array $currentRoute = null;
    protected array $currentParams = [];
    protected array $publicRoutes = [];
    protected array $callableReflectionCache = [];
    protected array $flightRecord = [];
    protected int $resolveStartedAt = 0;
    public Request $request;
    public Response $response;

    public function __construct(Request $request, Response $response)
    {
        $this->request = $request;
        $this->response = $response;
    }

    /**
     * Register GET route
     */
    public function get(string $path, $callback): Route
    {
        $path = $this->prefixPath($path);
        $this->registerRoute('get', $path, $callback);
        $mw = $this->getGroupMiddlewares();
        if (!empty($mw)) $this->routeMiddlewares["get:$path"] = $mw;
        return new Route($this, 'get', $path, $callback);
    }

    /**
     * Register an explicit HEAD route.
     *
     * When no explicit HEAD route is registered, HEAD requests fall back to
     * the matching GET route automatically.
     */
    public function head(string $path, $callback): Route
    {
        $path = $this->prefixPath($path);
        $this->registerRoute('head', $path, $callback);
        $mw = $this->getGroupMiddlewares();
        if (!empty($mw)) $this->routeMiddlewares["head:$path"] = $mw;
        return new Route($this, 'head', $path, $callback);
    }

    /**
     * Register POST route
     */
    public function post(string $path, $callback): Route
    {
        $path = $this->prefixPath($path);
        $this->registerRoute('post', $path, $callback);
        $mw = $this->getGroupMiddlewares();
        if (!empty($mw)) $this->routeMiddlewares["post:$path"] = $mw;
        return new Route($this, 'post', $path, $callback);
    }

    /**
     * Register a POST endpoint for an opt-in server-rendered Live Component.
     */
    public function liveComponent(string $path, string $componentClass): Route
    {
        if (str_contains($path, '{')) {
            throw new \InvalidArgumentException('Live component endpoints must use a static route path.');
        }
        if (isset($this->liveComponentPaths[$componentClass])) {
            throw new \InvalidArgumentException("Live component [{$componentClass}] already has a registered endpoint.");
        }

        $route = $this->post($path, static function () use ($componentClass): ?string {
            return LiveComponentRenderer::dispatch($componentClass, Application::$app->request);
        });
        $this->liveComponentPaths[$componentClass] = $route->path;

        return $route;
    }

    /**
     * Get the registered action endpoint for a live component class.
     */
    public function liveComponentPath(string $componentClass): ?string
    {
        return $this->liveComponentPaths[$componentClass] ?? null;
    }

    /**
     * Register PUT route
     */
    public function put(string $path, $callback): Route
    {
        $path = $this->prefixPath($path);
        $this->registerRoute('put', $path, $callback);
        $mw = $this->getGroupMiddlewares();
        if (!empty($mw)) $this->routeMiddlewares["put:$path"] = $mw;
        return new Route($this, 'put', $path, $callback);
    }

    /**
     * Register PATCH route
     */
    public function patch(string $path, $callback): Route
    {
        $path = $this->prefixPath($path);
        $this->registerRoute('patch', $path, $callback);
        $mw = $this->getGroupMiddlewares();
        if (!empty($mw)) $this->routeMiddlewares["patch:$path"] = $mw;
        return new Route($this, 'patch', $path, $callback);
    }

    /**
     * Register DELETE route
     */
    public function delete(string $path, $callback): Route
    {
        $path = $this->prefixPath($path);
        $this->registerRoute('delete', $path, $callback);
        $mw = $this->getGroupMiddlewares();
        if (!empty($mw)) $this->routeMiddlewares["delete:$path"] = $mw;
        return new Route($this, 'delete', $path, $callback);
    }

    /**
     * Register a route for multiple HTTP methods
     */
    public function match(array $methods, string $path, $callback): Route
    {
        $path = $this->prefixPath($path);
        $mw = $this->getGroupMiddlewares();
        foreach ($methods as $method) {
            $method = strtolower($method);
            $this->registerRoute($method, $path, $callback);
            if (!empty($mw)) $this->routeMiddlewares["$method:$path"] = $mw;
        }
        return new Route($this, $methods[0], $path, $callback);
    }

    /**
     * Register OPTIONS route
     */
    public function options(string $path, $callback): Route
    {
        $path = $this->prefixPath($path);
        $this->registerRoute('options', $path, $callback);
        $mw = $this->getGroupMiddlewares();
        if (!empty($mw)) $this->routeMiddlewares["options:$path"] = $mw;
        return new Route($this, 'options', $path, $callback);
    }

    protected function registerRoute(string $method, string $path, $callback): void
    {
        $this->routes[$method][$path] = $callback;
        unset($this->compiledRoutes["$method:$path"]);
        $this->dynamicIndex = [];
        $this->autoNamedRoutes = null;
    }

    /**
     * Explicitly add middleware to a specific route
     */
    public function addRouteMiddleware(string $method, string $path, array $middlewares): void
    {
        $key = strtolower($method) . ':' . $path;
        $this->routeMiddlewares[$key] = array_merge($this->routeMiddlewares[$key] ?? [], $middlewares);
    }

    /**
     * Mark a route as publicly accessible (e.g. skip ApiKeyMiddleware).
     */
    public function markRoutePublic(string $method, string $path): void
    {
        $this->publicRoutes[strtolower($method) . ':' . $path] = true;
    }

    /**
     * Attach OpenAPI metadata to a registered route.
     *
     * @param array<string, mixed> $metadata
     */
    public function setRouteOpenApiMetadata(string $method, string $path, array $metadata): void
    {
        $key = strtolower($method) . ':' . $path;
        $this->routeOpenApiMetadata[$key] = array_replace($this->routeOpenApiMetadata[$key] ?? [], $metadata);
    }

    /**
     * Whether the currently dispatching route was marked public.
     */
    public function isCurrentRoutePublic(): bool
    {
        if ($this->currentRoute === null) {
            return false;
        }
        $key = strtolower($this->currentRoute['method']) . ':' . $this->currentRoute['path'];
        return isset($this->publicRoutes[$key]);
    }

    /**
     * Get all route parameters for the currently dispatching route.
     */
    public function currentParams(): array
    {
        return $this->currentParams;
    }

    /**
     * Get a single route parameter for the currently dispatching route.
     */
    public function param(string $name, mixed $default = null): mixed
    {
        return $this->currentParams[$name] ?? $default;
    }

    /**
     * Register conventional RESTful resource routes.
     */
    public function resource(string $prefix, string $controllerClass, array $options = []): void
    {
        $this->registerResourceRoutes($prefix, $controllerClass, $options, true);
    }

    /**
     * Register conventional API resource routes (no create/edit HTML routes).
     */
    public function apiResource(string $prefix, string $controllerClass, array $options = []): void
    {
        $this->registerResourceRoutes($prefix, $controllerClass, $options, false);
    }

    protected function registerResourceRoutes(string $prefix, string $controllerClass, array $options, bool $withForms): void
    {
        $prefix = '/' . trim($prefix, '/');
        $only = isset($options['only']) ? array_map('strtolower', (array) $options['only']) : null;
        $except = isset($options['except']) ? array_map('strtolower', (array) $options['except']) : [];
        $middleware = $options['middleware'] ?? [];
        $namePrefix = $options['name'] ?? trim(str_replace('/', '.', $prefix), '.');

        $routes = [
            ['get', '', 'index', '', 'index'],
            ['get', '/create', 'create', '', 'create'],
            ['post', '', 'store', '', 'store'],
            ['get', '/{id}', 'show', '', 'show'],
            ['get', '/{id}/edit', 'edit', '', 'edit'],
            ['put', '/{id}', 'update', '/{id}', 'update'],
            ['patch', '/{id}', 'update', '/{id}', 'update'],
            ['delete', '/{id}', 'destroy', '/{id}', 'destroy'],
        ];

        foreach ($routes as [$method, $suffix, $action, $paramSuffix, $routeName]) {
            if (!$withForms && in_array($action, ['create', 'edit'], true)) {
                continue;
            }
            if ($only !== null && !in_array($action, $only, true)) {
                continue;
            }
            if (in_array($action, $except, true)) {
                continue;
            }

            $path = rtrim($prefix . $suffix, '/') ?: '/';
            $route = $this->{$method}($path, [$controllerClass, $action]);
            $route->name($namePrefix . '.' . $routeName);

            if (!empty($middleware)) {
                $route->middleware(...((array) $middleware));
            }
        }
    }

    /**
     * Add a regex constraint for a named route parameter.
     */
    public function addRouteConstraint(string $method, string $path, string $param, string $constraint): void
    {
        $key = strtolower($method) . ':' . $path;
        $this->routeConstraints[$key][$param] = $constraint;
        unset($this->compiledRoutes[$key]);
    }

    /**
     * Register explicit model or callback binding for a route parameter.
     */
    public function addRouteBinding(string $method, string $path, string $param, mixed $resolver, ?string $field = null): void
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $param)
            || !preg_match('/\{' . preg_quote($param, '/') . '(?:\?|:|\})/', $path)) {
            throw new \InvalidArgumentException("Route parameter '{$param}' is not present in '{$path}'.");
        }

        if (is_string($resolver) && is_subclass_of($resolver, Model::class)) {
            if ($field !== null && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $field)) {
                throw new \InvalidArgumentException('A model binding field must be a valid column name.');
            }
        } elseif (!is_callable($resolver)) {
            throw new \InvalidArgumentException('A route binding resolver must be a Model class or callable.');
        }

        $key = strtolower($method) . ':' . $path;
        $this->routeBindings[$key][$param] = ['resolver' => $resolver, 'field' => $field];
    }

    /**
     * Route group prefix stack (supports nesting)
     */
    protected array $groupPrefixes = [];

    /**
     * Route group middleware stack (supports nesting)
     */
    protected array $groupMiddlewares = [];

    /**
     * Register routes within a group sharing a prefix and/or middlewares.
     *
     *   $router->group('/admin', function($router) {
     *       $router->get('/dashboard', [DashboardController::class, 'index']);
     *   }, [AdminMiddleware::class]);
     *
     *   // Nested groups
     *   $router->group('/api', function($router) {
     *       $router->group('/v1', function($router) {
     *           $router->get('/users', [UserController::class, 'index']);
     *       });
     *   });
     */
    public function group(string $prefix, callable $callback, array $middlewares = []): void
    {
        $this->groupPrefixes[] = $prefix;
        $this->groupMiddlewares[] = $middlewares;

        $callback($this);

        array_pop($this->groupPrefixes);
        array_pop($this->groupMiddlewares);
    }

    /**
     * Get the current group prefix (concatenated from nested groups)
     */
    protected function getGroupPrefix(): string
    {
        return implode('', $this->groupPrefixes);
    }

    /**
     * Get all active group middlewares (merged from nested groups)
     */
    public function getGroupMiddlewares(): array
    {
        return array_merge(...($this->groupMiddlewares ?: [[]]));
    }

    /**
     * Apply the current group prefix to a path
     */
    protected function prefixPath(string $path): string
    {
        $prefix = $this->getGroupPrefix();
        if ($prefix === '') {
            return $path;
        }
        return rtrim($prefix, '/') . '/' . ltrim($path, '/');
    }

    /**
     * Register an explicit name for a route path.
     */
    public function registerName(string $name, string $path): void
    {
        $this->namedRoutes[$name] = $path;
    }

    /**
     * Get the route path associated with an explicit name.
     */
    public function getPathByName(string $name): ?string
    {
        return $this->namedRoutes[$name] ?? null;
    }

    /**
     * Return a normalized list of all registered routes in registration order.
     *
     * GET routes include the implicit HEAD fallback in `methods` unless an
     * explicit HEAD route is registered for the same path.
     *
     * @return array<int, array{
     *     method: string,
     *     methods: string[],
     *     path: string,
     *     name: ?string,
     *     action: string,
     *     middleware: string[],
     *     public: bool
     * }>
     */
    public function getRoutes(): array
    {
        $routes = [];

        $explicitHeadPaths = [];
        foreach (array_keys($this->routes['head'] ?? []) as $headPath) {
            $explicitHeadPaths[(string) $headPath] = true;
        }

        $namesByPath = [];
        foreach ($this->namedRoutes as $name => $path) {
            $namesByPath[(string) $path][] = (string) $name;
        }

        foreach ($this->routes as $method => $methodRoutes) {
            $methodLower = strtolower((string) $method);
            $upperMethod = strtoupper($methodLower);

            foreach ($methodRoutes as $path => $callback) {
                $path = (string) $path;
                $methods = [$upperMethod];

                if ($methodLower === 'get' && !isset($explicitHeadPaths[$path])) {
                    $methods[] = 'HEAD';
                }

                $key = $methodLower . ':' . $path;
                $routes[] = [
                    'method' => $upperMethod,
                    'methods' => $methods,
                    'path' => $path,
                    'name' => $namesByPath[$path][0] ?? $this->autoRouteNameForPath($path),
                    'action' => $this->describeRouteAction($callback),
                    'middleware' => $this->describeRouteMiddlewares($this->routeMiddlewares[$key] ?? []),
                    'public' => isset($this->publicRoutes[$key]),
                ];
            }
        }

        return $routes;
    }

    /**
     * Return route definitions required by OpenAPI generation, including callbacks.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getOpenApiRoutes(): array
    {
        $definitions = [];
        foreach ($this->getRoutes() as $route) {
            $method = strtolower((string) $route['method']);
            $path = (string) $route['path'];
            $key = $method . ':' . $path;

            $definitions[] = $route + [
                'callback' => $this->routes[$method][$path] ?? null,
                'constraints' => $this->routeConstraints[$key] ?? [],
                'openapi' => $this->routeOpenApiMetadata[$key] ?? [],
            ];
        }

        return $definitions;
    }

    protected function autoRouteNameForPath(string $path): ?string
    {
        foreach ($this->getAutoNamedRoutes() as $name => $candidatePath) {
            if ($candidatePath === $path) {
                return (string) $name;
            }
        }

        return null;
    }

    protected function describeRouteAction(mixed $callback): string
    {
        if ($callback instanceof \Closure) {
            return 'Closure';
        }

        if (is_string($callback)) {
            return $callback;
        }

        if (is_array($callback) && count($callback) === 2) {
            $target = is_object($callback[0] ?? null) ? get_class($callback[0]) : (string) ($callback[0] ?? '');
            return $target . '@' . (string) ($callback[1] ?? '');
        }

        if (is_object($callback)) {
            return method_exists($callback, '__invoke')
                ? get_class($callback) . '@__invoke'
                : get_class($callback);
        }

        return get_debug_type($callback);
    }

    /**
     * @param array<int, mixed> $middlewares
     * @return string[]
     */
    protected function describeRouteMiddlewares(array $middlewares): array
    {
        $described = [];

        foreach ($middlewares as $middleware) {
            if (is_string($middleware)) {
                $described[] = $middleware;
            } elseif ($middleware instanceof \Closure) {
                $described[] = 'Closure';
            } elseif (is_object($middleware)) {
                $described[] = get_class($middleware);
            } elseif (is_array($middleware) && count($middleware) === 2) {
                $target = is_object($middleware[0] ?? null) ? get_class($middleware[0]) : (string) ($middleware[0] ?? '');
                $described[] = $target . '@' . (string) ($middleware[1] ?? '');
            } else {
                $described[] = get_debug_type($middleware);
            }
        }

        return $described;
    }

    public function resolveRouteName(string $name): ?string
    {
        if (isset($this->namedRoutes[$name])) {
            return $this->namedRoutes[$name];
        }

        $map = $this->getAutoNamedRoutes();
        return $map[$name] ?? null;
    }

    /**
     * Build a lookup map for convention-based route names (e.g. /blog/{id} -> blog.id, blog).
     */
    protected function getAutoNamedRoutes(): array
    {
        if ($this->autoNamedRoutes !== null) {
            return $this->autoNamedRoutes;
        }

        $map = [];
        foreach ($this->routes as $routes) {
            foreach (array_keys($routes) as $path) {
                $path = (string) $path;

                $withParam = preg_replace('/\{([a-zA-Z0-9_]+)\??(?::(?:[^{}]|\{[^{}]*\})*)?\}/', '$1', $path);
                $withParam = trim($withParam, '/');
                $withParam = str_replace('/', '.', $withParam);
                if ($withParam !== '' && !isset($map[$withParam])) {
                    $map[$withParam] = $path;
                }

                $cleanPath = preg_replace('/\{[a-zA-Z0-9_]+\??(?::(?:[^{}]|\{[^{}]*\})*)?\}/', '', $path);
                $cleanPath = preg_replace('/\/+/', '/', $cleanPath);
                $withoutParam = trim($cleanPath, '/');
                $withoutParam = str_replace('/', '.', $withoutParam);
                if ($withoutParam !== '' && !isset($map[$withoutParam])) {
                    $map[$withoutParam] = $path;
                }
            }
        }

        return $this->autoNamedRoutes = $map;
    }

    /**
     * Resolve the request URI and method to a registered route callback.
     *
     * Static routes are matched via a hash lookup, dynamic routes via a
     * literal-prefix index so the regex engine only sees plausible candidates.
     */
    public function resolve(): mixed
    {
        $this->resolveStartedAt = hrtime(true);
        $this->flightRecord = ['matched' => false, 'middleware' => [], 'timings' => []];
        $path = $this->request->getPath();
        $method = $this->request->method();

        [$matched, $result] = $this->dispatchMethod($method, $path);
        if ($matched) {
            return $result;
        }

        // HEAD falls back to GET when no explicit HEAD route exists.
        if ($method === 'head') {
            [$matched, $result] = $this->dispatchMethod('get', $path);
            if ($matched) {
                return $result;
            }
        }

        $allowed = [];
        foreach (array_keys($this->routes) as $otherMethod) {
            if ($otherMethod === $method) {
                continue;
            }
            if ($this->routeMatchesAny($otherMethod, $path)) {
                $allowed[] = strtoupper($otherMethod);
            }
        }

        if (!empty($allowed)) {
            if (in_array('GET', $allowed, true) && !in_array('HEAD', $allowed, true)) {
                $allowed[] = 'HEAD';
            }
            $this->response->setHeader('Allow', implode(', ', $allowed));
            throw new Exception("Method not allowed", 405);
        }

        throw new Exception("Page not found", 404);
    }

    /**
     * Try to dispatch a request for a single method.
     *
     * @return array{0: bool, 1: mixed} [matched, result]
     */
    protected function dispatchMethod(string $method, string $path): array
    {
        if (!isset($this->routes[$method])) {
            return [false, null];
        }

        if (array_key_exists($path, $this->routes[$method])) {
            return [true, $this->dispatchMatchedRoute($method, $path, $this->routes[$method][$path], [])];
        }

        $match = $this->matchDynamicRoute($method, $path);
        if ($match !== null) {
            [$route, $params] = $match;
            return [true, $this->dispatchMatchedRoute($method, $route, $this->routes[$method][$route], $params)];
        }

        return [false, null];
    }

    protected function dispatchMatchedRoute(string $method, string $path, mixed $callback, array $params): mixed
    {
        $this->currentRoute = ['method' => $method, 'path' => $path];
        $middleware = $this->routeMiddlewares[strtolower($method) . ':' . $path] ?? [];
        $this->flightRecord = [
            'matched' => true,
            'method' => strtoupper($method),
            'route' => $path,
            'name' => $this->autoRouteNameForPath($path),
            'parameters' => array_keys($params),
            'middleware' => $this->describeRouteMiddlewares($middleware),
            'middleware_timings' => [],
            'timings' => [
                'resolution_ms' => $this->elapsedMilliseconds($this->resolveStartedAt),
            ],
        ];

        $bindingStartedAt = hrtime(true);
        $params = $this->resolveRouteBindings($method, $path, $params);
        $this->currentParams = $params;
        $this->flightRecord['timings']['binding_ms'] = $this->elapsedMilliseconds($bindingStartedAt);

        $middlewareStartedAt = hrtime(true);
        try {
            $this->executeRouteMiddlewares($method, $path);
        } finally {
            $this->flightRecord['timings']['middleware_ms'] = $this->elapsedMilliseconds($middlewareStartedAt);
        }

        $handlerStartedAt = hrtime(true);
        try {
            return $this->executeCallback($callback, $params);
        } finally {
            $this->flightRecord['timings']['handler_ms'] = $this->elapsedMilliseconds($handlerStartedAt);
            $this->flightRecord['timings']['total_ms'] = $this->elapsedMilliseconds($this->resolveStartedAt);
        }
    }

    /**
     * Get safe request-flight details without exposing parameter values or request input.
     *
     * @return array{matched: bool, method?: string, route?: string, name?: ?string, parameters?: string[], middleware: string[], timings: array<string, float>}
     */
    public function flightRecorder(): array
    {
        return $this->flightRecord;
    }

    protected function resolveRouteBindings(string $method, string $path, array $params): array
    {
        $bindings = $this->routeBindings[strtolower($method) . ':' . $path] ?? [];
        foreach ($bindings as $name => $binding) {
            if (!array_key_exists($name, $params) || $params[$name] === null) {
                continue;
            }

            $resolver = $binding['resolver'];
            $value = $params[$name];
            if (is_string($resolver) && is_subclass_of($resolver, Model::class)) {
                if ($binding['field'] === null) {
                    $params[$name] = $resolver::query()->findOrFail($value);
                    continue;
                }

                $model = $resolver::query()->where($binding['field'], $value)->first();
                if ($model === null) {
                    throw new \Ace\Exceptions\ModelNotFoundException($resolver, $value);
                }
                $params[$name] = $model;
                continue;
            }

            $callable = \Closure::fromCallable($resolver);
            $reflection = new ReflectionFunction($callable);
            $arguments = [$value, $this->request];
            $params[$name] = $callable(...array_slice($arguments, 0, $reflection->getNumberOfParameters()));
            if ($params[$name] === null) {
                throw new \Exception('Page not found', 404);
            }
        }

        return $params;
    }

    protected function elapsedMilliseconds(int $startedAt): float
    {
        return round(max(0, hrtime(true) - $startedAt) / 1_000_000, 2);
    }

    protected function routeMatchesAny(string $method, string $path): bool
    {
        if (array_key_exists($path, $this->routes[$method] ?? [])) {
            return true;
        }
        return $this->matchDynamicRoute($method, $path) !== null;
    }

    protected function getDynamicIndex(string $method): array
    {
        if (!isset($this->dynamicIndex[$method])) {
            $this->dynamicIndex[$method] = $this->buildDynamicIndex($method);
        }
        return $this->dynamicIndex[$method];
    }

    /**
     * Index dynamic routes by their leading literal path segments.
     */
    protected function buildDynamicIndex(string $method): array
    {
        $root = ['static' => [], 'routes' => []];
        $order = 0;

        foreach ($this->routes[$method] ?? [] as $route => $callback) {
            $order++;
            $route = (string) $route;
            if (!str_contains($route, '{')) {
                continue;
            }

            $trimmed = trim($route, '/');
            $segments = $trimmed === '' ? [] : explode('/', $trimmed);
            $node = &$root;

            foreach ($segments as $segment) {
                if (str_contains($segment, '{')) {
                    break;
                }
                if (!isset($node['static'][$segment])) {
                    $node['static'][$segment] = ['static' => [], 'routes' => []];
                }
                $node = &$node['static'][$segment];
            }

            $node['routes'][] = ['path' => $route, 'order' => $order];
            unset($node);
        }

        return $root;
    }

    /**
     * @return array{0: string, 1: array}|null [routePath, params]
     */
    protected function matchDynamicRoute(string $method, string $path): ?array
    {
        if (empty($this->routes[$method])) {
            return null;
        }

        $node = $this->getDynamicIndex($method);
        $candidates = $node['routes'];
        $trimmed = trim($path, '/');

        if ($trimmed !== '') {
            foreach (explode('/', $trimmed) as $segment) {
                if (!isset($node['static'][$segment])) {
                    break;
                }
                $node = $node['static'][$segment];
                foreach ($node['routes'] as $candidate) {
                    $candidates[] = $candidate;
                }
            }
        }

        if (empty($candidates)) {
            return null;
        }

        if (count($candidates) > 1) {
            // Prefer more specific routes (more literal segments / characters),
            // preserving registration order for ties.
            usort($candidates, function (array $a, array $b): int {
                $scoreA = $this->routeSpecificity($a['path']);
                $scoreB = $this->routeSpecificity($b['path']);
                if ($scoreA !== $scoreB) {
                    return $scoreB <=> $scoreA;
                }
                return $a['order'] <=> $b['order'];
            });
        }

        foreach ($candidates as $candidate) {
            $route = $candidate['path'];
            [$pattern, $names] = $this->compileRoute($method, $route);
            if (preg_match($pattern, $path, $matches)) {
                $params = [];
                foreach ($names as $name) {
                    $params[$name] = isset($matches[$name]) && $matches[$name] !== '' ? $matches[$name] : null;
                }
                return [$route, $params];
            }
        }

        return null;
    }

    /**
     * Score a route by how specific its literal segments are.
     */
    protected function routeSpecificity(string $route): int
    {
        $score = 0;
        foreach (explode('/', trim($route, '/')) as $segment) {
            if ($segment === '') {
                continue;
            }
            if (str_contains($segment, '{')) {
                $score += 5;
            } else {
                $score += 100 + strlen($segment);
            }
        }
        return $score;
    }

    /**
     * Compile a route path into a regex pattern and parameter list.
     * Supports {name}, {name?}, inline constraints {name:\d+}, and where() constraints.
     */
    protected function compileRoute(string $method, string $route): array
    {
        $cacheKey = $method . ':' . $route;
        if (isset($this->compiledRoutes[$cacheKey])) {
            return $this->compiledRoutes[$cacheKey];
        }

        $constraints = $this->routeConstraints[$cacheKey] ?? [];
        $names = [];
        $pattern = '';
        $literal = '';
        $len = strlen($route);
        $i = 0;

        while ($i < $len) {
            if ($route[$i] !== '{') {
                $literal .= $route[$i];
                $i++;
                continue;
            }

            $depth = 0;
            $end = -1;
            for ($j = $i; $j < $len; $j++) {
                if ($route[$j] === '{') {
                    $depth++;
                } elseif ($route[$j] === '}') {
                    $depth--;
                    if ($depth === 0) {
                        $end = $j;
                        break;
                    }
                }
            }

            if ($end === -1) {
                $literal .= '{';
                $i++;
                continue;
            }

            $content = substr($route, $i + 1, $end - $i - 1);
            $colon = strpos($content, ':');
            if ($colon === false) {
                $name = $content;
                $constraint = null;
            } else {
                $name = substr($content, 0, $colon);
                $constraint = substr($content, $colon + 1);
            }

            $optional = false;
            if (str_ends_with($name, '?')) {
                $optional = true;
                $name = substr($name, 0, -1);
            }

            if (!preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
                $literal .= substr($route, $i, $end - $i + 1);
                $i = $end + 1;
                continue;
            }

            if ($literal !== '') {
                $pattern .= preg_quote($literal, '#');
                $literal = '';
            }

            if ($constraint === null || $constraint === '') {
                $constraint = $constraints[$name] ?? '[^/]+';
            }
            $constraint = preg_replace('/(?<!\\\\)#/', '\\#', $constraint);

            $names[] = $name;
            if ($optional) {
                if (str_ends_with($pattern, '/')) {
                    $pattern = substr($pattern, 0, -1);
                    $pattern .= '(?:/(?P<' . $name . '>' . $constraint . '))?';
                } else {
                    $pattern .= '(?:(?P<' . $name . '>' . $constraint . '))?';
                }
            } else {
                $pattern .= '(?P<' . $name . '>' . $constraint . ')';
            }

            $i = $end + 1;
        }

        if ($literal !== '') {
            $pattern .= preg_quote($literal, '#');
        }

        $compiled = ['#^' . $pattern . '$#', $names];
        $this->compiledRoutes[$cacheKey] = $compiled;
        return $compiled;
    }

    /**
     * Execute any middlewares registered specifically for this route
     */
    protected function executeRouteMiddlewares(string $method, string $path): void
    {
        $key = strtolower($method) . ':' . $path;
        $middlewares = $this->routeMiddlewares[$key] ?? [];

        foreach ($middlewares as $mw) {
            $startedAt = hrtime(true);
            $name = is_string($mw)
                ? $mw
                : (is_object($mw) ? get_class($mw) : (is_array($mw) ? 'Callable middleware' : 'Middleware'));
            try {
                if (is_string($mw)) {
                    $instance = Application::$app->container->resolve($mw);
                    if ($instance instanceof Middleware) {
                        $instance->execute('');
                    } elseif (is_callable($instance)) {
                        $instance($this->request, $this->response);
                    }
                } elseif ($mw instanceof Middleware) {
                    $mw->execute('');
                } elseif (is_callable($mw)) {
                    $mw($this->request, $this->response);
                }
            } finally {
                $this->flightRecord['middleware_timings'][] = [
                    'name' => $name,
                    'duration_ms' => $this->elapsedMilliseconds($startedAt),
                ];
            }
        }
    }

    /**
     * Resolve the first parameter of a callable or controller method.
     * If the first parameter type-hints a FormRequest subclass, instantiate it,
     * run authorization + validation, and return it. Otherwise return the raw Request.
     *
     * @param \ReflectionParameter[] $reflectionParams
     * @return Request|FormRequest
     */
    protected function resolveRequestParameter(array $reflectionParams): Request|FormRequest
    {
        if (empty($reflectionParams)) {
            return $this->request;
        }

        $firstParam = $reflectionParams[0];
        $type = $firstParam->getType();

        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return $this->request;
        }

        $typeName = $type->getName();

        // If type-hinted as base Request, pass it directly
        if ($typeName === Request::class || $typeName === 'Ace\\Request') {
            return $this->request;
        }

        // If type-hinted as a FormRequest subclass, instantiate, validate, and return it
        if (class_exists($typeName) && is_subclass_of($typeName, FormRequest::class)) {
            /** @var FormRequest $formRequest */
            $formRequest = new $typeName($this->request);
            // Auto-validate: runs authorize() + rules() and handles failure automatically
            $formRequest->validated();
            return $formRequest;
        }

        // For any other type hint (e.g. a service), fall back to the raw Request
        return $this->request;
    }

    protected function resolveCallableArguments(\Reflector $reflection, array $params): array
    {
        $parameters = $reflection->getParameters();
        $arguments = [];

        foreach ($parameters as $parameter) {
            $name = $parameter->getName();
            $type = $parameter->getType();
            $typeName = $type instanceof ReflectionNamedType ? $type->getName() : null;

            if (array_key_exists($name, $params)) {
                $value = $params[$name];

                if ($typeName !== null && !$type->isBuiltin() && is_object($value) && $value instanceof $typeName) {
                    $arguments[] = $value;
                    continue;
                }

                // Implicit route model binding: {user} + User $user => User::findOrFail($id)
                if ($typeName !== null && !$type->isBuiltin() && class_exists($typeName)
                    && is_subclass_of($typeName, Model::class) && $value !== null) {
                    $arguments[] = $typeName::query()->findOrFail($value);
                    continue;
                }

                // Cast scalar route parameters to declared builtin types.
                if ($value !== null && $type instanceof ReflectionNamedType && $type->isBuiltin()) {
                    $value = match ($typeName) {
                        'int' => (int) $value,
                        'float' => (float) $value,
                        'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $value,
                        default => (string) $value,
                    };
                }

                if ($value === null && $parameter->isDefaultValueAvailable()) {
                    $arguments[] = $parameter->getDefaultValue();
                } else {
                    $arguments[] = $value;
                }
                continue;
            }

            if ($typeName !== null && !$type->isBuiltin()) {
                if ($typeName === Request::class || $typeName === 'Ace\\Request') {
                    $arguments[] = $this->request;
                    continue;
                }
                if (class_exists($typeName) && is_subclass_of($typeName, FormRequest::class)) {
                    $formRequest = new $typeName($this->request);
                    $formRequest->validated();
                    $arguments[] = $formRequest;
                    continue;
                }
                if (class_exists($typeName) || interface_exists($typeName)) {
                    $arguments[] = Application::$app->container->resolve($typeName);
                    continue;
                }
            }

            if ($parameter->isDefaultValueAvailable()) {
                $arguments[] = $parameter->getDefaultValue();
            } else {
                $arguments[] = null;
            }
        }

        return $arguments;
    }

    /**
     * Execute route callback (Closure, String View, or Controller Action)
     */
    protected function executeCallback($callback, array $params = []): mixed
    {
        if (is_string($callback)) {
            if (class_exists($callback)
                && is_subclass_of($callback, Controller::class)
                && method_exists($callback, '__invoke')) {
                $callback = [$callback, '__invoke'];
            } else {
                return $this->renderView($callback);
            }
        }

        if (is_array($callback)) {
            // callback is [Controller::class, 'action']
            $controllerClass = $callback[0];
            $action = $callback[1];

            // Instantiation via Container
            $controller = Application::$app->container->resolve($controllerClass);
            Application::$app->controller = $controller;
            $controller->action = $action;

            // Resolve and execute controller middlewares
            foreach ($controller->getMiddlewares() as $middleware) {
                $middleware->execute($action);
            }

            // Reflect the action method and resolve request, service, and route parameters
            $reflection = $this->getCallableReflection([$controller, $action]);
            $arguments = $this->resolveCallableArguments($reflection, $params);
            $result = call_user_func_array([$controller, $action], $arguments);

            return $this->normalizeResult($result);
        }

        if (is_callable($callback)) {
            // Reflect the closure and resolve all injected and route parameters
            $reflection = $this->getCallableReflection($callback);
            $arguments = $this->resolveCallableArguments($reflection, $params);
            $result = call_user_func_array($callback, $arguments);

            return $this->normalizeResult($result);
        }

        throw new Exception("Route callback is not valid", 500);
    }

    protected function getCallableReflection(array|\Closure $callback): ReflectionFunction|ReflectionMethod
    {
        if (is_array($callback)) {
            $controller = $callback[0];
            $action = (string) $callback[1];
            $class = is_object($controller) ? get_class($controller) : (string) $controller;
            $key = 'method:' . $class . '::' . $action;

            return $this->callableReflectionCache[$key]
                ??= new ReflectionMethod($controller, $action);
        }

        $key = 'closure:' . spl_object_id($callback);
        return $this->callableReflectionCache[$key] ??= new ReflectionFunction($callback);
    }

    /**
     * Convert framework response objects into the final route result.
     */
    protected function normalizeResult(mixed $result): mixed
    {
        if ($result instanceof JsonResponse) {
            return $result;
        }

        if ($result instanceof JsonResource) {
            return $result->toResponse($this->request);
        }

        if ($result instanceof JsonSerializable || is_array($result)) {
            $this->response->setHeader('Content-Type', 'application/json; charset=utf-8');
            return json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return $result;
    }

    /**
     * Render layout and view templates
     */
    public function renderView(string $view, array $params = []): string
    {
        return Application::$app->view->render($view, $params);
    }
}
