<?php

namespace App\Services\Queues;

final readonly class QueueObservedTimes
{
    public function __construct(public ?string $arrival, public ?string $start, public ?string $finish,
        public ?float $elapsed, public ?float $waitingCurrent, public ?float $waitingCompleted,
        public ?float $serviceCurrent, public ?float $serviceCompleted, public ?float $totalCompleted,
        public ?float $delay, public ?float $arrivalDeviation) {}
}
