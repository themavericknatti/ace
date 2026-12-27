<?php

namespace Ace;

/**
 * Number — Numeric formatting, abbreviation, clamping, and file size helpers.
 */
class Number
{
    public static function format(int|float $value, int $decimals = 0, string $decimalSeparator = '.', string $thousandsSeparator = ','): string
    {
        return number_format((float) $value, $decimals, $decimalSeparator, $thousandsSeparator);
    }

    public static function abbreviate(int|float $value, int $precision = 1): string
    {
        $abs = abs($value);
        $sign = $value < 0 ? '-' : '';
        $units = [
            1_000_000_000_000 => 'T',
            1_000_000_000 => 'B',
            1_000_000 => 'M',
            1_000 => 'K',
        ];
        foreach ($units as $divisor => $suffix) {
            if ($abs >= $divisor) {
                $formatted = number_format($abs / $divisor, $precision);
                $formatted = rtrim(rtrim($formatted, '0'), '.');
                return $sign . $formatted . $suffix;
            }
        }
        return (string) $value;
    }

    public static function fileSize(int|float $bytes, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $size = max(0.0, (float) $bytes);
        $power = $size > 0 ? (int) floor(log($size, 1024)) : 0;
        $power = min($power, count($units) - 1);
        $value = $size / (1024 ** $power);
        return ($power === 0 ? (string) (int) $value : number_format($value, $precision)) . ' ' . $units[$power];
    }

    public static function percent(int|float $value, int $precision = 0): string
    {
        return number_format((float) $value, $precision) . '%';
    }

    public static function ratioPercent(int|float $part, int|float $total, int $precision = 1): float
    {
        if ((float) $total === 0.0) {
            return 0.0;
        }
        return round(($part / $total) * 100, $precision);
    }

    public static function clamp(int|float $value, int|float $min, int|float $max): int|float
    {
        return max($min, min($max, $value));
    }

    public static function ordinal(int $value): string
    {
        $abs = abs($value) % 100;
        if ($abs >= 11 && $abs <= 13) {
            return $value . 'th';
        }
        return $value . match (abs($value) % 10) {
            1 => 'st',
            2 => 'nd',
            3 => 'rd',
            default => 'th',
        };
    }
}
