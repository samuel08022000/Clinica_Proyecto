<?php

namespace Tests\Support;

use App\Services\Queues\DiscreteEventSimulator;
use App\Services\Queues\QueueEvaluationInput;
use App\Services\Queues\ResourceCalendarService;
use App\Services\Queues\ScheduleRecommendationService;
use App\Services\Queues\TemporalQueueEvaluator;
use DateTimeImmutable;

/** Entirely synthetic, reproducible experimental ledger. No database or authenticated service. */
final class QueueExperimentCampaign
{
    public function run(int $replications = 30, int $seed = 28112026): array
    {
        $definitions = [
            ['demanda_baja', 3, 22, .1, 0], ['demanda_moderada', 5, 30, .35, 5],
            ['cercana_capacidad', 8, 30, .5, 5], ['saturacion', 14, 35, .5, 5],
            ['consultas_prolongadas', 8, 48, 1.0, 5], ['llegadas_tardias_anticipadas', 8, 30, .4, 20],
            ['pausas_bloqueos', 8, 30, .5, 5], ['cupos_preventivos_extraordinarios', 10, 30, .5, 5],
            ['varias_especialidades', 10, 30, .5, 5], ['sin_historico', 8, 30, .5, 5],
            ['historico_escaso_inconsistente', 8, 30, .5, 5], ['activa_fuera_historial', 8, 30, .5, 5],
        ];
        $result = [];
        foreach ($definitions as $index => [$name, $demand, $mean, $cv, $arrivalSd]) {
            $context = ['doctor' => 'SYN-M', 'specialty' => 'SYN-E', 'date' => '2026-11-28', 'duration' => 30,
                'available' => [[480, 720]], 'close' => 720, 'completo' => true, 'protected' => [], 'appointments' => []];
            if ($index === 6) {
                $context['available'] = [[480, 570], [585, 630], [660, 720]];
                $context['pauses'] = [[570, 585]];
                $context['blocks'] = [[630, 660]];
            }
            if ($index === 7) {
                $context['protected'] = [[540, 570]];
                $context['extraordinary'] = [['start' => 720, 'end' => 750]];
            }
            if ($index === 8) {
                $context['protected'] = [[540, 570], [630, 660]];
                $context['appointments'] = [
                    ['appointment' => 'SYN-OTHER-1', 'specialty' => 'SYN-OTHER', 'state' => 'Confirmada', 'start' => 540, 'end' => 570],
                    ['appointment' => 'SYN-OTHER-2', 'specialty' => 'SYN-OTHER', 'state' => 'Confirmada', 'start' => 630, 'end' => 660],
                ];
            }
            $quality = $index >= 9 ? [] : ['metricas' => ['consulta' => ['estado' => 'descriptivo', 'media' => $mean, 'cv' => $cv, 'n' => 30, 'dias' => 5]]];
            $parameters = ['demand' => $demand, 'replications' => $replications, 'seed' => $seed + $index,
                'service_cv' => $cv, 'arrival_sd' => $arrivalSd, 'no_show' => .05, 'cancellation' => .05,
                'every' => 3, 'margin' => 10, 'max_overtime' => 120, 'objective' => 'equilibrio'];
            $planning = (new ScheduleRecommendationService)->recommend($context, $parameters, $quality);
            foreach ($planning['alternativas'] as $plan) {
                $m = $plan['metricas'];
                if (abs($demand - $m['atendidos'] - $m['no_atendidos'] - $m['cancelados'] - $m['inasistentes']) > 1e-8) {
                    throw new \LogicException('No se conserva demanda en '.$name);
                }
            }
            $evaluation = $this->evaluation($planning['alternativas'][0]['ejemplo'], $context, $index);
            $result[] = ['id' => $index + 1, 'name' => $name, 'synthetic' => true, 'planning' => $planning,
                'temporal_evaluation' => $evaluation,
                'inconsistency_guard' => $index === 10 ? (new ScheduleRecommendationService)->recommend([], [], ['inconsistencia_servidor' => true]) : null];
        }

        return ['source' => 'synthetic', 'calibration' => 'no_calibrado', 'seed' => $seed, 'replications' => $replications,
            'model' => ScheduleRecommendationService::VERSION, 'scenarios' => $result, 'case_study' => $this->caseStudy(),
            'limits' => 'Los sorteos de duración, desviación respecto a H, cancelación e inasistencia permanecen por identidad y réplica. A cambia con el nuevo H más la misma desviación; no se mantiene una llegada absoluta al cambiar una cita hipotética. Cancelación e inasistencia se materializan solo si hay asignación; los solicitantes sin slot siguen diferidos aunque tengan componentes latentes. Cupos extraordinarios permanecen reservados, no se añaden pacientes para ocuparlos. Espera resumida solo de atendidos, cronología conserva los demás. IC Monte Carlo aproximado entre réplicas, sin incertidumbre de parámetros ni validez clínica.'];
    }

    private function stamp(float $minute): string
    {
        $epoch = (new DateTimeImmutable('2026-11-28T00:00:00-04:00'))->format('U');

        return DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', (float) $epoch + $minute * 60))->setTimezone(new \DateTimeZone('America/La_Paz'))->format('Y-m-d\TH:i:s.uP');
    }

