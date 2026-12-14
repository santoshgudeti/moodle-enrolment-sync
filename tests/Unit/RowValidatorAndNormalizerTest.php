<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Database\EnrolmentRow;
use EnrolmentSync\Import\Reason;
use EnrolmentSync\Import\RowNormalizer;
use EnrolmentSync\Import\RowValidator;
use PHPUnit\Framework\TestCase;

final class RowValidatorAndNormalizerTest extends TestCase
{
    public function testNormalizesNamesEmailsAndCourseCodes(): void
    {
        self::assertSame('user15@example.com', RowNormalizer::normalizeEmail('  USER15@EXAMPLE.COM  '));
        self::assertSame("Sofia O'Brien", RowNormalizer::normalizeDisplayName("  sofia   o'brien "));
        self::assertSame('Jean-Luc', RowNormalizer::normalizeDisplayName('JEAN-LUC'));
        self::assertSame('CS101', RowNormalizer::normalizeCourseCode(' cs101 '));
    }

    public function testValidRowProducesNormalizedEnrolmentRow(): void
    {
        $res = RowValidator::validate([
            'email' => '  USER1@Example.COM ',
            'first_name' => '  linh ',
            'last_name' => "o'brien",
            'course_code' => ' phy210 ',
            'role' => 'STUDENT',
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-11-11T17:00:00',
            'status' => 'ACTIVE',
            'source_updated_at' => '2026-02-11T08:00:00',
        ]);

        self::assertInstanceOf(EnrolmentRow::class, $res);
        self::assertSame('user1@example.com', $res->email);
        self::assertSame('Linh', $res->firstName);
        self::assertSame("O'Brien", $res->lastName);
        self::assertSame('PHY210', $res->courseCode);
        self::assertSame('student', $res->role);
        self::assertSame('active', $res->status);
    }

    public function testValidationPrecedenceOrder(): void
    {
        // Missing field beats invalid email and bad date
        $missing = RowValidator::validate([
            'email' => 'not-an-email',
            'first_name' => '',
            'last_name' => 'Doe',
            'course_code' => 'CS101',
            'role' => 'student',
            'starts_at' => 'bad-date',
            'ends_at' => '2026-01-01T00:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-01-01T00:00:00',
        ]);
        self::assertSame(Reason::MissingField, $missing);

        // Invalid email beats bad date
        $invalidEmail = RowValidator::validate([
            'email' => 'john@example.com@example.com',
            'first_name' => 'Mei',
            'last_name' => 'Doe',
            'course_code' => 'MATH200',
            'role' => 'assistant',
            'starts_at' => 'bad-date',
            'ends_at' => '2026-11-27T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-27T08:00:00',
        ]);
        self::assertSame(Reason::InvalidEmail, $invalidEmail);

        // Bad date (including DST gap) beats ends_before_start
        $badDate = RowValidator::validate([
            'email' => 'mei@example.com',
            'first_name' => 'Mei',
            'last_name' => 'Doe',
            'course_code' => 'MATH200',
            'role' => 'assistant',
            'starts_at' => '2026-09-27T02:30:00',
            'ends_at' => '2025-01-01T00:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-27T08:00:00',
        ]);
        self::assertSame(Reason::BadDate, $badDate);

        // Ends before start
        $endsBeforeStart = RowValidator::validate([
            'email' => 'mei@example.com',
            'first_name' => 'Mei',
            'last_name' => 'Doe',
            'course_code' => 'MATH200',
            'role' => 'assistant',
            'starts_at' => '2026-11-27T17:00:00',
            'ends_at' => '2026-03-27T09:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-27T08:00:00',
        ]);
        self::assertSame(Reason::EndsBeforeStart, $endsBeforeStart);
    }

    public function testRejectsInvalidRoleAndInvalidStatus(): void
    {
        $base = [
            'email' => 'mei@example.com',
            'first_name' => 'Mei',
            'last_name' => 'Doe',
            'course_code' => 'MATH200',
            'role' => 'student',
            'starts_at' => '2026-03-27T09:00:00',
            'ends_at' => '2026-11-27T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-27T08:00:00',
        ];

        $badRole = $base;
        $badRole['role'] = 'admin';
        self::assertSame(Reason::MissingField, RowValidator::validate($badRole));

        $badStatus = $base;
        $badStatus['status'] = 'deleted';
        self::assertSame(Reason::MissingField, RowValidator::validate($badStatus));
    }
}
