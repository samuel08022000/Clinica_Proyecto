<?php

namespace App\Services\Queues;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Walk-forward replay. Never queries SQL, persists predictions or reads future outcomes into model inputs. */
final class TemporalQueueEvaluator
{
    public function __construct(private DynamicQueueProjector $projector = new DynamicQueueProjector,
        private DurationStatisticsService $statistics = new DurationStatisticsService,
        private QueueEstimatePresenter $presenter = new QueueEstimatePresenter,
        private PredictionEvaluationMetrics $metrics = new PredictionEvaluationMetrics) {}

    public function evaluate(QueueEvaluationInput $input): array
    {
        $captures = $input->captures;
        usort($captures, fn ($a, $b) => $a <=> $b);
        $cases = $notEvaluable = [];
        foreach ($captures as $capture) {
            $capture = $capture->setTimezone(new DateTimeZone('America/La_Paz'));
            $date = $capture->format('Y-m-d');
            $rows = $originals = [];
            foreach ($input->appointments as $original) {
                if ($this->requiredTime($original['known_at'] ?? null) > $capture) {
                    continue;
                }
                $row = $this->replay($original, $capture);
                if ($row['fecha'] === $date || ($row['estado'] === 'En Espera' && $row['hora_inicio_atencion'] !== null)) {
                    $rows[$row['cod_med']][] = $row;
                    $originals[$row['cod_cit']] = $original;
                }
            }
            foreach ($rows as $doctor => $appointments) {
                $calendar = $this->calendarAt($input->calendars[$doctor.'|'.$date] ?? [], $capture);
                $history = [];
                // Outcome-gated training, separately for each physical doctor/specialty.
                foreach ($input->history as $h) {
                    $finish = $this->time($h['fecha_atencion'] ?? null);
                    if ($h['cod_med'] === $doctor && $h['estado'] === 'Atendida' && $finish && $finish <= $capture
                        && $h['fecha'] >= $capture->modify('-90 days')->format('Y-m-d') && $h['fecha'] <= $date
                        && ($h['known_at'] ?? null) !== null && $this->requiredTime($h['known_at']) <= $capture) {
                        $history[$h['cod_esp']][] = $h;
                    }
                }
                $samples = [];
                foreach ($history as $specialty => $items) {
                    $s = $this->statistics->analyze($items, $capture, []);
                    $samples[$specialty] = ['samples' => $s['valores_consulta'], 'days' => $s['metricas']['consulta']['dias']];
                }
                foreach ($appointments as &$appointment) {
                    // A present-day nominal setting is not evidence of a past setting.
                    if ($input->source !== 'synthetic') {
                        $appointment['duration'] = $calendar['durations'][$appointment['cod_esp']] ?? null;
                    }
                } unset($appointment);
                $snapshot = $this->projector->project(new QueueProjectionInput($doctor, $date, $capture, $appointments,
                    $calendar['available'] ?? [], array_merge($calendar['blocks'] ?? [], $calendar['pauses'] ?? []),
                    $calendar['protected'] ?? [], $samples, projectionsEnabled: $calendar !== null, exclusiveAttention: true,
                    minimumObservations: $input->minimumObservations, minimumDays: $input->minimumDays, minimumTail: $input->minimumTail));
                $visible = array_column($appointments, null, 'cod_cit');
                $activeElapsed = null;
                foreach ($snapshot->appointments as $candidate) {
                    if ($candidate->observed->serviceCurrent !== null) {
                        $activeElapsed = max($activeElapsed ?? 0, $candidate->observed->serviceCurrent);
                    }
                }
                foreach ($snapshot->appointments as $id => $result) {
                    if ($result->state === 'Inconsistente') {
                        $notEvaluable[] = ['appointment' => $id, 'capture' => $capture->format(DATE_ATOM), 'reason' => $result->abstention];
                    }
                    if ($visible[$id]['estado'] !== 'En Espera' || $visible[$id]['hora_inicio_atencion'] !== null || $result->observed->arrival === null) {
                        continue;
                    }
                    if (count($cases) >= 2000) {
                        throw new InvalidArgumentException('La evaluación admite hasta 2000 casos elegibles; reduce capturas o citas.');
                    }
                    $published = $this->presenter->patient($result);
                    $actual = $originals[$id];
                    $a = $this->time($actual['hora_llegada_checkin'] ?? null);
                    $b = $this->time($actual['hora_inicio_atencion'] ?? null);
                    $outcomeValid = $a && $b && $a <= $b && $b >= $capture && $b <= $input->outcomeCutoff;
                    $remaining = $outcomeValid ? $this->minutes($b, $capture) : null;
                    $p = $published['estimate']['remaining'];
                    $cases[] = ['appointment' => $id, 'capture' => $capture->format('Y-m-d\TH:i:s.uP'),
                        'doctor' => $doctor, 'specialty' => $actual['cod_esp'], 'date' => $date, 'eligible' => true,
                        'prediction' => $p, 'outcome' => $remaining, 'lower' => $published['estimate']['lower'], 'upper' => $published['estimate']['upper'],
                        'start_prediction' => $p === null ? null : (float) $capture->format('U.u') / 60 + $p,
                        'start_outcome' => $outcomeValid ? (float) $b->format('U.u') / 60 : null,
                        'ahead_prediction' => $result->ahead,
                        'ahead_outcome' => $outcomeValid ? $this->actualAhead($input->appointments, $actual, $capture, $b, $input->outcomeCutoff) : null,
                        'internal_prediction' => $result->estimate->remaining, 'internal_source' => $result->estimate->source,
                        'observations' => $result->estimate->observations, 'state' => $result->state,
                        'reason' => $p === null ? ($calendar === null ? 'calendario_historico_no_acreditado' : ($published['abstention'] ?? 'sin_estimacion_publicable')) : null,
                        'horizon' => $remaining === null ? 'sin_desenlace' : $this->band($remaining, $input->horizonCuts),
                        'admitted' => $snapshot->counts['admitidos'], 'active' => $snapshot->counts['en_atencion'] > 0,
                        'active_elapsed_minutes' => $activeElapsed,
                        'active_elapsed_band' => $activeElapsed === null ? 'sin_consulta_activa' : $this->band($activeElapsed, $input->horizonCuts),
                        'training_count' => count($samples[$actual['cod_esp']]['samples'] ?? []),
                        'training_days' => $samples[$actual['cod_esp']]['days'] ?? 0,
                        'agenda_load' => count(array_filter($appointments, fn ($a) => in_array($a['estado'], ['Confirmada', 'En Espera'], true))),
                        'arrival' => ($result->observed->arrivalDeviation ?? 0) < 0 ? 'anticipada' : 'puntual_o_tardia',
                        'calendar_version' => $calendar['version'] ?? null, 'has_pauses_or_blocks' => (bool) array_merge($calendar['pauses'] ?? [], $calendar['blocks'] ?? [])];
                }
            }
        }
        $strata = [];
        foreach (['doctor', 'specialty', 'date', 'horizon', 'admitted', 'active', 'active_elapsed_band', 'arrival', 'training_count', 'agenda_load', 'has_pauses_or_blocks', 'internal_source'] as $axis) {
            $groups = [];
            foreach ($cases as $case) {
                $groups[(string) $case[$axis]][] = $case;
            }
            foreach ($groups as $key => $group) {
                $strata[$axis][$key] = $this->metrics->summarize($group);
            }
        }

        return ['source' => $input->source, 'model_version' => QueueProjectionResult::VERSION, 'calibration' => 'no_calibrado',
            'policy' => 'Predicción publicable por QueueEstimatePresenter; puntos internos y posiciones se informan por separado.',
            'training' => 'Solo eventos conocidos y consultas finalizadas a cada captura; calendario versionado conocido a esa fecha.',
            'horizon_definition' => 'Tiempo observado hasta B, utilizado únicamente para estratificar después de generar la predicción.',
            'remaining_wait_minutes' => $this->metrics->summarize($cases),
            'internal_wait_error_minutes' => $this->metrics->summarize($cases, 'internal_prediction', 'outcome'),
            'start_error_minutes' => $this->metrics->summarize($cases, 'start_prediction', 'start_outcome'),
            'ahead_error_people' => $this->metrics->summarize($cases, 'ahead_prediction', 'ahead_outcome'),
            'not_evaluable' => $notEvaluable, 'strata' => $strata, 'cases' => $cases];
    }

