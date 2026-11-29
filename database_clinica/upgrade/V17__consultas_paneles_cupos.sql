BEGIN;
SET LOCAL ROLE clinica_owner;

CREATE FUNCTION cupos.bandeja_panel(p_actor text,p_fecha date,p_estado text,p_medico text,p_offset integer,p_avisos boolean)
RETURNS jsonb LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
DECLARE rol text; resultado jsonb;
BEGIN
    rol := cupos.validar_actor(p_actor,ARRAY['ROL002','ROL003','ROL004']);
    WITH solicitudes AS (
        SELECT q.*, CASE WHEN q.estado='Autorizada' AND q.vence_en<=statement_timestamp()
            THEN 'Expirada' ELSE q.estado END AS vigente
        FROM cupos.solicitudes_cupo q JOIN public.medicos m USING(cod_med)
        WHERE (rol<>'ROL003' OR m.cod_usu=p_actor)
          AND (p_fecha IS NULL OR q.fecha=p_fecha) AND (p_medico IS NULL OR q.cod_med=p_medico)
    ), avisos AS (
        SELECT cod_sol, tipo, fecha, solicitado_en, decidido_en, vence_en, vigente AS estado,
            cod_sol || ':' || vigente AS clave,
            CASE WHEN rol='ROL003' THEN solicitado_en WHEN vigente='Expirada' THEN vence_en ELSE decidido_en END AS evento_en
        FROM solicitudes WHERE CASE WHEN rol='ROL003'
            THEN vigente='Pendiente' AND fecha+hora_fin>public.ahora_clinica()
            ELSE vigente IN ('Autorizada','Rechazada','Expirada') END
    ), pagina AS (
        SELECT q.cod_sol,q.cod_med,q.cod_esp,q.tipo,q.fecha,q.hora_inicio,q.hora_fin,q.solicitado_en,
            q.vigente AS estado, q.vence_en,q.cod_cit,q.motivo_decision,
            up.nombre_completo AS paciente,um.nombre_completo AS medico,e.nombre_especialidad AS especialidad,
            s.inicio_at AS autorizado_inicio,s.fin_at AS autorizado_fin
        FROM solicitudes q JOIN public.pacientes p USING(cod_pac) JOIN public.usuarios up ON up.cod_usu=p.cod_usu
        JOIN public.medicos m ON m.cod_med=q.cod_med JOIN public.usuarios um ON um.cod_usu=m.cod_usu
        JOIN public.especialidades e ON e.cod_esp=q.cod_esp LEFT JOIN public.slots_agenda s ON s.cod_slot=q.cod_slot_autorizado
        WHERE NOT p_avisos AND (p_estado IS NULL OR q.vigente=p_estado)
        ORDER BY q.solicitado_en DESC,q.cod_sol DESC LIMIT 25 OFFSET greatest(0,p_offset)
    )
    SELECT CASE WHEN p_avisos THEN jsonb_build_object(
        'total',(SELECT count(*) FROM avisos),
        'claves',COALESCE((SELECT jsonb_agg(clave) FROM avisos),'[]'),
        'filas',COALESCE((SELECT jsonb_agg(to_jsonb(a)-ARRAY['clave','evento_en'] ORDER BY a.evento_en DESC,a.cod_sol DESC)
            FROM (SELECT * FROM avisos ORDER BY evento_en DESC,cod_sol DESC LIMIT 50 OFFSET greatest(0,p_offset)) a),'[]')
    ) ELSE jsonb_build_object(
        'total',(SELECT count(*) FROM solicitudes WHERE p_estado IS NULL OR vigente=p_estado),
        'filas',COALESCE((SELECT jsonb_agg(to_jsonb(p) ORDER BY p.solicitado_en DESC,p.cod_sol DESC) FROM pagina p),'[]'),
        'medicos',COALESCE((SELECT jsonb_agg(jsonb_build_object('codigo',m.cod_med,'nombre',u.nombre_completo)
            ORDER BY u.nombre_completo,m.cod_med) FROM public.medicos m JOIN public.usuarios u USING(cod_usu)
            WHERE rol='ROL004' OR (rol='ROL002' AND EXISTS (
                SELECT 1 FROM cupos.solicitudes_cupo q WHERE q.cod_med=m.cod_med
            ))),'[]'),
        'indicadores',CASE WHEN rol='ROL004' THEN (SELECT jsonb_build_object(
            'Total',count(*),'Pendientes',count(*) FILTER(WHERE vigente='Pendiente'),
            'Autorizadas',count(*) FILTER(WHERE vigente='Autorizada'),'Agendadas',count(*) FILTER(WHERE vigente='Agendada'),
            'Rechazadas',count(*) FILTER(WHERE vigente='Rechazada'),'Expiradas',count(*) FILTER(WHERE vigente='Expirada'),
            'Canceladas',count(*) FILTER(WHERE vigente='Cancelada'),
            'Preventivos utilizados',count(*) FILTER(WHERE cod_cit IS NOT NULL AND tipo='Preventivo'),
            'Extraordinarios utilizados',count(*) FILTER(WHERE cod_cit IS NOT NULL AND tipo='Extraordinario')
        ) FROM solicitudes) END
    ) END INTO resultado;
    RETURN resultado;
