<?php

namespace Ace;

/**
 * Arr — Dot-notation and functional array helpers.
 */
class Arr
{
    public static function get(array $array, string|int|null $key, mixed $default = null): mixed
    {
        if ($key === null || $key === '') {
            return $array;
        }
        if (array_key_exists($key, $array)) {
            return $array[$key];
        }
        foreach (explode('.', (string) $key) as $segment) {
            if (!is_array($array) || !array_key_exists($segment, $array)) {
                return $default;
            }
            $array = $array[$segment];
        }
        return $array;
    }

    public static function set(array &$array, string $key, mixed $value): array
    {
        $segments = explode('.', $key);
        $current = &$array;
        foreach ($segments as $i => $segment) {
            if ($i === count($segments) - 1) {
                $current[$segment] = $value;
                break;
            }
            if (!isset($current[$segment]) || !is_array($current[$segment])) {
                $current[$segment] = [];
            }
            $current = &$current[$segment];
        }
        return $array;
    }

    public static function has(array $array, string $key): bool
    {
        $marker = new \stdClass();
        return self::get($array, $key, $marker) !== $marker;
    }

    public static function forget(array &$array, string $key): void
    {
        $segments = explode('.', $key);
        $current = &$array;
        while (count($segments) > 1) {
            $segment = array_shift($segments);
            if (!isset($current[$segment]) || !is_array($current[$segment])) {
                return;
            }
            $current = &$current[$segment];
        }
        unset($current[array_shift($segments)]);
    }

    public static function only(array $array, array $keys): array
    {
        return array_intersect_key($array, array_flip($keys));
    }

    public static function except(array $array, array $keys): array
    {
        return array_diff_key($array, array_flip($keys));
    }

    public static function flatten(array $array, int $depth = PHP_INT_MAX): array
    {
        $result = [];
        foreach ($array as $item) {
            if (!is_array($item)) {
                $result[] = $item;
            } elseif ($depth === 1) {
                array_push($result, ...array_values($item));
            } else {
                array_push($result, ...self::flatten($item, $depth - 1));
            }
        }
        return $result;
    }

    public static function groupBy(array $array, string|callable $key): array
    {
        $grouped = [];
        foreach ($array as $item) {
            $groupKey = is_callable($key)
                ? $key($item)
                : (is_array($item) ? ($item[$key] ?? null) : ($item->{$key} ?? null));
            $grouped[(string) $groupKey][] = $item;
        }
        return $grouped;
    }

    public static function pluck(array $array, string $valueKey, ?string $indexKey = null): array
    {
        $result = [];
        foreach ($array as $item) {
            $val = is_array($item) ? ($item[$valueKey] ?? null) : ($item->{$valueKey} ?? null);
            if ($indexKey === null) {
                $result[] = $val;
            } else {
                $idx = is_array($item) ? ($item[$indexKey] ?? null) : ($item->{$indexKey} ?? null);
                $result[(string) $idx] = $val;
            }
        }
        return $result;
    }

    public static function first(array $array, ?callable $callback = null, mixed $default = null): mixed
    {
        if ($callback === null) {
            if (empty($array)) {
                return $default;
            }
            return $array[array_key_first($array)];
        }
        foreach ($array as $k => $v) {
            if ($callback($v, $k)) {
                return $v;
            }
        }
        return $default;
    }

    public static function last(array $array, ?callable $callback = null, mixed $default = null): mixed
    {
        if ($callback === null) {
            if (empty($array)) {
                return $default;
            }
            return $array[array_key_last($array)];
        }
        return self::first(array_reverse($array, true), $callback, $default);
    }

    public static function wrap(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        return is_array($value) ? $value : [$value];
    }

    public static function isAssoc(array $array): bool
    {
        return !array_is_list($array);
    }
}
