<?php

namespace App\Services\Administration;

use App\Services\Queues\DurationStatisticsService;
use App\Services\Queues\ResourceCalendarService;
use App\Services\Queues\ScheduleRecommendationService;
use DateTimeImmutable;

/** Commercial vocabulary and data-derived inputs; the existing queue engine owns all simulations. */
final class AgendaPlanningPresenter
{
    public function __construct(private DurationStatisticsService $statistics = new DurationStatisticsService,
        private ResourceCalendarService $calendar = new ResourceCalendarService,
        private ScheduleRecommendationService $recommendations = new ScheduleRecommendationService) {}

    public function statistics(array $rows, array $quality, array $context, DateTimeImmutable $capture): array
    {
        $states = array_count_values(array_column($rows, 'estado'));
        $completedPatients = [];
        foreach ($rows as $row) {
            [$finish] = $this->statistics->instant($row['fecha_atencion'] ?? null, $capture);
            if ($row['estado'] === 'Atendida' && $finish && isset($row['cod_pac'])) {
                $completedPatients[$row['cod_pac']] = true;
            }
        }
        $delays = $quality['valores_retraso'];
        // Punctuality means start at/before H. It is deliberately independent of the check-in wait target.
        $punctual = count(array_filter($delays, fn ($delay) => $delay <= 0));
        $other = count($rows) - ($states['Atendida'] ?? 0) - ($states['Cancelada'] ?? 0) - ($states['No Asistió'] ?? 0);
        $capacity = $occupied = null;
        if (($context['completo'] ?? false) && isset($context['actual_schedule'])) {
            $capacity = count($context['actual_schedule']);
            $occupied = 0;
            foreach ($context['actual_schedule'] as $slot) {
                $occupied += (int) (bool) array_filter($context['appointments'], fn ($a) => $a['specialty'] === $context['specialty']
                    && ! in_array($a['state'], ['Cancelada', 'Reprogramada', 'No Asistió'], true)
                    && abs($a['start'] - $slot['start']) < 1e-9 && abs($a['end'] - $slot['end']) < 1e-9);
            }
        }
        $series = [];
        foreach (['espera', 'consulta'] as $metric) {
            $series[$metric] = [];
            foreach ($quality['evolucion_observada'][$metric] ?? [] as $date => $point) {
                if ($point['mean'] !== null) {
                    $series[$metric][] = ['date' => $date, 'label' => substr($date, 8).'/'.substr($date, 5, 2), 'value' => $point['mean'], 'sample' => $point['n']];
                }
            }
        }

        return ['completed' => $quality['atendidas'], 'unique_patients' => count($completedPatients),
            'wait' => $quality['metricas']['espera'], 'service' => $quality['metricas']['consulta'],
            'punctuality' => ['n' => count($delays), 'within' => $punctual, 'outside' => count($delays) - $punctual,
                'percent' => $delays ? 100 * $punctual / count($delays) : null],
            'states' => [['label' => 'Atendidas', 'value' => $states['Atendida'] ?? 0], ['label' => 'Canceladas', 'value' => $states['Cancelada'] ?? 0],
                ['label' => 'Inasistencias registradas', 'value' => $states['No Asistió'] ?? 0], ['label' => 'Otros estados', 'value' => $other]],
            'state_counts' => $states, 'appointment_count' => count($rows), 'series' => $series,
            'occupation' => ['capacity' => $capacity, 'occupied' => $occupied, 'date' => $context['date'] ?? null,
                'percent' => $capacity !== null && $capacity > 0 ? 100 * $occupied / $capacity : null],
            'excluded' => ['wait' => $quality['metricas']['espera']['excluidas'], 'service' => $quality['metricas']['consulta']['excluidas']],
            'pending_outcomes' => $quality['desenlaces_pendientes']];
    }

