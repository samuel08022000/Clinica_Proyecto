<?php

namespace App\Services\Queues;

use DateTimeImmutable;
use InvalidArgumentException;

/** Controlled event ledger; ordinary current-state rows alone cannot establish historical knowledge. */
final readonly class QueueEvaluationInput
{
    /**
     * appointments: ordinary queue fields + known_at and explicit cancellation/reprogramming/no-show timestamps.
     * calendars: doctor|date => known_at, available, blocks, protected, version.
     * history: completed rows; only F<=capture is eligible for training.
     *
     * @param  list<DateTimeImmutable>  $captures
     */
    public function __construct(public array $appointments, public array $history, public array $captures,
        public array $calendars, public DateTimeImmutable $outcomeCutoff, public string $source = 'synthetic',
        public array $horizonCuts = [15, 30, 60], public int $minimumObservations = 30,
        public int $minimumDays = 5, public int $minimumTail = 5)
    {
        if (! in_array($source, ['synthetic', 'reconstructible_retrospective'], true)
            || count($appointments) > 500 || count($history) > 5000 || count($captures) > 100
            || $minimumObservations < 2 || $minimumDays < 1 || $minimumTail < 2) {
            throw new InvalidArgumentException('Evaluación fuera de presupuesto o sin procedencia explícita.');
        }
        $previous = 0;
        foreach ($horizonCuts as $cut) {
            if (! is_numeric($cut) || ! is_finite((float) $cut) || $cut <= $previous) {
                throw new InvalidArgumentException('Horizontes deben ser finitos, positivos y crecientes.');
            }
            $previous = $cut;
        }
        foreach ($captures as $capture) {
            if (! $capture instanceof DateTimeImmutable || $capture > $outcomeCutoff) {
                throw new InvalidArgumentException('Captura inválida o posterior al cierre de evaluación.');
            }
        }
    }
}
