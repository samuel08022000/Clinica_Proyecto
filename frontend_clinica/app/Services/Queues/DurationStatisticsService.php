<?php

namespace App\Services\Queues;

use DateTimeImmutable;
use DateTimeZone;

final class DurationStatisticsService
{
    /** Hyndman–Fan type 7: h=(n-1)p, linear interpolation of adjacent order statistics. */
    public function describe(array $values): array
    {
        $values = array_values(array_filter($values, fn ($v) => is_numeric($v) && is_finite((float) $v)));
        sort($values, SORT_NUMERIC);
        $n = count($values);
        $mean = $n ? array_sum($values) / $n : null;
        $variance = $n > 1 ? array_sum(array_map(fn ($v) => ($v - $mean) ** 2, $values)) / ($n - 1) : null;
        $sd = $variance === null ? null : sqrt($variance);
        $quantile = fn (float $p): ?float => $this->quantileSorted($values, $p);

        return ['n' => $n, 'media' => $mean, 'mediana' => $quantile(0.5), 'varianza' => $variance,
            'desviacion' => $sd, 'p50' => $quantile(0.5), 'p80' => $quantile(0.8), 'p90' => $quantile(0.9),
            'cv' => $mean !== null && $mean > 0 && $sd !== null ? $sd / $mean : null,
            'percentiles' => 'Tipo 7: interpolación lineal, h=(n-1)p'];
    }

    /** Linear type-7 quantile shared by planning and conditional residual estimates. */
    public function percentile(array $values, float $p): ?float
    {
        if (! is_finite($p) || $p < 0 || $p > 1) {
            throw new \InvalidArgumentException('Percentil inválido.');
        }
        $values = array_values(array_filter($values, fn ($v) => is_numeric($v) && is_finite((float) $v)));
        sort($values, SORT_NUMERIC);

        return $this->quantileSorted($values, $p);
    }

    private function quantileSorted(array $values, float $p): ?float
    {
        $n = count($values);
        if (! $n) {
            return null;
        }
        $h = ($n - 1) * $p;
        $j = (int) floor($h);

        return (float) ($values[$j] + ($h - $j) * ($values[min($j + 1, $n - 1)] - $values[$j]));
    }

