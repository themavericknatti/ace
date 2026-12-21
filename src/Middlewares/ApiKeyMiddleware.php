<?php

namespace Ace\Middlewares;

use Ace\ApiKey;
use Ace\Application;
use Ace\Middleware;

/**
 * ApiKeyMiddleware — Validates API Key Authentication
 *
 * Checks for a valid API key in:
 *   1. Authorization: Bearer <key> header
 *   2. X-Api-Key: <key> header
 *   3. ?api_key=<key> query parameter (not recommended for production)
 *
 * On success, stores the validated key record in the request for downstream use.
 * On failure, returns 401 Unauthorized JSON response.
 */
class ApiKeyMiddleware extends Middleware
{
    protected function run(): void
    {
        $request = Application::$app->request;

        // Already authenticated by an earlier middleware/group.
        if ($request->apiKey() !== null) {
            return;
        }

        $config = Application::$app->config['security']['api_key'] ?? [];
        $required = filter_var($config['required'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $allowQueryKey = filter_var($config['allow_query_key'] ?? false, FILTER_VALIDATE_BOOLEAN);

        // Allow routes explicitly marked public (e.g. GET /api/health).
        if (!$required || Application::$app->router->isCurrentRoutePublic()) {
            return;
        }

        // 1. Try Authorization: Bearer <key>
        $apiKey = $request->bearerToken();

        // 2. Try X-Api-Key header
        if (!$apiKey) {
            $apiKey = $request->header('X-Api-Key');
        }

        // 3. Legacy query parameter fallback — disabled by default to avoid leaking keys.
        if (!$apiKey && $allowQueryKey) {
            $apiKey = $_GET['api_key'] ?? null;
        }

        if (!$apiKey) {
            Application::$app->response->json([
                'success' => false,
                'status'  => 'error',
                'message' => 'API key is required. Provide it via Authorization: Bearer <key> or X-Api-Key header.',
                'code'    => 401,
            ], 401);
            return;
        }

        $keyRecord = ApiKey::validate((string) $apiKey);

        if ($keyRecord === false) {
            Application::$app->response->json([
                'success' => false,
                'status'  => 'error',
                'message' => 'Invalid or expired API key.',
                'code'    => 401,
            ], 401);
            return;
        }

        // Store the validated key record for downstream access
        // Controllers can access via: $request->apiKey()
        $request->setApiKey($keyRecord);
    }
}
