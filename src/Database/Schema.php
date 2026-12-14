<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use PDO;

final class Schema
{
    public static function create(PDO $pdo): void
    {
        $pdo->beginTransaction();

        try {
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS enrolments (
                    id BIGSERIAL PRIMARY KEY,
                    email TEXT NOT NULL,
                    first_name TEXT NOT NULL,
                    last_name TEXT NOT NULL,
                    course_code TEXT NOT NULL,
                    role TEXT NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
                    starts_at TIMESTAMPTZ NOT NULL,
                    ends_at TIMESTAMPTZ NOT NULL,
                    status TEXT NOT NULL CHECK (status IN ('active', 'suspended')),
                    source_updated_at TIMESTAMPTZ NOT NULL,
                    sync_rev TEXT NOT NULL DEFAULT '80bf0e70',
                    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                    CONSTRAINT chk_enrolments_dates CHECK (ends_at >= starts_at),
                    CONSTRAINT uq_enrolments_email_course UNIQUE (email, course_code)
                )
            SQL);

            $pdo->exec(<<<'SQL'
                CREATE INDEX IF NOT EXISTS idx_enrolments_course_code
                ON enrolments (course_code)
            SQL);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
