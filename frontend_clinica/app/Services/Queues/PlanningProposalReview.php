<?php

namespace App\Services\Queues;

/** Read-only compatibility assessment; a compatible scenario is never an applied schedule. */
final class PlanningProposalReview
{
    public function __construct(private ResourceCalendarService $calendar = new ResourceCalendarService) {}

    public function fingerprint(array $context): string
    {
        $keys = ['doctor', 'specialty', 'date', 'duration', 'available', 'pauses', 'blocks', 'protected',
            'extraordinary', 'appointments', 'slots', 'pending_referrals', 'analysis_fingerprint', 'completo'];
        $data = array_intersect_key($context, array_flip($keys));
        $data['model_version'] = ScheduleRecommendationService::VERSION;

        return hash('sha256', json_encode($this->canonical($data), JSON_THROW_ON_ERROR));
    }

    public function review(array $context, array $plan, ?string $expectedFingerprint = null): array
    {
        $fingerprint = $this->fingerprint($context);
        $issues = [];
        $matched = $blocking = 0;
        $schedule = $plan['horario'];
        foreach ($context['appointments'] ?? [] as $a) {
            if (in_array($a['state'], ['Cancelada', 'Reprogramada', 'No Asistió', 'Atendida'], true)) {
                continue;
            }
            if (isset($a['date']) && $a['date'] !== $context['date']) {
                if ($a['open'] ?? false) {
                    $issues[] = ['kind' => 'consulta_abierta_otra_fecha', 'appointment' => $a['appointment'], 'severity' => 'warning',
                        'message' => 'Existe una consulta abierta de otra fecha; revisar su cierre real sin trasladarla ni cerrarla desde esta propuesta.'];
                }

                continue;
            }
            $sameSpecialty = $a['specialty'] === $context['specialty'];
            $kept = false;
            foreach ($schedule as $s) {
                if ($sameSpecialty && $s['type'] === 'consulta' && abs($s['start'] - $a['start']) < 1e-9 && abs($s['end'] - $a['end']) < 1e-9) {
                    $kept = true;
                }
            }
            if (! $sameSpecialty) {
                $kept = ! array_filter($schedule, fn ($s) => in_array($s['type'], ['consulta', 'recuperacion'], true)
                    && $s['start'] < $a['end'] && $s['end'] > $a['start']);
            }
            if (! $kept || $a['state'] === 'Afectada/Pendiente Reprogramación') {
                $blocking++;
                $issues[] = ['kind' => 'cita_no_conservada', 'appointment' => $a['appointment'], 'severity' => 'blocking',
                    'message' => 'El intervalo o estado de esta cita requiere revisión: conservar la cita, elegir otra vigencia o coordinar el flujo autorizado de reprogramación.'];
            } else {
                $matched++;
            }
            if ($a['open'] ?? false) {
                $issues[] = ['kind' => 'consulta_abierta', 'appointment' => $a['appointment'], 'severity' => 'warning',
                    'message' => 'Existe una consulta abierta: su final no se presume con la duración nominal. No se cierra automáticamente.'];
            }
        }
        foreach ($schedule as $s) {
            if (! in_array($s['type'], ['consulta', 'recuperacion'], true)) {
                continue;
            }
            $outside = $this->calendar->minutes($this->calendar->subtract([[$s['start'], $s['end']]], $context['available']));
            $cuts = array_merge($context['protected'] ?? [], $context['pauses'] ?? [], $context['blocks'] ?? [],
                array_map(fn ($e) => [$e['start'], $e['end']], $context['extraordinary'] ?? []));
            $overlap = $this->calendar->minutes($this->calendar->intersection([[$s['start'], $s['end']]], $cuts));
            if ($outside > 1e-9 || $overlap > 1e-9) {
                $blocking++;
                $issues[] = ['kind' => 'restriccion_de_capacidad', 'severity' => 'blocking', 'start' => $s['start'], 'end' => $s['end'],
                    'message' => 'Consulta o recuperación invade capacidad no autorizada, pausa, bloqueo o intervalo reservado. No convertir una protección en recuperación.'];
            }
        }
        if (($context['pending_referrals'] ?? 0) > 0) {
            $issues[] = ['kind' => 'derivaciones_pendientes', 'severity' => 'information',
                'message' => $context['pending_referrals'].' derivaciones pendientes: coordinar su demanda; no equivalen a reservas ni prioridad clínica.'];
        }
        $warnings = count(array_filter($issues, fn ($i) => $i['severity'] === 'warning'));
        $state = $blocking ? ($matched ? 'parcialmente_compatible' : 'incompatible') : ($warnings ? 'parcialmente_compatible' : 'compatible');
        if (! ($context['completo'] ?? true)) {
            $state = 'no_evaluable';
        } elseif ($expectedFingerprint !== null && ! hash_equals($fingerprint, $expectedFingerprint)) {
            $state = 'desactualizada';
        }

        return ['state' => $state, 'fingerprint' => $fingerprint, 'preserved_appointments' => $matched,
            'blocking_conflicts' => $blocking, 'issues' => $issues, 'applied' => false,
            'recovery_status' => 'Propuesta simulada: los márgenes no están protegidos contra nuevas reservas. Requieren estructura y aprobación futuras.',
            'duration_scope' => 'La duración efectiva prioriza vínculo médico-especialidad, médico y especialidad. El formulario global actual modifica todos los vínculos activos; no usarlo como aplicación de una recomendación exclusiva de una especialidad.'];
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $isList = array_is_list($value);
        $value = array_map($this->canonical(...), $value);
        if ($isList && $value && is_array($value[0])) {
            usort($value, fn ($a, $b) => json_encode($a) <=> json_encode($b));
        } elseif (! $isList) {
            ksort($value);
        }

        return $value;
    }
}
