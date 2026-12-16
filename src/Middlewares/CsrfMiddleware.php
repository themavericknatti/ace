<?php

namespace Ace\Middlewares;

use Ace\Application;
use Ace\Middleware;
use Exception;

class CsrfMiddleware extends Middleware
{
    /**
     * Run the CSRF verification check.
     *
     * Validates CSRF tokens on all state-changing HTTP methods:
     * POST, PUT, PATCH, DELETE.
     *
     * Uses timing-safe comparison and enforces token expiration.
     */
    protected function run(): void
    {
        if (!filter_var(
            Application::$app->config['security']['csrf']['enabled'] ?? true,
            FILTER_VALIDATE_BOOLEAN
        )) {
            return;
        }

        $request = Application::$app->request;
        $method = strtoupper($request->method());

        // Only validate on state-changing methods
        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'])) {
            $path = $request->getPath();

            // Exempt automated webhook endpoints and external API routes
            if (
                str_starts_with($path, '/webhook/') || str_starts_with($path, 'webhook/') ||
                str_starts_with($path, '/api/') || str_starts_with($path, 'api/')
            ) {
                return;
            }

            $body = $request->getBody();
            $submittedToken = $body['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';

            if (empty($submittedToken)) {
                $rawInput = $request->getRawRequestContent();
                if (!empty($rawInput)) {
                    $jsonData = json_decode($rawInput, true);
                    if (is_array($jsonData) && isset($jsonData['csrf_token'])) {
                        $submittedToken = $jsonData['csrf_token'];
                    }
                }
            }

            // Use the Session's dedicated validation method (handles expiry + timing-safe check)
            if (!Application::$app->session->validateCsrfToken($submittedToken)) {
                throw new Exception("CSRF token validation failed. Unauthorized request.", 403);
            }
        }
    }
}
