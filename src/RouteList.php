<?php

namespace Ace;

class RouteList
{
    /**
     * Filter normalized route records by method and/or path substring.
     *
     * @param array<int, array<string, mixed>> $routes
     * @return array<int, array<string, mixed>>
     */
    public static function filter(array $routes, ?string $method = null, ?string $path = null): array
    {
        $method = ($method !== null && trim($method) !== '') ? strtoupper(trim($method)) : null;
        $path = ($path !== null && trim($path) !== '') ? trim($path) : null;

        return array_values(array_filter($routes, static function (array $route) use ($method, $path): bool {
            if ($method !== null && !in_array($method, (array) ($route['methods'] ?? []), true)) {
                return false;
            }

            if ($path !== null && stripos((string) ($route['path'] ?? ''), $path) === false) {
                return false;
            }

            return true;
        }));
    }

    /**
     * Render a CLI table for the route list.
     *
     * @param array<int, array<string, mixed>> $routes
     */
    public static function render(array $routes): string
    {
        if (empty($routes)) {
            return "No routes found.\n";
        }

        $hasMiddleware = false;
        $hasPublic = false;
        foreach ($routes as $route) {
            if (!empty($route['middleware'])) {
                $hasMiddleware = true;
            }
            if (!empty($route['public'])) {
                $hasPublic = true;
            }
        }

        $headers = ['Method', 'URI', 'Name', 'Action'];
        if ($hasMiddleware) {
            $headers[] = 'Middleware';
        }
        if ($hasPublic) {
            $headers[] = 'Public';
        }

        $rows = [];
        foreach ($routes as $route) {
            $row = [
                implode('|', (array) ($route['methods'] ?? [])),
                (string) ($route['path'] ?? ''),
                (string) ($route['name'] ?? ''),
                (string) ($route['action'] ?? ''),
            ];
            if ($hasMiddleware) {
                $row[] = implode(', ', (array) ($route['middleware'] ?? []));
            }
            if ($hasPublic) {
                $row[] = !empty($route['public']) ? 'yes' : '';
            }
            $rows[] = $row;
        }

        $columnCount = count($headers);
        $widths = array_fill(0, $columnCount, 0);
        foreach (array_merge([$headers], $rows) as $row) {
            foreach ($row as $i => $value) {
                $widths[$i] = max($widths[$i], strlen((string) $value));
            }
        }

        $formatRow = static function (array $row) use ($widths): string {
            $parts = [];
            $last = count($row) - 1;
            foreach ($row as $i => $value) {
                $value = (string) $value;
                if ($i === $last) {
                    $parts[] = $value;
                    continue;
                }
                $parts[] = str_pad($value, $widths[$i] + 2);
            }
            return rtrim(implode('', $parts));
        };

        return $formatRow($headers) . "\n"
            . str_repeat('-', array_sum($widths) + 2 * ($columnCount - 1)) . "\n"
            . implode("\n", array_map($formatRow, $rows)) . "\n";
    }

    /**
     * @param array<int, array<string, mixed>> $routes
     */
    public static function toJson(array $routes): string
    {
        return json_encode(array_values($routes), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]';
    }
}
