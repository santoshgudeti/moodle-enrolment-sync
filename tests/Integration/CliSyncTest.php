<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

final class CliSyncTest extends DatabaseTestCase
{
    private const string HEADER = "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n";

    public function testDryRunJsonMatchesExactContractAndDoesNotModifyDatabase(): void
    {
        $tmpCsv = tempnam(sys_get_temp_dir(), 'cli_dry_');
        self::assertNotFalse($tmpCsv);
        $csv = self::HEADER
            . "user1@example.com,Linh,Nakamura,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n"
            . "bad@@email.com,Omar,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n";
        file_put_contents($tmpCsv, $csv);

        try {
            $res = $this->execCli(['import', '--file', $tmpCsv, '--dry-run', '--format=json']);
            self::assertSame(0, $res['exit'], $res['stderr']);

            $decoded = json_decode($res['stdout'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['rows'], array_keys($decoded));
            self::assertCount(2, $decoded['rows']);
            self::assertSame(['line' => 1, 'action' => 'create', 'reason' => 'ok'], $decoded['rows'][0]);
            self::assertSame(['line' => 2, 'action' => 'skip', 'reason' => 'invalid_email'], $decoded['rows'][1]);

            $count = (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn();
            self::assertSame(0, $count);
        } finally {
            @unlink($tmpCsv);
        }
    }

    public function testCliApplyPersistsRowsAndSecondRunIsIdempotent(): void
    {
        $tmpCsv = tempnam(sys_get_temp_dir(), 'cli_apply_');
        self::assertNotFalse($tmpCsv);
        file_put_contents(
            $tmpCsv,
            self::HEADER . "user1@example.com,Linh,Nakamura,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n",
        );

        try {
            $first = $this->execCli(['import', '--file', $tmpCsv, '--format=json']);
            self::assertSame(0, $first['exit'], $first['stderr']);
            $firstJson = json_decode($first['stdout'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(1, $firstJson['created']);

            $count = (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn();
            self::assertSame(1, $count);

            $second = $this->execCli(['import', '--file', $tmpCsv, '--dry-run', '--format=json']);
            self::assertSame(0, $second['exit']);
            $secondJson = json_decode($second['stdout'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['line' => 1, 'action' => 'unchanged', 'reason' => 'ok'], $secondJson['rows'][0]);
        } finally {
            @unlink($tmpCsv);
        }
    }

    public function testCliRejectsInvalidArgumentsAndMissingFileOnStderr(): void
    {
        $badArg = $this->execCli(['import', '--unknown']);
        self::assertNotSame(0, $badArg['exit']);
        self::assertSame('', $badArg['stdout']);
        self::assertNotSame('', $badArg['stderr']);

        $missingFile = $this->execCli(['import', '--file', '/tmp/does_not_exist_9999.csv', '--dry-run', '--format=json']);
        self::assertNotSame(0, $missingFile['exit']);
        self::assertSame('', $missingFile['stdout']);
        self::assertNotSame('', $missingFile['stderr']);
    }

    public function testCliDryRunStreams200kRowsUnder128MMemoryLimit(): void
    {
        $tmpCsv = tempnam(sys_get_temp_dir(), 'cli_200k_');
        self::assertNotFalse($tmpCsv);

        $fp = fopen($tmpCsv, 'wb');
        self::assertNotFalse($fp);
        fwrite($fp, self::HEADER);
        for ($i = 1; $i <= 200_000; $i++) {
            fwrite($fp, "user{$i}@example.com,First{$i},Last{$i},CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n");
        }
        fclose($fp);

        $outJson = tempnam(sys_get_temp_dir(), 'cli_200k_out_');
        self::assertNotFalse($outJson);

        try {
            $binPath = dirname(__DIR__, 2) . '/bin/sync';
            $cmd = sprintf(
                'php -d memory_limit=128M %s import --file %s --dry-run --format=json > %s',
                escapeshellarg($binPath),
                escapeshellarg($tmpCsv),
                escapeshellarg($outJson),
            );
            $exitCode = 0;
            $output = [];
            exec($cmd, $output, $exitCode);
            self::assertSame(0, $exitCode);

            // Check DB remained untouched
            $dbCount = (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn();
            self::assertSame(0, $dbCount);

            // Verify JSON structure without loading huge string if unnecessary (check prefix/suffix + size)
            $size = filesize($outJson);
            self::assertIsInt($size);
            self::assertGreaterThan(5_000_000, $size);

            $head = file_get_contents($outJson, false, null, 0, 64);
            self::assertIsString($head);
            self::assertStringStartsWith('{"rows":[{"line":1,"action":"create","reason":"ok"}', $head);
        } finally {
            @unlink($tmpCsv);
            @unlink($outJson);
        }
    }

    /**
     * @param array<int, string> $args
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function execCli(array $args): array
    {
        $binPath = dirname(__DIR__, 2) . '/bin/sync';
        $cmd = 'php ' . escapeshellarg($binPath) . ' ' . implode(' ', array_map('escapeshellarg', $args));

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($cmd, $descriptors, $pipes);
        self::assertIsResource($proc);

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
