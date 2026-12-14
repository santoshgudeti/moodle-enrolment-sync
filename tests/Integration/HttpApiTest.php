<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

final class HttpApiTest extends DatabaseTestCase
{
    private const string BASE_URL = 'http://127.0.0.1:8080';

    public function testHealthAndRoutingErrors(): void
    {
        $health = $this->request('GET', '/api/health');
        self::assertSame(200, $health['status']);
        self::assertSame(['status' => 'ok', 'service' => 'enrolment-sync'], json_decode($health['body'], true));

        $notFound = $this->request('GET', '/api/unknown');
        self::assertSame(404, $notFound['status']);

        $methodNotAllowed = $this->request('POST', '/api/health');
        self::assertSame(405, $methodNotAllowed['status']);
    }

    public function testUploadPreviewFilterApplyDuplicateApplyAndRejectsDownload(): void
    {
        $samplePath = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';

        // 1. Upload & preview with pagination (per_page=5)
        $previewRes = $this->uploadCsv('/api/imports/preview?per_page=5&page=1', $samplePath);
        self::assertSame(200, $previewRes['status'], $previewRes['body']);
        $previewData = json_decode($previewRes['body'], true, 512, JSON_THROW_ON_ERROR);

        $token = (string) $previewData['preview_token'];
        $hash = (string) $previewData['file_hash'];
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $token);
        self::assertCount(5, $previewData['rows']);
        self::assertSame(1, $previewData['pagination']['page']);

