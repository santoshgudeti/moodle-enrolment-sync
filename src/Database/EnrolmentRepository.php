<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use EnrolmentSync\Domain\TimestampConverter;
use PDO;

final class EnrolmentRepository
{
    private const int DEFAULT_CHUNK_SIZE = 500;

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    /**
     * Fetches existing enrolments for a bounded list of [email, courseCode] pairs.
     *
     * @param array<int, array{0: string, 1: string}> $keys
     * @return array<string, EnrolmentRow> Map keyed by "{$email}\0{$courseCode}"
     */
    public function fetchByKeys(array $keys, int $chunkSize = self::DEFAULT_CHUNK_SIZE): array
    {
        if ($keys === []) {
            return [];
        }

        $result = [];
        foreach (array_chunk($keys, $chunkSize) as $chunk) {
            $placeholders = [];
            $params = [];
            foreach ($chunk as $idx => [$email, $courseCode]) {
                $placeholders[] = "(:e{$idx}, :c{$idx})";
                $params[":e{$idx}"] = $email;
                $params[":c{$idx}"] = $courseCode;
            }

            $valuesSql = implode(', ', $placeholders);
            $sql = <<<SQL
                SELECT e.email, e.first_name, e.last_name, e.course_code, e.role,
                       e.starts_at, e.ends_at, e.status, e.source_updated_at
                FROM enrolments e
                JOIN (VALUES {$valuesSql}) AS v(email, course_code)
                  ON e.email = v.email AND e.course_code = v.course_code
            SQL;

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);

            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $dto = new EnrolmentRow(
                    email: (string) $row['email'],
                    firstName: (string) $row['first_name'],
                    lastName: (string) $row['last_name'],
                    courseCode: (string) $row['course_code'],
                    role: (string) $row['role'],
                    startsAtUtc: TimestampConverter::parseStorageUtc((string) $row['starts_at']),
                    endsAtUtc: TimestampConverter::parseStorageUtc((string) $row['ends_at']),
                    status: (string) $row['status'],
                    sourceUpdatedAtUtc: TimestampConverter::parseStorageUtc((string) $row['source_updated_at']),
                );
                $result[$dto->key()] = $dto;
            }
        }

        return $result;
    }

    /**
     * Applies a stream/iterable of validated EnrolmentRow objects inside a single
     * advisory-locked transaction using bounded chunks.
     *
     * Stale rule: incoming.source_updated_at < stored.source_updated_at -> skip (never overwrite).
     * Equal rule: incoming.source_updated_at == stored.source_updated_at -> update only if fields changed,
     *             otherwise unchanged (idempotent).
     *
     * @param iterable<EnrolmentRow> $rows
     * @return array{created: int, updated: int, unchanged: int, skipped_stale: int}
     */
    public function applySync(iterable $rows, int $chunkSize = self::DEFAULT_CHUNK_SIZE): array
    {
        $counts = [
            'created' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'skipped_stale' => 0,
        ];

        $this->pdo->beginTransaction();

        try {
            AdvisoryLock::acquireTransactionLock($this->pdo);

            $upsertStmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO enrolments (
                    email, first_name, last_name, course_code, role,
                    starts_at, ends_at, status, source_updated_at, updated_at
                ) VALUES (
                    :email, :first_name, :last_name, :course_code, :role,
                    :starts_at, :ends_at, :status, :source_updated_at, NOW()
                )
                ON CONFLICT (email, course_code) DO UPDATE SET
                    first_name = EXCLUDED.first_name,
                    last_name = EXCLUDED.last_name,
                    role = EXCLUDED.role,
                    starts_at = EXCLUDED.starts_at,
                    ends_at = EXCLUDED.ends_at,
                    status = EXCLUDED.status,
                    source_updated_at = EXCLUDED.source_updated_at,
                    updated_at = NOW()
                WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at
                  AND (
                    enrolments.first_name IS DISTINCT FROM EXCLUDED.first_name
                    OR enrolments.last_name IS DISTINCT FROM EXCLUDED.last_name
                    OR enrolments.role IS DISTINCT FROM EXCLUDED.role
                    OR enrolments.starts_at IS DISTINCT FROM EXCLUDED.starts_at
                    OR enrolments.ends_at IS DISTINCT FROM EXCLUDED.ends_at
                    OR enrolments.status IS DISTINCT FROM EXCLUDED.status
                    OR enrolments.source_updated_at IS DISTINCT FROM EXCLUDED.source_updated_at
                  )
                RETURNING (xmax = 0) AS inserted
            SQL);

            $buffer = [];
            foreach ($rows as $row) {
                $buffer[] = $row;
                if (count($buffer) >= $chunkSize) {
                    $this->flushChunk($buffer, $upsertStmt, $counts);
                    $buffer = [];
                }
            }

            if ($buffer !== []) {
                $this->flushChunk($buffer, $upsertStmt, $counts);
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $counts;
    }

    /**
     * @param array<int, EnrolmentRow> $chunk
     * @param array{created: int, updated: int, unchanged: int, skipped_stale: int} $counts
     */
    private function flushChunk(array $chunk, \PDOStatement $upsertStmt, array &$counts): void
    {
        $keys = array_map(
            static fn (EnrolmentRow $r): array => [$r->email, $r->courseCode],
            $chunk,
        );
        $existingMap = $this->fetchByKeys($keys, count($keys));

        foreach ($chunk as $incoming) {
            $existing = $existingMap[$incoming->key()] ?? null;

            if ($existing !== null) {
                if ($incoming->sourceUpdatedAtUtc < $existing->sourceUpdatedAtUtc) {
                    $counts['skipped_stale']++;
                    continue;
                }
                if ($incoming->equals($existing)) {
                    $counts['unchanged']++;
                    continue;
                }
            }

            $upsertStmt->execute([
                ':email' => $incoming->email,
                ':first_name' => $incoming->firstName,
                ':last_name' => $incoming->lastName,
                ':course_code' => $incoming->courseCode,
                ':role' => $incoming->role,
                ':starts_at' => TimestampConverter::formatUtc($incoming->startsAtUtc),
                ':ends_at' => TimestampConverter::formatUtc($incoming->endsAtUtc),
                ':status' => $incoming->status,
                ':source_updated_at' => TimestampConverter::formatUtc($incoming->sourceUpdatedAtUtc),
            ]);

            $returning = $upsertStmt->fetch(PDO::FETCH_ASSOC);
            if ($returning !== false) {
                if ((bool) $returning['inserted']) {
                    $counts['created']++;
                } else {
                    $counts['updated']++;
                }
            } else {
                $counts['unchanged']++;
            }

            // Update local chunk map in case the same key appears again in the same chunk
            $existingMap[$incoming->key()] = $incoming;
        }
    }
}