    public function proposal(array $context, array $quality, array $rows, bool $enabled): array
    {
        $result = ['state' => 'insufficient', 'kind' => 'collect', 'title' => 'Continuar registrando atenciones',
            'message' => 'Todavía no contamos con suficientes atenciones registradas para recomendar ajustes personalizados. Por ahora se mantiene la configuración actual.',
            'sample' => $quality['metricas']['consulta']['n'], 'days' => $quality['metricas']['consulta']['dias'],
            'baseline' => null, 'suggested' => null, 'applied' => false];
        if (! $enabled) {
            return array_replace($result, ['state' => 'inactive', 'title' => 'Revisar la habilitación del profesional',
                'message' => 'El profesional o el vínculo seleccionado no está habilitado para ofrecer una nueva jornada. Puedes revisar su configuración actual.']);
        }
        if ($quality['inconsistencia_servidor']) {
            return array_replace($result, ['state' => 'inconsistent', 'title' => 'Revisar los registros de atención',
                'message' => 'Hay marcas de atención incompatibles. Se conservan las estadísticas válidas; revisa los registros antes de cambiar la jornada.']);
        }
        if ($quality['metricas']['consulta']['estado'] !== 'descriptivo') {
            return $result;
        }
        $arrival = $quality['metricas']['tardanza'];
        if ($arrival['estado'] !== 'descriptivo' || ! $quality['flujo_completo']) {
            return array_replace($result, ['title' => 'Completar los registros de llegada y cierre',
                'message' => 'Las duraciones registradas ya permiten comparar la atención con los turnos. Faltan llegadas o desenlaces para proponer una distribución completa con suficiente respaldo.']);
        }
        if (! ($context['completo'] ?? false) || ! ($context['compatible'] ?? false)) {
            return array_replace($result, ['state' => 'restrictions', 'title' => 'Revisar las restricciones de agenda',
                'message' => 'No se pudo comprobar toda la disponibilidad y las protecciones de esta jornada. Se mantiene la configuración actual.']);
        }
        if (! $context['available']) {
            return array_replace($result, ['state' => 'no_day', 'title' => 'Sin jornada autorizada en esta fecha',
                'message' => 'Selecciona un día de atención o revisa los horarios registrados. No se propone atender fuera de la jornada autorizada.']);
        }
        $service = $quality['metricas']['consulta'];
        if ($service['media'] > 180 || $service['cv'] === null || $service['cv'] > 2 || $arrival['desviacion'] === null || $arrival['desviacion'] > 60 || abs($arrival['media']) > 240) {
            return array_replace($result, ['state' => 'manual_review', 'title' => 'Revisar la organización de la jornada',
                'message' => 'Los tiempos registrados requieren una revisión con el equipo antes de proponer una distribución automática. Las estadísticas siguen disponibles.']);
        }
        $observedDays = [];
        $resolved = $cancelled = $noShows = 0;
        foreach ($rows as $row) {
            if ($row['estado'] !== 'Reprogramada') {
                $observedDays[$row['fecha']] = ($observedDays[$row['fecha']] ?? 0) + 1;
            }
            $resolved += (int) in_array($row['estado'], ['Atendida', 'Cancelada', 'No Asistió'], true);
            $cancelled += (int) ($row['estado'] === 'Cancelada');
            $noShows += (int) ($row['estado'] === 'No Asistió');
        }
        $demand = $observedDays ? (int) ceil(array_sum($observedDays) / count($observedDays)) : null;
        $booked = count(array_filter($context['appointments'], fn ($a) => $a['date'] === $context['date'] && $a['specialty'] === $context['specialty']
            && ! in_array($a['state'], ['Cancelada', 'Reprogramada', 'No Asistió'], true)));
        $demand = $demand === null ? null : max($booked, $demand);
        if ($demand === null || $demand > 200 || $resolved === 0 || $resolved === $cancelled) {
            return array_replace($result, ['state' => 'manual_review', 'title' => 'Revisar la cobertura de la jornada',
                'message' => 'No hay una referencia comparable de solicitudes y desenlaces dentro del alcance de la recomendación automática. Revisa las reservas y la cobertura con el equipo.']);
        }
        $duration = $context['duration'];
        $parameters = ['demand' => $demand, 'replications' => 8,
            'seed' => hexdec(substr(hash('sha256', $context['doctor'].'|'.$context['specialty'].'|'.$context['date']), 0, 7)),
            'arrival_mean' => $arrival['media'], 'arrival_sd' => $arrival['desviacion'],
            'cancellation' => $cancelled / $resolved, 'no_show' => $noShows / ($resolved - $cancelled),
            'every' => max(2, min(12, (int) floor($this->calendar->minutes($context['available']) / (4 * $duration)))),
            'margin' => max(5, min(30, (int) ceil($service['desviacion']))),
            'max_overtime' => 0, 'objective' => 'equilibrio', 'target' => $quality['cumplimiento_historico']['meta']];
        $analysis = $this->recommendations->recommend($context, $parameters, $quality);
        $id = $analysis['decision']['principal'] ?? null;
        if ($id === null) {
            return array_replace($result, ['state' => 'unavailable', 'title' => 'Sin propuesta comparable para esta jornada',
                'message' => 'Ninguna alternativa ofrece una comparación suficiente bajo las restricciones actuales. Mantén la configuración y revisa la cobertura.']);
        }
        $plan = collect($analysis['alternativas'])->firstWhere('id', $id);
        $base = $analysis['alternativas'][0];
        $kind = $plan['duracion'] > $duration ? 'duration' : ($plan['margen'] > 0 ? 'recovery' : 'maintain');
        $titles = ['duration' => 'Revisar la duración de los turnos', 'recovery' => 'Incorporar espacio para recuperar retrasos', 'maintain' => 'Mantener la distribución actual'];
        $messages = ['duration' => 'Considera turnos de '.$plan['duracion'].' minutos dentro de la jornada autorizada. Revisa primero los compromisos existentes.',
            'recovery' => 'Considera '.$plan['margen'].' minutos entre cada grupo de '.$plan['frecuencia'].' consultas para absorber parte de los retrasos.',
            'maintain' => 'La comparación no justifica cambiar la distribución actual de esta jornada con la información disponible.'];
        $reason = 'Las atenciones válidas duraron en promedio '.number_format($service['media'], 1, ',', '.').' minutos; los turnos reservan '.$duration.' minutos.';
        if ($plan['margen'] > 0 && $service['desviacion'] > 0) {
            $reason .= ' La variación entre consultas hace útil revisar espacios adicionales entre grupos.';
        }
        if ($kind === 'maintain' && round($service['media'], 1) > $duration) {
            $titles[$kind] = 'Revisar duración y cobertura antes de cambiar los turnos';
            $messages[$kind] = 'Las consultas registradas superan el tiempo reservado. La comparación no encuentra una distribución claramente preferible sin comprometer otros objetivos; revisa la duración con el equipo.';
        }
        $capacityDifference = $plan['metricas']['capacidad'] - $base['metricas']['capacidad'];
        $commonWaitDifference = $plan['cohorte_comun']['delta_espera_media'] ?? null;
        $benefit = 'Esta opción requiere revisar la cobertura y los compromisos. La comparación no acredita una reducción de espera para las mismas personas.';
        if ($kind === 'maintain') {
            $benefit = 'Conservar la oferta actual y seguir revisando los tiempos registrados.';
        } elseif ($commonWaitDifference !== null && $commonWaitDifference < -1e-9) {
            $benefit = 'La comparación orientativa sugiere menos espera para las mismas personas atendidas en ambas distribuciones. Depende de las llegadas y de cada atención; no garantiza un tiempo concreto.';
        } elseif ($plan['metricas']['atendidos'] > $base['metricas']['atendidos']) {
            $benefit = 'La comparación orientativa sugiere atender más solicitudes de referencia. La espera puede aumentar; revisa la cobertura junto con los tiempos y compromisos.';
        }

        return ['state' => 'ready', 'kind' => $kind, 'title' => $titles[$kind], 'message' => $messages[$kind], 'reason' => $reason,
            'benefit' => $benefit,
            'sample' => $service['n'], 'days' => $service['dias'], 'reference_demand' => $demand,
            'baseline' => $base, 'suggested' => $plan, 'capacity_difference' => $capacityDifference,
            'coverage_note' => $capacityDifference < 0 ? 'La propuesta ofrece '.abs($capacityDifference).' plazas ordinarias menos que la agenda actual. Menor espera con menor cobertura no implica una mejora automática.'
                : ($capacityDifference > 0 ? 'La propuesta ofrece '.$capacityDifference.' plazas ordinarias más que la agenda actual; revisa la cobertura junto con los compromisos existentes.' : 'La propuesta conserva la capacidad ordinaria ofrecida en la agenda actual.'),
            'applied' => false, 'budget' => ['scenarios' => 1, 'replications' => 8, 'alternatives' => count($analysis['alternativas'])]];
    }
}