END;
$$;

-- Proyección de las reglas de autorización. La escritura vuelve a comprobar bajo bloqueo.
CREATE FUNCTION cupos.opciones_extra_panel(p_medico text,p_esp text,p_fecha date,p_horario text,p_paciente text)
RETURNS TABLE(inicio timestamp,fin timestamp) LANGUAGE sql VOLATILE SET search_path = pg_catalog, public AS $$
    WITH contexto AS (
        SELECT p.*,COALESCE(me.duracion_consulta_min,m.duracion_consulta_min,e.duracion_consulta_min) AS minutos
        FROM cupos.politicas_cupo p JOIN public.medicos m USING(cod_med)
        JOIN public.usuarios u USING(cod_usu) JOIN public.roles r USING(cod_rol)
        JOIN public.medico_especialidades me USING(cod_med) JOIN public.especialidades e USING(cod_esp)
        WHERE p.cod_med=p_medico AND me.cod_esp=p_esp AND p.extraordinarios
          AND m.estado='Activo' AND u.estado='Activo' AND u.cod_rol='ROL003' AND r.estado='Activo'
          AND me.estado='Activo' AND e.estado='Activo' AND cupos.paciente_reservable(p_paciente)
          AND p_fecha BETWEEN public.fecha_clinica() AND public.fecha_clinica()+14
          AND EXISTS (SELECT 1 FROM public.horarios h WHERE h.cod_hor=p_horario AND h.cod_med=p_medico
              AND h.estado='Activo' AND h.dia_semana=extract(isodow FROM p_fecha))
    ), consumos AS (
        SELECT count(*) AS dia,count(*) FILTER(WHERE s.cod_hor=p_horario) AS turno
        FROM cupos.solicitudes_cupo q JOIN public.slots_agenda s ON s.cod_slot=q.cod_slot_autorizado
        WHERE q.cod_med=p_medico AND q.fecha=p_fecha AND q.tipo='Extraordinario'
          AND (q.estado='Agendada' OR (q.estado='Autorizada' AND q.vence_en>statement_timestamp()))
    )
    SELECT g.inicio, g.inicio+make_interval(mins=>ctx.minutos)
    FROM contexto ctx CROSS JOIN consumos n
    CROSS JOIN LATERAL generate_series(p_fecha+ctx.ampliacion_inicio,
        p_fecha+ctx.ampliacion_fin-make_interval(mins=>ctx.minutos),interval '1 minute') g(inicio)
    CROSS JOIN LATERAL (SELECT tsrange(g.inicio,g.inicio+make_interval(mins=>ctx.minutos),'[)') AS tramo) t
    WHERE n.dia<ctx.limite_dia AND n.turno<ctx.limite_turno AND g.inicio>public.ahora_clinica()
      AND NOT EXISTS (SELECT 1 FROM public.horarios h WHERE h.cod_med=p_medico AND h.estado='Activo'
        AND h.dia_semana=extract(isodow FROM p_fecha) AND tsrange(p_fecha+h.hora_inicio,p_fecha+h.hora_fin,'[)') && t.tramo)
      AND NOT EXISTS (SELECT 1 FROM public.bloqueos_agenda b WHERE b.cod_med=p_medico AND b.fecha_bloqueo=p_fecha
        AND (b.hora_inicio IS NULL OR tsrange(p_fecha+b.hora_inicio,p_fecha+b.hora_fin,'[)') && t.tramo))
      AND NOT EXISTS (SELECT 1 FROM public.citas c WHERE (c.cod_med=p_medico OR c.cod_pac=p_paciente)
        AND c.fecha=p_fecha AND c.estado NOT IN ('Cancelada','Reprogramada')
        AND tsrange(c.fecha+c.hora_inicio,c.fecha+c.hora_fin,'[)') && t.tramo)
      AND NOT EXISTS (SELECT 1 FROM public.slots_agenda s LEFT JOIN cupos.intervalos_cupo i USING(cod_slot)
        WHERE s.cod_hor=p_horario AND s.cod_esp=p_esp AND s.inicio_at=g.inicio
          AND s.fin_at=g.inicio+make_interval(mins=>ctx.minutos) AND i.tipo IS DISTINCT FROM 'Extraordinario')
      AND NOT cupos.intervalo_protegido(p_medico,g.inicio,g.inicio+make_interval(mins=>ctx.minutos));
