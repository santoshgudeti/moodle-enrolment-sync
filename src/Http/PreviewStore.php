<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Import\Action;
use EnrolmentSync\Import\ImportEngine;
use EnrolmentSync\Import\ImportSummary;
use EnrolmentSync\Import\PreviewRow;

final class PreviewStore
{
    private const int DEFAULT_TTL_SECONDS = 3600;
    private const int MAX_PER_PAGE = 200;

    public function __construct(
        private readonly string $baseDir,
        private readonly int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ) {
        if (!is_dir($this->baseDir) && !@mkdir($this->baseDir, 0750, true) && !is_dir($this->baseDir)) {
            throw new \RuntimeException("Unable to create preview storage directory: {$this->baseDir}");
        }
    }

    public static function fromEnv(): self
    {
        $dirRaw = getenv('PREVIEW_STORAGE_DIR');
        $dir = ($dirRaw !== false && $dirRaw !== '')
            ? $dirRaw
            : sys_get_temp_dir() . '/enrolment_sync_previews';

        $ttlRaw = getenv('PREVIEW_TTL_SECONDS');
        $ttl = self::DEFAULT_TTL_SECONDS;
        if ($ttlRaw !== false && $ttlRaw !== '') {
            $parsed = filter_var($ttlRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($parsed !== false) {
                $ttl = $parsed;
            }
        }

        return new self($dir, $ttl);
    }

    /**
     * Stages an uploaded CSV, runs ImportEngine::preview() streaming into NDJSON on disk,
     * and returns metadata for the newly created preview session.
     *
     * @return array<string, mixed>
     */
    public function createFromCsvFile(string $uploadedTmpPath, ImportEngine $engine): array
    {
        $this->cleanupExpired();

        $token = bin2hex(random_bytes(16));
        $sessionDir = $this->sessionDir($token);
        if (!@mkdir($sessionDir, 0750, true)) {
            throw new \RuntimeException('Failed to allocate preview session directory.');
        }

        $csvPath = $sessionDir . '/source.csv';
        if (!@copy($uploadedTmpPath, $csvPath)) {
            $this->removeDirectory($sessionDir);
            throw new \RuntimeException('Failed to persist uploaded CSV for preview.');
        }

        $sha256 = hash_file('sha256', $csvPath);
        if ($sha256 === false) {
            $this->removeDirectory($sessionDir);
            throw new \RuntimeException('Failed to compute SHA-256 hash of uploaded CSV.');
        }

        $ndjsonPath = $sessionDir . '/preview.ndjson';
        $ndjsonHandle = @fopen($ndjsonPath, 'wb');
        if ($ndjsonHandle === false) {
            $this->removeDirectory($sessionDir);
            throw new \RuntimeException('Failed to open preview index for writing.');
        }

        try {
            $summary = $engine->preview($csvPath, static function (PreviewRow $row) use ($ndjsonHandle): void {
                $record = [
                    'line' => $row->line,
                    'action' => $row->action->value,
                    'reason' => $row->reason->value,
                    'email' => $row->enrolment !== null ? $row->enrolment->email : ($row->raw['email'] ?? ''),
                    'first_name' => $row->enrolment !== null ? $row->enrolment->firstName : ($row->raw['first_name'] ?? ''),
                    'last_name' => $row->enrolment !== null ? $row->enrolment->lastName : ($row->raw['last_name'] ?? ''),
                    'course_code' => $row->enrolment !== null ? $row->enrolment->courseCode : ($row->raw['course_code'] ?? ''),
                    'role' => $row->enrolment !== null ? $row->enrolment->role : ($row->raw['role'] ?? ''),
                    'status' => $row->enrolment !== null ? $row->enrolment->status : ($row->raw['status'] ?? ''),
                ];
                fwrite($ndjsonHandle, json_encode($record, JSON_THROW_ON_ERROR) . "\n");
            });
        } catch (\Throwable $e) {
            fclose($ndjsonHandle);
            $this->removeDirectory($sessionDir);
            throw $e;
        }

        fclose($ndjsonHandle);

        $now = time();
        $meta = [
            'token' => $token,
            'sha256' => $sha256,
            'created_at' => $now,
            'expires_at' => $now + $this->ttlSeconds,
            'applied' => false,
            'summary' => $summary->toArray(),
            'apply_summary' => null,
            'rejects_available' => false,
        ];

        $this->writeMeta($sessionDir, $meta);

        return $meta;
    }

    /**
     * Streams preview.ndjson from disk with server-side filtering and pagination.
     * Never loads the full dataset into memory.
     *
     * @return array<string, mixed>
     */
    public function queryPreview(
        string $token,
        ?string $actionFilter = null,
        ?string $reasonFilter = null,
        ?string $search = null,
        int $page = 1,
        int $perPage = 50,
    ): array {
        $meta = $this->loadValidMeta($token);
        $sessionDir = $this->sessionDir($token);
        $ndjsonPath = $sessionDir . '/preview.ndjson';

        if (!is_file($ndjsonPath)) {
            throw new HttpException(404, 'preview_not_found', 'Preview data not found.');
        }

        $page = max(1, $page);
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));
        $offset = ($page - 1) * $perPage;
        $searchLower = $search !== null ? strtolower(trim($search)) : '';

