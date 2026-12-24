<?php

declare(strict_types=1);

namespace App\Tests\Domain\Enum\Calendar;

use App\Domain\Enum\Calendar\CalendarView;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * A month grid is six weeks from a Sunday, and the Sunday is the same one
 * whatever day of the week the 1st falls on.
 *
 * PHP's "sunday this week" follows a Monday-start week, so on a Sunday it
 * names the Sunday that has not happened yet. CalendarView::startOfWeek()
 * counts back from `w` instead, and these pin that arithmetic on the days
 * where the two answers disagree.
 */
final class CalendarViewTest extends TestCase
{
    public function testAMonthStartingOnASaturdayReachesBackToTheSundayBefore(): void
    {
        [$from, $to] = CalendarView::Month->range($this->day('2026-08-15'));

        self::assertSame('2026-07-26', $from->format('Y-m-d'));
        self::assertSame('2026-09-06', $to->format('Y-m-d'));
        self::assertSame(0, (int) $from->format('w'));
    }

    public function testAMonthStartingOnASundayStartsThere(): void
    {
        [$from] = CalendarView::Month->range($this->day('2026-02-10'));

        self::assertSame('2026-02-01', $from->format('Y-m-d'));
    }

    public function testAMonthStartingOnAMondayReachesBackToTheSundayBefore(): void
    {
        [$from] = CalendarView::Month->range($this->day('2026-06-15'));

        self::assertSame('2026-05-31', $from->format('Y-m-d'));
    }

    public function testStartOfWeekOnASundayIsThatSunday(): void
    {
        self::assertSame(
            '2026-08-09',
            CalendarView::startOfWeek($this->day('2026-08-09'))->format('Y-m-d'),
        );
    }

    public function testStartOfWeekOnASaturdayIsTheSundayBefore(): void
    {
        self::assertSame(
            '2026-08-09',
            CalendarView::startOfWeek($this->day('2026-08-15'))->format('Y-m-d'),
        );
    }

    private function day(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date . ' 12:00:00', new DateTimeZone('UTC'));
    }
}
