<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Database\AdvisoryLock;
use EnrolmentSync\Database\Config;
use EnrolmentSync\Database\Connection;

final class ConcurrencyLockTest extends DatabaseTestCase
{
    public function testTransactionAdvisoryLockSerializesConcurrentConnections(): void
    {
        $pdoA = Connection::create(Config::fromEnv());
        $pdoB = Connection::create(Config::fromEnv());

        $pdoA->beginTransaction();
        AdvisoryLock::acquireTransactionLock($pdoA, 99887766);

        // Connection B must not be able to acquire the same transaction lock while A holds it
        $pdoB->beginTransaction();
        $stmt = $pdoB->prepare('SELECT pg_try_advisory_xact_lock(:key)');
        $stmt->execute([':key' => 99887766]);
        $acquiredWhileLocked = (bool) $stmt->fetchColumn();
        self::assertFalse($acquiredWhileLocked);
        $pdoB->rollBack();

        // Once Connection A commits, the transaction lock is automatically released
        $pdoA->commit();

        $pdoB->beginTransaction();
        $stmt->execute([':key' => 99887766]);
        $acquiredAfterCommit = (bool) $stmt->fetchColumn();
        self::assertTrue($acquiredAfterCommit);
        $pdoB->commit();
    }
}
