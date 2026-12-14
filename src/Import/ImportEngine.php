<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Database\EnrolmentRepository;
use EnrolmentSync\Database\EnrolmentRow;

final class ImportEngine
{
    private const int CHUNK_SIZE = 500;
    private const int TS_OFFSET = 10_000_000_000;

    private const array ROLE_TO_INT = [
        'student' => 0,
        'teacher' => 1,
        'assistant' => 2,
    ];

    public function __construct(
        private readonly EnrolmentRepository $repository,
    ) {
    }

    /**
     * Streams a dry-run diff preview without modifying the database.
     *
     * @param null|callable(PreviewRow): void $onRow
     */
    public function preview(string $filePath, ?callable $onRow = null): ImportSummary
    {
        $inFileIndex = $this->buildInFileIndex($filePath);
        $summary = new ImportSummary();

        foreach ($this->streamClassifiedChunks($filePath, $inFileIndex) as $previewRow) {
            $summary->record($previewRow->action);
            if ($onRow !== null) {
                $onRow($previewRow);
            }
        }

        return $summary;
    }

    /**
     * Streams preview classification and applies valid winning rows inside a single
     * advisory-locked transaction. Optionally writes skipped/conflicted rows to $rejectsCsvPath.
     *
     * @param null|callable(PreviewRow): void $onRow
     */
    public function apply(
        string $filePath,
        ?callable $onRow = null,
        ?string $rejectsCsvPath = null,
    ): ImportSummary {
        $inFileIndex = $this->buildInFileIndex($filePath);
        $summary = new ImportSummary();

        $rejectHandle = null;
        if ($rejectsCsvPath !== null) {
            $rejectHandle = @fopen($rejectsCsvPath, 'wb');
            if ($rejectHandle === false) {
                throw new CsvException("Unable to open rejects CSV for writing: {$rejectsCsvPath}");
            }
            fputcsv($rejectHandle, array_merge(['line', 'action', 'reason'], CsvStreamReader::REQUIRED_HEADERS), ',', '"', '');
        }

        try {
            $rowGenerator = (function () use ($filePath, $inFileIndex, $summary, $onRow, $rejectHandle): \Generator {
                foreach ($this->streamClassifiedChunks($filePath, $inFileIndex) as $previewRow) {
                    $summary->record($previewRow->action);

                    if ($onRow !== null) {
                        $onRow($previewRow);
                    }

                    if ($rejectHandle !== null && ($previewRow->action === Action::Skip || $previewRow->action === Action::Conflict)) {
                        $csvRow = [
                            (string) $previewRow->line,
                            $previewRow->action->value,
                            $previewRow->reason->value,
                        ];
                        foreach (CsvStreamReader::REQUIRED_HEADERS as $col) {
                            $csvRow[] = $previewRow->raw[$col] ?? '';
                        }
                        fputcsv($rejectHandle, $csvRow, ',', '"', '');
                    }

                    if (($previewRow->action === Action::Create || $previewRow->action === Action::Update) && $previewRow->enrolment !== null) {
                        yield $previewRow->enrolment;
                    }
                }
            })();

            $this->repository->applySync($rowGenerator, self::CHUNK_SIZE);
        } finally {
            if ($rejectHandle !== null) {
                fclose($rejectHandle);
            }
        }

        return $summary;
    }

    /**
     * Pass 1: Build a compact bit-packed index for valid rows only.
     * Invalid rows do not participate in duplicate, stale, or role-conflict checks.
     *
     * Bit layout (62 bits in 64-bit signed int):
     * - bits 0..23:  first_line (24 bits)
     * - bits 24..25: role_code (2 bits)
     * - bit 26:      role_conflict_flag (1 bit)
     * - bits 27..61: source_ts + TS_OFFSET (35 bits)
     *
     * @return array<string, int>
     */
    private function buildInFileIndex(string $filePath): array
    {
        $index = [];

        foreach (CsvStreamReader::iterate($filePath) as [$line, $raw]) {
            $validated = RowValidator::validate($raw);
            if ($validated instanceof Reason) {
                continue;
            }

            $key = $validated->key();
            $roleInt = self::ROLE_TO_INT[$validated->role];

            if (!isset($index[$key])) {
                $ts = $validated->sourceUpdatedAtUtc->getTimestamp() + self::TS_OFFSET;
                $index[$key] = self::packMeta($line, $roleInt, 0, $ts);
                continue;
            }

            $packed = $index[$key];
            $firstRole = ($packed >> 24) & 0x3;
            $conflict = ($packed >> 26) & 0x1;

            if ($conflict === 0 && $firstRole !== $roleInt) {
                $index[$key] = $packed | (1 << 26);
            }
        }

        return $index;
    }

