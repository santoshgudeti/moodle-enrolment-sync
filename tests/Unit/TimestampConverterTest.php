<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Domain\TimestampConverter;
use PHPUnit\Framework\TestCase;

final class TimestampConverterTest extends TestCase
{
    public function testConvertsWinterNzstToUtc(): void
    {
        // July is NZST (UTC+12)
        $utc = TimestampConverter::parseAucklandToUtc('2026-07-15T09:00:00');
        self::assertNotNull($utc);
        self::assertSame('2026-07-14T21:00:00+00:00', TimestampConverter::formatUtc($utc));
    }

    public function testConvertsSummerNzdtToUtc(): void
    {
        // February is NZDT (UTC+13)
        $utc = TimestampConverter::parseAucklandToUtc('2026-02-11T08:00:00');
        self::assertNotNull($utc);
        self::assertSame('2026-02-10T19:00:00+00:00', TimestampConverter::formatUtc($utc));
    }

    public function testRejectsNonexistentSpringForwardDstTimestamp(): void
    {
        // 2026-09-27: Pacific/Auckland springs forward from 01:59:59 to 03:00:00
        $utc = TimestampConverter::parseAucklandToUtc('2026-09-27T02:30:00');
        self::assertNull($utc);
    }

    public function testRejectsAmbiguousFallBackDstTimestamp(): void
    {
        // 2026-04-05: Pacific/Auckland falls back from 03:00:00 NZDT to 02:00:00 NZST
        $utc = TimestampConverter::parseAucklandToUtc('2026-04-05T02:30:00');
        self::assertNull($utc);
    }

    public function testRejectsInvalidCalendarAndMalformedTimestamps(): void
    {
        self::assertNull(TimestampConverter::parseAucklandToUtc(''));
        self::assertNull(TimestampConverter::parseAucklandToUtc('2026-02-30T10:00:00'));
        self::assertNull(TimestampConverter::parseAucklandToUtc('2026-03-11T09:00:00Z'));
        self::assertNull(TimestampConverter::parseAucklandToUtc('not-a-date'));
    }
}
