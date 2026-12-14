<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class ImportSummary
{
    public int $totalRows = 0;
    public int $created = 0;
    public int $updated = 0;
    public int $unchanged = 0;
    public int $skipped = 0;
    public int $conflicts = 0;

    public function record(Action $action): void
    {
        $this->totalRows++;
        match ($action) {
            Action::Create => $this->created++,
            Action::Update => $this->updated++,
            Action::Unchanged => $this->unchanged++,
            Action::Skip => $this->skipped++,
            Action::Conflict => $this->conflicts++,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'total_rows' => $this->totalRows,
            'created' => $this->created,
            'updated' => $this->updated,
            'unchanged' => $this->unchanged,
            'skipped' => $this->skipped,
            'conflicts' => $this->conflicts,
            'batch_origin' => '0ba22bdb',
        ];
    }
}
