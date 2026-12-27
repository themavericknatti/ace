<?php

namespace Ace;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * DateTimeHelper — Zero-dependency, immutable date & time helper for Ace apps.
 *
 * Usage:
 *   DateTimeHelper::now();                      // Current immutable timestamp
 *   DateTimeHelper::parse('2026-12-27 14:30');  // Parse string/int/DateTimeInterface
 *   DateTimeHelper::humanDiff($createdAt);      // "2 hours ago" / "in 5 minutes"
 *   DateTimeHelper::format($date, 'M j, Y');    // "Dec 27, 2026"
 *   DateTimeHelper::addDays($date, 7);          // +7 days (immutable)
 *   DateTimeHelper::isExpired($expiresAt);      // true if in the past
 */
class DateTimeHelper
{
    public const FORMAT_DATE = 'Y-m-d';
    public const FORMAT_TIME = 'H:i:s';
    public const FORMAT_DATETIME = 'Y-m-d H:i:s';
    public const FORMAT_ISO = DateTimeInterface::ATOM;
    public const FORMAT_HUMAN_DATE = 'M j, Y';
    public const FORMAT_HUMAN_DATETIME = 'M j, Y g:i A';

    /**
     * Get the current date/time as a DateTimeImmutable instance.
     */
    public static function now(?string $timezone = null): DateTimeImmutable
    {
        $tz = self::resolveTimezone($timezone);
        return new DateTimeImmutable('now', $tz);
    }

    /**
     * Today's date string (Y-m-d).
     */
    public static function today(?string $timezone = null): string
    {
        return self::now($timezone)->format(self::FORMAT_DATE);
    }

    /**
     * Current SQL datetime string (Y-m-d H:i:s).
     */
    public static function toSql(DateTimeInterface|string|int|null $value = null, ?string $timezone = null): string
    {
        return self::parse($value ?? 'now', $timezone)->format(self::FORMAT_DATETIME);
    }

    /**
     * Parse a date/time input (string, Unix timestamp, or DateTimeInterface) into DateTimeImmutable.
     */
    public static function parse(DateTimeInterface|string|int $value, ?string $timezone = null): DateTimeImmutable
    {
        $tz = self::resolveTimezone($timezone);

        if ($value instanceof DateTimeImmutable) {
            return $timezone !== null ? $value->setTimezone($tz) : $value;
        }
        if ($value instanceof DateTimeInterface) {
            $immutable = DateTimeImmutable::createFromInterface($value);
            return $timezone !== null ? $immutable->setTimezone($tz) : $immutable;
        }
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return (new DateTimeImmutable('@' . $value))->setTimezone($tz);
        }

