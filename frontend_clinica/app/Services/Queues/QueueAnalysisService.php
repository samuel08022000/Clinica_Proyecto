<?php

namespace App\Services\Queues;

use App\Exceptions\ClinicalOperationException;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;

/** Shared analysis orchestration, with authorization left to each role's facade/presenter. */
final class QueueAnalysisService
{
    public function __construct(private QueueObservationRepository $observations = new QueueObservationRepository, private DurationStatisticsService $statistics = new DurationStatisticsService, private ResourceCalendarService $calendar = new ResourceCalendarService, private QueueMath $math = new QueueMath, private ScheduleRecommendationService $recommendations = new ScheduleRecommendationService) {}

    public function observe(Connection $db, array $filters, array $schedules, array $blocks, DateTimeImmutable $capture): array
    {
        $from = $filters['fecha_inicio'];
        $to = min($filters['fecha_fin'], $capture->format('Y-m-d'));
        if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > 365) {
            throw new ClinicalOperationException(422, 'El periodo de análisis admite hasta 366 fechas inclusivas.', 'LIMITE_ANALISIS');
        }
        $rows = $from <= $to ? $this->observations->observations($db, $from, $to, $filters['medico'], $filters['especialidad']) : [];
        $byDoctor = $byBlocks = $calendars = [];
        foreach ($schedules as $h) {
            $byDoctor[$h['cod_med']][] = $h;
        }
        foreach ($blocks as $b) {
            $byBlocks[$b['cod_med']][] = $b;
        }
        for ($date = new DateTimeImmutable($from); $date->format('Y-m-d') <= $to; $date = $date->add(new DateInterval('P1D'))) {
            $key = $date->format('Y-m-d');
            foreach ($byDoctor as $doctor => $hours) {
                $calendars[$doctor][$key] = $this->calendar->day($hours, $byBlocks[$doctor] ?? [], $key, $capture)['available'];
            }
        }
        $period = ['inicio' => $from, 'fin' => $to, 'captura' => $capture->format('Y-m-d\TH:i:s.uP'), 'fuente_capacidad' => 'Reconstrucción aproximada con configuración semanal actual; sin vigencias históricas completas. No equivale a tiempo trabajado.'];
        $quality = $this->statistics->analyze($rows, $capture, $period, (int) config('queues.minimum_observations', 30), (int) config('queues.minimum_days', 5), $calendars, (float) config('queues.wait_target_minutes', 30));
        $inconsistent = array_map(fn ($r) => $r->cod_med, $db->select("SELECT cod_med FROM public.citas WHERE estado='En Espera' AND hora_inicio_atencion IS NOT NULL GROUP BY cod_med HAVING count(*)>1"));
        if ($filters['medico'] !== null) {
            $inconsistent = array_values(array_intersect($inconsistent, [$filters['medico']]));
        }
        $quality['inconsistencia_servidor'] = $quality['inconsistencia_servidor'] || $inconsistent !== [];

