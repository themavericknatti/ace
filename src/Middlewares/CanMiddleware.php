<?php

namespace Ace\Middlewares;

use Ace\Application;
use Ace\Gate;
use Ace\Middleware;

/**
 * CanMiddleware — Route-level authorization using Gate / Policies.
 *
 * Examples:
 *   // Global ability (no model)
 *   $router->get('/settings', [SettingsController::class, 'index'])
 *       ->middleware(new CanMiddleware('manage-settings'));
 *
 *   // Class-level ability (create / viewAny)
 *   $router->post('/posts', [PostController::class, 'store'])
 *       ->middleware(new CanMiddleware('create', Post::class));
 *
 *   // Model instance ability resolved from a route parameter
 *   // GET /posts/{id}  =>  Post::query()->findOrFail($id) then Gate::authorize('update', $post)
 *   $router->put('/posts/{id}', [PostController::class, 'update'])
 *       ->middleware(new CanMiddleware('update', Post::class, 'id'));
 *
 *   // Shorthand
 *   ->middleware(CanMiddleware::for('update', Post::class, 'id'));
 */
class CanMiddleware extends Middleware
{
    public function __construct(
        protected string $ability,
        protected ?string $modelClass = null,
        protected ?string $routeParam = null,
        array $actions = []
    ) {
        parent::__construct($actions);
    }

    public static function for(string $ability, ?string $modelClass = null, ?string $routeParam = null): self
    {
        return new self($ability, $modelClass, $routeParam);
    }

    protected function run(): void
    {
        if ($this->modelClass === null) {
            Gate::authorize($this->ability);
            return;
        }

        $ability = $this->ability;
        $classLevelAbilities = ['create', 'createAny', 'viewAny', 'view-any'];
        if (in_array(strtolower($ability), array_map('strtolower', $classLevelAbilities), true)) {
            Gate::authorize($ability, $this->modelClass);
            return;
        }

        $router = Application::$app->router;
        $paramName = $this->routeParam ?? $this->guessRouteParam($this->modelClass);

        $value = $router->param($paramName);
        if ($value === null && $paramName !== 'id') {
            $value = $router->param('id');
        }

        if ($value === null) {
            throw new \Exception("Unable to resolve route parameter [{$paramName}] for policy ability [{$ability}].", 500);
        }

        $modelClass = $this->modelClass;
        $model = $modelClass::query()->findOrFail($value);

        Gate::authorize($ability, $model);
    }

    /**
     * Guess the route parameter name from the model class (Post => post, BlogPost => blog_post).
     */
    protected function guessRouteParam(string $modelClass): string
    {
        $shortName = substr($modelClass, strrpos($modelClass, '\\') + 1);
        return strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $shortName) ?? $shortName);
    }
}
