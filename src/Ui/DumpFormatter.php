<?php

namespace Ace\Ui;

use Closure;
use Countable;
use DateTimeInterface;
use UnitEnum;

/**
 * DumpFormatter — Converts PHP values into safe, structured HTML trees
 * (and ANSI text for CLI) for dd() and dump().
 */
class DumpFormatter
{
    public const MAX_DEPTH = 10;
    public const MAX_CHILDREN = 250;
    public const MAX_STRING_PREVIEW = 900;

    public static function typeLabel(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => 'float',
            is_string($value) => 'string',
            is_array($value) => 'array',
            $value instanceof Closure => 'closure',
            $value instanceof UnitEnum => 'enum',
            is_object($value) => 'object',
            is_resource($value) => 'resource',
            default => 'mixed',
        };
    }

    public static function typeClass(mixed $value): string
    {
        $map = [
            'null' => 'null',
            'boolean' => 'bool',
            'integer' => 'int',
            'float' => 'float',
            'string' => 'string',
            'array' => 'array',
            'closure' => 'object',
            'enum' => 'string',
            'object' => 'object',
            'resource' => 'resource',
            'mixed' => 'null',
        ];
        return $map[self::typeLabel($value)] ?? 'null';
    }

    public static function sizeInfo(mixed $value): string
    {
        if (is_string($value)) {
            $len = self::charLength($value);
            return number_format($len) . ' ' . ($len === 1 ? 'char' : 'chars');
        }
        if (is_array($value)) {
            $count = count($value);
            return number_format($count) . ' ' . ($count === 1 ? 'item' : 'items');
        }
        if ($value instanceof Countable) {
            try {
                $count = count($value);
                return number_format($count) . ' ' . ($count === 1 ? 'item' : 'items');
            } catch (\Throwable) {
                // fall through to property count
            }
        }
        if (is_object($value) && !$value instanceof DateTimeInterface && !$value instanceof UnitEnum && !$value instanceof Closure) {
            $props = count((array) $value);
            return number_format($props) . ' ' . ($props === 1 ? 'property' : 'properties');
        }
        return '';
    }

    /**
     * Render a value as a structured HTML dump tree.
     */
    public static function render(mixed $value, int $depth = 0, array $ancestors = []): string
    {
        if ($depth > self::MAX_DEPTH) {
            return '<span class="dd-note">… max depth (' . self::MAX_DEPTH . ') reached</span>';
        }

        if ($value === null) {
            return '<span class="dd-val dd-val-null">null</span>';
        }

        if (is_bool($value)) {
            return '<span class="dd-val dd-val-bool">' . ($value ? 'true' : 'false') . '</span>';
        }

        if (is_int($value)) {
            return '<span class="dd-val dd-val-number">' . $value . '</span>';
        }

        if (is_float($value)) {
            if (is_nan($value)) {
                return '<span class="dd-val dd-val-number">NAN</span>';
            }
            if (is_infinite($value)) {
                return '<span class="dd-val dd-val-number">' . ($value > 0 ? 'INF' : '-INF') . '</span>';
            }
            $text = (string) $value;
            if (!str_contains($text, '.') && !str_contains($text, 'E') && !str_contains($text, 'e')) {
                $text .= '.0';
            }
            return '<span class="dd-val dd-val-number">' . $text . '</span>';
        }

        if (is_string($value)) {
            return self::renderString($value);
        }

        if (is_array($value)) {
            return self::renderCollection($value, 'array', null, $depth, $ancestors);
        }

        if ($value instanceof Closure) {
            return '<span class="dd-val dd-val-object">Closure</span>';
        }

        if ($value instanceof UnitEnum) {
            return '<span class="dd-val dd-val-string">' . self::escape(get_class($value) . '::' . $value->name) . '</span>';
        }

        if ($value instanceof DateTimeInterface) {
            return '<span class="dd-val dd-val-object">' . self::escape(get_class($value)) . '</span>'
                . ' <span class="dd-val dd-val-string">"' . self::escape($value->format('Y-m-d H:i:s T')) . '"</span>';
        }

        if (is_object($value)) {
            return self::renderObject($value, $depth, $ancestors);
        }

        if (is_resource($value)) {
            return '<span class="dd-val dd-val-resource">resource(' . self::escape(get_resource_type($value)) . ')</span>'
                . ' <span class="dd-meta">#' . (int) $value . '</span>';
        }

        return '<span class="dd-val dd-val-null">' . self::escape(gettype($value)) . '</span>';
    }

    protected static function renderString(string $value): string
    {
        $length = self::charLength($value);
        $preview = self::substr($value, 0, self::MAX_STRING_PREVIEW);
        $rest = self::substr($value, self::MAX_STRING_PREVIEW);

        $html = '<span class="dd-val dd-val-string">"'
            . self::escape($preview)
            . ($rest !== '' ? '<span class="dd-str-rest is-hidden">' . self::escape($rest) . '</span>' : '')
            . '"</span>';

        if ($rest !== '') {
            $html .= ' <button type="button" class="dd-str-toggle" data-ace-str-toggle>Show all ('
                . number_format($length) . ' chars)</button>';
        }

        $html .= ' <span class="dd-meta">' . number_format($length) . ' ' . ($length === 1 ? 'char' : 'chars') . '</span>';

        return $html;
    }

    protected static function renderCollection(array $items, string $label, ?string $className, int $depth, array $ancestors): string
    {
        $total = count($items);

        if ($total === 0) {
            return '<span class="dd-type-chip dd-type-array">array</span> '
                . '<span class="dd-empty">[] empty</span>';
        }

        $head = '<span class="dd-type-chip dd-type-array">array</span>'
            . '<span class="dd-node-meta">' . number_format($total) . ' ' . ($total === 1 ? 'item' : 'items') . '</span>';

        $rows = '';
        $shown = 0;
        foreach ($items as $key => $item) {
            if ($shown >= self::MAX_CHILDREN) {
                $remaining = $total - $shown;
                $rows .= '<div class="dd-row dd-row-more">… +' . number_format($remaining) . ' more '
                    . ($remaining === 1 ? 'item' : 'items') . ' (limit ' . self::MAX_CHILDREN . ')</div>';
                break;
            }
            $keyHtml = is_int($key)
                ? '<span class="dd-key dd-key-int">' . $key . '</span>'
                : '<span class="dd-key dd-key-string">"' . self::escape($key) . '"</span>';
            $rows .= '<div class="dd-row">' . $keyHtml
                . '<span class="dd-colon">:</span>'
                . '<span class="dd-value">' . self::render($item, $depth + 1, $ancestors) . '</span>'
                . '</div>';
            $shown++;
        }

        return self::node($head, $rows, $depth);
    }

    protected static function renderObject(object $object, int $depth, array $ancestors): string
    {
        $className = get_class($object);
        $id = spl_object_id($object);

        $props = (array) $object;

        if (isset($ancestors[$id])) {
            return '<span class="dd-type-chip dd-type-object">object</span> '
                . '<span class="dd-val dd-val-object">' . self::escape($className) . '</span> '
                . '<span class="dd-note">(recursion detected)</span>';
        }

        if (empty($props)) {
            return '<span class="dd-type-chip dd-type-object">object</span> '
                . '<span class="dd-val dd-val-object">' . self::escape($className) . '</span> '
                . '<span class="dd-empty">{ } empty</span>';
        }

        $ancestors[$id] = true;
        $total = count($props);

        $head = '<span class="dd-type-chip dd-type-object">object</span>'
            . '<span class="dd-val dd-val-object">' . self::escape($className) . '</span>'
            . '<span class="dd-node-meta">' . number_format($total) . ' ' . ($total === 1 ? 'property' : 'properties') . '</span>';

        $rows = '';
        $shown = 0;
        foreach ($props as $key => $value) {
            if ($shown >= self::MAX_CHILDREN) {
                $remaining = $total - $shown;
                $rows .= '<div class="dd-row dd-row-more">… +' . number_format($remaining) . ' more '
                    . ($remaining === 1 ? 'property' : 'properties') . ' (limit ' . self::MAX_CHILDREN . ')</div>';
                break;
            }

            $visibility = '';
            $name = (string) $key;
            if (str_starts_with($name, "\0*\0")) {
                $name = substr($name, 3);
                $visibility = '<span class="dd-vis dd-vis-protected">protected</span>';
            } elseif (str_starts_with($name, "\0")) {
                $parts = explode("\0", $name);
                $name = end($parts) ?: $name;
                $visibility = '<span class="dd-vis dd-vis-private">private</span>';
            } elseif (str_contains($name, "\0")) {
                $parts = explode("\0", $name);
                $name = end($parts) ?: $name;
            }

            $rows .= '<div class="dd-row">' . $visibility
                . '<span class="dd-key dd-key-string">' . self::escape($name) . '</span>'
                . '<span class="dd-colon">:</span>'
                . '<span class="dd-value">' . self::render($value, $depth + 1, $ancestors) . '</span>'
                . '</div>';
            $shown++;
        }

        return self::node($head, $rows, $depth);
    }

    protected static function node(string $headHtml, string $rowsHtml, int $depth): string
    {
        return '<div class="dd-node dd-expandable" data-depth="' . $depth . '">'
            . '<div class="dd-node-head">'
            . '<button type="button" class="dd-toggle" aria-expanded="true" aria-label="Toggle section">'
            . '<span class="dd-caret" aria-hidden="true">▾</span>'
            . '</button>'
            . $headHtml
            . '</div>'
            . '<div class="dd-children">' . $rowsHtml . '</div>'
            . '</div>';
    }

    /**
     * Render a value for the terminal with ANSI colors.
     */
    public static function renderCli(mixed $value, int $depth = 0, array $ancestors = []): string
    {
        $indent = str_repeat('  ', $depth);

        if ($depth > self::MAX_DEPTH) {
            return "\033[90m… max depth reached\033[0m";
        }
        if ($value === null) {
            return "\033[90mnull\033[0m";
        }
        if (is_bool($value)) {
            return "\033[33m" . ($value ? 'true' : 'false') . "\033[0m";
        }
        if (is_int($value) || is_float($value)) {
            return "\033[36m" . (is_float($value) && is_nan($value) ? 'NAN' : (string) $value) . "\033[0m";
        }
        if (is_string($value)) {
            $len = self::charLength($value);
            $display = self::substr($value, 0, 500);
            $truncated = $len > 500 ? '… (+' . number_format($len - 500) . ' chars)' : '';
            return "\033[32m\"" . $display . $truncated . "\"\033[0m \033[90m(" . number_format($len) . " chars)\033[0m";
        }
        if ($value instanceof Closure) {
            return "\033[35mClosure\033[0m";
        }
        if ($value instanceof UnitEnum) {
            return "\033[32m" . get_class($value) . '::' . $value->name . "\033[0m";
        }
        if ($value instanceof DateTimeInterface) {
            return "\033[35m" . get_class($value) . "\033[0m(\033[32m" . $value->format('Y-m-d H:i:s T') . "\033[0m)";
        }

        if (is_array($value) || is_object($value)) {
            if (is_object($value)) {
                $id = spl_object_id($value);
                if (isset($ancestors[$id])) {
                    return "\033[35m" . get_class($value) . "\033[0m \033[31m(recursion)\033[0m";
                }
                $ancestors[$id] = true;
                $label = "\033[35m" . get_class($value) . "\033[0m";
                $items = (array) $value;
            } else {
                $label = "\033[35marray\033[0m";
                $items = $value;
            }

            $total = count($items);
            if ($total === 0) {
                return $label . " \033[90m{ }\033[0m";
            }

            $out = $label . '(' . $total . ") {\n";
            $shown = 0;
            foreach ($items as $key => $item) {
                if ($shown >= self::MAX_CHILDREN) {
                    $out .= $indent . "  \033[90m… +" . ($total - $shown) . " more\033[0m\n";
                    break;
                }
                $keyName = (string) $key;
                $vis = '';
                if (str_starts_with($keyName, "\0*\0")) {
                    $keyName = substr($keyName, 3);
                    $vis = "\033[90m#protected \033[0m";
                } elseif (str_starts_with($keyName, "\0")) {
                    $parts = explode("\0", $keyName);
                    $keyName = end($parts) ?: $keyName;
                    $vis = "\033[90m-private \033[0m";
                } elseif (str_contains($keyName, "\0")) {
                    $parts = explode("\0", $keyName);
                    $keyName = end($parts) ?: $keyName;
                }
                $keyColor = is_int($key) ? "\033[91m" : "\033[97m";
                $out .= $indent . '  ' . $vis . $keyColor . $keyName . "\033[0m => "
                    . self::renderCli($item, $depth + 1, $ancestors) . "\n";
                $shown++;
            }
            $out .= $indent . '}';
            return $out;
        }

        if (is_resource($value)) {
            return "\033[33mresource(" . get_resource_type($value) . ")\033[0m";
        }

        return gettype($value);
    }

    public static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    protected static function charLength(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    }

    protected static function substr(string $value, int $offset, ?int $length = null): string
    {
        if (function_exists('mb_substr')) {
            return $length === null
                ? mb_substr($value, $offset, null, 'UTF-8')
                : mb_substr($value, $offset, $length, 'UTF-8');
        }
        return $length === null ? substr($value, $offset) : substr($value, $offset, $length);
    }
}