    private function replay(array $row, DateTimeImmutable $capture): array
    {
        foreach (['Cancelada' => 'cancelled_at', 'Reprogramada' => 'rescheduled_at', 'No Asistió' => 'no_show_at'] as $state => $field) {
            if (($row['estado'] ?? null) === $state && empty($row[$field])) {
                throw new InvalidArgumentException('No se puede reconstruir un estado terminal sin fecha de transición.');
            }
        }
        foreach (['hora_llegada_checkin', 'hora_inicio_atencion', 'fecha_atencion'] as $field) {
            $time = $this->time($row[$field] ?? null);
            $row[$field] = $time && $time <= $capture ? $time->format('Y-m-d\TH:i:s.uP') : null;
        }
        if ($row['hora_llegada_checkin'] === null) {
            $row['checkin_por_usu'] = null;
        }
        $row['estado'] = $row['fecha_atencion'] !== null ? 'Atendida' : ($row['hora_llegada_checkin'] !== null ? 'En Espera' : 'Confirmada');
        foreach (['cancelled_at' => 'Cancelada', 'rescheduled_at' => 'Reprogramada', 'no_show_at' => 'No Asistió'] as $field => $state) {
            $at = $this->time($row[$field] ?? null);
            if ($at && $at <= $capture) {
                $row['estado'] = $state;
            }
        }

        return $row;
    }

