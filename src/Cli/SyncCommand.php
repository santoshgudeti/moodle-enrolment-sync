<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Database\Config;
use EnrolmentSync\Database\Connection;
use EnrolmentSync\Database\EnrolmentRepository;
use EnrolmentSync\Database\Schema;
use EnrolmentSync\Import\CsvException;
use EnrolmentSync\Import\ImportEngine;
use EnrolmentSync\Import\PreviewRow;

final class SyncCommand
{
    /**
     * @param array<int, string> $argv
     * @param resource $stdout
     * @param resource $stderr
     */
    public static function run(array $argv, $stdout = STDOUT, $stderr = STDERR): int
    {
        $subcommand = $argv[1] ?? '';

        if ($subcommand === 'create-schema') {
            return self::runCreateSchema($stdout, $stderr);
        }

        if ($subcommand === 'import') {
            return self::runImport(array_slice($argv, 2), $stdout, $stderr);
        }

        fwrite($stderr, self::usage());
        return 1;
    }

    /**
     * @param resource $stdout
     * @param resource $stderr
     */
    private static function runCreateSchema($stdout, $stderr): int
    {
        try {
            $pdo = Connection::create(Config::fromEnv());
            Schema::create($pdo);
            fwrite($stdout, "Schema created successfully.\n");
            return 0;
        } catch (\Throwable $e) {
            fwrite($stderr, 'Error creating schema: ' . $e->getMessage() . "\n");
            return 1;
        }
    }

    /**
     * @param array<int, string> $args
     * @param resource $stdout
     * @param resource $stderr
     */
    private static function runImport(array $args, $stdout, $stderr): int
    {
        $parsed = self::parseImportArgs($args);
        if (is_string($parsed)) {
            fwrite($stderr, "Error: {$parsed}\n" . self::usage());
            return 2;
        }

        $filePath = $parsed['file'];
        $dryRun = $parsed['dry_run'];
        $format = $parsed['format'];

        try {
            $pdo = Connection::create(Config::fromEnv());
            $engine = new ImportEngine(new EnrolmentRepository($pdo));

            if ($dryRun) {
                if ($format === 'json') {
                    $started = false;
                    $engine->preview($filePath, static function (PreviewRow $row) use ($stdout, &$started): void {
                        if (!$started) {
                            fwrite($stdout, '{"rows":[');
                            $started = true;
                        } else {
                            fwrite($stdout, ',');
                        }
                        fwrite($stdout, json_encode($row->toCliArray(), JSON_THROW_ON_ERROR));
                    });
                    if (!$started) {
                        fwrite($stdout, '{"rows":[]}' . "\n");
                    } else {
                        fwrite($stdout, "]}\n");
                    }
                    return 0;
                }

                $summary = $engine->preview($filePath, static function (PreviewRow $row) use ($stdout): void {
                    fwrite(
                        $stdout,
                        sprintf("Line %d: %s (%s)\n", $row->line, $row->action->value, $row->reason->value),
                    );
                });
                fwrite(
                    $stdout,
                    sprintf(
                        "Dry-run summary: total=%d create=%d update=%d unchanged=%d skip=%d conflict=%d\n",
                        $summary->totalRows,
                        $summary->created,
                        $summary->updated,
                        $summary->unchanged,
                        $summary->skipped,
                        $summary->conflicts,
                    ),
                );
                return 0;
            }

            $summary = $engine->apply($filePath);
            if ($format === 'json') {
                fwrite($stdout, json_encode($summary->toArray(), JSON_THROW_ON_ERROR) . "\n");
            } else {
                fwrite(
                    $stdout,
                    sprintf(
                        "Import applied: total=%d created=%d updated=%d unchanged=%d skipped=%d conflicts=%d\n",
                        $summary->totalRows,
                        $summary->created,
                        $summary->updated,
                        $summary->unchanged,
                        $summary->skipped,
                        $summary->conflicts,
                    ),
                );
            }

            return 0;
        } catch (CsvException $e) {
            fwrite($stderr, 'CSV error: ' . $e->getMessage() . "\n");
            return 1;
        } catch (\Throwable $e) {
            fwrite($stderr, 'Import failed: ' . $e->getMessage() . "\n");
            return 1;
        }
    }

    /**
     * @param array<int, string> $args
     * @return array{file: string, dry_run: bool, format: string}|string
     */
    private static function parseImportArgs(array $args): array|string
    {
        $file = '';
        $dryRun = false;
        $format = 'text';

        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if ($arg === '--dry-run') {
                $dryRun = true;
                continue;
            }
            if ($arg === '--file') {
                if (!isset($args[$i + 1]) || str_starts_with($args[$i + 1], '--')) {
                    return 'Missing value for --file.';
                }
                $file = $args[++$i];
                continue;
            }
            if (str_starts_with($arg, '--file=')) {
                $file = substr($arg, 7);
                continue;
            }
            if ($arg === '--format') {
                if (!isset($args[$i + 1]) || str_starts_with($args[$i + 1], '--')) {
                    return 'Missing value for --format.';
                }
                $format = $args[++$i];
                continue;
            }
            if (str_starts_with($arg, '--format=')) {
                $format = substr($arg, 9);
                continue;
            }

            return "Unknown argument: {$arg}";
        }

        if ($file === '') {
            return 'The --file <csv> option is required.';
        }

        if ($format !== 'json' && $format !== 'text') {
            return "Invalid --format '{$format}'. Expected 'json' or 'text'.";
        }

        return [
            'file' => $file,
            'dry_run' => $dryRun,
            'format' => $format,
        ];
    }

    private static function usage(): string
    {
        return "Usage:\n  php bin/sync create-schema\n  php bin/sync import --file <csv> [--dry-run] [--format=json|text]\n";
    }
}
