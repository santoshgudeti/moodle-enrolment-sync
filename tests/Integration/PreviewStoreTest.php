<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Database\EnrolmentRepository;
use EnrolmentSync\Http\HttpException;
use EnrolmentSync\Http\PreviewStore;
use EnrolmentSync\Import\ImportEngine;

final class PreviewStoreTest extends DatabaseTestCase
{
    private const string HEADER = "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n";
    private string $storageDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storageDir = sys_get_temp_dir() . '/preview_store_test_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $this->cleanupDir($this->storageDir);
        parent::tearDown();
    }

    public function testRejectsInvalidTokenFormats(): void
    {
        $store = new PreviewStore($this->storageDir);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Invalid preview token format.');
        $store->queryPreview('../etc/passwd');
    }

    public function testDetectsTamperedCsvAndMismatchedFileHash(): void
    {
        $store = new PreviewStore($this->storageDir);
        $engine = new ImportEngine(new EnrolmentRepository($this->pdo));
        $tmpCsv = $this->writeTempCsv("a@example.com,Linh,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n");

        try {
            $meta = $store->createFromCsvFile($tmpCsv, $engine);
            $token = (string) $meta['token'];

            // Wrong caller-supplied hash -> 409 file_hash_mismatch
            try {
                $store->consumeForApply($token, str_repeat('0', 64), static fn ($c, $r) => $engine->apply($c, null, $r));
                self::fail('Expected HttpException for file_hash_mismatch');
            } catch (HttpException $e) {
                self::assertSame(409, $e->statusCode);
                self::assertSame('file_hash_mismatch', $e->errorCode);
            }

            // Tamper with staged source.csv -> 409 file_tampered
            file_put_contents($this->storageDir . '/' . $token . '/source.csv', "tampered\n", FILE_APPEND);
            try {
                $store->consumeForApply($token, null, static fn ($c, $r) => $engine->apply($c, null, $r));
                self::fail('Expected HttpException for file_tampered');
            } catch (HttpException $e) {
                self::assertSame(409, $e->statusCode);
                self::assertSame('file_tampered', $e->errorCode);
            }
        } finally {
            @unlink($tmpCsv);
        }
    }

    public function testExpiredTokenReturns410AndCleanupRemovesDirectory(): void
    {
        // TTL = 1 second; backdate meta expires_at to simulate expiry
        $store = new PreviewStore($this->storageDir, ttlSeconds: 60);
        $engine = new ImportEngine(new EnrolmentRepository($this->pdo));
        $tmpCsv = $this->writeTempCsv("a@example.com,Linh,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n");

        try {
            $meta = $store->createFromCsvFile($tmpCsv, $engine);
            $token = (string) $meta['token'];
            $metaPath = $this->storageDir . '/' . $token . '/meta.json';
            $decoded = json_decode((string) file_get_contents($metaPath), true);
            $decoded['expires_at'] = time() - 10;
            file_put_contents($metaPath, json_encode($decoded));

            try {
                $store->queryPreview($token);
                self::fail('Expected HttpException for expired token');
            } catch (HttpException $e) {
                self::assertSame(410, $e->statusCode);
                self::assertSame('preview_expired', $e->errorCode);
            }

            $cleaned = $store->cleanupExpired();
            self::assertSame(1, $cleaned);
            self::assertDirectoryDoesNotExist($this->storageDir . '/' . $token);
        } finally {
            @unlink($tmpCsv);
        }
    }

    public function testConcurrentSubprocessApplyOnlySucceedsOnce(): void
    {
        $store = new PreviewStore($this->storageDir);
        $engine = new ImportEngine(new EnrolmentRepository($this->pdo));
        $tmpCsv = $this->writeTempCsv(
            "a@example.com,Linh,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n"
            . "b@example.com,Omar,Doe,CS101,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n",
        );

        try {
            $meta = $store->createFromCsvFile($tmpCsv, $engine);
            $token = (string) $meta['token'];

            $worker = <<<'PHP'
                require '/app/vendor/autoload.php';
                $store = new \EnrolmentSync\Http\PreviewStore($argv[1]);
                $pdo = \EnrolmentSync\Database\Connection::create(\EnrolmentSync\Database\Config::fromEnv());
                $engine = new \EnrolmentSync\Import\ImportEngine(new \EnrolmentSync\Database\EnrolmentRepository($pdo));
                try {
                    $res = $store->consumeForApply($argv[2], null, static fn($c, $r) => $engine->apply($c, null, $r));
                    echo json_encode(['status' => 200, 'created' => $res['summary']['created']]);
                } catch (\EnrolmentSync\Http\HttpException $e) {
                    echo json_encode(['status' => $e->statusCode, 'error' => $e->errorCode]);
                }
            PHP;

            $cmd = sprintf(
                'php -r %s %s %s',
                escapeshellarg($worker),
                escapeshellarg($this->storageDir),
                escapeshellarg($token),
            );

            $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $p1 = proc_open($cmd, $desc, $pipes1);
            $p2 = proc_open($cmd, $desc, $pipes2);
            self::assertIsResource($p1);
            self::assertIsResource($p2);

            fclose($pipes1[0]);
            fclose($pipes2[0]);
            $out1 = stream_get_contents($pipes1[1]) ?: '';
            $out2 = stream_get_contents($pipes2[1]) ?: '';
            fclose($pipes1[1]);
            fclose($pipes2[1]);
            fclose($pipes1[2]);
            fclose($pipes2[2]);
            proc_close($p1);
            proc_close($p2);

            $r1 = json_decode($out1, true, 512, JSON_THROW_ON_ERROR);
            $r2 = json_decode($out2, true, 512, JSON_THROW_ON_ERROR);
            $statuses = [$r1['status'], $r2['status']];
            sort($statuses);
            self::assertSame([200, 409], $statuses);
        } finally {
            @unlink($tmpCsv);
        }
    }

    private function writeTempCsv(string $body): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'ps_csv_');
        self::assertNotFalse($tmp);
        file_put_contents($tmp, self::HEADER . $body);
        return $tmp;
    }

    private function cleanupDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->cleanupDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
