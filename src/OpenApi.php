<?php

namespace Ace;

use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionUnionType;
use Throwable;

class OpenApi
{
    private const HTTP_METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    private Router $router;
    private array $info;

    /**
     * @param array<string, mixed> $info OpenAPI Info Object values.
     */
    public function __construct(Router $router, array $info = [])
    {
        $this->router = $router;
        $this->info = array_replace([
            'title' => 'Ace API',
            'version' => '1.0.0',
        ], $info);
    }

    /**
     * Build an OpenAPI 3.1 document from registered routes.
     *
     * @return array<string, mixed>
     */
    public function generate(?string $pathFilter = null): array
    {
        $paths = [];
        $needsApiKey = false;
        $operationIds = [];

        foreach ($this->router->getOpenApiRoutes() as $route) {
            $metadata = (array) ($route['openapi'] ?? []);
            if (!empty($metadata['exclude'])) {
                continue;
            }

            $method = strtolower((string) ($route['method'] ?? ''));
            $routePath = (string) ($route['path'] ?? '/');
            if (!in_array($method, self::HTTP_METHODS, true)) {
                continue;
            }
            if (!$this->isApiPath($routePath) && $metadata === []) {
                continue;
            }
            if ($pathFilter !== null && $pathFilter !== '' && stripos($routePath, $pathFilter) === false) {
                continue;
            }

            [$openApiPath, $pathParameters] = $this->normalizeRoutePath(
                $routePath,
                (array) ($route['constraints'] ?? [])
            );
            $formRequestClass = $this->formRequestClass($route['callback'] ?? null);
            $requestSchema = $formRequestClass !== null ? $this->formRequestSchema($formRequestClass) : null;

            $parameters = $this->mergeParameters(
                $pathParameters,
                (array) ($metadata['parameters'] ?? [])
            );
            if ($requestSchema !== null && in_array($method, ['get', 'head'], true)) {
                $parameters = $this->mergeParameters(
                    $parameters,
                    $this->queryParameters($requestSchema)
                );
            }

            $operationId = (string) ($metadata['operationId'] ?? $this->operationId($method, $routePath));
            if (isset($operationIds[$operationId])) {
                $operationId .= '_' . substr(hash('sha256', $method . ':' . $routePath), 0, 8);
                $duplicate = 2;
                while (isset($operationIds[$operationId])) {
                    $operationId = (string) ($metadata['operationId'] ?? $this->operationId($method, $routePath)) . '_' . $duplicate++;
                }
            }
            $operationIds[$operationId] = true;

            $operation = [
                'operationId' => $operationId,
                'summary' => (string) ($metadata['summary'] ?? (strtoupper($method) . ' ' . $routePath)),
                'tags' => array_values((array) ($metadata['tags'] ?? ['API'])),
                'responses' => $this->responses($metadata, $requestSchema !== null),
            ];

            if (!empty($metadata['description'])) {
                $operation['description'] = (string) $metadata['description'];
            }
            if ($parameters !== []) {
                $operation['parameters'] = $parameters;
            }
            if (isset($metadata['deprecated'])) {
                $operation['deprecated'] = (bool) $metadata['deprecated'];
            }
            if (isset($metadata['externalDocs']) && is_array($metadata['externalDocs'])) {
                $operation['externalDocs'] = $metadata['externalDocs'];
            }

            if (isset($metadata['requestBody']) && is_array($metadata['requestBody'])) {
                $operation['requestBody'] = $metadata['requestBody'];
            } elseif (
                $requestSchema !== null
                && in_array($method, ['post', 'put', 'patch', 'delete'], true)
            ) {
                $operation['requestBody'] = $this->requestBody($requestSchema);
            }

            $isProtectedApiRoute = empty($route['public']) && $this->usesApiKeyMiddleware((array) ($route['middleware'] ?? []));
            if ($isProtectedApiRoute) {
                $needsApiKey = true;
            }
            if (isset($metadata['security']) && is_array($metadata['security'])) {
                $operation['security'] = $metadata['security'];
            } elseif ($isProtectedApiRoute) {
                $operation['security'] = [['ApiKeyAuth' => []]];
            }

            if ($isProtectedApiRoute) {
                $operation['responses'] = array_replace($operation['responses'], [
                    '401' => ['description' => 'Missing or invalid API key.'],
                ]);
            }

            $paths[$openApiPath][$method] = $operation;
        }

        $document = [
            'openapi' => '3.1.0',
            'info' => $this->info,
            'paths' => (object) $paths,
        ];

        if ($needsApiKey) {
            $document['components'] = [
                'securitySchemes' => [
                    'ApiKeyAuth' => [
                        'type' => 'apiKey',
                        'in' => 'header',
                        'name' => 'X-Api-Key',
                        'description' => 'Ace accepts this header or an Authorization: Bearer token.',
                    ],
                ],
            ];
        }

        return $document;
    }

