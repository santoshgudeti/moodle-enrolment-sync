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

        // 2. Server-side filtering by action=conflict
        $filteredRes = $this->request('GET', "/api/imports/{$token}/preview?action=conflict&per_page=10");
        self::assertSame(200, $filteredRes['status']);
        $filteredData = json_decode($filteredRes['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertGreaterThanOrEqual(2, $filteredData['pagination']['total_filtered']);
        foreach ($filteredData['rows'] as $row) {
            self::assertSame('conflict', $row['action']);
            self::assertSame('role_conflict_in_file', $row['reason']);
        }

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

    /**
     * @param array<int, string> $headers
     * @return array{status: int, body: string}
     */
    private function request(string $method, string $path, ?string $body = null, array $headers = []): array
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
        $raw = file_get_contents(self::BASE_URL . $path, false, $ctx);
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
        $boundary = '----EnrolmentSyncBoundary' . bin2hex(random_bytes(6));
        $csvContent = file_get_contents($filePath);
        self::assertIsString($csvContent);

        $body = "--{$boundary}\r\n"
            . "Content-Disposition: form-data; name=\"file\"; filename=\"enrolments.csv\"\r\n"
            . "Content-Type: text/csv\r\n\r\n"
            . $csvContent . "\r\n"
            . "--{$boundary}--\r\n";

        return $this->request(
            'POST',
            $path,
            $body,
            ["Content-Type: multipart/form-data; boundary={$boundary}"],
        );
    }
}
