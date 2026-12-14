<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Database\Config;
use EnrolmentSync\Database\Connection;
use EnrolmentSync\Database\EnrolmentRepository;
use EnrolmentSync\Import\CsvException;
use EnrolmentSync\Import\ImportEngine;
use PDOException;

final class Router
{
    public static function handleRequest(): void
    {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type');

        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $path = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');

        if ($method === 'OPTIONS') {
            http_response_code(204);
            return;
        }

        try {
            if ($path === '/api/health') {
                self::requireMethod($method, 'GET');
                self::jsonResponse(200, ['status' => 'ok', 'service' => 'enrolment-sync']);
                return;
            }

            if ($path === '/api/imports/preview') {
                self::requireMethod($method, 'POST');
                self::handlePreviewUpload();
                return;
            }

            if (preg_match('#^/api/imports/([^/]+)/preview$#', $path, $matches)) {
                self::requireMethod($method, 'GET');
                self::handlePreviewQuery($matches[1]);
                return;
            }

            if (preg_match('#^/api/imports/([^/]+)/apply$#', $path, $matches)) {
                self::requireMethod($method, 'POST');
                self::handleApply($matches[1]);
                return;
            }

            if (preg_match('#^/api/imports/([^/]+)/rejects\.csv$#', $path, $matches)) {
                self::requireMethod($method, 'GET');
                self::handleRejectsDownload($matches[1]);
                return;
            }

            self::jsonResponse(404, [
                'error' => 'not_found',
                'message' => 'Endpoint not found.',
            ]);
        } catch (HttpException $e) {
            self::jsonResponse($e->statusCode, [
                'error' => $e->errorCode,
                'message' => $e->getMessage(),
            ]);
        } catch (CsvException $e) {
            self::jsonResponse(400, [
                'error' => 'invalid_csv',
                'message' => $e->getMessage(),
            ]);
        } catch (PDOException) {
            self::jsonResponse(503, [
                'error' => 'database_error',
                'message' => 'A database error occurred while processing the request.',
            ]);
        } catch (\Throwable) {
            self::jsonResponse(500, [
                'error' => 'internal_error',
                'message' => 'An unexpected internal error occurred.',
            ]);
        }
    }

    private static function handlePreviewUpload(): void
    {
        $tmpCsv = self::extractUploadedCsvPath();
        $cleanupTmp = false;

        if (is_array($tmpCsv)) {
            [$pathToCsv, $cleanupTmp] = $tmpCsv;
        } else {
            $pathToCsv = $tmpCsv;
        }

        try {
            $engine = self::createEngine();
            $store = PreviewStore::fromEnv();
            $meta = $store->createFromCsvFile($pathToCsv, $engine);

            $page = self::queryInt('page', 1);
            $perPage = self::queryInt('per_page', 50);
            $action = self::queryString('action');
            $reason = self::queryString('reason');
            $search = self::queryString('search');

            $response = $store->queryPreview((string) $meta['token'], $action, $reason, $search, $page, $perPage);
            self::jsonResponse(200, $response);
        } finally {
            if ($cleanupTmp && is_file($pathToCsv)) {
                @unlink($pathToCsv);
            }
        }
    }

    private static function handlePreviewQuery(string $token): void
    {
        $store = PreviewStore::fromEnv();
        $page = self::queryInt('page', 1);
        $perPage = self::queryInt('per_page', 50);
        $action = self::queryString('action');
        $reason = self::queryString('reason');
        $search = self::queryString('search');

        $response = $store->queryPreview($token, $action, $reason, $search, $page, $perPage);
        self::jsonResponse(200, $response);
    }

    private static function handleApply(string $token): void
    {
        $rawBody = file_get_contents('php://input');
        $expectedHash = null;

        if ($rawBody !== false && trim($rawBody) !== '') {
            $decoded = json_decode($rawBody, true);
            if (!is_array($decoded)) {
                throw new HttpException(400, 'invalid_json', 'Request body must be valid JSON.');
            }
            if (isset($decoded['file_hash'])) {
                if (!is_string($decoded['file_hash'])) {
                    throw new HttpException(400, 'invalid_input', 'file_hash must be a string.');
                }
                $expectedHash = $decoded['file_hash'];
            }
        }

        $engine = self::createEngine();
        $store = PreviewStore::fromEnv();
        $result = $store->consumeForApply(
            $token,
            $expectedHash,
            static fn (string $csvPath, string $rejectsPath) => $engine->apply($csvPath, null, $rejectsPath),
        );

        self::jsonResponse(200, $result);
    }

    private static function handleRejectsDownload(string $token): void
    {
        $store = PreviewStore::fromEnv();
        $rejectsPath = $store->getRejectsCsvPath($token);

        http_response_code(200);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="rejects.csv"');
        header('Content-Length: ' . (string) filesize($rejectsPath));

        readfile($rejectsPath);
    }

    /**
     * @return string|array{0: string, 1: bool}
     */
    private static function extractUploadedCsvPath(): string|array
    {
        if (isset($_FILES['file']) && is_array($_FILES['file'])) {
            $file = $_FILES['file'];
            $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($err !== UPLOAD_ERR_OK) {
                throw new HttpException(400, 'upload_error', self::uploadErrorMessage($err));
            }
            $tmpName = (string) ($file['tmp_name'] ?? '');
            if ($tmpName === '' || !is_file($tmpName)) {
                throw new HttpException(400, 'upload_error', 'Uploaded file is missing.');
            }
            if (filesize($tmpName) === 0) {
                throw new HttpException(400, 'invalid_csv', 'Uploaded CSV file is empty.');
            }
            return $tmpName;
        }

        $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
        if (str_contains($contentType, 'text/csv') || str_contains($contentType, 'text/plain')) {
            $raw = file_get_contents('php://input');
            if ($raw === false || trim($raw) === '') {
                throw new HttpException(400, 'invalid_csv', 'CSV request body is empty.');
            }
            $tmp = tempnam(sys_get_temp_dir(), 'raw_csv_');
            if ($tmp === false) {
                throw new \RuntimeException('Failed to create temporary CSV file.');
            }
            file_put_contents($tmp, $raw);
            return [$tmp, true];
        }

        throw new HttpException(400, 'missing_file', "Multipart form field 'file' (or text/csv body) is required.");
    }

    private static function uploadErrorMessage(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Uploaded file exceeds maximum allowed size.',
            UPLOAD_ERR_PARTIAL => 'Uploaded file was only partially received.',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
            default => "File upload failed with error code {$code}.",
        };
    }

    private static function createEngine(): ImportEngine
    {
        $pdo = Connection::create(Config::fromEnv());
        return new ImportEngine(new EnrolmentRepository($pdo));
    }

    private static function requireMethod(string $actual, string $expected): void
    {
        if ($actual !== $expected) {
            throw new HttpException(405, 'method_not_allowed', "Method {$actual} not allowed; expected {$expected}.");
        }
    }

    private static function queryInt(string $key, int $default): int
    {
        if (!isset($_GET[$key]) || $_GET[$key] === '') {
            return $default;
        }
        $val = filter_var($_GET[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($val === false) {
            throw new HttpException(400, 'invalid_query', "Query parameter '{$key}' must be a positive integer.");
        }
        return $val;
    }

    private static function queryString(string $key): ?string
    {
        if (!isset($_GET[$key]) || !is_string($_GET[$key])) {
            return null;
        }
        $trimmed = trim($_GET[$key]);
        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function jsonResponse(int $status, array $payload): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_THROW_ON_ERROR);
    }
}
