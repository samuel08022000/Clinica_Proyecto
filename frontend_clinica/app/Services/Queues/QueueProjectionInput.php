<?php

namespace App\Services\Queues;

use DateTimeImmutable;
use InvalidArgumentException;

/** Server-authorized snapshot only. Coordinates in calendars are local minutes, intervals [a,b). */
final readonly class QueueProjectionInput
{
    /** @param list<array<string,mixed>> $appointments @param array<string,array{samples:array,days:int}> $history */
    public function __construct(public string $doctor, public string $date, public DateTimeImmutable $capturedAt,
        public array $appointments, public array $available, public array $blocks = [],
        public array $protected = [], public array $history = [], public bool $projectionsEnabled = false,
        public bool $exclusiveAttention = false, public float $waitTarget = 30, public int $maximumHorizon = 480, public int $minimumObservations = 30, public int $minimumDays = 5, public int $minimumTail = 5)
    {
        if ($minimumObservations < 2 || $minimumDays < 1 || $minimumTail < 2 || count($appointments) > 500 || $maximumHorizon < 1 || $maximumHorizon > 1440 || ! is_finite($waitTarget) || $waitTarget < 0) {
            throw new InvalidArgumentException('Presupuesto de captura excedido.');
        }
    }
}
