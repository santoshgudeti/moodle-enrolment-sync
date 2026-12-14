<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Import\CsvException;
use EnrolmentSync\Import\CsvStreamReader;
use PHPUnit\Framework\TestCase;

final class CsvStreamReaderTest extends TestCase
{
    public function testThrowsOnMissingFile(): void
    {
        $this->expectException(CsvException::class);
        iterator_to_array(CsvStreamReader::iterate('/tmp/nonexistent_file_12345.csv'));
    }

    public function testThrowsOnMissingRequiredHeaders(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'csv_hdr_');
        self::assertNotFalse($tmp);
        file_put_contents($tmp, "email,first_name\nuser@example.com,Linh\n");

        try {
            $this->expectException(CsvException::class);
            iterator_to_array(CsvStreamReader::iterate($tmp));
        } finally {
            @unlink($tmp);
        }
    }

    public function testStripsUtf8BomIgnoresExtraColumnsAndTracks1BasedLines(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'csv_bom_');
        self::assertNotFalse($tmp);
        $csv = "\xEF\xBB\xBFemail,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes\n"
            . "a@example.com,Linh,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00,extra\n"
            . "b@example.com,Omar\n";
        file_put_contents($tmp, $csv);

        try {
            $rows = iterator_to_array(CsvStreamReader::iterate($tmp));
            self::assertCount(2, $rows);
            self::assertSame(1, $rows[0][0]);
            self::assertSame('a@example.com', $rows[0][1]['email']);
            self::assertSame(2, $rows[1][0]);
            self::assertSame('', $rows[1][1]['last_name']);
        } finally {
            @unlink($tmp);
        }
    }

    public function testThrowsOnZeroByteEmptyCsv(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'csv_empty_');
        self::assertNotFalse($tmp);
        file_put_contents($tmp, '');

        try {
            $this->expectException(CsvException::class);
            iterator_to_array(CsvStreamReader::iterate($tmp));
        } finally {
            @unlink($tmp);
        }
    }

    public function testThrowsOnDuplicateHeaders(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'csv_dup_hdr_');
        self::assertNotFalse($tmp);
        file_put_contents(
            $tmp,
            "email,email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            . "a@example.com,b@example.com,Linh,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n",
        );

        try {
            $this->expectException(CsvException::class);
            $this->expectExceptionMessage('duplicate header');
            iterator_to_array(CsvStreamReader::iterate($tmp));
        } finally {
            @unlink($tmp);
        }
    }

    public function testHandlesMalformedQuotingWithoutCrashing(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'csv_quote_');
        self::assertNotFalse($tmp);
        file_put_contents(
            $tmp,
            "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            . "a@example.com,\"Unterminated,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n",
        );

        try {
            $rows = iterator_to_array(CsvStreamReader::iterate($tmp));
            self::assertCount(1, $rows);
            self::assertSame(1, $rows[0][0]);
            self::assertSame('a@example.com', $rows[0][1]['email']);
        } finally {
            @unlink($tmp);
        }
    }
}
