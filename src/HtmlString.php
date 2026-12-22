<?php

namespace Ace;

/**
 * Marks a string as trusted HTML so {{ $value }} outputs it without escaping.
 *
 * Use {!! $value !!} for raw output when you don't need an object wrapper.
 */
class HtmlString implements \Stringable, \JsonSerializable
{
    public function __construct(private string $html)
    {
    }

    public function __toString(): string
    {
        return $this->html;
    }

    public function toHtml(): string
    {
        return $this->html;
    }

    public function isEmpty(): bool
    {
        return trim($this->html) === '';
    }

    public function jsonSerialize(): string
    {
        return $this->html;
    }
}
