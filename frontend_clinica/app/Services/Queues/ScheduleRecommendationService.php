<?php

namespace App\Services\Queues;

use InvalidArgumentException;

final class ScheduleRecommendationService
{
    public const VERSION = 'planning-4.0';

    public function __construct(private ResourceCalendarService $calendar = new ResourceCalendarService, private DiscreteEventSimulator $simulator = new DiscreteEventSimulator, private DurationStatisticsService $statistics = new DurationStatisticsService) {}

    public function recommend(array $context, array $parameters, array $quality): array
    {
        if ($quality['inconsistencia_servidor'] ?? false) {
            return ['estado' => 'inconsistencia', 'mensaje' => 'Consultas simultáneas incompatibles: revisar inicios/cierres antes de estimar.', 'alternativas' => []];
        }
        if (! ($context['completo'] ?? true)) {
            return ['estado' => 'incompleto', 'mensaje' => 'Protecciones incompletas: reduzca el ámbito antes de simular.', 'alternativas' => []];
        }
        $duration = (int) $context['duration'];
        $demand = (int) ($parameters['demand'] ?? 12);
        $replications = (int) ($parameters['replications'] ?? 30);
        $seed = (int) ($parameters['seed'] ?? 27112026);
        $every = (int) ($parameters['every'] ?? 3);
        $margin = (int) ($parameters['margin'] ?? 10);
        if ($duration < 5 || $duration > 180 || $replications < 2 || $replications > 100 || $demand < 0 || $demand > 200 || $every < 1 || $every > 12 || $margin < 0 || $margin > 30) {
            throw new InvalidArgumentException('Límites de escenario excedidos.');
        }
        $available = $this->calendar->union($context['available']);
        if (! $available) {
            return ['estado' => 'sin_jornada', 'mensaje' => 'No hay jornada autorizada para esa fecha.', 'alternativas' => []];
        }
        $doctor = $context['doctor'];
        $specialty = $context['specialty'];
        $descriptive = ($quality['metricas']['consulta']['estado'] ?? '') === 'descriptivo';
        $mean = $descriptive ? $quality['metricas']['consulta']['media'] : $duration;
        $cv = $descriptive ? ($quality['metricas']['consulta']['cv'] ?? 0) : (float) ($parameters['service_cv'] ?? 0.5);
        $distribution = ['service_mean' => $mean, 'service_cv' => $cv,
            'arrival_sd' => (float) ($parameters['arrival_sd'] ?? 5), 'arrival_mean' => (float) ($parameters['arrival_mean'] ?? 0), 'no_show' => (float) ($parameters['no_show'] ?? 0),
            'cancellation' => (float) ($parameters['cancellation'] ?? 0)];
        $target = (float) ($parameters['target'] ?? 15);
        $coverage = (float) ($parameters['coverage'] ?? 0);
        $utilizationLimit = $parameters['utilization_limit'] ?? null;
        if (! is_finite($target + $coverage) || $target < 0 || $target > 240 || $coverage < 0 || $coverage > 100 || ($utilizationLimit !== null && ($utilizationLimit <= 0 || $utilizationLimit > 100))) {
            throw new InvalidArgumentException('Metas del análisis inválidas.');
        }
        $definitions = [[$duration, 0, 0, 'Agenda actual configurada']];
        foreach (array_unique([2, $every, min(12, $every + 1)]) as $frequency) {
            foreach (array_unique([5, $margin, 15]) as $m) {
                if ($m > 0) {
                    $definitions[] = [$duration, $frequency, $m, 'Recuperación '.$m.' min cada '.$frequency.' citas'];
                }
            }
        }
        foreach (array_unique([min(180, $duration + 5), min(180, $duration + 10)]) as $d) {
            if ($d > $duration) {
                $definitions[] = [$d, $every, $margin, 'Intervalos de '.$d.' min · hipótesis'];
            }
        }
        $definitions = array_slice($definitions, 0, 12);
        $plans = [];
        $protected = $context['protected'] ?? [];
        // Other-specialty commitments/authorized extraordinary capacity remain reserved; not offered to arbitrary patients.
        $reservedExtra = array_map(fn ($e) => [$e['start'], $e['end']], $context['extraordinary'] ?? []);
        foreach ($definitions as $id => [$d, $frequency, $m, $label]) {
            $schedule = $this->calendar->template($available, $d, $frequency, $m, array_merge($protected, $reservedExtra, $context['pauses'] ?? [], $context['blocks'] ?? []));
            if ($id === 0 && array_key_exists('actual_schedule', $context)) {
                $schedule = array_map(fn ($s) => ['start' => $s['start'], 'end' => $s['end'], 'type' => 'consulta'], $context['actual_schedule']);
                $occupied = array_map(fn ($s) => [$s['start'], $s['end']], $schedule);
                foreach ($this->calendar->subtract($available, array_merge($occupied, $protected, $reservedExtra)) as [$a, $b]) {
                    $schedule[] = ['start' => $a, 'end' => $b, 'type' => 'fragmento'];
                }
                foreach ($this->calendar->intersection($available, $protected) as [$a, $b]) {
                    $schedule[] = ['start' => $a, 'end' => $b, 'type' => 'protegido'];
                }
            }
            foreach ($schedule as &$s) {
                $s['doctor'] = $doctor;
                $s['specialty'] = $specialty;
            }
            unset($s);
            // Full visible day, including pauses, blocks and authorized exceptional intervals.
            foreach (['pauses' => 'pausa', 'blocks' => 'bloqueo'] as $key => $type) {
                foreach ($context[$key] ?? [] as [$a, $b]) {
                    $schedule[] = ['start' => $a, 'end' => $b, 'type' => $type, 'doctor' => $doctor];
                }
            }
            foreach ($context['extraordinary'] ?? [] as $e) {
                $schedule[] = ['start' => $e['start'], 'end' => $e['end'], 'type' => 'extraordinario', 'doctor' => $doctor];
            }
            usort($schedule, fn ($a, $b) => $a['start'] <=> $b['start']);
            $conflicts = 0;
            foreach ($context['confirmed'] ?? [] as $appointment) {
                $matches = array_filter($schedule, fn ($s) => $s['type'] === 'consulta' && abs($s['start'] - $appointment['start']) < 1e-9 && abs($s['end'] - $appointment['end']) < 1e-9);
                if (! $matches) {
                    $conflicts++;
                }
            }
            $plans[$id] = ['id' => $id, 'nombre' => $label, 'duracion' => $d, 'frecuencia' => $frequency, 'margen' => $m,
                'horario' => $schedule, 'hipotetica' => $d !== $duration, 'conflictos_confirmados' => $conflicts,
                'aplicacion' => 'No aplicada; revisión manual y revalidación de citas obligatorias.', 'replicas' => [], 'cohorte_comun_replicas' => []];
        }
        $resources = [$doctor => ['available' => $available, 'specialties' => [$specialty], 'close' => $context['close'],
            'pauses' => $context['pauses'] ?? [], 'blocks' => array_merge($context['blocks'] ?? [], $protected, $reservedExtra)]];
        $latentFingerprint = null;
        for ($rep = 0; $rep < $replications; $rep++) {
            $patients = $this->simulator->patients($demand, $doctor, $specialty, $distribution, $seed, $rep);
            if ($rep === 0) {
                $latentFingerprint = hash('sha256', json_encode($patients, JSON_THROW_ON_ERROR));
            }
            $baseWaits = [];
            foreach ($plans as &$plan) {
                $simulation = $this->simulator->simulate($plan['horario'], $patients, $resources, ['target' => $target, 'max_overtime' => (float) ($parameters['max_overtime'] ?? 120)]);
                $waits = array_column(array_filter($simulation['cronologia'], fn ($p) => $p['status'] === 'atendido'), 'W', 'patient');
                if ($plan['id'] === 0) {
                    $baseWaits = $waits;
                }
                $common = array_intersect_key($waits, $baseWaits);
                $pairs = [];
                foreach ($common as $patient => $wait) {
                    $pairs[] = $wait - $baseWaits[$patient];
                }
                $plan['cohorte_comun_replicas'][] = ['n' => count($pairs), 'delta_espera' => $this->statistics->describe($pairs)['media']];
                $plan['replicas'][] = $simulation['metricas'];
                if ($rep === 0) {
                    $plan['ejemplo'] = $simulation;
                }
            }
            unset($plan);
        }
        $base = $plans[0]['replicas'];
        foreach ($plans as &$plan) {
            $summary = $difference = [];
            foreach (array_keys($base[0]) as $metric) {
                $sample = array_values(array_filter(array_column($plan['replicas'], $metric), fn ($v) => $v !== null));
                $summary[$metric] = $this->statistics->describe($sample)['media'];
                $diff = [];
                foreach ($plan['replicas'] as $rep => $r) {
                    if ($r[$metric] !== null && $base[$rep][$metric] !== null) {
                        $diff[] = $r[$metric] - $base[$rep][$metric];
                    }
                }
                $s = $this->statistics->describe($diff);
                $half = $s['n'] > 1 ? $this->critical($s['n'] - 1) * $s['desviacion'] / sqrt($s['n']) : null;
                $difference[$metric] = ['media' => $s['media'], 'n' => $s['n'], 'ic95_mc' => $half === null ? null : [$s['media'] - $half, $s['media'] + $half]];
            }
            $summary['utilizacion_simulada'] = 100 * (1 - $summary['ocioso'] / $this->calendar->minutes($available));
            $plan['metricas'] = $summary;
            $plan['diferencia_pareada'] = $difference;
            $plan['cumple_restricciones'] = ($demand === 0 || 100 * $summary['atendidos'] / $demand >= $coverage)
                && ($utilizationLimit === null || $summary['utilizacion_simulada'] <= $utilizationLimit);
            $plan['justificacion'] = 'Se compara espera y atención con la misma demanda y sorteos por paciente. Reservar '.$summary['recuperacion_reservada'].' min de recuperación puede absorber parte del retraso y reduce/redistribuye capacidad; no garantiza eliminar demoras.';
            $commonDeltas = array_values(array_filter(array_column($plan['cohorte_comun_replicas'], 'delta_espera'), fn ($v) => $v !== null));
            $commonStats = $this->statistics->describe($commonDeltas);
            $half = $commonStats['n'] > 1 ? $this->critical($commonStats['n'] - 1) * $commonStats['desviacion'] / sqrt($commonStats['n']) : null;
            $plan['cohorte_comun'] = ['replicas_evaluables' => $commonStats['n'],
                'pacientes_por_replica' => array_column($plan['cohorte_comun_replicas'], 'n'),
                'delta_espera_media' => $commonStats['media'],
                'ic95_mc' => $half === null ? null : [$commonStats['media'] - $half, $commonStats['media'] + $half],
                'interpretacion' => 'B−A, primero promedio por réplica de los mismos pacientes atendidos en ambas agendas; después promedio entre réplicas. No incluye pacientes diferidos. Las esperas generales pueden tener cohortes diferentes.'];
            $plan['capacidad_ordinaria_retirada'] = max(0, $plans[0]['metricas']['capacidad'] - $summary['capacidad']);
            unset($plan['replicas'], $plan['cohorte_comun_replicas']);
        }
        unset($plan);
        foreach ($plans as $id => &$plan) {
            $plan['pareto'] = $plan['cumple_restricciones'];
            foreach ($plans as $otherId => $other) {
                if ($id !== $otherId && $other['cumple_restricciones'] && $this->dominates($other['metricas'], $plan['metricas'])) {
                    $plan['pareto'] = false;
                }
            }
        }
        unset($plan);

        $decisions = new PlanningDecisionService;
        $reviewer = new PlanningProposalReview;
        foreach ($plans as &$plan) {
            $plan['cambios'] = $decisions->changes($plans[0]['metricas'], $plan['metricas']);
            $plan['revision'] = $reviewer->review($context, $plan, $parameters['expected_fingerprint'] ?? null);
            if (array_key_exists('appointments', $context)) {
                $plan['conflictos_confirmados'] = count(array_filter($plan['revision']['issues'], fn ($issue) => $issue['kind'] === 'cita_no_conservada'));
            }
        } unset($plan);
        $decision = $decisions->choose($plans, $parameters['objective'] ?? 'equilibrio');

        return ['estado' => 'simulado', 'mensaje' => 'Simulación sintética no calibrada; ninguna agenda fue guardada ni aplicada.',
            'version' => self::VERSION, 'decision' => $decision, 'source_fingerprint' => $reviewer->fingerprint($context),
            'fecha' => $context['date'], 'medico' => $doctor, 'especialidad' => $specialty, 'duracion_nominal' => $duration,
            'fuente_servicio' => $descriptive ? 'media histórica descriptiva; escenarios sintéticos' : 'duración configurada; variabilidad sintética del escenario',
            'distribucion' => $distribution, 'semilla' => $seed, 'replicaciones' => $replications, 'demanda' => $demand,
            'huella_sorteos_replica_0' => $latentFingerprint, 'metas' => ['espera' => $target, 'cobertura' => $coverage, 'utilizacion_maxima_referencia' => $utilizationLimit],
            'incertidumbre' => 'IC 95 % Monte Carlo aproximado de diferencias pareadas (t de Student); no incluye incertidumbre del modelo ni constituye rango individual.',
            'orden' => 'Orden programado fijo del escenario; no se impone al flujo asistencial real.',
            'fuente_agenda_a' => array_key_exists('actual_schedule', $context) ? 'Slots vigentes factibles; los intervalos ya transcurridos hoy se excluyen.' : 'Plantilla nominal reconstruida del escenario sintético.',
            'capacidad_slots_vigentes' => $context['actual_slots'] ?? null, 'extraordinaria_minutos' => $this->calendar->minutes($reservedExtra),
            'nota_extraordinarios' => 'Autorizaciones extraordinarias se conservan reservadas; no se consumen para pacientes sintéticos ordinarios ni se convierten en recuperación. Su atención propia requiere un escenario explícito compatible.',
            'calidad' => $quality, 'alternativas' => array_values($plans)];
    }

    private function critical(int $df): float
    {
        return match (true) {
            $df <= 1 => 12.706, $df <= 2 => 4.303, $df <= 4 => 3.182, $df <= 9 => 2.776, $df <= 19 => 2.262, $df <= 29 => 2.093, $df <= 59 => 2.045, default => 2.001
        };
    }

    public function dominates(array $left, array $right): bool
    {
        $strict = false;
        foreach (['espera_p90' => 1, 'no_atendidos' => 1, 'sobretiempo' => 1, 'ocioso' => 1, 'atendidos' => -1] as $metric => $direction) {
            if ($left[$metric] === null || $right[$metric] === null) {
                return false;
            }
            $delta = $direction * ($left[$metric] - $right[$metric]);
            if ($delta > 1e-9) {
                return false;
            }
            if ($delta < -1e-9) {
                $strict = true;
            }
        }

        return $strict;
    }
}
