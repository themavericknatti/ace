<?php

namespace Ace;

/**
 * JsonResource — Transform models and collections into structured JSON responses.
 *
 * Inherit from this class and override `toArray($request)` to customize fields.
 */
#[\AllowDynamicProperties]
class JsonResource implements \JsonSerializable
{
    private static ?object $missingValue = null;

    /**
     * The resource instance being wrapped.
     */
    protected mixed $resource;

    /**
     * Extra top-level values included in the resolved response.
     */
    protected array $additional = [];

    /**
     * Create a new resource instance.
     */
    public function __construct(mixed $resource)
    {
        $this->resource = $resource;
    }

    /**
     * Return the wrapped resource instance.
     */
    public function resource(): mixed
    {
        return $this->resource;
    }

    /**
     * Transform the resource into an array. Override in subclasses.
     */
    public function toArray(Request $request): array
    {
        if ($this->resource instanceof Model) {
            return $this->resource->toArray();
        }

        if ($this->resource instanceof Paginator) {
            return array_map(
                static fn($item) => $item instanceof Model ? $item->toArray() : $item,
                $this->resource->items()
            );
        }

        if ($this->resource instanceof Collection) {
            return $this->resource->toArray();
        }

        if ($this->resource instanceof \JsonSerializable) {
            $serialized = $this->resource->jsonSerialize();
            return is_array($serialized) ? $serialized : (array) $serialized;
        }

        if (is_array($this->resource)) {
            return $this->resource;
        }

        if (is_object($this->resource) && method_exists($this->resource, 'toArray')) {
            return (array) $this->resource->toArray();
        }

        return (array) $this->resource;
    }

    /**
     * Resolve the resource to an envelope wrapped array.
     */
    public function resolve(?Request $request = null): array
    {
        $request ??= static::currentRequest();
        $payload = [
            'data' => $this->resolveData($request),
        ];

        if ($this->resource instanceof Paginator) {
            $payload['meta'] = static::paginationMeta($this->resource);
            $payload['links'] = static::paginationLinks($this->resource);
        }

        return array_replace($payload, $this->additional);
    }

    /**
     * Resolve only the resource data, without the response envelope.
     */
    public function resolveData(?Request $request = null): array
    {
        $request ??= static::currentRequest();
        return $this->normalizeArray($this->toArray($request), $request);
    }

    /**
     * Add top-level values to the response envelope.
     */
    public function additional(array $data): static
    {
        $this->additional = array_replace($this->additional, $data);
        return $this;
    }

    /**
     * Convert the resource representation to a clean JSON string response.
     */
    public function toResponse(?Request $request = null): string
    {
        if (isset(Application::$app)) {
            Application::$app->response->setHeader('Content-Type', 'application/json; charset=utf-8');
        }
        return $this->toJson($request);
    }

    /**
     * Encode the resolved resource response as JSON.
     */
    public function toJson(?Request $request = null, int $flags = 0): string
    {
        return json_encode(
            $this->resolve($request),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | $flags | JSON_THROW_ON_ERROR
        );
    }

    public function jsonSerialize(): array
    {
        return $this->resolve();
    }

    /**
     * Transform a set of items into an array, preserving the existing collection API.
     *
     * Accepts arrays, Ace\Collection, Paginator, or any iterable.
     */
    public static function collection(mixed $resources): array
    {
        return static::resourceCollection($resources)->toArray();
    }

    /**
     * Create a fluent collection wrapper that supports metadata and pagination.
     */
    public static function resourceCollection(mixed $resources): ResourceCollection
    {
        return new ResourceCollection($resources, static::class);
    }

    /**
     * Alias for resourceCollection().
     */
    public static function collect(mixed $resources): ResourceCollection
    {
        return static::resourceCollection($resources);
    }

    /**
     * Return a collection wrapped in a data envelope as a JSON response.
     * Paginator inputs also include meta and links.
     */
    public static function collectionResponse(mixed $resources): string
    {
        return static::resourceCollection($resources)->toResponse();
    }

    /**
     * Include a value only when its condition is true.
     */
    public function when(mixed $condition, mixed $value, mixed $default = null): mixed
    {
        $hasDefault = func_num_args() >= 3;
        $condition = $this->evaluate($condition, $this->resource);

        if ($condition) {
            return $this->evaluate($value, $this->resource);
        }

        return $hasDefault ? $this->evaluate($default, $this->resource) : $this->missing();
    }

