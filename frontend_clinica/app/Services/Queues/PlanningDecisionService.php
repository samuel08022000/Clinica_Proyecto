<?php

namespace App\Services\Queues;

use InvalidArgumentException;

/** Scenario preferences only. Selection never applies a proposal or establishes institutional weights. */
final class PlanningDecisionService
{
    public function choose(array $plans, string $objective = 'equilibrio'): array
    {
        $orders = ['espera' => ['espera_p90', 'no_atendidos', 'sobretiempo', 'ocioso'],
            'cobertura' => ['no_atendidos', 'sobretiempo', 'espera_p90', 'ocioso'],
            'sobretiempo' => ['sobretiempo', 'no_atendidos', 'espera_p90', 'ocioso'],
            'equilibrio' => ['no_atendidos', 'espera_p90', 'sobretiempo', 'ocioso']];
        if (! isset($orders[$objective])) {
            throw new InvalidArgumentException('Objetivo de escenario no reconocido.');
        }
        $feasible = array_values(array_filter($plans, fn ($p) => $p['cumple_restricciones']));
        $candidates = array_values(array_filter($feasible, function ($p) use ($orders, $objective) {
            if (! $p['pareto']) {
                return false;
            }
            foreach ($orders[$objective] as $metric) {
                $v = $p['metricas'][$metric] ?? null;
                if (! is_numeric($v) || ! is_finite((float) $v)) {
                    return false;
                }
            }

            return true;
        }));
        if (! $candidates) {
            return ['estado' => $feasible ? 'sin_metricas_comparables' : 'ninguna_factible', 'principal' => null,
                'objetivo' => $objective, 'orden' => [], 'criterio' => 'No existe una alternativa evaluable que cumpla las metas elegidas; ajusta el escenario sin reducir tiempos clínicos automáticamente.'];
        }
        $extremes = [];
        foreach (['espera_p90', 'no_atendidos', 'sobretiempo'] as $metric) {
            $values = array_column(array_column($candidates, 'metricas'), $metric);
            $extremes[$metric] = [min($values), max($values)];
        }
        $rank = [];
        foreach ($candidates as $p) {
            $score = 0.0;
            foreach ($extremes as $metric => [$lo, $hi]) {
                $score = max($score, $hi > $lo ? ($p['metricas'][$metric] - $lo) / ($hi - $lo) : 0);
            }
            $key = $objective === 'equilibrio' ? [$score] : [];
            foreach ($orders[$objective] as $metric) {
                $key[] = $p['metricas'][$metric];
            }
            $key[] = $p['id'];
            $rank[] = ['id' => $p['id'], 'key' => $key, 'score' => $objective === 'equilibrio' ? $score : null];
        }
        usort($rank, fn ($a, $b) => $a['key'] <=> $b['key']);

        return ['estado' => 'destacada_para_objetivo', 'principal' => $rank[0]['id'], 'objetivo' => $objective,
            'orden' => array_column($rank, 'id'), 'puntuaciones_escenario' => array_column($rank, 'score', 'id'),
            'criterio' => $objective === 'equilibrio'
                ? 'Entre propuestas factibles no dominadas, minimiza la mayor pérdida normalizada en P90, no atendidos y sobretiempo. Normalización relativa a estas alternativas; desempate por cobertura, espera, sobretiempo y ociosidad. No es un óptimo universal ni una ponderación institucional.'
                : 'Entre propuestas factibles no dominadas, orden lexicográfico: '.implode(', ', $orders[$objective]).'. Es una preferencia explícita del escenario, no una orden clínica.',
            'aplicada' => false];
    }

    public function changes(array $base, array $candidate): array
    {
        $result = [];
        foreach (['espera_media', 'espera_p90', 'sobretiempo'] as $metric) {
            $a = $base[$metric] ?? null;
            $b = $candidate[$metric] ?? null;
            $valid = $a !== null && $b !== null && is_finite((float) $a) && is_finite((float) $b);
            $result[$metric] = ['diferencia_absoluta' => $valid ? $b - $a : null,
                'reduccion_porcentaje' => $valid && $a > 0 ? 100 * ($a - $b) / $a : null];
        }
        $result['variacion_atendidos'] = isset($base['atendidos'], $candidate['atendidos']) ? $candidate['atendidos'] - $base['atendidos'] : null;
        $result['variacion_capacidad'] = isset($base['capacidad'], $candidate['capacidad']) ? $candidate['capacidad'] - $base['capacidad'] : null;

        return $result;
    }
}
