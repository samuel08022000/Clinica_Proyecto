<?php

namespace App\Services\Queues;

/** Strict role projections: patient serialization never includes raw queues, foreign codes or instants. */
final class QueueEstimatePresenter
{
    public function patient(QueueProjectionResult $r): array
    {
        $range = $r->estimate->lower !== null && $r->estimate->upper !== null && $r->estimate->upper > $r->estimate->lower;
        $waiting = in_array($r->state, ['En Espera', 'Admitido anticipadamente'], true);

        return ['appointment' => $r->appointment, 'state' => $r->state, 'captured_at' => $r->capturedAt->format('Y-m-d\TH:i:s.uP'),
            'scheduled_at' => $r->scheduledAt, 'model_version' => QueueProjectionResult::VERSION, 'age_seconds' => 0, 'observed' => get_object_vars($r->observed),
            'ahead' => $r->ahead, 'position' => $r->position, 'active_before' => $r->activeBefore,
            'estimate' => ['status' => $waiting && ! $range ? 'insuficiente' : $r->estimate->status, 'remaining' => $range ? $r->estimate->remaining : null,
                'lower' => $range ? $r->estimate->lower : null, 'upper' => $range ? $r->estimate->upper : null, 'source' => $r->estimate->source,
                'observations' => $r->estimate->observations, 'calibration' => 'no_calibrado', 'range_kind' => 'escenarios_orientativos_sin_cobertura_validada'],
            'quality' => $r->quality, 'assumptions' => $r->assumptions, 'abstention' => $r->state === 'Inconsistente' ? 'Hay marcas temporales incoherentes; las estimaciones afectadas no están disponibles.' : ($waiting && ! $range ? 'No hay información suficiente para estimar el tiempo restante.' : null), 'horizon_minutes' => $r->horizonMinutes];
    }

    public function staff(array $capture): array
    {
        $admin = $capture['role'] === 'ROL004';
        $doctors = [];
        foreach ($capture['snapshots'] as $s) {
            $rows = [];
            if (! $admin) {
                foreach ($s->appointments as $r) {
                    if (($capture['specialty'] ?? null) !== null && $r->specialty !== $capture['specialty']) {
                        continue;
                    }
                    $a = $this->patient($r);
                    $a['specialty'] = $r->specialty;
                    $a['capacity_type'] = $r->capacityType;
                    $a['nominal_duration'] = $r->nominalDuration;
                    $a['abstention'] = $r->abstention;
                    $a['estimate']['remaining'] = $r->estimate->remaining;
                    $a['estimate']['projected_start'] = $r->estimate->projectedStart;
                    $a['estimate']['projected_finish'] = $r->estimate->projectedFinish;
                    $a['estimate']['status'] = $r->estimate->status;
                    $rows[] = $a;
                }
            }
            $doctors[] = ['doctor' => $s->doctor, 'name' => $capture['names'][$s->doctor] ?? $s->doctor, 'date' => $s->date,
                'counts' => $s->counts, 'forecast' => $s->forecast, 'inconsistent' => $s->inconsistent,
                'exclusive_attention' => $s->exclusiveAttention, 'appointments' => $rows];
        }

        return ['captured_at' => $capture['captured_at']->format('Y-m-d\TH:i:s.uP'), 'model_version' => QueueProjectionResult::VERSION,
            'specialties' => $capture['specialties'] ?? [], 'role' => $capture['role'], 'doctors' => $doctors, 'exclusive_attention' => $capture['exclusive_attention'],
            'scope' => 'Recurso físico completo; todas sus especialidades. No se suman retrasos individuales.'];
    }
}
