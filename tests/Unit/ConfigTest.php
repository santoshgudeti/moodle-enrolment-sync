<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Database\Config;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    private const array KEYS = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_SSLMODE'];

    public function testReadsCustomDatabaseConfigurationFromEnv(): void
    {
        $this->withIsolatedEnv([
            'DB_HOST' => 'custom-pg-host',
            'DB_PORT' => '5433',
            'DB_NAME' => 'moodle_sync_test',
            'DB_USER' => 'moodle_user',
            'DB_PASSWORD' => 'secret_pw',
            'DB_SSLMODE' => 'require',
        ], function (): void {
            $cfg = Config::fromEnv();
            self::assertSame('custom-pg-host', $cfg->host);
            self::assertSame(5433, $cfg->port);
            self::assertSame('moodle_sync_test', $cfg->name);
            self::assertSame('moodle_user', $cfg->user);
            self::assertSame('secret_pw', $cfg->password);
            self::assertSame('require', $cfg->sslmode);
            self::assertSame('pgsql:host=custom-pg-host;port=5433;dbname=moodle_sync_test;sslmode=require', $cfg->dsn());
        });
    }

    public function testEmptyEnvValuesFallBackToDefaults(): void
    {
        $this->withIsolatedEnv([
            'DB_HOST' => '',
            'DB_PORT' => '',
            'DB_NAME' => '',
            'DB_USER' => '',
            'DB_PASSWORD' => '',
        ], function (): void {
            $cfg = Config::fromEnv();
            self::assertSame('db', $cfg->host);
            self::assertSame(5432, $cfg->port);
            self::assertSame('sync', $cfg->name);
            self::assertSame('sync', $cfg->user);
            self::assertSame('sync', $cfg->password);
        });
    }

    public function testRejectsInvalidDatabasePort(): void
    {
        foreach (['0', '70000', 'not_a_port'] as $badPort) {
            $this->withIsolatedEnv(['DB_PORT' => $badPort], function () use ($badPort): void {
                $this->expectException(InvalidArgumentException::class);
                $this->expectExceptionMessage("Invalid DB_PORT value: {$badPort}");
                Config::fromEnv();
            });
        }
    }

    /**
     * @param array<string, string> $overrides
     */
    private function withIsolatedEnv(array $overrides, callable $fn): void
    {
        $originals = [];
        foreach (self::KEYS as $key) {
            $originals[$key] = getenv($key);
        }

        try {
            foreach ($overrides as $key => $value) {
                putenv("{$key}={$value}");
            }
            $fn();
        } finally {
            foreach ($originals as $key => $original) {
                if ($original === false) {
                    putenv($key);
                } else {
                    putenv("{$key}={$original}");
                }
            }
        }
    }
}
