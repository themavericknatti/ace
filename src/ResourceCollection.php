<?php

namespace Ace;

/**
 * A fluent, JSON-serializable collection of individual JsonResource instances.
 */
class ResourceCollection extends JsonResource implements \Countable, \IteratorAggregate
{
    private ?array $cachedItems = null;

    /**
     * @param class-string<JsonResource> $resourceClass
     */
    public function __construct(
        protected mixed $resources,
        protected string $resourceClass = JsonResource::class
    ) {
        parent::__construct($resources);
        if (!is_a($resourceClass, JsonResource::class, true)) {
            throw new \InvalidArgumentException('Resource collection items must use a JsonResource class.');
        }
    }

    /**
     * Return transformed collection items without a response envelope.
     */
    public function toArray(?Request $request = null): array
    {
        $request = JsonResource::requestContext($request);
        $resourceClass = $this->resourceClass;

        return array_map(
            static fn(mixed $resource): array => (new $resourceClass($resource))->resolveData($request),
            array_values($this->items())
        );
    }

    /**
     * Resolve the collection, pagination details, and additional top-level data.
     */
    public function resolve(?Request $request = null): array
    {
        $payload = ['data' => $this->toArray($request)];

        if ($this->resources instanceof Paginator) {
            $payload['meta'] = JsonResource::paginationMeta($this->resources);
            $payload['links'] = JsonResource::paginationLinks($this->resources);
        }

        return array_replace($payload, $this->additional);
    }

    public function count(): int
    {
        return count($this->items());
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->toArray());
    }

    private function items(): array
    {
        if ($this->cachedItems !== null) {
            return $this->cachedItems;
        }

        if ($this->resources instanceof Paginator) {
            $items = $this->resources->items();
        } elseif ($this->resources instanceof Collection) {
            $items = $this->resources->all();
        } elseif (is_array($this->resources)) {
            $items = $this->resources;
        } elseif ($this->resources instanceof \Traversable) {
            $items = iterator_to_array($this->resources);
        } else {
            $items = $this->resources === null ? [] : [$this->resources];
        }

        return $this->cachedItems = $items;
    }
}