<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class DateCalculationTest extends TestCase
{
    public function testCalendarIntervalHandlesLeapYear(): void
    {
        $start=new DateTimeImmutable('2024-02-29');
        $end=new DateTimeImmutable('2025-03-01');
        $interval=$start->diff($end);
        self::assertSame(366,$interval->days);
        self::assertSame(1,$interval->y);
        self::assertSame(0,$interval->m);
        self::assertSame(0,$interval->d);
    }

    public function testMonthBoundaryUsesCalendarArithmetic(): void
    {
        $interval=(new DateTimeImmutable('2026-01-15'))->diff(new DateTimeImmutable('2026-03-02'));
        self::assertSame(0,$interval->y);
        self::assertSame(1,$interval->m);
        self::assertSame(15,$interval->d);
    }
}