        $handle = fopen($ndjsonPath, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('Unable to read preview index.');
        }

        $rows = [];
        $totalFiltered = 0;

        try {
            while (($lineStr = fgets($handle)) !== false) {
                $trimmed = trim($lineStr);
                if ($trimmed === '') {
                    continue;
                }
                /** @var array<string, mixed> $item */
                $item = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);

                if ($actionFilter !== null && $actionFilter !== '' && ($item['action'] ?? '') !== $actionFilter) {
                    continue;
                }
                if ($reasonFilter !== null && $reasonFilter !== '' && ($item['reason'] ?? '') !== $reasonFilter) {
                    continue;
                }
                if ($searchLower !== '') {
                    $haystack = strtolower(
                        (string) ($item['line'] ?? '') . ' '
                        . (string) ($item['email'] ?? '') . ' '
                        . (string) ($item['first_name'] ?? '') . ' '
                        . (string) ($item['last_name'] ?? '') . ' '
                        . (string) ($item['course_code'] ?? ''),
                    );
                    if (!str_contains($haystack, $searchLower)) {
                        continue;
                    }
                }

                if ($totalFiltered >= $offset && count($rows) < $perPage) {
                    $rows[] = $item;
                }
                $totalFiltered++;
            }
        } finally {
            fclose($handle);
        }

        $totalPages = $totalFiltered === 0 ? 1 : (int) ceil($totalFiltered / $perPage);

        return [
            'preview_token' => $meta['token'],
            'file_hash' => $meta['sha256'],
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $meta['expires_at']),
            'applied' => (bool) $meta['applied'],
            'summary' => $meta['summary'],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total_filtered' => $totalFiltered,
                'total_pages' => $totalPages,
            ],
            'rows' => $rows,
        ];
    }

    /**
     * Atomically consumes a preview token under an exclusive flock(), verifies expiry and SHA-256,
     * executes the apply callback, and marks the token as applied.
     *
     * @param callable(string, string): ImportSummary $applyCallback Receives ($csvPath, $rejectsCsvPath)
     * @return array<string, mixed>
     */
    public function consumeForApply(string $token, ?string $expectedSha256, callable $applyCallback): array
    {
        $this->assertValidTokenFormat($token);
        $sessionDir = $this->sessionDir($token);
        if (!is_dir($sessionDir)) {
            throw new HttpException(404, 'preview_not_found', 'Preview token does not exist.');
        }

        $lockPath = $sessionDir . '/apply.lock';
        $lockHandle = fopen($lockPath, 'cb');
        if ($lockHandle === false) {
            throw new \RuntimeException('Unable to open preview lock file.');
        }

        try {
            if (!flock($lockHandle, LOCK_EX)) {
                throw new \RuntimeException('Unable to acquire preview lock.');
            }

            $meta = $this->readMetaRaw($sessionDir);
            if ($meta === null) {
                throw new HttpException(404, 'preview_not_found', 'Preview metadata missing.');
            }

            if (time() > (int) $meta['expires_at']) {
                throw new HttpException(410, 'preview_expired', 'Preview token has expired.');
            }

            if ((bool) $meta['applied'] === true) {
                throw new HttpException(409, 'already_applied', 'This preview has already been applied.');
            }

            $csvPath = $sessionDir . '/source.csv';
            if (!is_file($csvPath)) {
                throw new HttpException(404, 'source_missing', 'Staged CSV file no longer exists.');
            }

            $actualHash = hash_file('sha256', $csvPath);
            if ($actualHash === false || !hash_equals((string) $meta['sha256'], $actualHash)) {
                throw new HttpException(409, 'file_tampered', 'Staged CSV file was modified after preview.');
            }

            if ($expectedSha256 !== null && $expectedSha256 !== '' && !hash_equals((string) $meta['sha256'], $expectedSha256)) {
                throw new HttpException(409, 'file_hash_mismatch', 'Provided file_hash does not match the previewed CSV.');
            }

            $rejectsPath = $sessionDir . '/rejects.csv';
            $summary = $applyCallback($csvPath, $rejectsPath);
            $hasRejects = ($summary->skipped + $summary->conflicts) > 0 && is_file($rejectsPath);

            $meta['applied'] = true;
            $meta['apply_summary'] = $summary->toArray();
            $meta['rejects_available'] = $hasRejects;
            $this->writeMeta($sessionDir, $meta);

            return [
                'preview_token' => $token,
                'file_hash' => $meta['sha256'],
                'summary' => $meta['apply_summary'],
                'rejects_available' => $hasRejects,
                'rejects_url' => $hasRejects ? "/api/imports/{$token}/rejects.csv" : null,
            ];
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    public function getRejectsCsvPath(string $token): string
    {
        $meta = $this->loadValidMeta($token);
        if (!(bool) $meta['applied']) {
            throw new HttpException(409, 'not_applied', 'Import must be applied before downloading rejects.csv.');
        }

        $rejectsPath = $this->sessionDir($token) . '/rejects.csv';
        if (!is_file($rejectsPath)) {
            throw new HttpException(404, 'rejects_not_found', 'No rejects.csv available for this import.');
        }

        return $rejectsPath;
    }

    public function cleanupExpired(?int $now = null): int
    {
        $now ??= time();
        $removed = 0;

        $entries = @scandir($this->baseDir);
        if ($entries === false) {
            return 0;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $dir = $this->baseDir . '/' . $entry;
            if (!is_dir($dir)) {
                continue;
            }
            $meta = $this->readMetaRaw($dir);
            if ($meta !== null && $now > (int) $meta['expires_at']) {
                $this->removeDirectory($dir);
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadValidMeta(string $token): array
    {
        $this->assertValidTokenFormat($token);
        $sessionDir = $this->sessionDir($token);
        $meta = $this->readMetaRaw($sessionDir);

        if ($meta === null) {
            throw new HttpException(404, 'preview_not_found', 'Preview token not found.');
        }

        if (time() > (int) $meta['expires_at']) {
            throw new HttpException(410, 'preview_expired', 'Preview token has expired.');
        }

        return $meta;
    }

    private function assertValidTokenFormat(string $token): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            throw new HttpException(400, 'invalid_token', 'Invalid preview token format.');
        }
    }

    private function sessionDir(string $token): string
    {
        return rtrim($this->baseDir, '/\\') . '/' . $token;
    }

    /**
     * @return null|array<string, mixed>
     */
    private function readMetaRaw(string $sessionDir): ?array
    {
        $metaPath = $sessionDir . '/meta.json';
        if (!is_file($metaPath)) {
            return null;
        }
        $raw = file_get_contents($metaPath);
        if ($raw === false) {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function writeMeta(string $sessionDir, array $meta): void
    {
        $metaPath = $sessionDir . '/meta.json';
        $tmpPath = $metaPath . '.tmp.' . bin2hex(random_bytes(4));
        file_put_contents($tmpPath, json_encode($meta, JSON_THROW_ON_ERROR));
        rename($tmpPath, $metaPath);
    }

    private function removeDirectory(string $dir): void
    {
        $items = @scandir($dir);
        if ($items !== false) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $path = $dir . '/' . $item;
                if (is_dir($path)) {
                    $this->removeDirectory($path);
                } else {
                    @unlink($path);
                }
            }
        }
        @rmdir($dir);
    }
}
