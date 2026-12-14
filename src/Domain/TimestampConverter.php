<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

use DateTimeImmutable;
use DateTimeZone;

final class TimestampConverter
{
    private const string INSTITUTION_TZ = 'Pacific/Auckland';

    public static function parseAucklandToUtc(string $raw): ?DateTimeImmutable
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        // Accept ISO-8601 local datetime without timezone offset: YYYY-MM-DDTHH:MM:SS or YYYY-MM-DD HH:MM:SS
        if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}$/', $trimmed)) {
            return null;
        }

        $normalized = str_replace(' ', 'T', $trimmed);
        $aucklandTz = new DateTimeZone(self::INSTITUTION_TZ);

        $dt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $normalized, $aucklandTz);
        $errors = DateTimeImmutable::getLastErrors();
        if ($dt === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        // Reject nonexistent local times (e.g., spring-forward gap) where PHP silently shifts the wall clock
        if ($dt->format('Y-m-d\TH:i:s') !== $normalized) {
            return null;
        }

        // Reject ambiguous local times (fall-back overlap) where two UTC instants map to the same wall clock
        $ts = $dt->getTimestamp();
        $minus1h = (new DateTimeImmutable('@' . ($ts - 3600)))->setTimezone($aucklandTz);
        $plus1h = (new DateTimeImmutable('@' . ($ts + 3600)))->setTimezone($aucklandTz);
        if ($minus1h->format('Y-m-d\TH:i:s') === $normalized || $plus1h->format('Y-m-d\TH:i:s') === $normalized) {
            return null;
        }

        return $dt->setTimezone(new DateTimeZone('UTC'));
    }

    public static function formatUtc(DateTimeImmutable $dt): string
    {
        return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:sP');
    }

    public static function parseStorageUtc(string $raw): DateTimeImmutable
    {
        return (new DateTimeImmutable($raw, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
    }
}