        return ['quality' => $quality, 'rows' => $rows, 'calendars' => $calendars, 'schedules' => $byDoctor, 'blocks' => $byBlocks,
            'diarias' => $quality['diarias'], 'period' => $period, 'inconsistent_doctors' => $inconsistent];
    }

    public function enrich(array $panel, array $observed, Connection $db, array $filters, string $actor, bool $advanced): array
    {
        $capture = new DateTimeImmutable($observed['period']['captura']);
        $panel['diagnostico'] = $observed['quality'];
        foreach ($panel['por_medico'] as &$doctor) {
            $code = $doctor['cod_med'];
            $rows = array_values(array_filter($observed['rows'], fn ($r) => $r['cod_med'] === $code));
            $quality = $this->statistics->analyze($rows, $capture, $observed['period'], (int) config('queues.minimum_observations', 30), (int) config('queues.minimum_days', 5), $observed['calendars'], (float) config('queues.wait_target_minutes', 30));
            if (in_array($code, $observed['inconsistent_doctors'], true)) {
                $quality['inconsistencia_servidor'] = true;
            }
            $doctor['estadistica'] = $quality;
            if (! $quality['flujo_completo']) {
                $doctor['metricas'] = array_replace($this->math->mm1(null, $doctor['metricas']['mu']), ['etiqueta' => 'Flujo incompleto: llegadas/desenlaces sin acreditar']);
            }
            $doctor['capacidad_nominal'] = $doctor['metricas']['mu'] === null ? null : $doctor['horas_efectivas'] * $doctor['metricas']['mu'];
            $doctor['fuente_capacidad'] = $observed['period']['fuente_capacidad'];
            $booked = $available = $busy = 0.0;
            foreach ($observed['calendars'][$code] ?? [] as $date => $segments) {
                $available += $this->calendar->minutes($segments);
                $dayRows = array_filter($rows, fn ($r) => $r['fecha'] === $date && ! in_array($r['estado'], ['Cancelada', 'Reprogramada', 'Afectada/Pendiente Reprogramación'], true));
                $reserved = array_map(fn ($r) => [$this->calendar->minute($r['hora_inicio']), $this->calendar->minute($r['hora_fin'])], array_values($dayRows));
                $booked += $this->calendar->minutes($this->calendar->intersection($reserved, $segments));
                $midnight = (new DateTimeImmutable($date, new DateTimeZone('America/La_Paz')))->getTimestamp() / 60;
                $absolute = array_map(fn ($s) => [$midnight + $s[0], $midnight + $s[1]], $segments);
                $busy += $this->calendar->minutes($this->calendar->intersection($quality['intervalos_atencion'][$code] ?? [], $absolute));
            }
            $doctor['indicadores'] = ['carga_teorica' => $doctor['metricas']['rho_porcentaje'],
                'ocupacion_agenda_reconstruida' => $available > 0 ? 100 * $booked / $available : null,
                'minutos_reservados_union' => $booked, 'minutos_disponibles_reconstruidos' => $available,
                'minutos_atencion_union' => $busy, 'utilizacion_asistencial_observada' => null,
                'utilizacion_asistencial_referencia' => $available > 0 ? 100 * $busy / $available : null,
                'motivo_utilizacion_no_disponible' => 'Denominador histórico no comprobado: solo se conserva configuración actual; no se acredita tiempo realmente trabajado.'];
            $duration = $quality['metricas']['consulta'];
            $intervals = $quality['intervalos_llegada'];
            $ca2 = $intervals['n'] >= (int) config('queues.minimum_observations', 30) && $intervals['cv'] !== null ? $intervals['cv'] ** 2 : null;
            $cs2 = $duration['estado'] === 'descriptivo' && $duration['cv'] !== null ? $duration['cv'] ** 2 : null;
            $doctor['kingman'] = $this->math->kingman($doctor['metricas']['lambda'], $duration['media'], $ca2, $cs2);
            if ($quality['inconsistencia_servidor']) {
                $doctor['metricas'] = array_replace($this->math->mm1(null, $doctor['metricas']['mu']), ['etiqueta' => 'Consultas simultáneas incompatibles; estimación suspendida']);
                $doctor['kingman'] = $this->math->kingman(null, null, null, null);
            }
            if (isset($doctor['utilizacion'])) {
                $doctor['utilizacion'] = ['valor' => $doctor['metricas']['rho_porcentaje'], 'estado' => $doctor['metricas']['estado'], 'etiqueta' => 'Carga nominal reconstruida; no utilización asistencial real'];
            }
        }
        unset($doctor);
        foreach ($panel['por_especialidad'] as &$specialty) {
            $rows = array_values(array_filter($observed['rows'], fn ($r) => $r['cod_esp'] === $specialty['cod_esp']));
            $specialty['estadistica'] = $this->statistics->analyze($rows, $capture, $observed['period'], (int) config('queues.minimum_observations', 30), (int) config('queues.minimum_days', 5), $observed['calendars'], (float) config('queues.wait_target_minutes', 30));
        }
        unset($specialty);
        if (($filters['medico'] ?? null) !== null && count($panel['por_medico']) === 1) {
            $panel['resumen_global']['metricas'] = $panel['por_medico'][0]['metricas'];
            if (isset($panel['resumen_global']['utilizacion'])) {
                $panel['resumen_global']['utilizacion'] = $panel['por_medico'][0]['utilizacion'];
            }
        }
        $panel['planificacion'] = null;
        if (! $advanced || ! ($filters['plan'] ?? false)) {
            return $panel;
        }
        $doctorCode = $filters['medico'] ?? null;
        $specialtyCode = $filters['especialidad'] ?? null;
        if ($doctorCode === null || $specialtyCode === null) {
            $panel['planificacion'] = ['estado' => 'seleccion_requerida', 'mensaje' => 'Selecciona un médico y una especialidad para generar agendas compatibles.', 'alternativas' => []];

            return $panel;
        }
        $doctor = current(array_filter($panel['por_medico'], fn ($d) => $d['cod_med'] === $doctorCode));
        $specialty = current(array_filter($panel['por_especialidad'], fn ($s) => $s['cod_esp'] === $specialtyCode));
        if (! $doctor || ! $specialty || ! $doctor['habilitado'] || $specialty['estado_catalogo'] !== 'Activo' || $specialty['servidores'] < 1) {
            $panel['planificacion'] = ['estado' => 'no_habilitado', 'mensaje' => 'El médico o la especialidad no están habilitados en el ámbito seleccionado.', 'alternativas' => []];

            return $panel;
        }
        $context = $this->planningContext($db, $doctor, $specialtyCode, $observed, $filters['plan_fecha'] ?? $capture->modify('+1 day')->format('Y-m-d'), $actor);
        if (! ($context['compatible'] ?? true)) {
            $panel['planificacion'] = ['estado' => 'vinculo_no_habilitado', 'mensaje' => 'El médico no tiene un vínculo activo con esta especialidad.', 'alternativas' => []];

            return $panel;
        }
        $p = [];
        foreach (['plan_demanda' => 'demand', 'plan_replicas' => 'replications', 'plan_semilla' => 'seed', 'plan_frecuencia' => 'every', 'plan_margen' => 'margin',
            'plan_cv' => 'service_cv', 'plan_llegada_sd' => 'arrival_sd', 'plan_ausencia' => 'no_show', 'plan_cancelacion' => 'cancellation', 'plan_meta' => 'target',
            'plan_cobertura' => 'coverage', 'plan_utilizacion' => 'utilization_limit', 'plan_sobretiempo' => 'max_overtime',
            'plan_objetivo' => 'objective', 'plan_huella' => 'expected_fingerprint'] as $key => $name) {
            if (isset($filters[$key])) {
                $p[$name] = $filters[$key];
            }
        }
        $panel['planificacion'] = $this->recommendations->recommend($context, $p, $doctor['estadistica']);

        return $panel;
    }

    /** Shared calendar/commitment preparation for the existing facade and the commercial agenda. */
    public function planningContext(Connection $db, array $doctor, string $specialtyCode, array $observed, string $date, string $actor): array
    {
        $capture = new DateTimeImmutable($observed['period']['captura']);
        $doctorCode = $doctor['cod_med'];
        $context = $this->observations->planning($db, $doctorCode, $specialtyCode, $date, $actor);
        if (! ($context['compatible'] ?? true)) {
            return $context;
        }
        $appointments = [];
        foreach ($context['appointments'] ?? [] as $a) {
            $appointments[] = ['appointment' => $a['cod_cit'], 'specialty' => $a['cod_esp'], 'date' => $a['fecha'], 'state' => $a['estado'],
                'start' => $this->calendar->minute($a['hora_inicio']), 'end' => $this->calendar->minute($a['hora_fin']), 'open' => (bool) $a['open'], 'admitted' => (bool) $a['admitted']];
        }
        $day = $this->calendar->day($observed['schedules'][$doctorCode] ?? [], $context['blocks'], $date);
        if ($date === $capture->format('Y-m-d')) {
            $day['available'] = $this->calendar->intersection($day['available'], [[$this->calendar->minute($capture->format('H:i:s')), 1440]]);
        }
        $protected = $extra = $confirmed = $slots = [];
        foreach ($context['cupos']['preventivos'] ?? [] as $p) {
            if ($p['protegido'] && substr($p['inicio'], 0, 10) === $date) {
                $protected[] = [$this->calendar->minute(substr($p['inicio'], 11)), $this->calendar->minute(substr($p['fin'], 11))];
            }
        }
        foreach ($context['extraordinarios'] as $e) {
            if ($e['inicio'] === null || $e['fin'] === null) {
                continue;
            }
            $extra[] = ['start' => $this->calendar->minute(substr($e['inicio'], 11)), 'end' => $this->calendar->minute(substr($e['fin'], 11))];
        }
        foreach ($context['slots'] as $slot) {
            $interval = ['start' => $this->calendar->minute($slot['hora_inicio']), 'end' => $this->calendar->minute($slot['hora_fin'])];
            if ($slot['estado_cita'] !== null && $slot['cod_esp'] !== $specialtyCode) {
                $protected[] = [$interval['start'], $interval['end']];
            }
            if ($slot['cod_esp'] === $specialtyCode && in_array($slot['estado_disponibilidad'], ['Disponible', 'Ocupado'], true) && abs($interval['end'] - $interval['start'] - $doctor['duracion_minutos']) < 1e-9) {
                $slots[] = $interval;
            }
            if ($slot['estado_cita'] !== null) {
                $confirmed[] = $interval;
            }
        }
        $context = array_merge($context, ['doctor' => $doctorCode, 'specialty' => $specialtyCode, 'date' => $date,
            'analysis_fingerprint' => hash('sha256', json_encode($doctor['estadistica']['metricas']['consulta'], JSON_THROW_ON_ERROR)),
            'duration' => $context['duration'] ?? $doctor['duracion_minutos'], 'appointments' => $appointments,
            'available' => $day['available'], 'pauses' => $day['pauses'], 'blocks' => $day['blocks'],
            'close' => $day['hours'] ? max(array_column($day['hours'], 1)) : 0, 'protected' => $protected,
            'extraordinary' => $extra, 'confirmed' => $confirmed,
            'actual_schedule' => $this->calendar->feasibleSlots($slots, $day['available'], array_merge($protected, array_map(fn ($e) => [$e['start'], $e['end']], $extra))),
            'actual_slots' => count($this->calendar->feasibleSlots($slots, $day['available'], array_merge($protected, array_map(fn ($e) => [$e['start'], $e['end']], $extra))))]);

        return $context;
    }
}
