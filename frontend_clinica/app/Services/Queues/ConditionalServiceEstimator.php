<?php

namespace App\Services\Queues;

/** Empirical residual S-e | S>e. No zero residual inferred from passing the nominal mean. */
final class ConditionalServiceEstimator
{
    public function __construct(private DurationStatisticsService $statistics = new DurationStatisticsService) {}

    public function estimate(array $samples, float $elapsed, int $minimum = 30, int $minimumTail = 5): array
    {
        if (! is_finite($elapsed) || $elapsed < 0) {
            throw new \InvalidArgumentException('Tiempo transcurrido inválido.');
        }
        $samples = array_values(array_filter($samples, fn ($s) => is_numeric($s) && is_finite((float) $s) && $s > 0));
        $tail = array_values(array_map(fn ($s) => $s - $elapsed, array_filter($samples, fn ($s) => $s > $elapsed)));
        $empty = ['status' => 'insuficiente', 'mean' => null, 'low' => null, 'high' => null, 'n' => count($samples), 'tail_n' => count($tail),
            'source' => 'residual_empirico_no_calibrado', 'reason' => 'Cola de duración insuficiente; tiempo restante no disponible.'];
        if (count($samples) < max(2, $minimum) || count($tail) < max(2, $minimumTail)) {
            return $empty;
        }
        $s = $this->statistics->describe($tail);

        return array_replace($empty, ['status' => 'orientativo', 'mean' => $s['media'],
            'low' => min($s['media'], $this->statistics->percentile($tail, .1)),
            'high' => max($s['media'], $s['p90']), 'reason' => null]);
    }
}
