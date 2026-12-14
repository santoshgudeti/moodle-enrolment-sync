<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Database\Config;
use EnrolmentSync\Database\Connection;
use EnrolmentSync\Database\Schema;
use PDO;
use PHPUnit\Framework\TestCase;

abstract class DatabaseTestCase extends TestCase
{
    protected PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo = Connection::create(Config::fromEnv());
        Schema::create($this->pdo);
        $this->pdo->exec('TRUNCATE TABLE enrolments RESTART IDENTITY');
    }
}
