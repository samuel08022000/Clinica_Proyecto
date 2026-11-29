<?php

namespace App\Services\Queues;

/** Pure scoring; all errors are prediction minus outcome in the named target's units. */
final class PredictionEvaluationMetrics
{
    public function summarize(array $cases, string $prediction = 'prediction', string $outcome = 'outcome'): array
    {
        $errors = $widths = [];
        $covered = $rangeCount = $eligible = $abstained = $censored = 0;
        $reasons = [];
        foreach ($cases as $case) {
            if (! ($case['eligible'] ?? true)) {
                continue;
            }
            $eligible++;
            $p = $case[$prediction] ?? null;
            $y = $case[$outcome] ?? null;
            if (! $this->finite($p)) {
                $abstained++;
                $reason = $case['reason'] ?? 'estimacion_no_emitida';
                $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
            }
            if (! $this->finite($y)) {
                $censored++;

                continue;
            }
            if ($this->finite($p)) {
                $errors[] = $p - $y;
            }
            // Range scoring applies only to the remaining-wait target, never positions or starts.
            $lo = $case['lower'] ?? null;
            $hi = $case['upper'] ?? null;
            if ($prediction === 'prediction' && $this->finite($p) && $this->finite($lo) && $this->finite($hi) && $hi >= $lo) {
                $rangeCount++;
                $widths[] = $hi - $lo;
                $covered += (int) ($lo <= $y && $y <= $hi);
            }
        }
        $n = count($errors);

        return ['eligible' => $eligible, 'comparable' => $n, 'without_outcome' => $censored,
            'abstained' => $abstained, 'abstention_percent' => $eligible ? 100 * $abstained / $eligible : null,
            'abstention_reasons' => $reasons,
            'mae' => $n ? array_sum(array_map(abs(...), $errors)) / $n : null,
            'rmse' => $n ? sqrt(array_sum(array_map(fn ($e) => $e ** 2, $errors)) / $n) : null,
            'bias' => $n ? array_sum($errors) / $n : null, 'range_count' => $rangeCount,
            'coverage_percent' => $rangeCount ? 100 * $covered / $rangeCount : null,
            'mean_width' => $rangeCount ? array_sum($widths) / $rangeCount : null];
    }

    private function finite(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value);
    }
}
