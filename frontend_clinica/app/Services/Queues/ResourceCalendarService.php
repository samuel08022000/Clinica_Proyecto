<?php

namespace App\Services\Queues;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Pure calendar algebra. Daily coordinates are local minutes after midnight, intervals [a,b). */
final class ResourceCalendarService
{
    /** Earliest non-preemptive start; never crosses a protected interval. */
    public function nextAvailable(float $candidate, float $duration, array $available): ?float
    {
        if (! is_finite($candidate + $duration) || $duration <= 0) {
            throw new InvalidArgumentException('Evento no válido.');
        }
        foreach ($this->union($available) as [$a,$b]) {
            $start = max($a, $candidate);
            if ($start + $duration <= $b + 1e-9) {
                return $start;
            }
        }

        return null;
    }

    public function union(array $intervals): array
    {
        foreach ($intervals as $i) {
            if (count($i) !== 2 || ! is_numeric($i[0]) || ! is_numeric($i[1]) || ! is_finite((float) $i[0]) || ! is_finite((float) $i[1]) || $i[1] < $i[0]) {
                throw new InvalidArgumentException('Intervalo inválido.');
            }
        }
        usort($intervals, fn ($a, $b) => $a[0] <=> $b[0]);
        $result = [];
        foreach ($intervals as [$a, $b]) {
            if ($b <= $a) {
                continue;
            }
            $last = count($result) - 1;
            if ($last >= 0 && $a <= $result[$last][1]) {
                $result[$last][1] = (float) max($b, $result[$last][1]);
            } else {
                $result[] = [(float) $a, (float) $b];
            }
        }

        return $result;
    }

    public function subtract(array $intervals, array $cuts): array
    {
        $result = $this->union($intervals);
        foreach ($this->union($cuts) as [$a, $b]) {
            $next = [];
            foreach ($result as [$x, $y]) {
                if ($b <= $x || $a >= $y) {
                    $next[] = [$x, $y];
                } else {
                    if ($a > $x) {
                        $next[] = [$x, $a];
                    }
                    if ($b < $y) {
                        $next[] = [$b, $y];
                    }
                }
            }
            $result = $next;
        }

        return $result;
    }

    public function intersection(array $left, array $right): array
    {
        $out = [];
        foreach ($this->union($left) as [$a, $b]) {
            foreach ($this->union($right) as [$x, $y]) {
                if (min($b, $y) > max($a, $x)) {
                    $out[] = [max($a, $x), min($b, $y)];
                }
            }
        }

        return $this->union($out);
    }

    public function minutes(array $intervals): float
    {
        return array_sum(array_map(fn ($i) => $i[1] - $i[0], $this->union($intervals)));
    }

    public function minute(string $time): float
    {
        if (! preg_match('/^(\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?$/D', $time, $m) || (int) $m[1] > 23 || (int) $m[2] > 59 || (int) ($m[3] ?? 0) > 59) {
            throw new InvalidArgumentException('Hora clínica inválida.');
        }

        return (int) $m[1] * 60 + (int) $m[2] + (int) ($m[3] ?? 0) / 60;
    }

    public function clock(float $minute): string
    {
        $seconds = (int) round($minute * 60);

        return sprintf('%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
    }

    public function day(array $schedules, array $blocks, string $date, ?DateTimeImmutable $capture = null): array
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('America/La_Paz'));
        if (! $d || $d->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Fecha inválida.');
        }
        $hours = $cuts = $pauses = [];
        foreach ($schedules as $h) {
            if ((int) $h['dia_semana'] !== (int) $d->format('N')) {
                continue;
            }
            $hours[] = [$this->minute($h['hora_inicio']), $this->minute($h['hora_fin'])];
            if ($h['pausa_inicio'] !== null && $h['pausa_fin'] !== null) {
                $pauses[] = [$this->minute($h['pausa_inicio']), $this->minute($h['pausa_fin'])];
            }
        }
        foreach ($blocks as $b) {
            if ($b['fecha_bloqueo'] !== $date) {
                continue;
            }
            $cuts[] = $b['hora_inicio'] === null || $b['hora_fin'] === null ? [0, 1440] : [$this->minute($b['hora_inicio']), $this->minute($b['hora_fin'])];
        }
        $available = $this->subtract($hours, array_merge($cuts, $pauses));
        if ($capture !== null) {
            $capture = $capture->setTimezone(new DateTimeZone('America/La_Paz'));
            if ($date > $capture->format('Y-m-d')) {
                $available = [];
            } elseif ($date === $capture->format('Y-m-d')) {
                $available = $this->intersection($available, [[0, $this->minute($capture->format('H:i:s'))]]);
            }
        }

