<?php

namespace Ace;

class Route
{
    public string $method;
    public string $path;
    public $callback;
    protected Router $router;

    public function __construct(Router $router, string $method, string $path, $callback)
    {
        $this->router = $router;
        $this->method = $method;
        $this->path = $path;
        $this->callback = $callback;
    }

    /**
     * Set a custom name for this route.
     *
     * @param string $name
     * @return $this
     */
    public function name(string $name): self
    {
        $this->router->registerName($name, $this->path);
        return $this;
    }

    /**
     * Attach middleware(s) to this route.
     *
     * @param mixed ...$middlewares
     * @return $this
     */
    public function middleware(mixed ...$middlewares): self
    {
        $flattened = [];
        foreach ($middlewares as $mw) {
            if (is_array($mw)) {
                $flattened = array_merge($flattened, $mw);
            } else {
                $flattened[] = $mw;
            }
        }
        $this->router->addRouteMiddleware($this->method, $this->path, $flattened);
        return $this;
    }

    /**
     * Constrain a named route parameter with a regex, e.g. ->where('id', '\d+').
     */
    public function where(string $param, string $constraint): self
    {
        $this->router->addRouteConstraint($this->method, $this->path, $param, $constraint);
        return $this;
    }

    /**
     * Bind a route parameter to a model class or custom resolver.
     *
     * Model bindings default to the model primary key; pass a field to use another column.
     */
    public function bind(string $parameter, mixed $resolver, ?string $field = null): self
    {
        $this->router->addRouteBinding($this->method, $this->path, $parameter, $resolver, $field);
        return $this;
    }

    /**
     * Mark this route as public (skips ApiKeyMiddleware when applied to an API group).
     */
    public function public(): self
    {
        $this->router->markRoutePublic($this->method, $this->path);
        return $this;
    }

    /**
     * Attach OpenAPI operation metadata to this route.
     *
     * @param array<string, mixed> $metadata
     */
    public function openApi(array $metadata): self
    {
        $this->router->setRouteOpenApiMetadata($this->method, $this->path, $metadata);
        return $this;
    }
}
