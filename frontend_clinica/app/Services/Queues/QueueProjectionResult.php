<?php

namespace App\Services\Queues;

use DateTimeImmutable;

/** A per-appointment result; role presenters must explicitly allow-list fields. */
final readonly class QueueProjectionResult
{
    public const VERSION = 'dynamic-queue-3.0';

    public function __construct(public string $appointment, public string $state, public DateTimeImmutable $capturedAt,
        public QueueObservedTimes $observed, public QueueWaitEstimate $estimate, public ?int $ahead = null,
        public ?int $position = null, public bool $activeBefore = false, public array $quality = [],
        public array $assumptions = [], public ?string $abstention = null, public int $horizonMinutes = 480, public ?string $scheduledAt = null, public ?string $specialty = null, public ?string $capacityType = null, public ?float $nominalDuration = null) {}
}