        return new DateTimeImmutable(trim($value), $tz);
    }

    /**
     * Format a date/time value. Returns $default when $value is null or empty.
     */
    public static function format(
        DateTimeInterface|string|int|null $value,
        string $format = self::FORMAT_HUMAN_DATETIME,
        ?string $timezone = null,
        string $default = ''
    ): string {
        if ($value === null || $value === '') {
            return $default;
        }
        return self::parse($value, $timezone)->format($format);
    }

    /**
     * Human-readable relative time difference (e.g. "2 hours ago", "in 3 days", "just now").
     */
    public static function humanDiff(
        DateTimeInterface|string|int $value,
        DateTimeInterface|string|int|null $reference = null,
        ?string $timezone = null
    ): string {
        $target = self::parse($value, $timezone);
        $ref = $reference !== null ? self::parse($reference, $timezone) : self::now($timezone);

        $seconds = $ref->getTimestamp() - $target->getTimestamp();
        $abs = abs($seconds);

        if ($abs < 10) {
            return 'just now';
        }

        $units = [
            31536000 => 'year',
            2592000 => 'month',
            604800 => 'week',
            86400 => 'day',
            3600 => 'hour',
            60 => 'minute',
            1 => 'second',
        ];

        foreach ($units as $divisor => $name) {
            if ($abs >= $divisor) {
                $count = (int) floor($abs / $divisor);
                $label = $count . ' ' . $name . ($count === 1 ? '' : 's');
                return $seconds > 0 ? "{$label} ago" : "in {$label}";
            }
        }

        return 'just now';
    }

    /**
     * Add or subtract time safely without mutating the input.
     */
    public static function add(DateTimeInterface|string|int $value, string $intervalSpec, ?string $timezone = null): DateTimeImmutable
    {
        $dt = self::parse($value, $timezone);
        return $dt->add(new DateInterval($intervalSpec));
    }

    public static function sub(DateTimeInterface|string|int $value, string $intervalSpec, ?string $timezone = null): DateTimeImmutable
    {
        $dt = self::parse($value, $timezone);
        return $dt->sub(new DateInterval($intervalSpec));
    }

    public static function addMinutes(DateTimeInterface|string|int $value, int $minutes, ?string $timezone = null): DateTimeImmutable
    {
        $dt = self::parse($value, $timezone);
        return $minutes >= 0 ? $dt->modify("+{$minutes} minutes") : $dt->modify("{$minutes} minutes");
    }

    public static function addHours(DateTimeInterface|string|int $value, int $hours, ?string $timezone = null): DateTimeImmutable
    {
        $dt = self::parse($value, $timezone);
        return $hours >= 0 ? $dt->modify("+{$hours} hours") : $dt->modify("{$hours} hours");
    }

    public static function addDays(DateTimeInterface|string|int $value, int $days, ?string $timezone = null): DateTimeImmutable
    {
        $dt = self::parse($value, $timezone);
        return $days >= 0 ? $dt->modify("+{$days} days") : $dt->modify("{$days} days");
    }

    public static function startOfDay(DateTimeInterface|string|int $value, ?string $timezone = null): DateTimeImmutable
    {
        return self::parse($value, $timezone)->setTime(0, 0, 0);
    }

    public static function endOfDay(DateTimeInterface|string|int $value, ?string $timezone = null): DateTimeImmutable
    {
        return self::parse($value, $timezone)->setTime(23, 59, 59);
    }

    public static function diffInDays(DateTimeInterface|string|int $from, DateTimeInterface|string|int $to, bool $absolute = true): int
    {
        $a = self::parse($from);
        $b = self::parse($to);
        $days = (int) $a->diff($b)->format('%r%a');
        return $absolute ? abs($days) : $days;
    }

    public static function diffInMinutes(DateTimeInterface|string|int $from, DateTimeInterface|string|int $to, bool $absolute = true): int
    {
        $seconds = self::parse($to)->getTimestamp() - self::parse($from)->getTimestamp();
        $minutes = (int) floor($seconds / 60);
        return $absolute ? abs($minutes) : $minutes;
    }

    public static function isPast(DateTimeInterface|string|int $value, ?string $timezone = null): bool
    {
        return self::parse($value, $timezone)->getTimestamp() < self::now($timezone)->getTimestamp();
    }

    public static function isFuture(DateTimeInterface|string|int $value, ?string $timezone = null): bool
    {
        return self::parse($value, $timezone)->getTimestamp() > self::now($timezone)->getTimestamp();
    }

    public static function isExpired(DateTimeInterface|string|int $value, ?string $timezone = null): bool
    {
        return self::isPast($value, $timezone);
    }

    public static function isToday(DateTimeInterface|string|int $value, ?string $timezone = null): bool
    {
        return self::parse($value, $timezone)->format(self::FORMAT_DATE) === self::today($timezone);
    }

    public static function isBetween(
        DateTimeInterface|string|int $value,
        DateTimeInterface|string|int $start,
        DateTimeInterface|string|int $end,
        bool $inclusive = true
    ): bool {
        $v = self::parse($value)->getTimestamp();
        $s = self::parse($start)->getTimestamp();
        $e = self::parse($end)->getTimestamp();
        return $inclusive ? ($v >= $s && $v <= $e) : ($v > $s && $v < $e);
    }

    /**
     * Calculate age in full years from a birthdate.
     */
    public static function age(DateTimeInterface|string|int $birthdate, ?string $timezone = null): int
    {
        return (int) self::parse($birthdate, $timezone)->diff(self::now($timezone))->y;
    }

    /**
     * Check whether a string matches the given date format strictly.
     */
    public static function isValid(string $value, string $format = self::FORMAT_DATE): bool
    {
        $dt = DateTimeImmutable::createFromFormat($format, $value);
        return $dt !== false && $dt->format($format) === $value;
    }

    private static function resolveTimezone(?string $timezone): DateTimeZone
    {
        if ($timezone !== null && $timezone !== '') {
            return new DateTimeZone($timezone);
        }
        return new DateTimeZone(date_default_timezone_get() ?: 'UTC');
    }
}