    /**
     * Include a value only when the wrapped resource attribute is present.
     */
    public function whenHas(string $attribute, mixed $value = null, mixed $default = null): mixed
    {
        $hasValue = func_num_args() >= 2;
        $hasDefault = func_num_args() >= 3;

        if (!$this->hasAttribute($attribute)) {
            return $hasDefault ? $this->evaluate($default, $this->resource) : $this->missing();
        }

        $attributeValue = $this->attributeValue($attribute);
        return $hasValue ? $this->evaluate($value, $attributeValue) : $attributeValue;
    }

    /**
     * Include a relation only if it is already loaded; never trigger lazy loading.
     */
    public function whenLoaded(string $relationship, mixed $value = null, mixed $default = null): mixed
    {
        $hasValue = func_num_args() >= 2;
        $hasDefault = func_num_args() >= 3;

        if (!$this->isRelationLoaded($relationship)) {
            return $hasDefault ? $this->evaluate($default, $this->resource) : $this->missing();
        }

        $relation = $this->loadedRelation($relationship);
        return $hasValue ? $this->evaluate($value, $relation) : $relation;
    }

    /**
     * Include a relation count attribute when it was selected on the resource.
     */
    public function whenCounted(string $relationship, mixed $value = null, mixed $default = null): mixed
    {
        $arguments = func_num_args();
        return match ($arguments) {
            1 => $this->whenHas($relationship . '_count'),
            2 => $this->whenHas($relationship . '_count', $value),
            default => $this->whenHas($relationship . '_count', $value, $default),
        };
    }

    /**
     * Include a relationship aggregate attribute when it was selected.
     */
    public function whenAggregated(
        string $relationship,
        string $column,
        string $aggregate,
        mixed $value = null,
        mixed $default = null
    ): mixed {
        $attribute = $relationship . '_' . $column . '_' . strtolower($aggregate);
        $arguments = func_num_args();
        return match (true) {
            $arguments <= 3 => $this->whenHas($attribute),
            $arguments === 4 => $this->whenHas($attribute, $value),
            default => $this->whenHas($attribute, $value, $default),
        };
    }

    /**
     * Include a value unless it is null.
     */
    public function whenNotNull(mixed $value, mixed $default = null): mixed
    {
        return $value !== null
            ? $this->evaluate($value, $this->resource)
            : (func_num_args() >= 2 ? $this->evaluate($default, $this->resource) : $this->missing());
    }

    /**
     * Merge top-level attributes into the resource representation.
     */
    public function merge(array $data): ResourceMergeValue
    {
        return new ResourceMergeValue($data);
    }

    /**
     * Merge top-level attributes only when the condition is true.
     */
    public function mergeWhen(mixed $condition, mixed $data, mixed $default = null): mixed
    {
        $hasDefault = func_num_args() >= 3;
        $condition = $this->evaluate($condition, $this->resource);

        if ($condition) {
            return $this->merge($this->resolveMergeData($data));
        }

        return $hasDefault ? $this->merge($default === null ? [] : $this->resolveMergeData($default)) : $this->missing();
    }

    /**
     * Merge top-level attributes unless the condition is true.
     */
    public function mergeUnless(mixed $condition, mixed $data): mixed
    {
        return $this->mergeWhen(!$this->evaluate($condition, $this->resource), $data);
    }

    /**
     * The request associated with the active application, or a standalone request.
     */
    public static function requestContext(?Request $request = null): Request
    {
        return $request ?? static::currentRequest();
    }

    /**
     * Read-only property forwarding to the wrapped model, array, or object.
     */
    public function __get(string $name): mixed
    {
        if ($this->resource instanceof Model) {
            return $this->resource->{$name};
        }
        if (is_array($this->resource)) {
            return $this->resource[$name] ?? null;
        }
        if ($this->resource instanceof \ArrayAccess) {
            return $this->resource->offsetExists($name) ? $this->resource[$name] : null;
        }
        return is_object($this->resource) ? ($this->resource->{$name} ?? null) : null;
    }

