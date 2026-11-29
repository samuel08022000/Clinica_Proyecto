<?php

namespace App\Services\Queues;

use InvalidArgumentException;

/** Pure analytical references. Rates are patients/hour; reported waits are minutes. */
final class QueueMath
{
    public const EPSILON = 1e-12;

    public function stable(float $rho): bool
    {
        return is_finite($rho) && $rho < 1.0;
    }

    public function minimumServers(?float $lambda, ?float $mu): ?int
    {
        $this->nonnegative($lambda, $mu);
        if ($lambda === null || $mu === null || $mu == 0.0) {
            return null;
        }
        if ($lambda == 0.0) {
            return 0;
        }
        $value = $this->rateRatio($lambda, $mu);
        if (! is_finite($value) || $value > PHP_INT_MAX - 2) {
            return null;
        }
        $c = (int) floor($value) + 1;
        while (! $this->stable($value / $c)) {
            $c++;
        }

        return $c;
    }

    public function mm1(?float $lambda, ?float $mu): array
    {
        return $this->mmc($lambda, $mu, 1);
    }

    /** Operational use requires demonstrated pooling, simultaneous compatible homogeneous resources. */
    public function mmc(?float $lambda, ?float $mu, int $servers): array
    {
        $this->nonnegative($lambda, $mu);
        if ($servers < 0 || $servers > 10000) {
            throw new InvalidArgumentException('Cantidad de servidores fuera del dominio.');
        }
        $r = [
            'modelo' => $servers === 1 ? 'M/M/1' : 'M/M/c', 'lambda' => $lambda, 'mu' => $mu,
            'servidores' => $servers, 'capacidad_total' => $mu === null ? null : $servers * $mu,
            'intensidad_trafico' => null, 'rho' => null, 'rho_porcentaje' => null,
            'es_estable' => false, 'estado' => 'datos_insuficientes', 'etiqueta' => 'Datos insuficientes',
            'p0' => null, 'p0_porcentaje' => null, 'p_espera' => null, 'p_espera_porcentaje' => null,
            'lq' => null, 'l' => null, 'wq_horas' => null, 'wq_minutos' => null,
            'w_horas' => null, 'w_minutos' => null, 'servidores_minimos' => $this->minimumServers($lambda, $mu),
            'recomendacion' => 'Referencia analítica; no representa una predicción calibrada ni una decisión clínica.',
            'hipotesis' => 'Llegadas Poisson, servicio exponencial independiente, orden fijado compatible, capacidad constante y cola común para c > 1.',
            'uso' => 'hipotetico',
        ];
        if ($mu === null) {
            return array_replace($r, ['estado' => 'servicio_desconocido', 'etiqueta' => 'Servicio desconocido']);
        }
        if ($lambda === null) {
            return $r;
        }
        if ($lambda == 0.0) {
            return array_replace($r, [
                'estado' => 'sin_demanda', 'etiqueta' => 'Sin demanda observada',
                'rho' => $mu > 0 && $servers > 0 ? 0.0 : null,
                'rho_porcentaje' => $mu > 0 && $servers > 0 ? 0.0 : null,
            ]);
        }
        if ($mu == 0.0 || $servers === 0) {
            return array_replace($r, ['estado' => 'sin_capacidad', 'etiqueta' => 'Sin capacidad de servicio']);
        }
        $a = $this->rateRatio($lambda, $mu);
        $rho = $a / $servers;
        $r = array_replace($r, ['intensidad_trafico' => $a, 'rho' => $rho, 'rho_porcentaje' => 100 * $rho]);
        if (! $this->stable($rho)) {
            return array_replace($r, ['estado' => 'saturado', 'etiqueta' => 'Saturado bajo estos supuestos', 'recomendacion' => 'Mínimo estable: '.$r['servidores_minimos'].' servidores hipotéticos; no garantiza una meta de espera.']);
        }
        if (1 - $rho <= self::EPSILON) {
            return array_replace($r, ['es_estable' => true, 'estado' => 'frontera_numerica',
                'etiqueta' => 'Estable en teoría; cálculo demasiado próximo al límite',
                'recomendacion' => 'ρ es menor que 1, pero el margen numérico es insuficiente para publicar tiempos estacionarios fiables. No se clasifica como saturación ni se inventa espera cero.']);
        }
        // Erlang B recursion, then B -> C, avoids overflow of a^c and factorials.
        $b = 1.0;
        for ($n = 1; $n <= $servers; $n++) {
            $b = ($a * $b) / ($n + $a * $b);
        }
        $c = $b / (1 - $rho + $rho * $b);
        $term = 1.0;
        $sum = 1.0;
        for ($n = 1; $n < $servers; $n++) {
            $term *= $a / $n;
            $sum += $term;
        }
        $den = $sum + $term * $a / $servers / (1 - $rho);
        $p0 = is_finite($den) ? 1 / $den : 0.0;
        $lq = $c * $rho / (1 - $rho);
        $wq = $lq / $lambda;
        $w = $wq + 1 / $mu;

        return array_replace($r, [
            'estado' => 'estable', 'etiqueta' => 'Estable bajo estos supuestos', 'es_estable' => true,
            'p0' => $p0, 'p0_porcentaje' => 100 * $p0, 'p_espera' => $c, 'p_espera_porcentaje' => 100 * $c,
            'lq' => $lq, 'l' => $lambda * $w, 'wq_horas' => $wq, 'wq_minutos' => 60 * $wq,
            'w_horas' => $w, 'w_minutos' => 60 * $w,
        ]);
    }

