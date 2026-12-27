<?php

namespace Ace;

/**
 * Unit — Common weight, length, temperature, and duration conversions.
 */
class Unit
{
    private const WEIGHT_TO_KG = [
        'mg' => 0.000001,
        'g' => 0.001,
        'kg' => 1.0,
        't' => 1000.0,
        'oz' => 0.028349523125,
        'lb' => 0.45359237,
    ];

    private const LENGTH_TO_M = [
        'mm' => 0.001,
        'cm' => 0.01,
        'm' => 1.0,
        'km' => 1000.0,
        'in' => 0.0254,
        'ft' => 0.3048,
        'yd' => 0.9144,
        'mi' => 1609.344,
    ];

    public static function weight(float $value, string $from, string $to): float
    {
        $f = strtolower($from);
        $t = strtolower($to);
        if (!isset(self::WEIGHT_TO_KG[$f], self::WEIGHT_TO_KG[$t])) {
            throw new \InvalidArgumentException("Unsupported weight unit conversion: {$from} -> {$to}.");
        }
        return ($value * self::WEIGHT_TO_KG[$f]) / self::WEIGHT_TO_KG[$t];
    }

    public static function length(float $value, string $from, string $to): float
    {
        $f = strtolower($from);
        $t = strtolower($to);
        if (!isset(self::LENGTH_TO_M[$f], self::LENGTH_TO_M[$t])) {
            throw new \InvalidArgumentException("Unsupported length unit conversion: {$from} -> {$to}.");
        }
        return ($value * self::LENGTH_TO_M[$f]) / self::LENGTH_TO_M[$t];
    }

    public static function temperature(float $value, string $from, string $to): float
    {
        $f = strtoupper($from);
        $t = strtoupper($to);
        if ($f === $t) {
            return $value;
        }

        // Convert to Celsius first
        $c = match ($f) {
            'C' => $value,
            'F' => ($value - 32.0) * 5.0 / 9.0,
            'K' => $value - 273.15,
            default => throw new \InvalidArgumentException("Unsupported temperature unit: {$from}."),
        };

        return match ($t) {
            'C' => $c,
            'F' => ($c * 9.0 / 5.0) + 32.0,
            'K' => $c + 273.15,
            default => throw new \InvalidArgumentException("Unsupported temperature unit: {$to}."),
        };
    }

    /**
     * Format seconds into a compact human duration (e.g. "1h 5m 12s").
     */
    public static function duration(int $seconds): string
    {
        $s = max(0, $seconds);
        if ($s === 0) {
            return '0s';
        }
        $parts = [];
        $days = intdiv($s, 86400);
        $s %= 86400;
        $hours = intdiv($s, 3600);
        $s %= 3600;
        $mins = intdiv($s, 60);
        $secs = $s % 60;

        if ($days > 0) {
            $parts[] = "{$days}d";
        }
        if ($hours > 0) {
            $parts[] = "{$hours}h";
        }
        if ($mins > 0) {
            $parts[] = "{$mins}m";
        }
        if ($secs > 0) {
            $parts[] = "{$secs}s";
        }
        return implode(' ', $parts);
    }
}
