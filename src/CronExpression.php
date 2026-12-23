<?php

namespace Ace;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Minimal dependency-free 5-field cron expression evaluator.
 *
 * Fields: minute hour day-of-month month day-of-week
 * Supports: *, ?, lists (a,b), ranges (a-b), steps (x/n, a-b/n) and dow 0-7.
 */
class CronExpression
{
    /**
     * Validate an expression, throwing on malformed input.
     */
    public static function validate(string $expression): void
    {
        self::parse($expression);
    }

    public static function matches(string $expression, int $timestamp, ?string $timezone = null): bool
    {
        $fields = self::parse($expression);
        $dt = (new DateTimeImmutable('@' . $timestamp));
        if ($timezone !== null && $timezone !== '') {
            $dt = $dt->setTimezone(new DateTimeZone($timezone));
        }
        return self::matchesDateTime($fields, $dt);
    }

    /**
     * Compute the next run timestamp after (but not including) the given time.
     */
    public static function nextRunTime(string $expression, int $fromTimestamp, ?string $timezone = null): ?int
    {
        $fields = self::parse($expression);
        $tz = ($timezone !== null && $timezone !== '')
            ? new DateTimeZone($timezone)
            : new DateTimeZone(date_default_timezone_get());

        $dt = (new DateTimeImmutable('@' . $fromTimestamp))->setTimezone($tz);
        $dt = $dt->setTime((int) $dt->format('G'), (int) $dt->format('i'), 0)->modify('+1 minute');

        $deadline = $fromTimestamp + 366 * 86400;
        while ($dt->getTimestamp() <= $deadline) {
            if (!self::fieldMatches($fields['month'], (int) $dt->format('n'), 1, 12)) {
                $dt = $dt->modify('first day of next month')->setTime(0, 0);
                continue;
            }
            if (!self::dayMatches($fields, $dt)) {
                $dt = $dt->modify('+1 day')->setTime(0, 0);
                continue;
            }
            if (!self::fieldMatches($fields['hour'], (int) $dt->format('G'), 0, 23)) {
                $dt = $dt->setTime((int) $dt->format('G'), 0, 0)->modify('+1 hour');
                continue;
            }
            if (!self::fieldMatches($fields['minute'], (int) $dt->format('i'), 0, 59)) {
                $dt = $dt->modify('+1 minute');
                continue;
            }
            return $dt->getTimestamp();
        }

        return null;
    }

    /**
     * @return array{minute: string, hour: string, dom: string, month: string, dow: string}
     */
    protected static function parse(string $expression): array
    {
        $parts = preg_split('/\s+/', trim($expression)) ?: [];
        if (count($parts) !== 5) {
            throw new InvalidArgumentException("Invalid cron expression: '{$expression}' (expected 5 fields).");
        }

        $fields = [
            'minute' => $parts[0],
            'hour' => $parts[1],
            'dom' => $parts[2],
            'month' => $parts[3],
            'dow' => $parts[4],
        ];

        $bounds = [
            'minute' => [0, 59],
            'hour' => [0, 23],
            'dom' => [1, 31],
            'month' => [1, 12],
            'dow' => [0, 7],
        ];

        foreach ($fields as $name => $field) {
            [$min, $max] = $bounds[$name];
            self::validateField($field, $min, $max, $expression);
        }

        return $fields;
    }

    protected static function validateField(string $field, int $min, int $max, string $expression): void
    {
        foreach (explode(',', $field) as $segment) {
            $segment = trim($segment);
            if ($segment === '' || $segment === '*' || $segment === '?') {
                continue;
            }

            $range = $segment;
            if (str_contains($segment, '/')) {
                [$range, $stepPart] = explode('/', $segment, 2);
                if (!ctype_digit($stepPart) || (int) $stepPart < 1) {
                    throw new InvalidArgumentException("Invalid cron step in '{$expression}'.");
                }
            }

            if ($range === '*') {
                continue;
            }

            if (str_contains($range, '-')) {
                [$from, $to] = explode('-', $range, 2);
                if (!ctype_digit($from) || !ctype_digit($to)) {
                    throw new InvalidArgumentException("Invalid cron range in '{$expression}'.");
                }
                $from = (int) $from;
                $to = (int) $to;
                if ($from > $to) {
                    throw new InvalidArgumentException("Invalid cron range in '{$expression}'.");
                }
                if ($from < $min || $to > $max) {
                    throw new InvalidArgumentException("Cron value out of range in '{$expression}'.");
                }
            } else {
                if (!ctype_digit($range)) {
                    throw new InvalidArgumentException("Invalid cron value '{$range}' in '{$expression}'.");
                }
                $value = (int) $range;
                if ($value < $min || $value > $max) {
                    throw new InvalidArgumentException("Cron value out of range in '{$expression}'.");
                }
            }
        }
    }

    /**
     * @param array{minute: string, hour: string, dom: string, month: string, dow: string} $fields
     */
    protected static function matchesDateTime(array $fields, DateTimeImmutable $dt): bool
    {
        return self::fieldMatches($fields['minute'], (int) $dt->format('i'), 0, 59)
            && self::fieldMatches($fields['hour'], (int) $dt->format('G'), 0, 23)
            && self::dayMatches($fields, $dt)
            && self::fieldMatches($fields['month'], (int) $dt->format('n'), 1, 12);
    }

    /**
     * @param array{minute: string, hour: string, dom: string, month: string, dow: string} $fields
     */
    protected static function dayMatches(array $fields, DateTimeImmutable $dt): bool
    {
        $dom = trim($fields['dom']);
        $dow = trim($fields['dow']);
        $domRestricted = $dom !== '*' && $dom !== '?';
        $dowRestricted = $dow !== '*' && $dow !== '?';

        $domMatch = self::fieldMatches($dom, (int) $dt->format('j'), 1, 31);
        $dowMatch = self::fieldMatches($dow, (int) $dt->format('w'), 0, 6, true);

        if ($domRestricted && $dowRestricted) {
            return $domMatch || $dowMatch;
        }
        if ($domRestricted) {
            return $domMatch;
        }
        if ($dowRestricted) {
            return $dowMatch;
        }
        return true;
    }

    protected static function fieldMatches(string $field, int $value, int $min, int $max, bool $isDayOfWeek = false): bool
    {
        $field = trim($field);
        if ($field === '*' || $field === '?') {
            return true;
        }

        foreach (explode(',', $field) as $segment) {
            $segment = trim($segment);
            if ($segment === '') {
                continue;
            }

            $step = 1;
            if (str_contains($segment, '/')) {
                [$segment, $stepPart] = explode('/', $segment, 2);
                $step = max(1, (int) $stepPart);
            }

            if ($segment === '*') {
                $from = $min;
                $to = $max;
            } elseif (str_contains($segment, '-')) {
                [$from, $to] = explode('-', $segment, 2);
                $from = (int) $from;
                $to = (int) $to;
            } else {
                $from = $to = (int) $segment;
            }

            if ($value < $from || $value > $to) {
                // Sunday may be written as 7 in day-of-week fields.
                if ($isDayOfWeek && $value === 0 && $to === 7 && $from <= 7) {
                    $from = $to = 7;
                } else {
                    continue;
                }
            }

            if (($value - $from) % $step === 0) {
                return true;
            }
        }

        return false;
    }
}