    public function kingman(?float $lambda, ?float $meanMinutes, ?float $ca2, ?float $cs2): array
    {
        $this->nonnegative($lambda, $meanMinutes, $ca2, $cs2);
        $r = $this->mm1($lambda, $meanMinutes !== null && $meanMinutes > 0 ? 60 / $meanMinutes : null);
        $r['modelo'] = 'G/G/1 · Kingman';
        $r['hipotesis'] = 'Aproximación de espera media, servidor único, intervalos homogéneos independientes; no predicción individual.';
        $r['ca2'] = $ca2;
        $r['cs2'] = $cs2;
        if ($ca2 === null || $cs2 === null) {
            return array_replace($r, ['estado' => 'datos_insuficientes', 'etiqueta' => 'Variabilidad no disponible',
                'wq_minutos' => null, 'wq_horas' => null, 'w_minutos' => null, 'w_horas' => null,
                'l' => null, 'lq' => null, 'p0' => null, 'p0_porcentaje' => null,
                'p_espera' => null, 'p_espera_porcentaje' => null, 'es_estable' => false]);
        }
        // Kingman does not provide Erlang probabilities, even if the means match.
        $r = array_replace($r, ['p0' => null, 'p0_porcentaje' => null, 'p_espera' => null, 'p_espera_porcentaje' => null]);
        if (! $r['es_estable'] || $r['estado'] === 'frontera_numerica') {
            return $r;
        }
        $wq = (($ca2 + $cs2) / 2) * $r['rho'] / (1 - $r['rho']) * ($meanMinutes / 60);
        $w = $wq + $meanMinutes / 60;

        return array_replace($r, ['wq_horas' => $wq, 'wq_minutos' => 60 * $wq,
            'w_horas' => $w, 'w_minutos' => 60 * $w, 'lq' => $lambda * $wq, 'l' => $lambda * $w]);
    }

    /** Correct only machine-rounding around a positive integral load (e.g. 0.6/0.2). */
    private function rateRatio(float $lambda, float $mu): float
    {
        $ratio = $lambda / $mu;
        $integer = round($ratio);

        return is_finite($ratio) && $integer >= 1 && abs($ratio - $integer) <= 4 * PHP_FLOAT_EPSILON * max(1, abs($ratio))
            ? $integer : $ratio;
    }

    private function nonnegative(?float ...$values): void
    {
        foreach ($values as $value) {
            if ($value !== null && (! is_finite($value) || $value < 0)) {
                throw new InvalidArgumentException('Los parámetros deben ser finitos, no negativos o desconocidos (null).');
            }
        }
    }
}