    private function calendarAt(array $versions, DateTimeImmutable $capture): ?array
    {
        $found = null;
        foreach (isset($versions['known_at']) ? [$versions] : $versions as $version) {
            $known = $this->requiredTime($version['known_at'] ?? null);
            if ($known <= $capture && isset($version['version']) && ($found === null || $known > $this->requiredTime($found['known_at']))) {
                $found = $version;
            }
        }

        return $found;
    }

    private function actualAhead(array $appointments, array $own, DateTimeImmutable $capture, DateTimeImmutable $start, DateTimeImmutable $cutoff): int
    {
        $people = [];
        foreach ($appointments as $other) {
            if ($other['cod_med'] !== $own['cod_med'] || $other['cod_pac'] === $own['cod_pac']) {
                continue;
            }
            $b = $this->time($other['hora_inicio_atencion'] ?? null);
            $f = $this->time($other['fecha_atencion'] ?? null);
            if ($b && $b < $start && $b <= $cutoff && ($b >= $capture || ($f && $f > $capture))) {
                $people[$other['cod_pac']] = true;
            }
        }

        return count($people);
    }

    private function band(float $value, array $cuts): string
    {
        $lower = 0;
        foreach ($cuts as $upper) {
            if ($value < $upper) {
                return $lower.'–<'.$upper.' min';
            }
            $lower = $upper;
        }

        return $lower.'+ min';
    }

    private function minutes(DateTimeImmutable $later, DateTimeImmutable $earlier): float
    {
        return ((float) $later->format('U.u') - (float) $earlier->format('U.u')) / 60;
    }

    private function requiredTime(mixed $value): DateTimeImmutable
    {
        return $this->time($value) ?? throw new InvalidArgumentException('Falta una marca de conocimiento verificable.');
    }

    private function time(mixed $value): ?DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        [$time, $error] = $this->statistics->instant($value, new DateTimeImmutable('9999-12-31T23:59:59+00:00'));
        if ($error !== null) {
            throw new InvalidArgumentException('El ledger contiene una marca inválida; no se reconstruye.');
        }

        return $time;
    }
}