    /**
     * Register an opt-in Swagger UI and JSON spec endpoint in development environments.
     *
     * @param array<string, mixed> $config OpenAPI configuration, including a `docs` section.
     */
    public static function registerDevelopmentRoutes(Router $router, array $config, string $environment): bool
    {
        $environment = strtolower(trim($environment));
        if (!in_array($environment, ['local', 'development', 'dev'], true)) {
            return false;
        }

        $docs = isset($config['docs']) && is_array($config['docs']) ? $config['docs'] : $config;
        if (!filter_var($docs['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        $uiPath = self::normalizeEndpointPath((string) ($docs['path'] ?? '/api/docs'));
        $specPath = self::normalizeEndpointPath((string) ($docs['spec_path'] ?? $uiPath . '/openapi.json'));
        if ($uiPath === $specPath) {
            throw new \InvalidArgumentException('OpenAPI docs UI and spec paths must be different.');
        }

        $info = (array) ($config['info'] ?? $docs['info'] ?? []);
        $router->get($specPath, static function () use ($router, $info): JsonResponse {
            return new JsonResponse((new self($router, $info))->generate());
        })->openApi(['exclude' => true]);

        $title = htmlspecialchars((string) ($info['title'] ?? 'Ace API'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $specUrl = json_encode($specPath, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . $title . ' — API Reference</title>'
            . '<link rel="stylesheet" href="https://unpkg.com/swagger-ui-dist@5/swagger-ui.css">'
            . '</head><body><div id="swagger-ui"></div>'
            . '<script src="https://unpkg.com/swagger-ui-dist@5/swagger-ui-bundle.js"></script>'
            . '<script>SwaggerUIBundle({url:' . ($specUrl ?: '"/api/docs/openapi.json"')
            . ',dom_id:"#swagger-ui"});</script></body></html>';

        $router->get($uiPath, static fn(): string => $html)->openApi(['exclude' => true]);

        return true;
    }

    /**
     * @param array<string, mixed> $constraints
     * @return array{string, array<int, array<string, mixed>>}
     */
    private function normalizeRoutePath(string $path, array $constraints): array
    {
        $openApiPath = '';
        $parameters = [];
        $length = strlen($path);

        for ($i = 0; $i < $length; $i++) {
            if ($path[$i] !== '{') {
                $openApiPath .= $path[$i];
                continue;
            }

            $depth = 0;
            $end = null;
            for ($j = $i; $j < $length; $j++) {
                if ($path[$j] === '{') {
                    $depth++;
                } elseif ($path[$j] === '}') {
                    $depth--;
                    if ($depth === 0) {
                        $end = $j;
                        break;
                    }
                }
            }
            if ($end === null) {
                $openApiPath .= $path[$i];
                continue;
            }

            $content = substr($path, $i + 1, $end - $i - 1);
            $colon = strpos($content, ':');
            $name = $colon === false ? $content : substr($content, 0, $colon);
            $inlineConstraint = $colon === false ? null : substr($content, $colon + 1);
            $optional = str_ends_with($name, '?');
            if ($optional) {
                $name = substr($name, 0, -1);
            }

            if (preg_match('/^[a-zA-Z0-9_]+$/', $name) !== 1) {
                $openApiPath .= substr($path, $i, $end - $i + 1);
                $i = $end;
                continue;
            }

            $pattern = $constraints[$name] ?? $inlineConstraint;
            $schema = [];
            if (is_string($pattern) && $pattern !== '') {
                $schema['pattern'] = $pattern;
            }
            $parameter = [
                'name' => $name,
                'in' => 'path',
                'required' => true,
                'schema' => $schema === [] ? ['type' => 'string'] : $schema,
            ];
            if ($optional) {
                $parameter['description'] = 'This Ace route parameter is optional; OpenAPI path parameters are always required.';
            }
            $parameters[] = $parameter;
            $openApiPath .= '{' . $name . '}';
            $i = $end;
        }

        return [$openApiPath === '' ? '/' : $openApiPath, $parameters];
    }

    /**
     * @param array<int, array<string, mixed>> $base
     * @param array<int, array<string, mixed>> $additional
     * @return array<int, array<string, mixed>>
     */
    private function mergeParameters(array $base, array $additional): array
    {
        $parameters = [];
        foreach (array_merge($base, $additional) as $parameter) {
            if (!is_array($parameter) || empty($parameter['name']) || empty($parameter['in'])) {
                continue;
            }
            $key = strtolower((string) $parameter['in']) . ':' . (string) $parameter['name'];
            if (strtolower((string) $parameter['in']) === 'path') {
                $parameter['required'] = true;
            }
            $parameters[$key] = $parameter;
        }

        return array_values($parameters);
    }

    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    private function responses(array $metadata, bool $hasFormRequest): array
    {
        $responses = [
            '200' => ['description' => 'Successful response.'],
        ];
        if ($hasFormRequest) {
            $responses['422'] = [
                'description' => 'Validation failed.',
                'content' => [
                    'application/json' => [
                        'schema' => [
                            'type' => 'object',
                            'properties' => [
                                'success' => ['type' => 'boolean'],
                                'message' => ['type' => 'string'],
                                'errors' => ['type' => 'object'],
                            ],
                        ],
                    ],
                ],
            ];
        }

        return array_replace($responses, (array) ($metadata['responses'] ?? []));
    }

    /** @param array<string, mixed> $schema */
    private function requestBody(array $schema): array
    {
        $content = [
            'application/json' => ['schema' => $schema],
            'application/x-www-form-urlencoded' => ['schema' => $schema],
        ];
        if ($this->containsBinarySchema($schema)) {
            $content['multipart/form-data'] = ['schema' => $schema];
        }

        return [
            'required' => !empty($schema['required']),
            'content' => $content,
        ];
    }

    /** @param array<string, mixed> $schema */
    private function containsBinarySchema(array $schema): bool
    {
        if (($schema['format'] ?? null) === 'binary') {
            return true;
        }
        foreach ($schema as $value) {
            if (is_array($value) && $this->containsBinarySchema($value)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, mixed> $schema
     *  @return array<int, array<string, mixed>>
     */
    private function queryParameters(array $schema): array
    {
        $parameters = [];
        $required = (array) ($schema['required'] ?? []);
        foreach ((array) ($schema['properties'] ?? []) as $name => $propertySchema) {
            $parameters[] = [
                'name' => (string) $name,
                'in' => 'query',
                'required' => in_array((string) $name, $required, true),
                'schema' => $propertySchema,
            ];
        }
        return $parameters;
    }

    private function formRequestClass(mixed $callback): ?string
    {
        try {
            if ($callback instanceof \Closure) {
                $reflection = new ReflectionFunction($callback);
            } elseif (is_array($callback) && count($callback) === 2) {
                $reflection = new ReflectionMethod($callback[0], (string) $callback[1]);
            } elseif (is_object($callback) && method_exists($callback, '__invoke')) {
                $reflection = new ReflectionMethod($callback, '__invoke');
            } else {
                return null;
            }

            foreach ($reflection->getParameters() as $parameter) {
                $type = $parameter->getType();
                $types = $type instanceof ReflectionNamedType
                    ? [$type]
                    : ($type instanceof ReflectionUnionType ? $type->getTypes() : []);
                foreach ($types as $namedType) {
                    if (!$namedType->isBuiltin()) {
                        $class = $namedType->getName();
                        if (class_exists($class) && is_subclass_of($class, FormRequest::class)) {
                            return $class;
                        }
                    }
                }
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function formRequestSchema(string $class): array
    {
        try {
            $reflection = new ReflectionClass($class);
            if (!$reflection->isInstantiable()) {
                return ['type' => 'object', 'properties' => []];
            }

            $request = $reflection->newInstanceWithoutConstructor();
            $requestProperty = new \ReflectionProperty(FormRequest::class, 'request');
            $requestProperty->setValue($request, new Request());
            $rules = $request->rules();
        } catch (Throwable) {
            return ['type' => 'object', 'properties' => []];
        }

        $properties = [];
        $required = [];
        foreach ($rules as $field => $fieldRules) {
            if (!is_string($field) || $field === '') {
                continue;
            }
            $fieldSchema = $this->schemaForRules($fieldRules);
            $this->insertPropertySchema($properties, $field, $fieldSchema);
            if (in_array('required', $this->ruleNames($fieldRules), true) && !str_contains($field, '.')) {
                $required[] = $field;
            }
        }

        $schema = ['type' => 'object', 'properties' => $properties];
        if ($required !== []) {
            $schema['required'] = array_values(array_unique($required));
        }
        return $schema;
    }

    /** @param array<string, mixed> $properties
     *  @param array<string, mixed> $schema
     */
    private function insertPropertySchema(array &$properties, string $field, array $schema): void
    {
        if (str_ends_with($field, '.*')) {
            $field = substr($field, 0, -2);
            $properties[$field] = array_replace($properties[$field] ?? [], [
                'type' => 'array',
                'items' => $schema,
            ]);
            return;
        }

        $segments = explode('.', $field);
        $leaf = array_pop($segments);
        $target =& $properties;
        foreach ($segments as $segment) {
            if (!isset($target[$segment]) || !is_array($target[$segment])) {
                $target[$segment] = ['type' => 'object', 'properties' => []];
            }
            if (!isset($target[$segment]['properties']) || !is_array($target[$segment]['properties'])) {
                $target[$segment]['properties'] = [];
            }
            $target =& $target[$segment]['properties'];
        }
        $target[$leaf] = $schema;
    }

    /** @return array<string, mixed> */
    private function schemaForRules(mixed $rules): array
    {
        $tokens = $this->ruleTokens($rules);
        $schema = [];
        $nullable = false;
        $isArray = false;

        foreach ($tokens as $token) {
            [$name, $value] = array_pad(explode(':', $token, 2), 2, null);
            $name = strtolower(trim($name));
            $value = $value !== null ? trim($value) : null;

            switch ($name) {
                case 'nullable':
                    $nullable = true;
                    break;
                case 'string':
                case 'integer':
                case 'numeric':
                case 'boolean':
                    $schema['type'] = match ($name) {
                        'integer' => 'integer',
                        'numeric' => 'number',
                        'boolean' => 'boolean',
                        default => 'string',
                    };
                    break;
                case 'array':
                    $schema['type'] = 'array';
                    $isArray = true;
                    break;
                case 'email':
                    $schema['type'] = $schema['type'] ?? 'string';
                    $schema['format'] = 'email';
                    break;
                case 'url':
                    $schema['type'] = $schema['type'] ?? 'string';
                    $schema['format'] = 'uri';
                    break;
                case 'uuid':
                    $schema['type'] = $schema['type'] ?? 'string';
                    $schema['format'] = 'uuid';
                    break;
                case 'date':
                    $schema['type'] = $schema['type'] ?? 'string';
                    $schema['format'] = 'date';
                    break;
                case 'file':
                case 'image':
                    $schema['type'] = 'string';
                    $schema['format'] = 'binary';
                    break;
                case 'min':
                case 'max':
                    if ($value !== null && is_numeric($value)) {
                        if (!isset($schema['type'])) {
                            $schema['type'] = 'string';
                        }
                        $key = match ([$name, $schema['type']]) {
                            ['min', 'array'] => 'minItems',
                            ['max', 'array'] => 'maxItems',
                            ['min', 'integer'], ['min', 'number'] => 'minimum',
                            ['max', 'integer'], ['max', 'number'] => 'maximum',
                            ['min', 'string'] => 'minLength',
                            default => $name === 'min' ? 'minLength' : 'maxLength',
                        };
                        $schema[$key] = str_contains((string) $value, '.') ? (float) $value : (int) $value;
                    }
                    break;
                case 'size':
                    if ($value !== null && is_numeric($value)) {
                        $key = match ($schema['type'] ?? 'string') {
                            'array' => 'minItems',
                            'integer', 'number' => 'minimum',
                            default => 'minLength',
                        };
                        $schema[$key] = (int) $value;
                        $maxKey = match ($schema['type'] ?? 'string') {
                            'array' => 'maxItems',
                            'integer', 'number' => 'maximum',
                            default => 'maxLength',
                        };
                        $schema[$maxKey] = (int) $value;
                    }
                    break;
                case 'in':
                    if ($value !== null) {
                        $schema['enum'] = array_map('trim', explode(',', $value));
                    }
                    break;
                case 'regex':
                    if ($value !== null) {
                        $schema['pattern'] = $this->regexPattern($value);
                    }
                    break;
                case 'between':
                    if ($value !== null) {
                        [$minimum, $maximum] = array_pad(explode(',', $value, 2), 2, null);
                        if (is_numeric($minimum) && is_numeric($maximum)) {
                            $minimumKey = ($schema['type'] ?? 'string') === 'string' ? 'minLength' : 'minimum';
                            $maximumKey = ($schema['type'] ?? 'string') === 'string' ? 'maxLength' : 'maximum';
                            $schema[$minimumKey] = (int) $minimum;
                            $schema[$maximumKey] = (int) $maximum;
                        }
                    }
                    break;
            }
        }

        if ($isArray && !isset($schema['items'])) {
            $schema['items'] = [];
        }
        if (!isset($schema['type'])) {
            $schema['type'] = 'string';
        }
        if ($nullable) {
            $types = is_array($schema['type']) ? $schema['type'] : [$schema['type']];
            $schema['type'] = array_values(array_unique(array_merge($types, ['null'])));
        }
        return $schema;
    }

    /** @return string[] */
    private function ruleNames(mixed $rules): array
    {
        return array_map(static function (string $token): string {
            return strtolower(trim((string) strtok($token, ':')));
        }, $this->ruleTokens($rules));
    }

    /** @return string[] */
    private function ruleTokens(mixed $rules): array
    {
        $tokens = [];
        foreach (is_array($rules) ? $rules : [$rules] as $rule) {
            if (is_string($rule)) {
                foreach (explode('|', $rule) as $token) {
                    if (trim($token) !== '') {
                        $tokens[] = trim($token);
                    }
                }
            }
        }
        return $tokens;
    }

    private function regexPattern(string $regex): string
    {
        if (strlen($regex) > 2 && preg_match('/^([^a-zA-Z0-9\\s])(.*)\\1[a-z]*$/s', $regex, $matches) === 1) {
            return $matches[2];
        }
        return $regex;
    }

    private function operationId(string $method, string $path): string
    {
        $id = strtolower($method) . '_' . trim($path, '/');
        $id = preg_replace('/[^a-zA-Z0-9_]+/', '_', $id) ?: strtolower($method) . '_route';
        return trim($id, '_') ?: strtolower($method) . '_route';
    }

    /** @param string[] $middlewares */
    private function usesApiKeyMiddleware(array $middlewares): bool
    {
        foreach ($middlewares as $middleware) {
            if (is_string($middleware) && str_contains(strtolower($middleware), 'apikeymiddleware')) {
                return true;
            }
        }
        return false;
    }

    private function isApiPath(string $path): bool
    {
        $path = strtolower($path);
        return $path === '/api' || str_starts_with($path, '/api/');
    }

    private static function normalizeEndpointPath(string $path): string
    {
        $path = trim($path);
        if ($path === '' || str_contains($path, '?') || str_contains($path, '#') || str_contains($path, '{')) {
            throw new \InvalidArgumentException('OpenAPI docs paths must be static URL paths.');
        }
        return '/' . trim($path, '/');
    }
}