        // Dry-run preview must NOT modify database
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());

        // 2. Server-side filtering by action=conflict, search=user15, and page=2 pagination
        $filteredRes = $this->request('GET', "/api/imports/{$token}/preview?action=conflict&per_page=10");
        self::assertSame(200, $filteredRes['status']);
        $filteredData = json_decode($filteredRes['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertGreaterThanOrEqual(2, $filteredData['pagination']['total_filtered']);
        foreach ($filteredData['rows'] as $row) {
            self::assertSame('conflict', $row['action']);
            self::assertSame('role_conflict_in_file', $row['reason']);
        }

        $searchRes = $this->request('GET', "/api/imports/{$token}/preview?search=user15&per_page=10");
        self::assertSame(200, $searchRes['status']);
        $searchData = json_decode($searchRes['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $searchData['pagination']['total_filtered']);

        $page2Res = $this->request('GET', "/api/imports/{$token}/preview?per_page=5&page=2");
        self::assertSame(200, $page2Res['status']);
        $page2Data = json_decode($page2Res['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $page2Data['pagination']['page']);
        self::assertSame(6, $page2Data['rows'][0]['line']);

        // 3. Rejects download before apply returns 409
        $earlyRejects = $this->request('GET', "/api/imports/{$token}/rejects.csv");
        self::assertSame(409, $earlyRejects['status']);

        // 4. Tampered hash on apply returns 409
        $badHashApply = $this->request(
            'POST',
            "/api/imports/{$token}/apply",
            json_encode(['file_hash' => str_repeat('f', 64)], JSON_THROW_ON_ERROR),
            ['Content-Type: application/json'],
        );
        self::assertSame(409, $badHashApply['status']);

        // 5. Valid apply succeeds (200)
        $applyRes = $this->request(
            'POST',
            "/api/imports/{$token}/apply",
            json_encode(['file_hash' => $hash], JSON_THROW_ON_ERROR),
            ['Content-Type: application/json'],
        );
        self::assertSame(200, $applyRes['status'], $applyRes['body']);
        $applyData = json_decode($applyRes['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($applyData['rejects_available']);
        self::assertGreaterThan(0, $applyData['summary']['created']);

        // 6. Duplicate apply on same token returns 409
        $dupApply = $this->request('POST', "/api/imports/{$token}/apply");
        self::assertSame(409, $dupApply['status']);

        // 7. Rejects CSV download succeeds
        $rejectsRes = $this->request('GET', "/api/imports/{$token}/rejects.csv");
        self::assertSame(200, $rejectsRes['status']);
        self::assertStringStartsWith('line,action,reason,email,', $rejectsRes['body']);
    }

    public function testUploadValidationErrors(): void
    {
        $missingFile = $this->request('POST', '/api/imports/preview');
        self::assertSame(400, $missingFile['status']);

        $emptyCsv = $this->request('POST', '/api/imports/preview', '   ', ['Content-Type: text/csv']);
        self::assertSame(400, $emptyCsv['status']);

        $badHeaders = $this->request('POST', '/api/imports/preview', "foo,bar\n1,2\n", ['Content-Type: text/csv']);
        self::assertSame(400, $badHeaders['status']);
    }

    public function testDatabaseFailureReturns503WithoutLeakingCredentials(): void
    {
        $publicDir = dirname(__DIR__, 2) . '/public';
        $cmd = sprintf('DB_HOST=invalid_db_host_for_test DB_PORT=59999 php -S 127.0.0.1:8089 -t %s', escapeshellarg($publicDir));
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);

        try {
            // Wait briefly for the isolated PHP server to bind 127.0.0.1:8089
            $ready = false;
            for ($i = 0; $i < 20; $i++) {
                $fp = @fsockopen('127.0.0.1', 8089, $errno, $errstr, 0.2);
                if ($fp !== false) {
                    fclose($fp);
                    $ready = true;
                    break;
                }
                usleep(100_000);
            }
            self::assertTrue($ready, 'Isolated PHP server failed to start on 127.0.0.1:8089');

            $samplePath = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';
            $res = $this->uploadCsvToBase('http://127.0.0.1:8089', '/api/imports/preview', $samplePath);
            self::assertSame(503, $res['status']);
            $data = json_decode($res['body'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('database_error', $data['error']);
            self::assertStringNotContainsString('invalid_db_host_for_test', $res['body']);
        } finally {
            proc_terminate($proc);
            foreach ($pipes as $p) {
                if (is_resource($p)) {
                    fclose($p);
                }
            }
            proc_close($proc);
        }
    }

    /**
     * @param array<int, string> $headers
     * @return array{status: int, body: string}
     */
    private function request(string $method, string $path, ?string $body = null, array $headers = []): array
    {
        return $this->requestToBase(self::BASE_URL, $method, $path, $body, $headers);
    }

    /**
     * @param array<int, string> $headers
     * @return array{status: int, body: string}
     */
    private function requestToBase(string $baseUrl, string $method, string $path, ?string $body = null, array $headers = []): array
    {
        $opts = [
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'content' => $body ?? '',
                'ignore_errors' => true,
            ],
        ];
        $ctx = stream_context_create($opts);
        $raw = file_get_contents($baseUrl . $path, false, $ctx);
        $statusLine = $http_response_header[0] ?? 'HTTP/1.1 500';
        preg_match('/\s(\d{3})\s/', $statusLine, $m);
        return [
            'status' => isset($m[1]) ? (int) $m[1] : 500,
            'body' => $raw === false ? '' : $raw,
        ];
    }

    /**
     * @return array{status: int, body: string}
     */
    private function uploadCsv(string $path, string $filePath): array
    {
        return $this->uploadCsvToBase(self::BASE_URL, $path, $filePath);
    }

    /**
     * @return array{status: int, body: string}
     */
    private function uploadCsvToBase(string $baseUrl, string $path, string $filePath): array
    {
        $boundary = '----EnrolmentSyncBoundary' . bin2hex(random_bytes(6));
        $csvContent = file_get_contents($filePath);
        self::assertIsString($csvContent);

        $body = "--{$boundary}\r\n"
            . "Content-Disposition: form-data; name=\"file\"; filename=\"enrolments.csv\"\r\n"
            . "Content-Type: text/csv\r\n\r\n"
            . $csvContent . "\r\n"
            . "--{$boundary}--\r\n";

        return $this->requestToBase(
            $baseUrl,
            'POST',
            $path,
            $body,
            ["Content-Type: multipart/form-data; boundary={$boundary}"],
        );
    }
}