    public function __isset(string $name): bool
    {
        if ($this->resource instanceof Model) {
            return $this->resource->hasAttribute($name) || $this->resource->relationLoaded($name);
        }
        if (is_array($this->resource)) {
            return isset($this->resource[$name]);
        }
        if ($this->resource instanceof \ArrayAccess) {
            return $this->resource->offsetExists($name);
        }
        return is_object($this->resource) && isset($this->resource->{$name});
    }

    private function hasAttribute(string $attribute): bool
    {
        if ($this->resource instanceof Model) {
            return $this->resource->hasAttribute($attribute);
        }
        if (is_array($this->resource)) {
            return array_key_exists($attribute, $this->resource);
        }
        if ($this->resource instanceof \ArrayAccess) {
            return $this->resource->offsetExists($attribute);
        }
        return is_object($this->resource) && property_exists($this->resource, $attribute);
    }

    private function attributeValue(string $attribute): mixed
    {
        if (is_array($this->resource)) {
            return $this->resource[$attribute];
        }
        if ($this->resource instanceof \ArrayAccess) {
            return $this->resource[$attribute];
        }
        return $this->resource->{$attribute};
    }

    private function isRelationLoaded(string $relationship): bool
    {
        if ($this->resource instanceof Model) {
            return $this->resource->relationLoaded($relationship);
        }
        return is_object($this->resource)
            && is_callable([$this->resource, 'relationLoaded'])
            && $this->resource->relationLoaded($relationship);
    }

    private function loadedRelation(string $relationship): mixed
    {
        if ($this->resource instanceof Model) {
            return $this->resource->getRelation($relationship);
        }
        if (is_callable([$this->resource, 'getRelation'])) {
            return $this->resource->getRelation($relationship);
        }
        if ($this->resource instanceof \ArrayAccess) {
            return $this->resource[$relationship];
        }
        return $this->resource->{$relationship};
    }

    private function evaluate(mixed $value, mixed ...$arguments): mixed
    {
        $isDeferred = $value instanceof \Closure
            || (is_object($value) && is_callable($value))
            || (is_array($value) && is_callable($value));
        return $isDeferred ? $value(...$arguments) : $value;
    }

    private function resolveMergeData(mixed $data): array
    {
        $data = $this->evaluate($data, $this->resource);
        if (!is_array($data)) {
            throw new \InvalidArgumentException('Merged resource values must resolve to an array.');
        }
        return $data;
    }

    private function missing(): object
    {
        return self::$missingValue ??= new \stdClass();
    }

    private static function currentRequest(): Request
    {
        return isset(Application::$app) ? Application::$app->request : new Request();
    }

    private function normalizeArray(array $data, Request $request): array
    {
        $wasList = array_is_list($data);
        $result = [];

        foreach ($data as $key => $value) {
            if ($value instanceof ResourceMergeValue) {
                $result = array_merge($result, $this->normalizeArray($value->data, $request));
                continue;
            }
            if ($value === $this->missing()) {
                continue;
            }

            $result[$key] = $this->normalizeValue($value, $request);
        }

        return $wasList ? array_values($result) : $result;
    }

    private function normalizeValue(mixed $value, Request $request): mixed
    {
        if ($value instanceof ResourceMergeValue) {
            return $this->normalizeArray($value->data, $request);
        }
        if ($value instanceof self) {
            return $value->resolveData($request);
        }
        if ($value instanceof ResourceCollection) {
            return $value->toArray($request);
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::ATOM);
        }
        if (is_array($value)) {
            return $this->normalizeArray($value, $request);
        }
        if ($value instanceof \Traversable) {
            return $this->normalizeArray(iterator_to_array($value), $request);
        }
        if ($value instanceof \JsonSerializable) {
            return $this->normalizeValue($value->jsonSerialize(), $request);
        }
        return $value;
    }

    /**
     * Build standardized pagination metadata.
     */
    public static function paginationMeta(Paginator $paginator): array
    {
        return [
            'total' => $paginator->total(),
            'per_page' => $paginator->perPage(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];
    }

    /**
     * Build standardized pagination links.
     */
    public static function paginationLinks(Paginator $paginator): array
    {
        return [
            'first' => $paginator->url(1),
            'last' => $paginator->url($paginator->lastPage()),
            'prev' => $paginator->previousPageUrl(),
            'next' => $paginator->nextPageUrl(),
        ];
    }
}
