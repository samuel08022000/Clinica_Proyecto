<?php

namespace App\Services\Queues;

use DateTimeImmutable;

final readonly class DoctorQueueProjection
{
    /** @param array<string,QueueProjectionResult> $appointments */
    public function __construct(public string $doctor, public string $date, public DateTimeImmutable $capturedAt,
        public array $appointments, public array $counts, public array $forecast, public bool $inconsistent,
        public bool $exclusiveAttention) {}
}