    private function evaluation(array $simulation, array $context, int $scenario): array
    {
        $appointments = $history = [];
        foreach ($simulation['cronologia'] as $p) {
            if ($p['H'] === null) {
                continue; // Exogenous unassigned requests remain in planning; they are not admitted queue patients.
            }
            $state = match ($p['status']) {
                'atendido' => 'Atendida', 'cancelado' => 'Cancelada', 'inasistente' => 'No Asistió', default => 'En Espera',
            };
            $appointments[] = ['cod_cit' => $p['patient'], 'cod_pac' => $p['patient'], 'cod_med' => $context['doctor'], 'cod_esp' => $context['specialty'],
                'fecha' => $context['date'], 'hora_inicio' => substr($this->stamp($p['H']), 11, 8),
                'hora_fin' => substr($this->stamp($p['H'] + 30), 11, 8), 'estado' => $state,
                'hora_llegada_checkin' => $p['A'] === null ? null : $this->stamp($p['A']), 'checkin_por_usu' => $p['A'] === null ? null : 'SYN-S',
                'hora_inicio_atencion' => $p['B'] === null ? null : $this->stamp($p['B']), 'fecha_atencion' => $p['F'] === null ? null : $this->stamp($p['F']),
                'cancelled_at' => $state === 'Cancelada' ? $this->stamp($p['H'] - 60) : null,
                'no_show_at' => $state === 'No Asistió' ? $this->stamp($p['H'] + 30) : null,
                'known_at' => '2026-11-20T00:00:00-04:00', 'compatible' => true, 'duration' => 30];
        }
        // Controlled prolonged open service, strictly longer than every training observation.
        if ($scenario === 11 && $appointments) {
            $appointments[0]['estado'] = 'Atendida';
            $appointments[0]['hora_llegada_checkin'] = '2026-11-28T08:00:00-04:00';
            $appointments[0]['hora_inicio_atencion'] = '2026-11-28T08:00:00-04:00';
            $appointments[0]['fecha_atencion'] = '2026-11-28T11:00:00-04:00';
            // The rest of this alternate synthetic truth must not overlap the prolonged consultation.
            $next = 660.0;
            foreach ($appointments as $i => &$row) {
                if ($i && $row['estado'] === 'Atendida') {
                    $row['hora_inicio_atencion'] = $this->stamp($next);
                    $row['fecha_atencion'] = $this->stamp($next + 30);
                    $next += 30;
                }
            } unset($row);
        }
        if ($scenario !== 9) {
            for ($day = 0; $day < 5; $day++) {
                for ($i = 0; $i < ($scenario === 10 ? 1 : 6); $i++) {
                    $date = '2026-11-'.(22 + $day);
                    $b = new DateTimeImmutable($date.'T08:00:00-04:00');
                    $b = $b->modify('+'.($i * 60).' minutes');
                    $f = $b->modify('+'.[20, 30, 40, 50, 30, 40][$i].' minutes');
                    $history[] = ['cod_cit' => 'SYN-H-'.$day.'-'.$i, 'cod_med' => $context['doctor'], 'cod_esp' => $context['specialty'],
                        'fecha' => $date, 'hora_inicio' => $b->format('H:i:s'), 'hora_fin' => $f->format('H:i:s'), 'estado' => 'Atendida',
                        'hora_llegada_checkin' => $b->modify('-5 minutes')->format(DATE_ATOM), 'checkin_por_usu' => 'SYN-S',
                        'hora_inicio_atencion' => $b->format(DATE_ATOM), 'fecha_atencion' => $f->format(DATE_ATOM), 'known_at' => $f->format(DATE_ATOM)];
                }
            }
        }
        $captures = array_map(fn ($time) => new DateTimeImmutable('2026-11-28T'.$time.':00-04:00'), ['08:05', '08:25', '08:45', '09:05', '09:25', '09:45', '10:15', '10:45', '11:15']);
        $calendar = array_merge($context, ['known_at' => '2026-11-20T00:00:00-04:00', 'version' => 'synthetic-static-1']);
        $calendar['protected'] = array_map(fn ($interval) => ['start' => $interval[0], 'end' => $interval[1], 'appointment' => null], $context['protected']);

        return (new TemporalQueueEvaluator)->evaluate(new QueueEvaluationInput($appointments, $history, $captures,
            [$context['doctor'].'|'.$context['date'] => $calendar], new DateTimeImmutable('2026-11-28T20:00:00-04:00')));
    }

    public function caseStudy(): array
    {
        $calendar = new ResourceCalendarService;
        $simulator = new DiscreteEventSimulator;
        $r = ['SYN-M' => ['available' => [[480, 600], [615, 750]], 'pauses' => [[600, 615]], 'specialties' => ['SYN-E'], 'close' => 750]];
        $results = [];
        foreach (['absorcion_parcial' => [40, 30, 30, 35, 30, 30], 'margen_insuficiente' => [80, 70, 60, 45, 30, 30]] as $name => $durations) {
            $patients = [];
            foreach ($durations as $i => $duration) {
                $patients[] = ['id' => 'SYN-P'.($i + 1), 'doctor' => 'SYN-M', 'specialty' => 'SYN-E', 'duration' => $duration, 'offset' => 0];
            }
            $results[$name] = ['A' => $simulator->simulate($calendar->template($r['SYN-M']['available'], 30), $patients, $r),
                'B' => $simulator->simulate($calendar->template($r['SYN-M']['available'], 30, 2, 10), $patients, $r)];
        }

        return $results;
    }
}
