<?php

namespace App\Services\Queues;

use InvalidArgumentException;

/** Discrete events for independent, explicitly assigned resources; no clinical ordering is inferred. */
final class DiscreteEventSimulator
{
    public function __construct(private ResourceCalendarService $calendar = new ResourceCalendarService, private DurationStatisticsService $statistics = new DurationStatisticsService) {}

    /** Counter-based draws: changing slot count/order never reassigns a patient's random components. */
    public function uniform(int $seed, int $replication, string $patient, string $component): float
    {
        $hex = substr(hash('sha256', $seed.'|'.$replication.'|'.$patient.'|'.$component), 0, 13);

        return (hexdec($hex) + 0.5) / (4503599627370496.0);
    }

    private function normal(int $seed, int $rep, string $id, string $component): float
    {
        return sqrt(-2 * log($this->uniform($seed, $rep, $id, $component.'-u'))) * cos(2 * M_PI * $this->uniform($seed, $rep, $id, $component.'-v'));
    }

    public function patients(int $demand, string $doctor, string $specialty, array $parameters, int $seed, int $rep): array
    {
        if ($demand < 0 || $demand > 200) {
            throw new InvalidArgumentException('Demanda fuera del presupuesto (0–200).');
        }
        $mean = (float) $parameters['service_mean'];
        $cv = (float) $parameters['service_cv'];
        $arrivalSd = (float) $parameters['arrival_sd'];
        $arrivalMean = (float) ($parameters['arrival_mean'] ?? 0);
        $absence = (float) $parameters['no_show'];
        $cancel = (float) $parameters['cancellation'];
        if ($mean <= 0 || $mean > 180 || $cv < 0 || $cv > 2 || $arrivalSd < 0 || $arrivalSd > 60 || abs($arrivalMean) > 240 || $absence < 0 || $absence > 1 || $cancel < 0 || $cancel > 1 || ! is_finite($mean + $cv + $arrivalSd + $arrivalMean + $absence + $cancel)) {
            throw new InvalidArgumentException('Distribución sintética inválida.');
        }
        $sigma = sqrt(log(1 + $cv ** 2));
        $patients = [];
        for ($i = 0; $i < $demand; $i++) {
            $id = 'SIM-'.($i + 1);
            $patients[] = ['id' => $id, 'doctor' => $doctor, 'specialty' => $specialty,
                'duration' => $mean * exp($sigma * $this->normal($seed, $rep, $id, 'service') - $sigma ** 2 / 2),
                'offset' => $arrivalMean + $arrivalSd * $this->normal($seed, $rep, $id, 'arrival'),
                'no_show' => $this->uniform($seed, $rep, $id, 'absence') < $absence,
                'cancelled' => $this->uniform($seed, $rep, $id, 'cancellation') < $cancel,
                'cancel_lead' => 30 + 90 * $this->uniform($seed, $rep, $id, 'cancel-time')];
        }

        return $patients;
    }

    private function nextStart(float $candidate, float $duration, array $available, bool $overtime): ?float
    {
        foreach ($available as $i => [$a, $b]) {
            $start = max($a, $candidate);
            if ($start + $duration <= $b + 1e-9) {
                return $start;
            }
            // A service may continue beyond final closing only when overtime is explicitly allowed.
            if ($i === count($available) - 1 && $overtime) {
                return $start;
            }
        }

        return null;
    }

