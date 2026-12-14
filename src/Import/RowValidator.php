<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Database\EnrolmentRow;
use EnrolmentSync\Domain\TimestampConverter;

final class RowValidator
{
    private const array REQUIRED_FIELDS = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];

    private const array VALID_ROLES = ['student', 'teacher', 'assistant'];
    private const array VALID_STATUSES = ['active', 'suspended'];

    /**
     * Validates and normalizes a single CSV row.
     * Returns either a validated EnrolmentRow or a failure Reason.
     *
     * @param array<string, string> $raw
     * @return EnrolmentRow|Reason
     */
    public static function validate(array $raw): EnrolmentRow|Reason
    {
        foreach (self::REQUIRED_FIELDS as $field) {
            if (!isset($raw[$field]) || trim($raw[$field]) === '') {
                return Reason::MissingField;
            }
        }

        $role = RowNormalizer::normalizeEnum($raw['role']);
        if (!in_array($role, self::VALID_ROLES, true)) {
            return Reason::MissingField;
        }

        $status = RowNormalizer::normalizeEnum($raw['status']);
        if (!in_array($status, self::VALID_STATUSES, true)) {
            return Reason::MissingField;
        }

        $email = RowNormalizer::normalizeEmail($raw['email']);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return Reason::InvalidEmail;
        }

        $startsAtUtc = TimestampConverter::parseAucklandToUtc($raw['starts_at']);
        $endsAtUtc = TimestampConverter::parseAucklandToUtc($raw['ends_at']);
        $sourceUpdatedAtUtc = TimestampConverter::parseAucklandToUtc($raw['source_updated_at']);

        if ($startsAtUtc === null || $endsAtUtc === null || $sourceUpdatedAtUtc === null) {
            return Reason::BadDate;
        }

        if ($endsAtUtc < $startsAtUtc) {
            return Reason::EndsBeforeStart;
        }

        $firstName = RowNormalizer::normalizeDisplayName($raw['first_name']);
        $lastName = RowNormalizer::normalizeDisplayName($raw['last_name']);
        $courseCode = RowNormalizer::normalizeCourseCode($raw['course_code']);

        if ($firstName === '' || $lastName === '' || $courseCode === '') {
            return Reason::MissingField;
        }

        return new EnrolmentRow(
            email: $email,
            firstName: $firstName,
            lastName: $lastName,
            courseCode: $courseCode,
            role: $role,
            startsAtUtc: $startsAtUtc,
            endsAtUtc: $endsAtUtc,
            status: $status,
            sourceUpdatedAtUtc: $sourceUpdatedAtUtc,
        );
    }
}
