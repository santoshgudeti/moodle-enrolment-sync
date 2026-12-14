<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class CsvStreamReader
{
    public const array REQUIRED_HEADERS = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];

    /**
     * Streams a CSV file row by row without loading the file into memory.
     *
     * @return \Generator<int, array{0: int, 1: array<string, string>}> Yields [1-based data line, associative row]
     */
    public static function iterate(string $filePath): \Generator
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new CsvException("CSV file does not exist or is not readable: {$filePath}");
        }

        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            throw new CsvException("Unable to open CSV file: {$filePath}");
        }

        try {
            $headerRow = fgetcsv($handle, 0, ',', '"', '');
            if ($headerRow === false || $headerRow === [null]) {
                throw new CsvException('CSV file is empty or missing header row.');
            }

            $headers = self::normalizeHeaders($headerRow);
            self::assertRequiredHeaders($headers);

            $headerCount = count($headers);
            $dataLine = 0;

            while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                // Skip completely blank EOF/newline rows
                if ($row === [null]) {
                    continue;
                }

                $dataLine++;
                $assoc = [];
                for ($i = 0; $i < $headerCount; $i++) {
                    $assoc[$headers[$i]] = isset($row[$i]) ? (string) $row[$i] : '';
                }

                yield [$dataLine, $assoc];
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param array<int, string|null> $rawHeaders
     * @return array<int, string>
     */
    private static function normalizeHeaders(array $rawHeaders): array
    {
        $headers = [];
        foreach ($rawHeaders as $idx => $h) {
            $value = (string) ($h ?? '');
            if ($idx === 0) {
                // Strip UTF-8 BOM if present
                $value = preg_replace('/^\xEF\xBB\xBF/', '', $value) ?? $value;
            }
            $headers[] = strtolower(trim($value));
        }
        return $headers;
    }

    /**
     * @param array<int, string> $headers
     */
    private static function assertRequiredHeaders(array $headers): void
    {
        $counts = array_count_values($headers);
        $duplicates = array_keys(array_filter($counts, static fn (int $c): bool => $c > 1));
        if ($duplicates !== []) {
            throw new CsvException('CSV contains duplicate header column(s): ' . implode(', ', $duplicates));
        }

        $missing = array_diff(self::REQUIRED_HEADERS, $headers);
        if ($missing !== []) {
            throw new CsvException('CSV is missing required header column(s): ' . implode(', ', $missing));
        }
    }
}
