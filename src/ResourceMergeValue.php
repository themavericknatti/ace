<?php

namespace Ace;

/**
 * Internal marker used by JsonResource to merge conditional top-level values.
 */
final class ResourceMergeValue
{
    public function __construct(public readonly array $data)
    {
    }
}