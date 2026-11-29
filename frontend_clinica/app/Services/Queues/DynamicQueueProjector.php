<?php

namespace App\Services\Queues;

use DateTimeImmutable;
use DateTimeZone;

/** Pure, bounded Lindley projection. Sorting is a scenario assumption, not a clinical instruction. */
final class DynamicQueueProjector
{
    public function __construct(private DurationStatisticsService $statistics = new DurationStatisticsService,
        private ResourceCalendarService $calendar = new ResourceCalendarService,
        private ConditionalServiceEstimator $conditional = new ConditionalServiceEstimator) {}

    public function project(QueueProjectionInput $in): DoctorQueueProjection
    {
        $t = $in->capturedAt->setTimezone(new DateTimeZone('America/La_Paz'));
        $epoch = (float) $t->format('U.u');
        $midnight = (new DateTimeImmutable($in->date, new DateTimeZone('America/La_Paz')))->getTimestamp();
        $minute = ($epoch - $midnight) / 60;
        $rows = $waiting = $active = $results = [];
        $inconsistent = false;
        $counts = ['admitidos' => 0, 'elegibles' => 0, 'anticipados' => 0, 'en_atencion' => 0, 'completadas' => 0, 'confirmadas_sin_llegada' => 0,
            'canceladas' => 0, 'reprogramadas' => 0, 'inasistencias' => 0, 'fuera_meta' => 0, 'espera_media_actual' => null, 'espera_maxima_actual' => null];
        foreach ($in->appointments as $r) {
            if (($r['cod_med'] ?? $in->doctor) !== $in->doctor) {
                throw new \InvalidArgumentException('Recurso incompatible.');
            }
            $id = $r['cod_cit'];
            if (isset($rows[$id])) {
                continue;
            }
            [$a,$ea] = $this->statistics->instant($r['hora_llegada_checkin'] ?? null, $t);
            [$b,$eb] = $this->statistics->instant($r['hora_inicio_atencion'] ?? null, $t);
            [$f,$ef] = $this->statistics->instant($r['fecha_atencion'] ?? null, $t);
            $reason = null;
            $scheduleValid = true;
            try {
                $h = new DateTimeImmutable($r['fecha'].' '.$r['hora_inicio'], new DateTimeZone('America/La_Paz'));
                $scheduleErrors = DateTimeImmutable::getLastErrors();
                if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $r['fecha']) || ($scheduleErrors !== false && ($scheduleErrors['warning_count'] || $scheduleErrors['error_count']))) {
                    throw new \InvalidArgumentException('Horario inválido.');
                }
            } catch (\Exception) {
                $h = $t;
                $reason = 'horario_programado_invalido';
                $scheduleValid = false;
            }
            foreach (['hora_llegada_checkin' => $ea, 'hora_inicio_atencion' => $eb, 'fecha_atencion' => $ef] as $field => $error) {
                if (! empty($r[$field]) && $error !== null) {
                    $reason = $error;
                }
            }
            if (($a && $b && $b < $a) || ($b && $f && $f < $b) || ($a && $f && $f < $a)) {
                $reason = 'cronologia_invertida';
            }
            $admitted = $a !== null && ! empty($r['checkin_por_usu']);
            $state = match ($r['estado']) {
                'En Espera' => $b ? 'En Atención' : ($admitted ? ($h > $t ? 'Admitido anticipadamente' : 'En Espera') : 'Inconsistente'),
                default => $r['estado']
            };
            if (($r['estado'] === 'En Espera' && (! $admitted || $f !== null)) || ($r['estado'] === 'Confirmada' && ($a || $b || $f))
                || ($r['estado'] === 'Atendida' && $f === null)) {
                $reason = 'marcas_incompatibles_con_estado';
            }
            if ($b && ! $admitted && $r['estado'] === 'En Espera') {
                $reason = 'inicio_sin_llegada_acreditada';
            }
            $valid = $reason === null;
            $diff = static fn ($x, $y) => (float) $x->format('U.u') - (float) $y->format('U.u');
            $obs = new QueueObservedTimes($admitted ? $a->format('Y-m-d\TH:i:s.uP') : null, $valid ? $b?->format(DATE_ATOM) : null, $valid ? $f?->format(DATE_ATOM) : null,
                $admitted ? max(0, $diff($t, $a) / 60) : null,
                $valid && $admitted && ! $b && $r['estado'] === 'En Espera' ? max(0, $diff($t, $a) / 60) : null,
                $valid && $admitted && $b ? $diff($b, $a) / 60 : null,
                $valid && $b && ! $f && $r['estado'] === 'En Espera' ? max(0, $diff($t, $b) / 60) : null,
                $valid && $b && $f && $r['estado'] === 'Atendida' && $f > $b ? $diff($f, $b) / 60 : null,
                $valid && $admitted && $f && $r['estado'] === 'Atendida' ? $diff($f, $a) / 60 : null,
                $valid && $b ? max(0, $diff($b, $h) / 60) : null, $valid && $admitted ? $diff($a, $h) / 60 : null);
            if (! $valid) {
                $state = 'Inconsistente';
            }
            $rows[$id] = array_merge($r, ['state' => $state, 'observed' => $obs, 'reason' => $reason, 'h' => ($h->getTimestamp() - $midnight) / 60, 'schedule_valid' => $scheduleValid]);
            // Raw open markers also trigger abstention if their timestamps are malformed.
            if ($r['estado'] === 'En Espera' && ! empty($r['hora_inicio_atencion']) && empty($r['fecha_atencion'])) {
                $active[] = $id;
            }
            if ($valid && $r['estado'] === 'En Espera' && $b === null && $admitted && $r['fecha'] === $in->date) {
                $waiting[] = $id;
            }
            $key = match ($r['estado']) {
                'Atendida' => 'completadas','Confirmada' => 'confirmadas_sin_llegada','Cancelada' => 'canceladas','Reprogramada' => 'reprogramadas','No Asistió' => 'inasistencias',default => null
            };
            if ($key && $r['fecha'] === $in->date) {
                $counts[$key]++;
            }
            if (! $valid && $r['estado'] === 'En Espera') {
                $inconsistent = true;
            }
        }
        $inconsistent = $inconsistent || count($active) > 1;
        $counts['en_atencion'] = count($active);
        usort($waiting, fn ($a, $b) => [$rows[$a]['h'], $a] <=> [$rows[$b]['h'], $b]);
        $people = [];
        $current = [];
        $currentPeople = $eligiblePeople = $earlyPeople = $activePeople = [];
        foreach ($active as $id) {
            $activePeople[$rows[$id]['cod_pac'] ?? $id] = true;
        }
        foreach (array_merge($active, $waiting) as $id) {
            $people[$rows[$id]['cod_pac'] ?? $id] = true;
        }
        $counts['admitidos'] = count($people);
        foreach ($waiting as $id) {
            $early = $rows[$id]['state'] === 'Admitido anticipadamente';
            $person = $rows[$id]['cod_pac'] ?? $id;
            if (! isset($activePeople[$person])) {
                if ($early) {
                    $earlyPeople[$person] = true;
                } else {
                    $eligiblePeople[$person] = true;
                }
            }
            $w = $rows[$id]['observed']->waitingCurrent;
            if ($w !== null) {
                $currentPeople[$person] = max($currentPeople[$person] ?? 0, $w);
            }
        }
        $counts['elegibles'] = count($eligiblePeople);
        $counts['anticipados'] = count(array_diff_key($earlyPeople, $eligiblePeople));
        $current = array_values(array_diff_key($currentPeople, $activePeople));
        $counts['fuera_meta'] = count(array_filter($current, fn ($w) => $w > $in->waitTarget));
        $counts['dentro_meta'] = count($current) - $counts['fuera_meta'];
        $counts['espera_media_actual'] = $this->statistics->describe($current)['media'];
        $counts['espera_maxima_actual'] = $current ? max($current) : null;
        $allowed = $in->projectionsEnabled && $in->exclusiveAttention && ! $inconsistent && $in->date === $t->format('Y-m-d');
        $cursor = $low = $high = $minute;
        $ranges = true;
        $residual = null;
        if ($active) {
            $open = $rows[$active[0]];
            $hist = $in->history[$open['cod_esp']] ?? [];
            $samples = ($hist['days'] ?? 0) >= $in->minimumDays ? ($hist['samples'] ?? []) : [];
            $e = $open['observed']->serviceCurrent;
            $residual = $e === null ? null : $this->conditional->estimate($samples, $e, $in->minimumObservations, $in->minimumTail);
            if (($residual['mean'] ?? null) === null) {
                $cursor = $low = $high = null;
            } else {
                $cursor += $residual['mean'];
                $low += $residual['low'];
                $high += $residual['high'];
            }
        }
        $starts = $estimates = [];
        $peopleAhead = [];
        foreach ($active as $id) {
            $peopleAhead[$rows[$id]['cod_pac'] ?? $id] = true;
        }
        $positions = [];
        $serviceStatistics = [];
        foreach ($waiting as $id) {
            $r = $rows[$id];
            $ownKey = $r['cod_pac'] ?? $id;
            $ahead = count(array_diff_key($peopleAhead, [$ownKey => true]));
            $positions[$id] = $inconsistent || $in->date !== $t->format('Y-m-d') || $r['state'] === 'Admitido anticipadamente' ? [null, null] : [$ahead, $ahead + 1];
            $peopleAhead[$ownKey] = true;
            $hist = $in->history[$r['cod_esp']] ?? [];
            $samples = ($hist['days'] ?? 0) >= $in->minimumDays ? ($hist['samples'] ?? []) : [];
            // One summary per specialty in this physical-resource capture; never a shared patient cache.
            $serviceStatistics[$r['cod_esp']] ??= ['summary' => $this->statistics->describe($samples), 'p10' => $this->statistics->percentile($samples, .1)];
            $s = $serviceStatistics[$r['cod_esp']]['summary'];
            $enough = $s['n'] >= $in->minimumObservations;
            $duration = $enough ? $s['media'] : ($r['duration'] ?? null);
            $source = $enough ? 'observado_descriptivo_no_calibrado' : 'configuracion_nominal';
            $failure = ! ($r['compatible'] ?? true) ? 'El calendario actual no acredita compatibilidad del slot; se conservan los tiempos observados.' : ($inconsistent ? 'Consultas abiertas o marcas incompatibles.' : (! $in->exclusiveAttention ? 'Protección M07 pendiente de instalación.' : (! $in->projectionsEnabled ? 'Proyección orientativa deshabilitada.' : null)));
            if ($allowed && $cursor !== null && $duration !== null && $duration > 0 && ($r['compatible'] ?? true)) {
                $cuts = [];
                foreach ($in->protected as $p) {
                    if (($p['appointment'] ?? null) !== $id) {
                        $cuts[] = [$p['start'], $p['end']];
                    }
                }
                $available = $in->available;
                if (! empty($r['extraordinary'])) {
                    $available[] = $r['extraordinary'];
                }
                $close = $available ? max(array_column($available, 1)) : null;
                // Extrapolation beyond close is a scenario, not authorization to extend work.
                if ($close !== null && $close < $minute + $in->maximumHorizon) {
                    $available[] = [$close, $minute + $in->maximumHorizon];
                }
                $available = $this->calendar->subtract($available, array_merge($in->blocks, $cuts));
                $start = $this->calendar->nextAvailable(max($minute, $r['h'], $cursor), (float) $duration, $available);
                if ($start !== null && $start + $duration <= $minute + $in->maximumHorizon) {
                    $finish = $start + $duration;
                    $starts[$id] = $start;
                    $lo = $hi = null;
                    if ($enough && $ranges && $low !== null && $high !== null) {
                        $small = min($duration, $serviceStatistics[$r['cod_esp']]['p10']);
                        $large = max($duration, $s['p90']);
                        $lo = $this->calendar->nextAvailable(max($minute, $r['h'], $low), $small, $available);
                        $hi = $this->calendar->nextAvailable(max($minute, $r['h'], $high), $large, $available);
                        $low = $lo === null ? null : $lo + $small;
                        $high = $hi === null ? null : $hi + $large;
                    } else {
                        $ranges = false;
                        $low = $high = null;
                    }
                    $estimates[$id] = new QueueWaitEstimate('orientativo', max(0, $start - $minute),
                        $lo === null ? null : max(0, min($lo, $start) - $minute), $hi === null ? null : max(0, max($hi, $start) - $minute),
                        $this->at($midnight, $start), $this->at($midnight, $finish), $source, $s['n']);
                    $cursor = $finish;

                    continue;
                }
                $failure = 'Calendario o presupuesto de horizonte insuficiente.';
            }
            $cursor = $low = $high = null;
            $estimates[$id] = new QueueWaitEstimate($inconsistent ? 'inconsistente' : 'insuficiente', reason: $failure ?? 'Duración restante de la consulta activa no disponible.');
        }
        $assumptions = ['Proyección condicionada por elegibilidad max(llegada,hora programada), hora programada e identificador como desempate; el médico conserva el orden asistencial.',
            'Cupos preventivos y extraordinarios no implican prioridad clínica. Rangos orientativos de escenarios sin cobertura predictiva validada.'];
        foreach ($rows as $id => $r) {
            [$ahead,$position] = $positions[$id] ?? [null, null];
            $estimate = $estimates[$id] ?? new QueueWaitEstimate($r['state'] === 'Inconsistente' ? 'inconsistente' : 'observado', reason: $r['reason']);
            $results[$id] = new QueueProjectionResult($id, $r['state'], $t, $r['observed'], $estimate, $ahead, $position,
                isset($positions[$id]) && count($active) > 0, ['calibracion' => 'no_calibrado', 'marcas_validas' => $r['reason'] === null],
                $assumptions, $r['reason'] ?? $estimate->reason, $in->maximumHorizon, $r['schedule_valid'] ? $this->at($midnight, $r['h']) : null, $r['cod_esp'], $r['capacity_type'] ?? null, isset($r['duration']) ? (float) $r['duration'] : null);
        }
        $close = $in->available ? max(array_column($in->available, 1)) : null;
        $first = $waiting[0] ?? null;

        return new DoctorQueueProjection($in->doctor, $in->date, $t, $results, $counts, [
            'cierre_admitidos' => $allowed && $cursor !== null && ($waiting || $active) ? $this->at($midnight, $cursor) : null,
            'sobretiempo' => $allowed && $cursor !== null && $close !== null && ($waiting || $active) ? max(0, $cursor - $close) : null,
            'retraso_siguiente' => $first && isset($starts[$first]) ? max(0, $starts[$first] - $rows[$first]['h']) : null,
            'servicio_restante_actual' => $allowed ? $residual : null, 'solo_admitidos' => true, 'recuperacion' => 'No hay intervalos de recuperación aprobados en la agenda. Los huecos libres reales no son pausas protegidas; las propuestas de planificación permanecen simuladas.',
        ], $inconsistent, $in->exclusiveAttention);
    }

    private function at(int $midnight, float $minute): string
    {
        return (new DateTimeImmutable('@'.(string) (int) round($midnight + $minute * 60)))->setTimezone(new DateTimeZone('America/La_Paz'))->format(DATE_ATOM);
    }
}