    /**
     * Pass 2: Stream CSV in bounded chunks, classify against in-file index + DB state,
     * and yield PreviewRow objects in exact 1-based data line order.
     *
     * @param array<string, int> $inFileIndex
     * @return \Generator<int, PreviewRow>
     */
    private function streamClassifiedChunks(string $filePath, array $inFileIndex): \Generator
    {
        $buffer = [];

        foreach (CsvStreamReader::iterate($filePath) as [$line, $raw]) {
            $buffer[] = [$line, $raw];
            if (count($buffer) >= self::CHUNK_SIZE) {
                yield from $this->classifyChunk($buffer, $inFileIndex);
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            yield from $this->classifyChunk($buffer, $inFileIndex);
        }
    }

    /**
     * @param array<int, array{0: int, 1: array<string, string>}> $chunk
     * @param array<string, int> $inFileIndex
     * @return \Generator<int, PreviewRow>
     */
    private function classifyChunk(array $chunk, array $inFileIndex): \Generator
    {
        $preClassified = [];
        $winnerKeys = [];

        foreach ($chunk as [$line, $raw]) {
            $validated = RowValidator::validate($raw);
            if ($validated instanceof Reason) {
                $preClassified[] = new PreviewRow($line, Action::Skip, $validated, $raw, null);
                continue;
            }

            $key = $validated->key();
            $packed = $inFileIndex[$key];
            $firstLine = $packed & 0xFFFFFF;
            $conflict = ($packed >> 26) & 0x1;
            $firstTs = (($packed >> 27) & 0x7FFFFFFFF) - self::TS_OFFSET;

            if ($conflict === 1) {
                $preClassified[] = new PreviewRow($line, Action::Conflict, Reason::RoleConflictInFile, $raw, $validated);
                continue;
            }

            if ($line > $firstLine) {
                $incomingTs = $validated->sourceUpdatedAtUtc->getTimestamp();
                $reason = $incomingTs < $firstTs ? Reason::StaleSource : Reason::DuplicateInFile;
                $preClassified[] = new PreviewRow($line, Action::Skip, $reason, $raw, $validated);
                continue;
            }

            // Winning row for this key in the file: needs DB comparison
            $winnerKeys[] = [$validated->email, $validated->courseCode];
            $preClassified[] = [$line, $raw, $validated];
        }

        $existingMap = $winnerKeys !== [] ? $this->repository->fetchByKeys($winnerKeys, count($winnerKeys)) : [];

        foreach ($preClassified as $item) {
            if ($item instanceof PreviewRow) {
                yield $item;
                continue;
            }

            /** @var array{0: int, 1: array<string, string>, 2: EnrolmentRow} $item */
            [$line, $raw, $enrolment] = $item;
            $existing = $existingMap[$enrolment->key()] ?? null;

            if ($existing === null) {
                yield new PreviewRow($line, Action::Create, Reason::Ok, $raw, $enrolment);
                continue;
            }

            if ($enrolment->sourceUpdatedAtUtc < $existing->sourceUpdatedAtUtc) {
                yield new PreviewRow($line, Action::Skip, Reason::StaleSource, $raw, $enrolment);
                continue;
            }

            if ($enrolment->equals($existing)) {
                yield new PreviewRow($line, Action::Unchanged, Reason::Ok, $raw, $enrolment);
                continue;
            }

            yield new PreviewRow($line, Action::Update, Reason::Ok, $raw, $enrolment);
        }
    }

    private static function packMeta(int $line, int $roleInt, int $conflict, int $tsWithOffset): int
    {
        return ($line & 0xFFFFFF)
            | (($roleInt & 0x3) << 24)
            | (($conflict & 0x1) << 26)
            | (($tsWithOffset & 0x7FFFFFFFF) << 27);
    }
}