    public function simulate(array $schedule, array $patients, array $resources, array $options = []): array
    {
        if (count($schedule) > 600 || count($patients) > 200 || count($resources) > 20) {
            throw new InvalidArgumentException('Presupuesto de simulación excedido.');
        }
        $target = (float) ($options['target'] ?? 15);
        $maxOvertime = (float) ($options['max_overtime'] ?? 120);
        if ($target < 0 || $maxOvertime < 0 || $maxOvertime > 480) {
            throw new InvalidArgumentException('Metas inválidas.');
        }
        $events = $waits = $delays = $busy = [];
        $completed = $withinDay = $noShow = $cancelled = $deferred = $unserved = $withinTarget = 0;
        $recovered = $plannedRecovery = $availableMinutes = $idle = $extraMinutes = $overtimeMinutes = 0.0;
        $servedIds = $chronology = [];
        if (count($resources) > 1 && array_filter($schedule, fn ($s) => ! isset($s['doctor']))) {
            throw new InvalidArgumentException('Cada intervalo requiere un recurso explícito en escenarios con varios médicos.');
        }
        $capacity = count(array_filter($schedule, fn ($s) => $s['type'] === 'consulta'));
        $known = array_fill_keys(array_keys($resources), true);
        foreach ($patients as $p) {
            if (isset($chronology[$p['id']])) {
                throw new InvalidArgumentException('Identificador sintético de paciente duplicado.');
            }
            $chronology[$p['id']] = ['patient' => $p['id'], 'doctor' => $p['doctor'], 'specialty' => $p['specialty'],
                'status' => 'diferido', 'H' => null, 'A' => null, 'B' => null, 'F' => null,
                'S' => null, 'W' => null, 'delay' => null, 'total' => null];
            if (! isset($known[$p['doctor']])) {
                $unserved++;
                $chronology[$p['id']]['status'] = 'recurso_incompatible';
            }
        }
        foreach ($resources as $doctor => $resource) {
            if (! empty($resource['extraordinary']) && ! ($resource['extraordinary_authorized'] ?? false)) {
                throw new InvalidArgumentException('La ampliación del recurso requiere autorización explícita del escenario.');
            }
            $available = $this->calendar->union(array_merge($resource['available'], $resource['extraordinary'] ?? []));
            $extraMinutes += $this->calendar->minutes($this->calendar->subtract($resource['extraordinary'] ?? [], $resource['available']));
            $availableMinutes += $this->calendar->minutes($available);
            $slots = array_values(array_filter($schedule, fn ($s) => ($s['doctor'] ?? $doctor) === $doctor));
            usort($slots, fn ($a, $b) => $a['start'] <=> $b['start']);
            $candidates = array_values(array_filter($patients, fn ($p) => $p['doctor'] === $doctor));
            $pending = [];
            foreach ($candidates as $p) {
                if (! in_array($p['specialty'], $resource['specialties'], true)) {
                    $unserved++;
                    $chronology[$p['id']]['status'] = 'especialidad_incompatible';
                } else {
                    $pending[] = $p;
                }
            }
            $previous = 0.0;
            $intervals = [];
            $recoveryIntervals = [];
            $shiftEnd = (float) $resource['close'];
            $authorizedEnd = max($shiftEnd, $available ? max(array_column($available, 1)) : $shiftEnd);
            $serviceCalendar = $this->calendar->subtract($available, array_merge($resource['pauses'] ?? [], $resource['blocks'] ?? []));
            if (($options['allow_overtime'] ?? true) && $maxOvertime > 0) {
                $serviceCalendar = $this->calendar->subtract(array_merge($available, [[$authorizedEnd, $authorizedEnd + $maxOvertime]]), array_merge($resource['pauses'] ?? [], $resource['blocks'] ?? []));
            }
            foreach ($slots as $slot) {
                if ($slot['type'] === 'recuperacion') {
                    $recoveryIntervals[] = [$slot['start'], $slot['end']];
                    $events[] = ['time' => $slot['start'], 'type' => 'recuperacion', 'doctor' => $doctor];

                    continue;
                }
                if ($slot['type'] !== 'consulta') {
                    continue;
                }
                $matching = array_key_first(array_filter($pending, fn ($p) => ! isset($slot['specialty']) || $p['specialty'] === $slot['specialty']));
                if ($matching === null) {
                    continue;
                }
                $p = $pending[$matching];
                unset($pending[$matching]);
                $h = (float) $slot['start'];
                $arrival = isset($p['arrival']) ? (float) $p['arrival'] : $h + $p['offset'];
                $chronology[$p['id']]['H'] = $h;
                if ($p['cancelled'] ?? false) {
                    $cancelled++;
                    $chronology[$p['id']]['status'] = 'cancelado';
                    $events[] = ['time' => $h - ($p['cancel_lead'] ?? 60), 'type' => 'cancelacion', 'patient' => $p['id']];

                    continue;
                }
                if ($p['no_show'] ?? false) {
                    $noShow++;
                    $chronology[$p['id']]['status'] = 'inasistente';
                    $events[] = ['time' => $slot['end'], 'type' => 'inasistencia', 'patient' => $p['id']];

                    continue;
                }
                $events[] = ['time' => $arrival, 'type' => 'llegada', 'patient' => $p['id']];
                $chronology[$p['id']]['A'] = $arrival;
                $duration = (float) $p['duration'];
                if (! is_finite($duration) || $duration <= 0 || ! is_finite($arrival)) {
                    throw new InvalidArgumentException('Evento no finito o duración no positiva.');
                }
                $start = $this->nextStart(max($arrival, $h, $previous), $duration, $serviceCalendar, false);
                if ($start === null || $start + $duration > $authorizedEnd + $maxOvertime) {
                    $unserved++;
                    $chronology[$p['id']]['status'] = 'sin_cierre_por_limite';
                    $events[] = ['time' => $authorizedEnd, 'type' => 'no_atendida', 'patient' => $p['id']];

                    continue;
                }
                $finish = $start + $duration;
                $chronology[$p['id']] = array_merge($chronology[$p['id']], ['status' => 'atendido',
                    'B' => $start, 'F' => $finish, 'S' => $duration, 'W' => $start - $arrival,
                    'delay' => max(0, $start - $h), 'total' => $finish - $arrival]);
                $previous = $finish;
                $intervals[] = [$start, $finish];
                $waits[] = $start - $arrival;
                $delays[] = max(0, $start - $h);
                $withinTarget += (int) ($start - $arrival <= $target);
                $completed++;
                $withinDay += (int) ($finish <= $shiftEnd);
                $servedIds[] = $p['id'];
                $events[] = ['time' => $start, 'type' => 'inicio', 'patient' => $p['id'], 'doctor' => $doctor];
                $events[] = ['time' => $finish, 'type' => 'cierre', 'patient' => $p['id'], 'doctor' => $doctor];
            }
            $deferred += count($pending);
            // Union avoids double counting overlapping recovery markers. Occupied recovery is descriptive,
            // not the causal benefit: that requires the paired counterfactual agenda.
            $plannedRecovery += $this->calendar->minutes($recoveryIntervals);
            $recovered += $this->calendar->minutes($this->calendar->intersection($recoveryIntervals, $intervals));
            $idle += $this->calendar->minutes($available) - $this->calendar->minutes($this->calendar->intersection($intervals, $available));
            $overtimeMinutes += max(0, $previous - $authorizedEnd);
            foreach ($resource['pauses'] ?? [] as [$a, $b]) {
                $events[] = ['time' => $a, 'end' => $b, 'type' => 'pausa', 'doctor' => $doctor];
            }
            foreach ($resource['blocks'] ?? [] as [$a, $b]) {
                $events[] = ['time' => $a, 'end' => $b, 'type' => 'bloqueo', 'doctor' => $doctor];
            }
            $events[] = ['time' => $authorizedEnd, 'type' => 'fin_jornada', 'doctor' => $doctor];
            $busy[$doctor] = $intervals;
        }
        usort($events, fn ($a, $b) => [$a['time'], $a['type'], $a['patient'] ?? ''] <=> [$b['time'], $b['type'], $b['patient'] ?? '']);
        $w = $this->statistics->describe($waits);

        return ['metricas' => ['espera_media' => $w['media'], 'espera_mediana' => $w['mediana'], 'espera_p80' => $w['p80'], 'espera_p90' => $w['p90'], 'espera_maxima' => $waits ? max($waits) : null,
            'retraso_medio' => $this->statistics->describe($delays)['media'], 'atendidos' => $completed, 'atendidos_en_jornada' => $withinDay, 'atendidos_fuera_jornada' => $completed - $withinDay,
            'no_atendidos' => $unserved + $deferred, 'diferidos' => $deferred, 'sin_cierre_por_limite' => $unserved,
            'inasistentes' => $noShow, 'cancelados' => $cancelled, 'demanda' => count($patients), 'capacidad' => $capacity,
            'ocioso' => max(0, $idle), 'sobretiempo' => $overtimeMinutes,
            'cumplimiento' => $completed ? 100 * $withinTarget / $completed : null, 'muestra_espera' => $w['n'],
            'recuperacion_absorbida' => $recovered, 'recuperacion_reservada' => $plannedRecovery, 'recuperacion_no_utilizada' => max(0, $plannedRecovery - $recovered), 'extraordinario_minutos' => $extraMinutes],
            'cronologia' => array_values($chronology),
            'denominadores' => ['espera_retraso' => $completed, 'cumplimiento' => $completed, 'cobertura' => count($patients)],
            'nota_recuperacion' => 'Absorbida = unión de minutos de recuperación ocupados por atención; no es una estimación causal. No utilizada = reservada menos absorbida. Diferidos conservan su identidad y no reciben una espera ficticia.',
            'eventos' => $events, 'intervalos_atencion' => $busy, 'pacientes_atendidos' => $servedIds,
            'supuestos' => 'Orden fijado por citas en este escenario; sin adelanto de atención. Pausas/bloqueos no interrumpen consultas; los inicios se desplazan al siguiente intervalo compatible. Recuperación no interrumpe atención. Cancelaciones no se rellenan automáticamente.'];
    }
}
