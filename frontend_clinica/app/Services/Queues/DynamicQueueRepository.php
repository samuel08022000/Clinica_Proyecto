<?php

namespace App\Services\Queues;

use App\Exceptions\ClinicalOperationException;
use DateTimeImmutable;
use Illuminate\Database\Connection;

/** Internal authorized reads; never expose these rows directly to a browser. */
final class DynamicQueueRepository
{
    public function load(Connection $db, array $doctors, string $date, DateTimeImmutable $capture): array
    {
        if (! $doctors) {
            return [];
        }
        if (count($doctors) > 20) {
            throw new ClinicalOperationException(422, 'Selecciona un médico para reducir el ámbito de seguimiento.', 'LIMITE_COLA');
        }
        $marks = implode(',', array_fill(0, count($doctors), '?'));
        $helpers = (bool) $db->scalar("SELECT COALESCE(has_function_privilege(to_regprocedure('cupos.horario_compatible(text,boolean)'),'EXECUTE'),false) AND COALESCE(has_function_privilege(to_regprocedure('cupos.intervalo_protegido(text,timestamp without time zone,timestamp without time zone,text,text)'),'EXECUTE'),false)");
        $flags = $helpers ? 'cupos.horario_compatible(c.cod_slot,false) AS compatible,cupos.horario_compatible(c.cod_slot,true) AS weekly' : 'false AS compatible,false AS weekly';
        $rows = $db->select("SELECT c.cod_cit,c.cod_pac,c.cod_med,c.cod_esp,e.nombre_especialidad,c.cod_slot,c.fecha::text,c.hora_inicio::text,c.hora_fin::text,c.estado,
            c.hora_llegada_checkin::text,c.checkin_por_usu,c.hora_inicio_atencion::text,c.fecha_atencion::text,c.cod_cit_padre,c.canal_reserva,
            COALESCE(me.duracion_consulta_min,m.duracion_consulta_min,e.duracion_consulta_min) AS duration,$flags
            FROM public.citas c JOIN public.medicos m USING(cod_med)
            JOIN public.especialidades e USING(cod_esp) JOIN public.medico_especialidades me ON me.cod_med=c.cod_med AND me.cod_esp=c.cod_esp
            WHERE c.cod_med IN ($marks) AND (c.fecha=?::date OR (c.estado='En Espera' AND c.hora_inicio_atencion IS NOT NULL AND c.fecha_atencion IS NULL))
            ORDER BY c.cod_med,c.fecha,c.hora_inicio,c.cod_cit LIMIT 501", array_merge($doctors, [$date]));
        if (count($rows) > 500) {
            throw new ClinicalOperationException(422, 'La captura excede 500 citas; selecciona un médico.', 'LIMITE_COLA');
        }
        $schedules = $db->select("SELECT cod_med,dia_semana,hora_inicio::text,hora_fin::text,pausa_inicio::text,pausa_fin::text FROM public.horarios WHERE estado='Activo' AND cod_med IN ($marks)", $doctors);
        $blocks = $db->select("SELECT cod_med,fecha_bloqueo::text,hora_inicio::text,hora_fin::text FROM public.bloqueos_agenda WHERE cod_med IN ($marks) AND fecha_bloqueo=?::date", array_merge($doctors, [$date]));
        $protected = [];
        if ($helpers) {
            $protected = $db->select("SELECT s.cod_med,s.hora_inicio::text,s.hora_fin::text,c.cod_cit
                FROM public.slots_agenda s LEFT JOIN public.citas c ON c.cod_slot=s.cod_slot AND c.estado NOT IN ('Cancelada','Reprogramada','No Asistió')
                WHERE s.cod_med IN ($marks) AND s.fecha=?::date
                AND cupos.intervalo_protegido(s.cod_med,s.inicio_at,s.fin_at)
                AND (NOT cupos.intervalo_protegido(s.cod_med,s.inicio_at,s.fin_at,NULL,s.cod_slot)
                    OR NOT cupos.horario_compatible(s.cod_slot,true)) LIMIT 2001", array_merge($doctors, [$date]));
            if (count($protected) > 2000) {
                throw new ClinicalOperationException(422, 'Demasiadas protecciones para una captura completa.', 'LIMITE_COLA');
            }
        }
        $history = $db->select("SELECT c.cod_med,c.cod_esp,c.fecha::text,c.hora_inicio::text,c.hora_fin::text,c.estado,
            c.hora_llegada_checkin::text,c.checkin_por_usu,c.hora_inicio_atencion::text,c.fecha_atencion::text
            FROM public.citas c WHERE c.cod_med IN ($marks) AND c.estado='Atendida'
            AND c.fecha BETWEEN ?::date-90 AND ?::date AND c.hora_inicio_atencion IS NOT NULL AND c.fecha_atencion IS NOT NULL
            ORDER BY c.fecha_atencion DESC,c.cod_cit LIMIT 5001", array_merge($doctors, [$capture->format('Y-m-d'), $capture->format('Y-m-d')]));

        return ['rows' => array_map(fn ($r) => (array) $r, $rows), 'schedules' => array_map(fn ($r) => (array) $r, $schedules),
            'blocks' => array_map(fn ($r) => (array) $r, $blocks), 'protected' => array_map(fn ($r) => (array) $r, $protected),
            'history' => count($history) > 5000 ? [] : array_map(fn ($r) => (array) $r, $history), 'history_complete' => count($history) <= 5000, 'helpers' => $helpers];
    }
}