$$;

CREATE FUNCTION cupos.agenda_panel(p_actor text,p_medico text,p_esp text,p_fecha date,p_paciente text,p_codigo text)
RETURNS jsonb LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
DECLARE rol text; q cupos.solicitudes_cupo%ROWTYPE; politica cupos.politicas_cupo%ROWTYPE;
    estado_medico text; turnos jsonb; preventivos jsonb; opciones jsonb; ordinarios jsonb; bloqueos jsonb;
    confirmable boolean := false; origenes jsonb;
BEGIN
    rol := cupos.validar_actor(p_actor,ARRAY['ROL002','ROL003','ROL004']);
    IF p_codigo IS NOT NULL THEN
        SELECT s.* INTO q FROM cupos.solicitudes_cupo s JOIN public.medicos m USING(cod_med)
        WHERE s.cod_sol=p_codigo AND (rol<>'ROL003' OR m.cod_usu=p_actor);
        IF NOT FOUND THEN RAISE EXCEPTION 'Solicitud inexistente.' USING ERRCODE='P4040'; END IF;
        p_medico:=q.cod_med; p_esp:=q.cod_esp; p_fecha:=q.fecha; p_paciente:=q.cod_pac;
    ELSIF rol='ROL003' THEN
        RAISE EXCEPTION 'Se requiere una solicitud propia.' USING ERRCODE='P4030';
    END IF;
    SELECT CASE WHEN m.estado='Activo' AND u.estado='Activo' AND r.estado='Activo' AND u.cod_rol='ROL003'
        THEN 'Activo' ELSE 'Inactivo' END INTO estado_medico
    FROM public.medicos m JOIN public.usuarios u USING(cod_usu) JOIN public.roles r USING(cod_rol)
    WHERE m.cod_med=p_medico;
    SELECT * INTO politica FROM cupos.politicas_cupo p WHERE p.cod_med=p_medico;

    SELECT COALESCE(jsonb_agg(jsonb_build_object('inicio',hora_inicio,'fin',hora_fin,'estado',situacion,
            'bloqueoAdministrativo',EXISTS (SELECT 1 FROM public.bloqueos_agenda b WHERE b.cod_med=p_medico AND b.fecha_bloqueo=p_fecha
                AND (b.hora_inicio IS NULL OR tsrange(p_fecha+b.hora_inicio,p_fecha+b.hora_fin,'[)') && tsrange(p_fecha+h.hora_inicio,p_fecha+h.hora_fin,'[)'))),
            'extraordinario',situacion='Ocupado' AND COALESCE(politica.extraordinarios,false) AND EXISTS (
                SELECT 1 FROM cupos.opciones_extra_panel(p_medico,p_esp,p_fecha,h.cod_hor,p_paciente)
            ),'preventivo',COALESCE(politica.preventivos,false) AND EXISTS(
                SELECT 1 FROM cupos.v_disponibilidad_base v JOIN cupos.intervalos_cupo i USING(cod_slot)
                WHERE i.protegido AND v.cod_med=p_medico AND v.cod_esp=p_esp AND v.fecha=p_fecha
                  AND v.hora_inicio>=h.hora_inicio AND v.hora_fin<=h.hora_fin
                  AND v.estado_disponibilidad='Disponible' AND cupos.horario_compatible(v.cod_slot,true)
                  AND NOT cupos.intervalo_protegido(p_medico,v.fecha+v.hora_inicio,v.fecha+v.hora_fin,NULL,v.cod_slot)
                  AND cupos.paciente_reservable(p_paciente)
                  AND NOT EXISTS (SELECT 1 FROM public.citas c WHERE c.cod_pac=p_paciente AND c.fecha=p_fecha
                    AND c.estado NOT IN ('Cancelada','Reprogramada')
                    AND tsrange(c.fecha+c.hora_inicio,c.fecha+c.hora_fin,'[)') && tsrange(p_fecha+v.hora_inicio,p_fecha+v.hora_fin,'[)'))
            )) ORDER BY hora_inicio),'[]') INTO turnos
    FROM (
        SELECT h.cod_hor,h.hora_inicio,h.hora_fin,
            CASE WHEN p_fecha+h.hora_fin<=public.ahora_clinica() THEN 'Vencido'
                WHEN bool_or(v.estado_disponibilidad='Disponible') THEN 'Disponible'
                WHEN cupos.franja_ordinaria_saturada(p_medico,p_esp,p_fecha,h.hora_inicio,h.hora_fin) THEN 'Ocupado'
                WHEN bool_or(v.estado_disponibilidad='Bloqueado') THEN 'Bloqueado'
                WHEN bool_or(v.estado_disponibilidad='Expirado') THEN 'Vencido'
                ELSE 'Sin turno' END AS situacion
        FROM public.horarios h LEFT JOIN public.v_agenda_disponibilidad v ON v.cod_med=h.cod_med
            AND v.cod_esp=p_esp AND v.fecha=p_fecha AND v.hora_inicio>=h.hora_inicio AND v.hora_fin<=h.hora_fin
        WHERE rol='ROL002' AND q.cod_sol IS NULL AND estado_medico='Activo' AND h.cod_med=p_medico
          AND h.estado='Activo' AND h.dia_semana=extract(isodow FROM p_fecha)
        GROUP BY h.cod_hor,h.hora_inicio,h.hora_fin
    ) h;

    IF rol='ROL003' THEN
        SELECT COALESCE(jsonb_agg(jsonb_build_object('inicio',v.hora_inicio,'fin',v.hora_fin,
            'estado',v.estado_disponibilidad) ORDER BY v.hora_inicio),'[]') INTO ordinarios
        FROM public.v_agenda_disponibilidad v WHERE v.cod_med=p_medico AND v.cod_esp=p_esp AND v.fecha=p_fecha
          AND v.hora_inicio>=q.hora_inicio AND v.hora_fin<=q.hora_fin;
        SELECT COALESCE(jsonb_agg(jsonb_build_object('inicio',b.hora_inicio,'fin',b.hora_fin)
            ORDER BY b.hora_inicio),'[]') INTO bloqueos
        FROM public.bloqueos_agenda b WHERE b.cod_med=p_medico AND b.fecha_bloqueo=p_fecha;
        IF q.estado='Pendiente' AND q.tipo='Extraordinario'
            AND cupos.franja_ordinaria_saturada(p_medico,p_esp,p_fecha,q.hora_inicio,q.hora_fin) THEN
            SELECT COALESCE(jsonb_agg(jsonb_build_object('horario',h.cod_hor,'anclaInicio',h.hora_inicio,
                'anclaFin',h.hora_fin,'inicio',to_char(o.inicio,'YYYY-MM-DD HH24:MI'),
                'fin',to_char(o.fin,'YYYY-MM-DD HH24:MI')) ORDER BY o.inicio,h.cod_hor),'[]') INTO opciones
            FROM public.horarios h CROSS JOIN LATERAL cupos.opciones_extra_panel(p_medico,p_esp,p_fecha,h.cod_hor,p_paciente) o
            WHERE h.cod_med=p_medico AND h.estado='Activo' AND h.dia_semana=extract(isodow FROM p_fecha)
              AND h.hora_inicio<q.hora_fin AND h.hora_fin>q.hora_inicio;
        END IF;
    END IF;

    IF (rol='ROL003' AND q.tipo='Preventivo' AND q.estado='Pendiente' AND politica.preventivos
        AND cupos.paciente_reservable(p_paciente)) OR (rol='ROL004' AND q.cod_sol IS NULL) THEN
        SELECT COALESCE(jsonb_agg(jsonb_build_object('slot',v.cod_slot,'especialidad',v.nombre_especialidad,
            'inicio',v.hora_inicio,'fin',v.hora_fin,'protegido',COALESCE(i.protegido,false),
            'liberable',COALESCE(i.protegido AND politica.liberacion_manual,false) AND NOT EXISTS (
                SELECT 1 FROM cupos.solicitudes_cupo a WHERE a.cod_slot_autorizado=v.cod_slot
                  AND a.estado='Autorizada' AND a.vence_en>statement_timestamp()
            )) ORDER BY v.hora_inicio,v.nombre_especialidad),'[]') INTO preventivos
        FROM cupos.v_disponibilidad_base v LEFT JOIN cupos.intervalos_cupo i USING(cod_slot)
        WHERE v.cod_med=p_medico AND v.fecha=p_fecha AND (
            (rol='ROL004' AND (i.protegido OR (politica.preventivos AND EXISTS (
                SELECT 1 FROM public.v_agenda_disponibilidad d WHERE d.cod_slot=v.cod_slot AND d.estado_disponibilidad='Disponible'))))
            OR (rol='ROL003' AND i.protegido AND v.cod_esp=p_esp AND v.hora_inicio>=q.hora_inicio AND v.hora_fin<=q.hora_fin
                AND v.estado_disponibilidad='Disponible' AND cupos.horario_compatible(v.cod_slot,true)
                AND NOT cupos.intervalo_protegido(p_medico,p_fecha+v.hora_inicio,p_fecha+v.hora_fin,NULL,v.cod_slot)
                AND NOT EXISTS (SELECT 1 FROM public.citas c WHERE c.cod_pac=p_paciente AND c.fecha=p_fecha
                    AND c.estado NOT IN ('Cancelada','Reprogramada')
                    AND tsrange(c.fecha+c.hora_inicio,c.fecha+c.hora_fin,'[)') && tsrange(p_fecha+v.hora_inicio,p_fecha+v.hora_fin,'[)')))
        );
    END IF;

    IF rol='ROL002' AND q.estado='Autorizada' AND q.vence_en>statement_timestamp() THEN
        SELECT EXISTS (SELECT 1 FROM cupos.v_disponibilidad_base v JOIN cupos.intervalos_cupo i USING(cod_slot)
            WHERE v.cod_slot=q.cod_slot_autorizado AND v.estado_disponibilidad='Disponible'
              AND cupos.paciente_reservable(p_paciente)
              AND NOT cupos.intervalo_protegido(p_medico,p_fecha+v.hora_inicio,p_fecha+v.hora_fin,q.cod_sol,v.cod_slot)
              AND ((q.tipo='Preventivo' AND politica.preventivos AND i.protegido AND cupos.horario_compatible(v.cod_slot,true))
                  OR (q.tipo='Extraordinario' AND politica.extraordinarios AND v.hora_inicio>=politica.ampliacion_inicio
                      AND v.hora_fin<=politica.ampliacion_fin))
              AND EXISTS (SELECT 1 FROM public.medicos m WHERE m.cod_med=p_medico AND m.cod_usu=q.decidido_por)
              AND NOT EXISTS (SELECT 1 FROM public.citas c WHERE c.cod_pac=p_paciente AND c.fecha=p_fecha
                  AND c.estado NOT IN ('Cancelada','Reprogramada')
                  AND tsrange(c.fecha+c.hora_inicio,c.fecha+c.hora_fin,'[)') && tsrange(p_fecha+v.hora_inicio,p_fecha+v.hora_fin,'[)'))
        ) INTO confirmable;
        IF confirmable THEN
            SELECT COALESCE(jsonb_agg(jsonb_build_object('cita',c.cod_cit,'fecha',c.fecha,'inicio',c.hora_inicio)
                ORDER BY c.fecha,c.hora_inicio),'[]') INTO origenes
            FROM public.citas c WHERE c.cod_pac=p_paciente AND c.estado IN ('Confirmada','Afectada/Pendiente Reprogramación')
              AND c.fecha>=public.fecha_clinica() AND NOT EXISTS (SELECT 1 FROM public.derivaciones d WHERE d.cod_cit_hija=c.cod_cit
                  AND (d.estado<>'Agendada' OR d.cod_esp_destino<>p_esp OR (d.cod_med_destino IS NOT NULL AND d.cod_med_destino<>p_medico)));
        END IF;
    END IF;

    RETURN jsonb_build_object('medicoEstado',estado_medico,'politica',CASE WHEN rol<>'ROL002' THEN to_jsonb(politica) END,
        'habilitaExtra',COALESCE(politica.extraordinarios,false),'habilitaPreventivo',COALESCE(politica.preventivos,false),
        'turnos',turnos,'ordinarios',COALESCE(ordinarios,'[]'),'bloqueos',COALESCE(bloqueos,'[]'),
        'preventivos',COALESCE(preventivos,'[]'),'opciones',COALESCE(opciones,'[]'),
        'confirmable',confirmable,'origenes',COALESCE(origenes,'[]'));
END;
$$;

CREATE FUNCTION cupos.etiquetas_panel(p_actor text,p_citas text[])
RETURNS jsonb LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
BEGIN
    -- El panel del paciente usa sus consultas habituales; esta proyección es exclusiva del médico.
    PERFORM cupos.validar_actor(p_actor,ARRAY['ROL003']);
    RETURN COALESCE((SELECT jsonb_object_agg(q.cod_cit,q.tipo)
        FROM cupos.solicitudes_cupo q JOIN public.medicos m USING(cod_med)
        WHERE m.cod_usu=p_actor AND q.cod_cit=ANY(p_citas)),'{}');
END;
$$;

REVOKE ALL ON FUNCTION cupos.bandeja_panel(text,date,text,text,integer,boolean),
    cupos.opciones_extra_panel(text,text,date,text,text),cupos.agenda_panel(text,text,text,date,text,text),
    cupos.etiquetas_panel(text,text[]) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION cupos.bandeja_panel(text,date,text,text,integer,boolean),
    cupos.agenda_panel(text,text,text,date,text,text),cupos.etiquetas_panel(text,text[]) TO clinica_app;
COMMIT;