    public function instant(mixed $value, DateTimeImmutable $capture): array
    {
        if ($value === null || $value === '') {
            return [null, 'marca_ausente'];
        }
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}(?::?\d{2})?)?$/D', $value)) {
            return [null, 'marca_invalida'];
        }
        try {
            $time = new DateTimeImmutable($value, new DateTimeZone('America/La_Paz'));
            $errors = DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) {
                return [null, 'marca_invalida'];
            }
            if ($time > $capture) {
                return [null, 'marca_futura'];
            }

            return [$time, null];
        } catch (\Exception) {
            return [null, 'marca_invalida'];
        }
    }

    /** No identities: each row contains only resource codes, state, scheduled/observed instants. */
    public function analyze(array $rows, DateTimeImmutable $capture, array $period, int $minimum = 30, int $minimumDays = 5, array $calendars = [], float $waitTarget = 30): array
    {
        $metrics = ['espera', 'consulta', 'total', 'retraso', 'tardanza'];
        $values = array_fill_keys($metrics, []);
        $excluded = array_fill_keys($metrics, []);
        $daily = $days = $arrivals = $serviceIntervals = [];
        $validArrivals = $completed = $open = $unaccredited = $unresolved = 0;
        $inconsistent = false;
        $legacy = [];
        foreach ($rows as $row) {
            $date = $row['fecha'];
            $doctor = $row['cod_med'];
            [$a, $ea] = $this->instant($row['hora_llegada_checkin'] ?? null, $capture);
            [$b, $eb] = $this->instant($row['hora_inicio_atencion'] ?? null, $capture);
            [$f, $ef] = $this->instant($row['fecha_atencion'] ?? null, $capture);
            $futureDate = $date > $capture->setTimezone(new DateTimeZone('America/La_Paz'))->format('Y-m-d');
            $active = in_array($row['estado'], ['En Espera', 'Atendida'], true);
            $closed = $row['estado'] === 'Atendida';
            $arrivalOk = $a !== null && ! empty($row['checkin_por_usu']) && ! $futureDate;
            if (! $futureDate && ($active || ($row['hora_llegada_checkin'] ?? null) !== null) && ! $arrivalOk) {
                $unaccredited++;
            }
            $scheduledEnd = new DateTimeImmutable($date.' '.$row['hora_fin'], new DateTimeZone('America/La_Paz'));
            if ($row['estado'] === 'Confirmada' && $scheduledEnd < $capture) {
                $unresolved++;
            }
            if ($arrivalOk) {
                $validArrivals++;
                $arrivals[$doctor][$date][] = $a;
            }
            if ($closed && $f !== null && ! $futureDate) {
                $completed++;
            }
            if ($row['estado'] === 'En Espera' && $b !== null) {
                $open++;
            }
            if (($row['consultas_abiertas'] ?? 0) > 1) {
                $inconsistent = true;
            }
            $invalidOrder = ($a && $b && $b < $a) || ($b && $f && $f < $b) || ($a && $f && $f < $a);
            $presentErrors = [];
            foreach (['hora_llegada_checkin' => $ea, 'hora_inicio_atencion' => $eb, 'fecha_atencion' => $ef] as $field => $error) {
                if (($row[$field] ?? null) !== null && $row[$field] !== '' && $error !== null) {
                    $presentErrors[] = $error;
                }
            }
            $reason = $futureDate ? 'fecha_programada_futura' : ($invalidOrder ? 'cronologia_invertida' : ($presentErrors[0] ?? null));
            $h = new DateTimeImmutable($date.' '.$row['hora_inicio'], new DateTimeZone('America/La_Paz'));
            $v = [
                'espera' => $active && $arrivalOk && $b ? ((float) $b->format('U.u') - (float) $a->format('U.u')) / 60 : null,
                'consulta' => $closed && $b && $f ? ((float) $f->format('U.u') - (float) $b->format('U.u')) / 60 : null,
                'total' => $closed && $arrivalOk && $f ? ((float) $f->format('U.u') - (float) $a->format('U.u')) / 60 : null,
                'retraso' => $active && $b ? max(0, ((float) $b->format('U.u') - (float) $h->format('U.u')) / 60) : null,
                'tardanza' => $arrivalOk ? ((float) $a->format('U.u') - (float) $h->format('U.u')) / 60 : null,
            ];
            foreach ($metrics as $metric) {
                $needs = match ($metric) {
                    'espera' => [$ea, $eb], 'consulta' => [$eb, $ef], 'total' => [$ea, $ef],
                    'retraso' => [$eb], default => [$ea],
                };
                $why = $reason;
                if ($why === null && $v[$metric] === null) {
                    $why = current(array_filter($needs)) ?: 'estado_o_acreditacion_incompatible';
                }
                if ($why === null && $metric === 'consulta' && $v[$metric] <= 0) {
                    $why = 'duracion_no_positiva';
                }
                if ($why !== null) {
                    $excluded[$metric][$why] = ($excluded[$metric][$why] ?? 0) + 1;
                } else {
                    $values[$metric][] = $v[$metric];
                    $days[$metric][$date] = true;
                }
            }
            if (! $reason && $closed && $b && $f && $f > $b) {
                $serviceIntervals[$doctor][] = [(float) $b->format('U.u') / 60, (float) $f->format('U.u') / 60];
            }
            if (! $reason && $closed && $arrivalOk && $f && $f >= $a && (float) $f->format('U.u') - (float) $a->format('U.u') <= 43200) {
                $legacy[] = ((float) $f->format('U.u') - (float) $a->format('U.u')) / 60;
            }
            $key = $doctor.'|'.$row['cod_esp'].'|'.$date;
            if (! isset($daily[$key])) {
                $daily[$key] = ['cod_med' => $doctor, 'cod_esp' => $row['cod_esp'], 'fecha' => $date,
                    'llegadas' => 0, 'atendidas' => 0, 'muestra_empirica' => 0, 'suma_w_empirico_min' => 0,
                    'muestra_espera' => 0, 'suma_espera' => 0, 'muestra_consulta' => 0, 'suma_consulta' => 0,
                    'muestra_retraso' => 0, 'suma_retraso' => 0, 'suma_programada' => 0, 'muestra_total' => 0, 'suma_total' => 0];
            }
            $daily[$key]['llegadas'] += (int) $arrivalOk;
            $daily[$key]['atendidas'] += (int) ($closed && ! $futureDate);
            foreach (['espera', 'consulta', 'total', 'retraso'] as $metric) {
                $valid = ! $reason && $v[$metric] !== null && ($metric !== 'consulta' || $v[$metric] > 0);
                if ($valid) {
                    $daily[$key]['muestra_'.$metric]++;
                    $daily[$key]['suma_'.$metric] += $v[$metric];
                    if ($metric === 'consulta') {
                        $cal = new ResourceCalendarService;
                        $daily[$key]['suma_programada'] += $cal->minute($row['hora_fin']) - $cal->minute($row['hora_inicio']);
                    }
                }
            }
            if (! $reason && $closed && $arrivalOk && $f && (float) $f->format('U.u') - (float) $a->format('U.u') <= 43200) {
                $daily[$key]['muestra_empirica']++;
                $daily[$key]['suma_w_empirico_min'] += ((float) $f->format('U.u') - (float) $a->format('U.u')) / 60;
            }
        }
        // Interarrival intervals are within the same doctor/date/available segment only.
        $interarrival = [];
        foreach ($arrivals as $doctor => $dates) {
            foreach ($dates as $date => $times) {
                usort($times, fn ($a, $b) => $a <=> $b);
                foreach (($calendars[$doctor][$date] ?? []) as [$start, $end]) {
                    $previous = null;
                    foreach ($times as $time) {
                        $local = $time->setTimezone(new DateTimeZone('America/La_Paz'));
                        if ($local->format('Y-m-d') !== $date) {
                            continue;
                        }
                        $m = (int) $local->format('H') * 60 + (int) $local->format('i') + (int) $local->format('s') / 60;
                        if ($m < $start || $m >= $end) {
                            continue;
                        }
                        if ($previous !== null) {
                            $interarrival[] = ((float) $time->format('U.u') - (float) $previous->format('U.u')) / 60;
                        }
                        $previous = $time;
                    }
                }
            }
        }
        $described = [];
        foreach ($metrics as $metric) {
            $s = $this->describe($values[$metric]);
            $described[$metric] = $s + ['excluidas' => array_sum($excluded[$metric]), 'motivos' => $excluded[$metric],
                'cobertura' => count($rows) ? $s['n'] / count($rows) : null, 'dias' => count($days[$metric] ?? []),
                'periodo' => $period, 'fuente' => 'citas: marcas registradas; fecha_atencion es cierre',
                'estado' => $s['n'] >= max(2, $minimum) && count($days[$metric] ?? []) >= max(1, $minimumDays) ? 'descriptivo' : 'insuficiente',
                'calibracion' => 'no_calibrado'];
        }
        $cal = new ResourceCalendarService;
        $overlap = false;
        $busy = 0.0;
        foreach ($serviceIntervals as $intervals) {
            $sum = array_sum(array_map(fn ($i) => $i[1] - $i[0], $intervals));
            $union = $cal->minutes($intervals);
            if ($sum > $union + 1e-9) {
                $overlap = true;
            }
            $busy += $union;
        }

        $series = [];
        foreach ($daily as $d) {
            foreach (['espera', 'consulta', 'retraso'] as $metric) {
                $date = $d['fecha'];
                $series[$metric][$date]['n'] = ($series[$metric][$date]['n'] ?? 0) + $d['muestra_'.$metric];
                $series[$metric][$date]['sum'] = ($series[$metric][$date]['sum'] ?? 0) + $d['suma_'.$metric];
            }
        }
        foreach ($series as &$items) {
            ksort($items);
            foreach ($items as &$point) {
                $point['mean'] = $point['n'] ? $point['sum'] / $point['n'] : null;
            }unset($point);
        }unset($items);
        $distributions = [];
        foreach (['espera', 'consulta', 'retraso'] as $metric) {
            $bins = ['0–15 min' => 0, '>15–30 min' => 0, '>30–60 min' => 0, '>60 min' => 0];
            foreach ($values[$metric] as $v) {
                $label = $v <= 15 ? '0–15 min' : ($v <= 30 ? '>15–30 min' : ($v <= 60 ? '>30–60 min' : '>60 min'));
                $bins[$label]++;
            }
            $distributions[$metric] = ['n' => count($values[$metric]), 'buckets' => $bins];
        }
        $within = count(array_filter($values['espera'], fn ($v) => $v <= $waitTarget));

        return ['metricas' => $described, 'evolucion_observada' => $series, 'distribuciones' => $distributions, 'cumplimiento_historico' => ['meta' => $waitTarget, 'n' => count($values['espera']), 'dentro' => $within, 'fuera' => count($values['espera']) - $within, 'porcentaje' => count($values['espera']) ? 100 * $within / count($values['espera']) : null], 'intervalos_llegada' => $this->describe($interarrival), 'llegadas_validas' => $validArrivals,
            'total_registros' => count($rows), 'llegadas_sin_acreditacion' => $unaccredited, 'desenlaces_pendientes' => $unresolved, 'flujo_completo' => $unaccredited === 0 && $unresolved === 0, 'atendidas' => $completed, 'abiertas' => $open,
            'inconsistencia_servidor' => $inconsistent || $overlap, 'minutos_atencion_union' => $busy,
            'valores_consulta' => $values['consulta'], 'valores_retraso' => $values['retraso'], 'intervalos_atencion' => $serviceIntervals, 'diarias' => array_values($daily),
            'legado' => $this->describe($legacy), 'periodo' => $period,
            'mensaje' => $described['consulta']['estado'] === 'insuficiente' ? 'Datos históricos insuficientes' : 'Estadísticas descriptivas; pronóstico no calibrado',
            'criterio' => ['min_observaciones' => $minimum, 'min_dias' => $minimumDays, 'nota' => 'Umbrales de revisión, no garantía de validez ni calibración.']];
    }
}
