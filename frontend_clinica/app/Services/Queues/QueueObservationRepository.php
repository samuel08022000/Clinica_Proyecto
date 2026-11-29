<?php

namespace App\Services\Queues;

use App\Exceptions\ClinicalOperationException;
use Illuminate\Database\Connection;

/** No authorization policy here: caller supplies an already-authorized connection/scope. SELECT only. */
final class QueueObservationRepository
{
    public function observations(Connection $db, string $from, string $to, ?string $doctor = null, ?string $specialty = null): array
    {
        $sql = <<<'SQL'
            SELECT c.cod_med,c.cod_esp,c.cod_pac,c.fecha::text,c.hora_inicio::text,c.hora_fin::text,c.estado,
                c.hora_llegada_checkin::text,c.hora_inicio_atencion::text,c.fecha_atencion::text,
                c.checkin_por_usu,c.cod_cit_padre
            FROM public.citas c WHERE c.fecha BETWEEN ?::date AND ?::date
            SQL;
        $bindings = [$from, $to];
        if ($doctor !== null) {
            $sql .= ' AND c.cod_med=?';
            $bindings[] = $doctor;
        }
        if ($specialty !== null) {
            $sql .= ' AND c.cod_esp=?';
            $bindings[] = $specialty;
        }
        $limit = max(1, (int) config('queues.maximum_observations', 20000));
        $sql .= ' ORDER BY c.cod_med,c.fecha,c.hora_inicio,c.cod_cit LIMIT ?';
        $bindings[] = $limit + 1;

        $rows = $db->select($sql, $bindings);
        if (count($rows) > $limit) {
            throw new ClinicalOperationException(422, 'Demasiadas observaciones; reduce el periodo o selecciona un médico.', 'LIMITE_ANALISIS');
        }

        return array_map(fn ($r) => (array) $r, $rows);
    }

    public function planning(Connection $db, string $doctor, string $specialty, string $date, string $actor): array
    {
        $profile = $db->selectOne("SELECT COALESCE(me.duracion_consulta_min,m.duracion_consulta_min,e.duracion_consulta_min) AS duration
            FROM public.medico_especialidades me JOIN public.medicos m USING(cod_med) JOIN public.especialidades e USING(cod_esp)
            WHERE me.cod_med=? AND me.cod_esp=? AND me.estado='Activo' AND e.estado='Activo' AND m.estado='Activo'", [$doctor, $specialty]);
        if (! $profile) {
            return ['compatible' => false, 'completo' => false, 'blocks' => [], 'slots' => [], 'cupos' => [], 'extraordinarios' => []];
        }
        $appointments = $db->select("SELECT cod_cit,cod_esp,fecha::text,estado,hora_inicio::text,hora_fin::text,
            hora_llegada_checkin IS NOT NULL AS admitted,
            (estado='En Espera' AND hora_inicio_atencion IS NOT NULL AND fecha_atencion IS NULL) AS open
            FROM public.citas WHERE cod_med=? AND (fecha=?::date OR (estado='En Espera' AND hora_inicio_atencion IS NOT NULL AND fecha_atencion IS NULL))
            ORDER BY fecha,hora_inicio,cod_cit LIMIT 501", [$doctor, $date]);
        $referrals = (int) $db->scalar("SELECT count(*) FROM public.derivaciones WHERE estado='Pendiente' AND cod_esp_destino=?
            AND (cod_med_destino=? OR cod_med_destino IS NULL)", [$specialty, $doctor]);
        $slots = $db->select(<<<'SQL'
            SELECT s.cod_slot,s.cod_esp,s.hora_inicio::text,s.hora_fin::text,
                v.estado_disponibilidad,c.estado AS estado_cita
            FROM public.slots_agenda s
            LEFT JOIN (
                SELECT cod_slot,estado_disponibilidad FROM public.v_agenda_disponibilidad
                WHERE cod_med=? AND fecha=?::date
            ) v ON v.cod_slot=s.cod_slot
            LEFT JOIN public.citas c ON c.cod_slot=s.cod_slot AND c.estado NOT IN ('Cancelada','Reprogramada')
            WHERE s.cod_med=? AND s.fecha=?::date
            ORDER BY s.hora_inicio,s.hora_fin,s.cod_slot
            SQL, [$doctor, $date, $doctor, $date]);
        // Existing SECURITY DEFINER read API; never acquire direct grants on cupos tables.
        $ready = (bool) $db->scalar("SELECT COALESCE(has_function_privilege(to_regprocedure('cupos.consultar_configuracion(text,text)'),'EXECUTE'),false)");
        $config = $ready ? json_decode($db->scalar('SELECT cupos.consultar_configuracion(?,?)', [$actor, $doctor]), true, flags: JSON_THROW_ON_ERROR) : ['politica' => null, 'preventivos' => []];
        $extra = [];
        $complete = $ready && count($appointments) <= 500;
        if ($ready) {
            for ($offset = 0; $offset < 500; $offset += 25) {
                // Project only interval/authorization metadata; no patient identity or clinical reason leaves PostgreSQL.
                $page = $db->selectOne(<<<'SQL'
                    WITH page AS (SELECT cupos.bandeja_panel(?,?::date,NULL,?,?,false) AS payload)
                    SELECT (payload->>'total')::integer AS total,
                        COALESCE((SELECT jsonb_agg(jsonb_build_object('tipo',r->>'tipo','estado',r->>'estado',
                            'especialidad',r->>'cod_esp','inicio',r->>'autorizado_inicio','fin',r->>'autorizado_fin'))
                            FROM jsonb_array_elements(payload->'filas') r
                            WHERE r->>'tipo'='Extraordinario' AND r->>'estado' IN ('Autorizada','Agendada')
                              AND NOT EXISTS (SELECT 1 FROM public.citas c WHERE c.cod_cit=r->>'cod_cit'
                                AND c.estado IN ('Cancelada','Reprogramada','No Asistió'))),'[]'::jsonb) AS intervalos
                    FROM page
                    SQL, [$actor, $date, $doctor, $offset]);
                $extra = array_merge($extra, json_decode($page->intervalos, true, flags: JSON_THROW_ON_ERROR));
                if ($offset + 25 >= (int) $page->total) {
                    break;
                }
                if ($offset === 475) {
                    $complete = false;
                }
            }
        }

        $blocks = array_map(fn ($b) => (array) $b, $db->select('SELECT cod_med,fecha_bloqueo::text,hora_inicio::text,hora_fin::text FROM public.bloqueos_agenda WHERE cod_med=? AND fecha_bloqueo=?::date', [$doctor, $date]));

        return ['compatible' => true, 'duration' => (int) $profile->duration, 'appointments' => array_map(fn ($a) => (array) $a, array_slice($appointments, 0, 500)),
            'pending_referrals' => $referrals, 'blocks' => $blocks, 'slots' => array_map(fn ($s) => (array) $s, $slots), 'cupos' => $config,
            'extraordinarios' => $extra, 'completo' => $complete, 'cupos_disponibles' => $ready];
    }
}
