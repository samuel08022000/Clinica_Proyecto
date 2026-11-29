<?php

namespace App\Services\Queues;

/** Bounds describe unvalidated scenarios, never a calibrated coverage interval. */
final readonly class QueueWaitEstimate
{
    public function __construct(public string $status = 'insuficiente', public ?float $remaining = null,
        public ?float $lower = null, public ?float $upper = null, public ?string $projectedStart = null,
        public ?string $projectedFinish = null, public string $source = 'no_disponible',
        public int $observations = 0, public ?string $reason = null) {}
}
