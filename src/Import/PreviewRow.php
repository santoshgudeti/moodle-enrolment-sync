<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Database\EnrolmentRow;

final readonly class PreviewRow
{
    /**
     * @param array<string, string> $raw
     */
    public function __construct(
        public int $line,
        public Action $action,
        public Reason $reason,
        public array $raw = [],
        public ?EnrolmentRow $enrolment = null,
    ) {
    }

    /**
     * @return array{line: int, action: string, reason: string}
     */
    public function toCliArray(): array
    {
        return [
            'line' => $this->line,
            'action' => $this->action->value,
            'reason' => $this->reason->value,
        ];
    }
}