        return ['available' => $available, 'hours' => $this->union($hours), 'pauses' => $this->union($pauses), 'blocks' => $this->union($cuts), 'minutes' => $this->minutes($available)];
    }

    /** Integrated nominal capacity, never product of averages. Each resource is counted once. */
    public function nominal(array $resources): ?float
    {
        $total = 0.0;
        $seen = [];
        foreach ($resources as $r) {
            if (isset($seen[$r['doctor']])) {
                throw new InvalidArgumentException('Recurso físico duplicado.');
            }
            $seen[$r['doctor']] = true;
            if ($r['mu'] === null || $r['hours'] === null) {
                return null;
            }
            if (! is_finite((float) $r['mu']) || ! is_finite((float) $r['hours']) || $r['mu'] < 0 || $r['hours'] < 0) {
                throw new InvalidArgumentException('Capacidad inválida.');
            }
            $total += $r['hours'] * $r['mu'];
        }

        return $total;
    }

    /** Maximum mutually compatible physical slot count; alternatives across specialties are not additive. */
    public function feasibleSlots(array $slots, array $available, array $protected = []): array
    {
        $free = $this->subtract($available, $protected);
        $candidates = array_filter($slots, function ($s) use ($free) {
            foreach ($free as [$a, $b]) {
                if ($s['start'] >= $a && $s['end'] <= $b && $s['end'] > $s['start']) {
                    return true;
                }
            }

            return false;
        });
        usort($candidates, fn ($a, $b) => [$a['end'], $a['start']] <=> [$b['end'], $b['start']]);
        $result = [];
        $end = -INF;
        foreach ($candidates as $s) {
            if ($s['start'] >= $end) {
                $result[] = $s;
                $end = $s['end'];
            }
        }

        return $result;
    }

    /** Complete proposed template. Recovery is absence of NEW bookings, not a server vacation. */
    public function template(array $available, float $duration, int $every = 0, float $recovery = 0, array $protected = []): array
    {
        if (! is_finite($duration) || $duration < 5 || $duration > 180 || $every < 0 || $recovery < 0 || $recovery > 60) {
            throw new InvalidArgumentException('Parámetros de agenda inválidos.');
        }
        $rows = [];
        $count = 0;
        foreach ($this->subtract($available, $protected) as [$a, $b]) {
            $cursor = $a;
            while ($cursor + $duration <= $b + 1e-9) {
                $rows[] = ['start' => $cursor, 'end' => $cursor + $duration, 'type' => 'consulta'];
                $cursor += $duration;
                $count++;
                if ($every > 0 && $count % $every === 0 && $recovery > 0 && $cursor + $recovery + $duration <= $b + 1e-9) {
                    $rows[] = ['start' => $cursor, 'end' => $cursor + $recovery, 'type' => 'recuperacion'];
                    $cursor += $recovery;
                }
            }
            if ($cursor < $b) {
                $rows[] = ['start' => $cursor, 'end' => $b, 'type' => 'fragmento'];
            }
        }
        foreach ($this->intersection($available, $protected) as [$a, $b]) {
            $rows[] = ['start' => $a, 'end' => $b, 'type' => 'protegido'];
        }
        usort($rows, fn ($a, $b) => $a['start'] <=> $b['start']);

        return $rows;
    }

    /** A measured numerator does not establish a verified historical denominator. */
    public function observedUtilization(array $serviceIntervals, array $available, bool $availabilityVerified): array
    {
        $minutes = $this->minutes($available);
        $busy = $this->minutes($this->intersection($serviceIntervals, $available));

        return ['minutos_atencion_union' => $busy, 'minutos_disponibles' => $minutes,
            'valor' => $availabilityVerified && $minutes > 0 ? 100 * $busy / $minutes : null,
            'disponibilidad_verificada' => $availabilityVerified];
    }
}
