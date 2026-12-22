<?php

namespace Ace;

/**
 * Metadata for the current iteration of a template loop (`$loop` variable).
 */
class ViewLoop
{
    public readonly int $index;
    public readonly int $iteration;
    public readonly ?int $count;
    public readonly ?int $remaining;
    public readonly bool $first;
    public readonly ?bool $last;
    public readonly bool $even;
    public readonly bool $odd;
    public readonly int $depth;
    public readonly ?ViewLoop $parent;

    public function __construct(int $index, ?int $count = null, int $depth = 1, ?ViewLoop $parent = null)
    {
        $this->index = $index;
        $this->iteration = $index + 1;
        $this->count = $count;
        $this->remaining = $count !== null ? max(0, $count - $index - 1) : null;
        $this->first = $index === 0;
        $this->last = $count !== null ? $index === $count - 1 : null;
        $this->even = ($this->iteration % 2) === 0;
        $this->odd = !$this->even;
        $this->depth = $depth;
        $this->parent = $parent;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'index' => $this->index,
            'iteration' => $this->iteration,
            'count' => $this->count,
            'remaining' => $this->remaining,
            'first' => $this->first,
            'last' => $this->last,
            'even' => $this->even,
            'odd' => $this->odd,
            'depth' => $this->depth,
            'parent' => $this->parent,
        ];
    }
}
