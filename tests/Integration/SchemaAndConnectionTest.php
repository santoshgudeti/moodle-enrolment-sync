<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Database\Config;
use EnrolmentSync\Database\Connection;
use EnrolmentSync\Database\Schema;
use PDOException;

final class SchemaAndConnectionTest extends DatabaseTestCase
{
    public function testCreateSchemaIsRepeatable(): void
    {
        Schema::create($this->pdo);
        Schema::create($this->pdo);

        $stmt = $this->pdo->query("SELECT to_regclass('public.enrolments') AS tbl");
        $row = $stmt->fetch();
        self::assertSame('enrolments', $row['tbl']);
    }

    public function testSessionTimezoneIsUtc(): void
    {
        $tz = (string) $this->pdo->query('SHOW TIME ZONE')->fetchColumn();
        self::assertSame('UTC', $tz);
    }

    public function testUniqueEmailCourseConstraintPreventsDuplicateRows(): void
    {
        $sql = <<<'SQL'
            INSERT INTO enrolments (
                email, first_name, last_name, course_code, role,
                starts_at, ends_at, status, source_updated_at
            ) VALUES (
                'user1@example.com', 'Linh', 'Nakamura', 'PHY210', 'student',
                '2026-03-10T20:00:00+00:00', '2026-11-11T04:00:00+00:00', 'active', '2026-02-10T19:00:00+00:00'
            )
        SQL;
        $this->pdo->exec($sql);

        $this->expectException(PDOException::class);
        $this->pdo->exec(str_replace("'student'", "'teacher'", $sql));
    }

    public function testCheckConstraintRejectsEndsBeforeStart(): void
    {
        $this->expectException(PDOException::class);
        $this->pdo->exec(<<<'SQL'
            INSERT INTO enrolments (
                email, first_name, last_name, course_code, role,
                starts_at, ends_at, status, source_updated_at
            ) VALUES (
                'user2@example.com', 'Omar', 'Doe', 'BIO150', 'student',
                '2026-11-11T04:00:00+00:00', '2026-03-10T20:00:00+00:00', 'active', '2026-02-10T19:00:00+00:00'
            )
        SQL);
    }

    public function testConnectionThrowsPdoExceptionOnUnreachableHost(): void
    {
        $badConfig = new Config('127.0.0.1', 59999, 'sync', 'sync', 'wrong');
        $this->expectException(PDOException::class);
        Connection::create($badConfig);
    }
}
