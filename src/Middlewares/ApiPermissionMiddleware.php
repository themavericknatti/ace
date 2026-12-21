<?php

namespace Ace\Middlewares;

use Ace\Application;
use Ace\Middleware;

/**
 * ApiPermissionMiddleware — Enforces an API key permission on a route.
 *
 * Usage:
 *   $router->get('/users', [UserController::class, 'index'])
 *       ->middleware(new \Ace\Middlewares\ApiPermissionMiddleware('users:read'));
 */
class ApiPermissionMiddleware extends Middleware
{
    public function __construct(
        protected string $permission,
        array $actions = []
    ) {
        parent::__construct($actions);
    }

    public static function for(string $permission, array $actions = []): self
    {
        return new self($permission, $actions);
    }

    protected function run(): void
    {
        $request = Application::$app->request;

        if ($request->apiKey() === null) {
            Application::$app->response->json([
                'success' => false,
                'status'  => 'error',
                'message' => 'API key authentication is required.',
                'code'    => 401,
            ], 401);
            return;
        }

        if (!$request->hasPermission($this->permission)) {
            Application::$app->response->json([
                'success' => false,
                'status'  => 'error',
                'message' => 'This API key does not have the required permission: ' . $this->permission,
                'code'    => 403,
            ], 403);
            return;
        }
    }
}
