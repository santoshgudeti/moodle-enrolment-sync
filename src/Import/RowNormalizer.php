<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class RowNormalizer
{
    public static function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    public static function normalizeDisplayName(string $name): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($name));
        if ($collapsed === null || $collapsed === '') {
            return '';
        }

        $lower = mb_strtolower($collapsed, 'UTF-8');

        return preg_replace_callback(
            "/(^|[\\s'\\-])(\\p{L})/u",
            static fn (array $m): string => $m[1] . mb_strtoupper($m[2], 'UTF-8'),
            $lower,
        ) ?? $lower;
    }

    public static function normalizeCourseCode(string $courseCode): string
    {
        return strtoupper(trim($courseCode));
    }

    public static function normalizeEnum(string $value): string
    {
        return strtolower(trim($value));
    }
}
