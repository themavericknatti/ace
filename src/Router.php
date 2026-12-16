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
    protected array $compiledRoutes = [];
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
        $this->routes['get'][$path] = $callback;
        $mw = $this->getGroupMiddlewares();
        if (!empty($mw)) $this->routeMiddlewares["get:$path"] = $mw;
        return new Route($this, 'get', $path, $callback);
    }

    /**
     * Register POST route
     */
    public function post(string $path, $callback): Route
    {
        $path = $this->prefixPath($path);
        $this->routes['post'][$path] = $callback;
        $mw = $this->getGroupMiddlewares();
        if (!empty($mw)) $this->routeMiddlewares["post:$path"] = $mw;
        return new Route($this, 'post', $path, $callback);
    }

    /**
     * Register PUT route
     */
    public function put(string $path, $callback): Route
    {
        $path = $this->prefixPath($path);
        $this->routes['put'][$path] = $callback;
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
        $this->routes['patch'][$path] = $callback;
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
        $this->routes['delete'][$path] = $callback;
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
            $this->routes[$method][$path] = $callback;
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
        $this->routes['options'][$path] = $callback;
        $mw = $this->getGroupMiddlewares();
        if (!empty($mw)) $this->routeMiddlewares["options:$path"] = $mw;
        return new Route($this, 'options', $path, $callback);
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

    public function resolveRouteName(string $name): ?string
    {
        // 1. Check explicit named routes
        if (isset($this->namedRoutes[$name])) {
            return $this->namedRoutes[$name];
        }

        // 2. Check auto-naming convention in registered routes
        foreach ($this->routes as $method => $routes) {
            foreach ($routes as $path => $callback) {
                // Convention A: with parameter name (e.g. /blog/{id} -> blog.id)
                $autoNameWithParam = str_replace(['{', '}', '?'], '', $path);
                $autoNameWithParam = trim($autoNameWithParam, '/');
                $autoNameWithParam = str_replace('/', '.', $autoNameWithParam);

                if ($autoNameWithParam === $name) {
                    return $path;
                }

                // Convention B: without parameter name (e.g. /blog/{id} -> blog)
                $cleanPath = preg_replace('/\{[a-zA-Z0-9_]+\??\}/', '', $path);
                $cleanPath = preg_replace('/\/+/', '/', $cleanPath);
                $autoNameWithoutParam = trim($cleanPath, '/');
                $autoNameWithoutParam = str_replace('/', '.', $autoNameWithoutParam);

                if ($autoNameWithoutParam === $name) {
                    return $path;
                }
            }
        }

        return null;
    }

    /**
     * Resolve the request URI and method to a registered route callback
     */
    public function resolve(): mixed
    {
        $path = $this->request->getPath();
        $method = $this->request->method();

        // Exact match
        $callback = $this->routes[$method][$path] ?? false;

        if ($callback === false) {
            foreach ($this->routes[$method] ?? [] as $route => $routeCallback) {
                if (!str_contains($route, '{')) {
                    continue;
                }
                [$pattern, $names] = $this->compileRoute($route);
                if (preg_match($pattern, $path, $matches)) {
                    $params = [];
                    foreach ($names as $name) {
                        $params[$name] = isset($matches[$name]) && $matches[$name] !== '' ? $matches[$name] : null;
                    }
                    $this->executeRouteMiddlewares($method, $route);
                    return $this->executeCallback($routeCallback, $params);
                }
            }

            foreach ($this->routes as $otherMethod => $otherRoutes) {
                if ($otherMethod === $method) {
                    continue;
                }
                if (isset($otherRoutes[$path])) {
                    throw new Exception("Method not allowed", 405);
                }
                foreach (array_keys($otherRoutes) as $route) {
                    if (!str_contains($route, '{')) {
                        continue;
                    }
                    [$pattern] = $this->compileRoute($route);
                    if (preg_match($pattern, $path)) {
                        throw new Exception("Method not allowed", 405);
                    }
                }
            }

            throw new Exception("Page not found", 404);
        }

        $this->executeRouteMiddlewares($method, $path);
        return $this->executeCallback($callback);
    }

    /**
     * Execute any middlewares registered specifically for this route
     */
    protected function compileRoute(string $route): array
    {
        if (isset($this->compiledRoutes[$route])) {
            return $this->compiledRoutes[$route];
        }

        $names = [];
        preg_match_all('/\{([a-zA-Z0-9_]+)\??\}/', $route, $matches);
        $names = $matches[1];
        $pattern = preg_replace_callback('#/\{([a-zA-Z0-9_]+)\?\}#', function ($match) {
            return '(?:/(?P<' . $match[1] . '>[^/]+))?';
        }, $route);
        $pattern = preg_replace_callback('/\{([a-zA-Z0-9_]+)\}/', function ($match) {
            return '(?P<' . $match[1] . '>[^/]+)';
        }, $pattern);
        $pattern = '@^' . str_replace('/', '\\/', $pattern) . '$@';
        $this->compiledRoutes[$route] = [$pattern, $names];
        return [$pattern, $names];
    }

    /**
     * Execute any middlewares registered specifically for this route
     */
    protected function executeRouteMiddlewares(string $method, string $path): void
    {
        $key = strtolower($method) . ':' . $path;
        $middlewares = $this->routeMiddlewares[$key] ?? [];

        foreach ($middlewares as $mw) {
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
            if (array_key_exists($name, $params)) {
                $arguments[] = $params[$name];
                continue;
            }

            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $typeName = $type->getName();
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
            } elseif ($parameter->isOptional()) {
                $arguments[] = null;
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
            return $this->renderView($callback);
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
            $reflection = new ReflectionMethod($controller, $action);
            $arguments = $this->resolveCallableArguments($reflection, $params);
            $result = call_user_func_array([$controller, $action], $arguments);

            if ($result instanceof JsonResource) {
                return $result->toResponse($this->request);
            }

            return $result;
        }

        if (is_callable($callback)) {
            // Reflect the closure and resolve all injected and route parameters
            $reflection = new ReflectionFunction($callback);
            $arguments = $this->resolveCallableArguments($reflection, $params);
            $result = call_user_func_array($callback, $arguments);

            if ($result instanceof JsonResource) {
                return $result->toResponse($this->request);
            }

            return $result;
        }

        throw new Exception("Route callback is not valid", 500);
    }

    /**
     * Render layout and view templates
     */
    public function renderView(string $view, array $params = []): string
    {
        return Application::$app->view->render($view, $params);
    }
}
