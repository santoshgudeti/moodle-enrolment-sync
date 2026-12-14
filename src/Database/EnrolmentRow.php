<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use DateTimeImmutable;

final readonly class EnrolmentRow
{
    public function __construct(
        public string $email,
        public string $firstName,
        public string $lastName,
        public string $courseCode,
        public string $role,
        public DateTimeImmutable $startsAtUtc,
        public DateTimeImmutable $endsAtUtc,
        public string $status,
        public DateTimeImmutable $sourceUpdatedAtUtc,
    ) {
    }

    public function key(): string
    {
        return $this->email . "\0" . $this->courseCode;
    }

    public function equals(self $other): bool
    {
        return $this->email === $other->email
            && $this->firstName === $other->firstName
            && $this->lastName === $other->lastName
            && $this->courseCode === $other->courseCode
            && $this->role === $other->role
            && $this->startsAtUtc->getTimestamp() === $other->startsAtUtc->getTimestamp()
            && $this->endsAtUtc->getTimestamp() === $other->endsAtUtc->getTimestamp()
            && $this->status === $other->status
            && $this->sourceUpdatedAtUtc->getTimestamp() === $other->sourceUpdatedAtUtc->getTimestamp();
    }
}
