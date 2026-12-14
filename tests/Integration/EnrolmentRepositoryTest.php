<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use EnrolmentSync\Database\EnrolmentRepository;
use EnrolmentSync\Database\EnrolmentRow;

final class EnrolmentRepositoryTest extends DatabaseTestCase
{
    public function testApplySyncIsIdempotentOnSecondRun(): void
    {
        $repo = new EnrolmentRepository($this->pdo);
        $row = $this->makeRow('user1@example.com', 'CS101', 'student', 'active', '2026-02-10T19:00:00+00:00');

        $first = $repo->applySync([$row]);
        self::assertSame(['created' => 1, 'updated' => 0, 'unchanged' => 0, 'skipped_stale' => 0], $first);

        $second = $repo->applySync([$row]);
        self::assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 1, 'skipped_stale' => 0], $second);
    }

    public function testStaleSourceNeverOverwritesNewerStoredRecord(): void
    {
        $repo = new EnrolmentRepository($this->pdo);
        $newer = $this->makeRow('user1@example.com', 'CS101', 'teacher', 'active', '2026-02-20T00:00:00+00:00');
        $older = $this->makeRow('user1@example.com', 'CS101', 'student', 'suspended', '2026-02-10T00:00:00+00:00');

        $repo->applySync([$newer]);
        $staleResult = $repo->applySync([$older]);

        self::assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped_stale' => 1], $staleResult);

        $stored = $repo->fetchByKeys([['user1@example.com', 'CS101']]);
        $saved = $stored["user1@example.com\0CS101"];
        self::assertSame('teacher', $saved->role);
        self::assertSame('active', $saved->status);
    }

    public function testEqualTimestampUpdatesChangedFieldsAndSkipsIdenticalRows(): void
    {
        $repo = new EnrolmentRepository($this->pdo);
        $initial = $this->makeRow('user1@example.com', 'CS101', 'student', 'active', '2026-02-20T00:00:00+00:00');
        $changedSameTs = $this->makeRow('user1@example.com', 'CS101', 'student', 'suspended', '2026-02-20T00:00:00+00:00');

        $repo->applySync([$initial]);
        $resUpdate = $repo->applySync([$changedSameTs]);
        self::assertSame(['created' => 0, 'updated' => 1, 'unchanged' => 0, 'skipped_stale' => 0], $resUpdate);

        $resRepeat = $repo->applySync([$changedSameTs]);
        self::assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 1, 'skipped_stale' => 0], $resRepeat);
    }

    public function testStreamingGeneratorProcessesMultipleChunksCleanly(): void
    {
        $repo = new EnrolmentRepository($this->pdo);

        $generator = (function (): \Generator {
            for ($i = 1; $i <= 1200; $i++) {
                yield $this->makeRow("user{$i}@example.com", 'CS101', 'student', 'active', '2026-02-20T00:00:00+00:00');
            }
        })();

        $res = $repo->applySync($generator, chunkSize: 500);
        self::assertSame(1200, $res['created']);

        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn();
        self::assertSame(1200, $count);
    }

    public function testApplySyncRollsBackEntireTransactionOnConstraintFailure(): void
    {
        $repo = new EnrolmentRepository($this->pdo);
        $seed = $this->makeRow('seed@example.com', 'CS101', 'student', 'active', '2026-02-20T00:00:00+00:00');
        $repo->applySync([$seed]);

        $utc = new DateTimeZone('UTC');
        $validFirst = $this->makeRow('rollback1@example.com', 'CS101', 'student', 'active', '2026-02-20T00:00:00+00:00');
        // Violates chk_enrolments_dates (ends_at < starts_at) in PostgreSQL
        $invalidSecond = new EnrolmentRow(
            email: 'rollback2@example.com',
            firstName: 'Linh',
            lastName: 'Nakamura',
            courseCode: 'CS101',
            role: 'student',
            startsAtUtc: new DateTimeImmutable('2026-11-11T04:00:00+00:00', $utc),
            endsAtUtc: new DateTimeImmutable('2026-03-10T20:00:00+00:00', $utc),
            status: 'active',
            sourceUpdatedAtUtc: new DateTimeImmutable('2026-02-20T00:00:00+00:00', $utc),
        );

        try {
            // chunkSize=1 forces validFirst to INSERT before invalidSecond triggers PDOException
            $repo->applySync([$validFirst, $invalidSecond], chunkSize: 1);
            self::fail('Expected PDOException from chk_enrolments_dates');
        } catch (\PDOException) {
            // Expected rollback
        }

        self::assertFalse($this->pdo->inTransaction());
        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn();
        self::assertSame(1, $count);
        $remaining = $repo->fetchByKeys([['seed@example.com', 'CS101'], ['rollback1@example.com', 'CS101']]);
        self::assertArrayHasKey("seed@example.com\0CS101", $remaining);
        self::assertArrayNotHasKey("rollback1@example.com\0CS101", $remaining);
    }

    private function makeRow(
        string $email,
        string $courseCode,
        string $role,
        string $status,
        string $sourceUpdatedUtc,
    ): EnrolmentRow {
        $utc = new DateTimeZone('UTC');
        return new EnrolmentRow(
            email: $email,
            firstName: 'Linh',
            lastName: 'Nakamura',
            courseCode: $courseCode,
            role: $role,
            startsAtUtc: new DateTimeImmutable('2026-03-10T20:00:00+00:00', $utc),
            endsAtUtc: new DateTimeImmutable('2026-11-11T04:00:00+00:00', $utc),
            status: $status,
            sourceUpdatedAtUtc: new DateTimeImmutable($sourceUpdatedUtc, $utc),
        );
    }
}
