<?php

namespace Ace;

/**
 * JsonResource — Transform models and collections into structured JSON responses.
 *
 * Inherit from this class and override `toArray($request)` to customize fields.
 */
#[\AllowDynamicProperties]
class JsonResource
{
    /**
     * The resource instance being wrapped.
     */
    protected mixed $resource;

    /**
     * Create a new resource instance.
     */
    public function __construct(mixed $resource)
    {
        $this->resource = $resource;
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
                static fn($item) => $item instanceof Model ? $item->toArray() : (is_array($item) ? $item : (array) $item),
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
    public function resolve(Request $request): array
    {
        $payload = [
            'data' => $this->toArray($request)
        ];

        if ($this->resource instanceof Paginator) {
            $payload['meta'] = static::paginationMeta($this->resource);
            $payload['links'] = static::paginationLinks($this->resource);
        }

        return $payload;
    }

    /**
     * Convert the resource representation to a clean JSON string response.
     */
    public function toResponse(Request $request): string
    {
        $response = Application::$app->response;
        $response->setHeader('Content-Type', 'application/json; charset=utf-8');
        return json_encode($this->resolve($request), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Create a new anonymous resource collection.
     *
     * Accepts arrays, Ace\Collection, Paginator, or any iterable.
     */
    public static function collection(mixed $resources): array
    {
        $request = Application::$app->request;

        if ($resources instanceof Paginator) {
            $items = $resources->items();
        } elseif ($resources instanceof Collection) {
            $items = $resources->all();
        } elseif (is_iterable($resources)) {
            $items = is_array($resources) ? $resources : iterator_to_array($resources);
        } else {
            $items = [$resources];
        }

        return array_map(function ($resource) use ($request) {
            return (new static($resource))->toArray($request);
        }, array_values($items));
    }

    /**
     * Return a collection wrapped in a data envelope as a JSON response.
     * Paginator inputs also include meta and links.
     */
    public static function collectionResponse(mixed $resources): string
    {
        $response = Application::$app->response;
        $response->setHeader('Content-Type', 'application/json; charset=utf-8');

        $payload = [
            'data' => static::collection($resources)
        ];

        if ($resources instanceof Paginator) {
            $payload['meta'] = static::paginationMeta($resources);
            $payload['links'] = static::paginationLinks($resources);
        }

        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
