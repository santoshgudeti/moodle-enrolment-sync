<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Database\EnrolmentRepository;
use EnrolmentSync\Import\Action;
use EnrolmentSync\Import\ImportEngine;
use EnrolmentSync\Import\PreviewRow;
use EnrolmentSync\Import\Reason;

final class ImportEngineIntegrationTest extends DatabaseTestCase
{
    private const string HEADER = "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n";

    public function testSampleCsvPreviewAndApply(): void
    {
        $repo = new EnrolmentRepository($this->pdo);
        $engine = new ImportEngine($repo);
        $samplePath = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';

        $rows = [];
        $summary = $engine->preview($samplePath, static function (PreviewRow $r) use (&$rows): void {
            $rows[$r->line] = $r;
        });

        self::assertGreaterThan(10, $summary->totalRows);
        // Line 5 in sample has john@example.com@example.com
        self::assertSame(Action::Skip, $rows[5]->action);
        self::assertSame(Reason::InvalidEmail, $rows[5]->reason);

        // Line 10 in sample has empty last_name
        self::assertSame(Action::Skip, $rows[10]->action);
        self::assertSame(Reason::MissingField, $rows[10]->reason);

        // Lines 15 & 16: user15@example.com (assistant) vs USER15@EXAMPLE.COM (teacher) for ENG120 -> both conflict
        self::assertSame(Action::Conflict, $rows[15]->action);
        self::assertSame(Reason::RoleConflictInFile, $rows[15]->reason);
        self::assertSame(Action::Conflict, $rows[16]->action);
        self::assertSame(Reason::RoleConflictInFile, $rows[16]->reason);

        $rejectsPath = tempnam(sys_get_temp_dir(), 'rejects_');
        self::assertNotFalse($rejectsPath);

        try {
            $applySummary = $engine->apply($samplePath, null, $rejectsPath);
            self::assertSame($summary->created, $applySummary->created);
            self::assertFileExists($rejectsPath);
            $rejectLines = file($rejectsPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            self::assertIsArray($rejectLines);
            self::assertGreaterThan(1, count($rejectLines));

            // Second import of the exact same file must produce 0 creates and 0 updates
            $secondSummary = $engine->preview($samplePath);
            self::assertSame(0, $secondSummary->created);
            self::assertSame(0, $secondSummary->updated);
            self::assertSame($applySummary->created, $secondSummary->unchanged);
        } finally {
            @unlink($rejectsPath);
        }
    }

    public function testInvalidRowDoesNotParticipateInInFileConflictOrDuplicateChecks(): void
    {
        $csv = self::HEADER
            . "a@example.com,Linh,,CS101,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n"
            . "a@example.com,Linh,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n";

        $rows = $this->runPreviewOnString($csv);
        self::assertSame(Action::Skip, $rows[1]->action);
        self::assertSame(Reason::MissingField, $rows[1]->reason);
        // Line 2 is valid and NOT a conflict because line 1 failed validation
        self::assertSame(Action::Create, $rows[2]->action);
        self::assertSame(Reason::Ok, $rows[2]->reason);
    }

    public function testDuplicateAndStaleInFilePrecedence(): void
    {
        $csv = self::HEADER
            . "a@example.com,Linh,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-15T08:00:00\n"
            . "a@example.com,Linh,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,suspended,2026-02-20T08:00:00\n"
            . "a@example.com,Linh,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,suspended,2026-02-10T08:00:00\n";

        $rows = $this->runPreviewOnString($csv);
        // First occurrence wins
        self::assertSame(Action::Create, $rows[1]->action);
        self::assertSame(Reason::Ok, $rows[1]->reason);
        // Line 2 has newer/equal timestamp -> duplicate_in_file
        self::assertSame(Action::Skip, $rows[2]->action);
        self::assertSame(Reason::DuplicateInFile, $rows[2]->reason);
        // Line 3 has older timestamp -> stale_source
        self::assertSame(Action::Skip, $rows[3]->action);
        self::assertSame(Reason::StaleSource, $rows[3]->reason);
    }

    public function testThreeRowTimestampScenarioComparesAgainstWinningFirstOccurrence(): void
    {
        // Row 1: 10:00 (wins), Row 2: 12:00 (skipped as duplicate), Row 3: 11:00 (>= Row 1's 10:00 -> duplicate_in_file)
        $csv = self::HEADER
            . "a@example.com,Linh,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-15T10:00:00\n"
            . "a@example.com,Linh,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-15T12:00:00\n"
            . "a@example.com,Linh,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-15T11:00:00\n";

        $rows = $this->runPreviewOnString($csv);
        self::assertSame(Action::Create, $rows[1]->action);
        self::assertSame(Reason::Ok, $rows[1]->reason);
        self::assertSame(Action::Skip, $rows[2]->action);
        self::assertSame(Reason::DuplicateInFile, $rows[2]->reason);
        self::assertSame(Action::Skip, $rows[3]->action);
        self::assertSame(Reason::DuplicateInFile, $rows[3]->reason);
    }

    public function testStaleAgainstDatabaseIsSkippedOnPreview(): void
    {
        $repo = new EnrolmentRepository($this->pdo);
        $engine = new ImportEngine($repo);

        $newerCsv = tempnam(sys_get_temp_dir(), 'newer_');
        $olderCsv = tempnam(sys_get_temp_dir(), 'older_');
        self::assertNotFalse($newerCsv);
        self::assertNotFalse($olderCsv);

        file_put_contents($newerCsv, self::HEADER . "a@example.com,Linh,Doe,CS101,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-20T08:00:00\n");
        file_put_contents($olderCsv, self::HEADER . "a@example.com,Linh,Doe,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,suspended,2026-02-10T08:00:00\n");

        try {
            $engine->apply($newerCsv);
            $preview = [];
            $engine->preview($olderCsv, static function (PreviewRow $r) use (&$preview): void {
                $preview[$r->line] = $r;
            });
            self::assertSame(Action::Skip, $preview[1]->action);
            self::assertSame(Reason::StaleSource, $preview[1]->reason);
        } finally {
            @unlink($newerCsv);
            @unlink($olderCsv);
        }
    }

    public function testStreams200kRowsUnder128MMemoryLimit(): void
    {
        $tmpCsv = tempnam(sys_get_temp_dir(), 'csv_200k_');
        self::assertNotFalse($tmpCsv);

        $fp = fopen($tmpCsv, 'wb');
        self::assertNotFalse($fp);
        fwrite($fp, self::HEADER);
        for ($i = 1; $i <= 200_000; $i++) {
            fwrite($fp, "user{$i}@example.com,First{$i},Last{$i},CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n");
        }
        fclose($fp);

        // Execute preview in an isolated PHP subprocess strictly capped at memory_limit=128M
        $script = <<<'PHP'
            require '/app/vendor/autoload.php';
            $pdo = \EnrolmentSync\Database\Connection::create(\EnrolmentSync\Database\Config::fromEnv());
            $engine = new \EnrolmentSync\Import\ImportEngine(new \EnrolmentSync\Database\EnrolmentRepository($pdo));
            $summary = $engine->preview($argv[1]);
            echo json_encode([
                'total' => $summary->totalRows,
                'created' => $summary->created,
                'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
            ]);
        PHP;

        try {
            $cmd = sprintf(
                'php -d memory_limit=128M -r %s %s',
                escapeshellarg($script),
                escapeshellarg($tmpCsv),
            );
            $output = shell_exec($cmd);
            self::assertIsString($output);
            $data = json_decode($output, true);
            self::assertIsArray($data);
            self::assertSame(200_000, $data['total']);
            self::assertSame(200_000, $data['created']);
            self::assertLessThan(128.0, (float) $data['peak_mb']);
        } finally {
            @unlink($tmpCsv);
        }
    }

    /**
     * @return array<int, PreviewRow>
     */
    private function runPreviewOnString(string $csvContent): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'csv_str_');
        self::assertNotFalse($tmp);
        file_put_contents($tmp, $csvContent);

        try {
            $engine = new ImportEngine(new EnrolmentRepository($this->pdo));
            $rows = [];
            $engine->preview($tmp, static function (PreviewRow $r) use (&$rows): void {
                $rows[$r->line] = $r;
            });
            return $rows;
        } finally {
            @unlink($tmp);
        }
    }
}
