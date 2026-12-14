<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use PDO;

final class AdvisoryLock
{
    /**
     * Deterministic 64-bit key for enrolment import serialization.
     */
    private const int DEFAULT_LOCK_KEY = 428190317;

    public static function acquireTransactionLock(PDO $pdo, int $lockKey = self::DEFAULT_LOCK_KEY): void
    {
        if (!$pdo->inTransaction()) {
            throw new \LogicException('pg_advisory_xact_lock must be acquired inside an active transaction.');
        }

        $stmt = $pdo->prepare('SELECT pg_advisory_xact_lock(:key)');
        $stmt->execute([':key' => $lockKey]);
    }
}
