<?php

namespace Tests\Unit;

use Ace\DateTimeHelper;
use PHPUnit\Framework\TestCase;

class DateTimeHelperTest extends TestCase
{
    public function testParseFormatAndSql(): void
    {
        $dt = DateTimeHelper::parse('2026-12-27 14:30:00', 'UTC');
        $this->assertSame('2026-12-27 14:30:00', DateTimeHelper::toSql($dt));
        $this->assertSame('Dec 27, 2026', DateTimeHelper::format($dt, DateTimeHelper::FORMAT_HUMAN_DATE));
        $this->assertSame('fallback', DateTimeHelper::format(null, DateTimeHelper::FORMAT_DATE, null, 'fallback'));
    }

    public function testHumanDiffAndArithmetic(): void
    {
        $ref = '2026-12-27 12:00:00';
        $this->assertSame('just now', DateTimeHelper::humanDiff('2026-12-27 11:59:55', $ref, 'UTC'));
        $this->assertSame('2 hours ago', DateTimeHelper::humanDiff('2026-12-27 10:00:00', $ref, 'UTC'));
        $this->assertSame('in 3 days', DateTimeHelper::humanDiff('2026-12-30 12:00:00', $ref, 'UTC'));

        $plus7 = DateTimeHelper::addDays($ref, 7, 'UTC');
        $this->assertSame('2027-01-03', $plus7->format('Y-m-d'));
        $this->assertSame(7, DateTimeHelper::diffInDays($ref, $plus7));
        $this->assertSame(120, DateTimeHelper::diffInMinutes('2026-12-27 10:00:00', $ref));
    }

    public function testBoundariesChecksAndValidation(): void
    {
        $this->assertSame('2026-12-27 00:00:00', DateTimeHelper::startOfDay('2026-12-27 15:42:10', 'UTC')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-27 23:59:59', DateTimeHelper::endOfDay('2026-12-27 15:42:10', 'UTC')->format('Y-m-d H:i:s'));
        $this->assertTrue(DateTimeHelper::isBetween('2026-12-27', '2026-12-01', '2026-12-31'));
        $this->assertTrue(DateTimeHelper::isValid('2026-12-27', 'Y-m-d'));
        $this->assertFalse(DateTimeHelper::isValid('2026-02-30', 'Y-m-d'));
        $this->assertTrue(DateTimeHelper::isPast('2020-01-01'));
        $this->assertTrue(DateTimeHelper::isFuture('2099-01-01'));
    }
}
