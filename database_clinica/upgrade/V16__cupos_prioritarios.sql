BEGIN;
SET LOCAL ROLE clinica_owner;

CREATE SCHEMA cupos AUTHORIZATION clinica_owner;
REVOKE ALL ON SCHEMA cupos FROM PUBLIC;

CREATE TABLE cupos.politicas_cupo (
    cod_med text PRIMARY KEY REFERENCES public.medicos(cod_med),
    extraordinarios boolean NOT NULL,
    preventivos boolean NOT NULL,
    limite_dia integer NOT NULL CHECK (limite_dia > 0),
    limite_turno integer NOT NULL CHECK (limite_turno > 0 AND limite_turno <= limite_dia),
    vigencia_minutos integer NOT NULL CHECK (vigencia_minutos > 0),
    ampliacion_inicio time NOT NULL,
    ampliacion_fin time NOT NULL,
    liberacion_manual boolean NOT NULL,
    CHECK (ampliacion_inicio < ampliacion_fin)
);

-- El cupo físico siempre tiene un horario semanal real como ancla. Esta tabla
-- identifica los intervalos fechados especiales sin cambiar la FK ni su nulabilidad.
CREATE TABLE cupos.intervalos_cupo (
    cod_slot text PRIMARY KEY REFERENCES public.slots_agenda(cod_slot),
    tipo text NOT NULL CHECK (tipo IN ('Preventivo','Extraordinario')),
    protegido boolean NOT NULL
);

CREATE TABLE cupos.solicitudes_cupo (
    secuencial bigint GENERATED ALWAYS AS IDENTITY UNIQUE,
    cod_sol text GENERATED ALWAYS AS ('SCP' || lpad(secuencial::text, greatest(length(secuencial::text), 8), '0')) STORED PRIMARY KEY,
    cod_pac text NOT NULL REFERENCES public.pacientes(cod_pac),
    cod_med text NOT NULL REFERENCES public.medicos(cod_med),
    cod_esp text NOT NULL REFERENCES public.especialidades(cod_esp),
    fecha date NOT NULL,
    hora_inicio time NOT NULL,
    hora_fin time NOT NULL,
    tipo text NOT NULL CHECK (tipo IN ('Preventivo','Extraordinario')),
    motivo_administrativo text NOT NULL CHECK (length(btrim(motivo_administrativo)) BETWEEN 1 AND 500),
    solicitado_por text NOT NULL REFERENCES public.usuarios(cod_usu),
    solicitado_en timestamptz NOT NULL DEFAULT clock_timestamp(),
    estado text NOT NULL DEFAULT 'Pendiente'
        CHECK (estado IN ('Pendiente','Autorizada','Rechazada','Cancelada','Expirada','Agendada')),
    decidido_por text REFERENCES public.usuarios(cod_usu),
    decidido_en timestamptz,
    motivo_decision text CHECK (length(btrim(motivo_decision)) BETWEEN 1 AND 500),
    alternativa_inicio timestamp,
    alternativa_fin timestamp,
    vence_en timestamptz,
    cod_slot_autorizado text REFERENCES cupos.intervalos_cupo(cod_slot),
    cod_cit text UNIQUE REFERENCES public.citas(cod_cit),
    CHECK (hora_inicio < hora_fin),
    CHECK ((decidido_por IS NULL AND decidido_en IS NULL AND motivo_decision IS NULL)
        OR (decidido_por IS NOT NULL AND decidido_en IS NOT NULL AND motivo_decision IS NOT NULL)),
    CHECK ((alternativa_inicio IS NULL AND alternativa_fin IS NULL)
        OR (alternativa_inicio IS NOT NULL AND alternativa_fin IS NOT NULL
            AND alternativa_inicio < alternativa_fin AND estado='Rechazada')),
    CHECK ((cod_slot_autorizado IS NULL AND vence_en IS NULL)
        OR (cod_slot_autorizado IS NOT NULL AND vence_en IS NOT NULL
            AND decidido_en IS NOT NULL AND vence_en > decidido_en)),
    CHECK ((estado='Agendada') = (cod_cit IS NOT NULL)),
    CHECK (estado NOT IN ('Autorizada','Expirada','Agendada') OR cod_slot_autorizado IS NOT NULL),
    CHECK (estado NOT IN ('Pendiente','Rechazada') OR cod_slot_autorizado IS NULL),
    CHECK (estado <> 'Pendiente' OR decidido_por IS NULL),
    CHECK (estado <> 'Rechazada' OR decidido_por IS NOT NULL)
);
CREATE INDEX ix_solicitudes_medico_estado ON cupos.solicitudes_cupo(cod_med, estado, fecha);
CREATE INDEX ix_solicitudes_estado_fecha ON cupos.solicitudes_cupo(estado, solicitado_en DESC);
CREATE INDEX ix_solicitudes_slot_vigencia ON cupos.solicitudes_cupo(cod_slot_autorizado, vence_en)
    WHERE estado='Autorizada';
CREATE UNIQUE INDEX uq_solicitudes_abiertas
    ON cupos.solicitudes_cupo(cod_pac, cod_med, cod_esp, fecha, hora_inicio, hora_fin, tipo)
    WHERE estado IN ('Pendiente','Autorizada');

CREATE FUNCTION cupos.auditar() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
DECLARE anterior jsonb; nuevo jsonb;
BEGIN
    IF TG_OP='UPDATE' THEN anterior := to_jsonb(OLD) - ARRAY['motivo_administrativo','motivo_decision']; END IF;
    nuevo := to_jsonb(NEW) - ARRAY['motivo_administrativo','motivo_decision'];
    INSERT INTO public.bitacora(cod_usu,nombre_tabla,accion,clave_registro,detalles,datos_anteriores,datos_nuevos)
    VALUES (public.actor_actual(),TG_TABLE_NAME,TG_OP,nuevo->>TG_ARGV[0],TG_OP || ' en ' || TG_TABLE_NAME,anterior,nuevo);
    RETURN NEW;
END;
$$;

CREATE FUNCTION cupos.bloquear_solicitud(p_codigo text) RETURNS cupos.solicitudes_cupo
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
DECLARE solicitud cupos.solicitudes_cupo%ROWTYPE;
BEGIN
    SELECT * INTO solicitud FROM cupos.solicitudes_cupo WHERE cod_sol=p_codigo;
    IF NOT FOUND THEN RAISE EXCEPTION 'Solicitud inexistente.' USING ERRCODE='P4040'; END IF;
    PERFORM public.bloquear_agenda_medico(solicitud.cod_med);
    SELECT * INTO STRICT solicitud FROM cupos.solicitudes_cupo WHERE cod_sol=p_codigo FOR UPDATE;
    RETURN solicitud;
END;
$$;

CREATE FUNCTION cupos.bloquear_agendas_reprogramacion(p_origen text,p_medico_destino text) RETURNS void
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
DECLARE medico text;
BEGIN
    FOR medico IN
        SELECT cod_med FROM (
            SELECT cod_med FROM public.citas WHERE cod_cit=p_origen
            UNION SELECT p_medico_destino WHERE p_medico_destino IS NOT NULL
        ) agendas ORDER BY cod_med
    LOOP
        PERFORM public.bloquear_agenda_medico(medico);
    END LOOP;
END;
$$;

CREATE FUNCTION cupos.configurar_politica(p_medico text,p_extra boolean,p_preventivo boolean,
    p_dia integer,p_turno integer,p_vigencia integer,p_inicio time,p_fin time,p_liberar boolean) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
DECLARE politica cupos.politicas_cupo%ROWTYPE;
BEGIN
    PERFORM cupos.validar_actor(public.actor_actual(),ARRAY['ROL004']);
    PERFORM public.bloquear_agenda_medico(p_medico);
    INSERT INTO cupos.politicas_cupo VALUES (p_medico,p_extra,p_preventivo,p_dia,p_turno,p_vigencia,p_inicio,p_fin,p_liberar)
    ON CONFLICT (cod_med) DO UPDATE SET extraordinarios=excluded.extraordinarios,preventivos=excluded.preventivos,
        limite_dia=excluded.limite_dia,limite_turno=excluded.limite_turno,vigencia_minutos=excluded.vigencia_minutos,
        ampliacion_inicio=excluded.ampliacion_inicio,ampliacion_fin=excluded.ampliacion_fin,
        liberacion_manual=excluded.liberacion_manual
    RETURNING * INTO politica;
    RETURN to_jsonb(politica);
END;
$$;

CREATE FUNCTION cupos.gestionar_preventivo(p_slot text,p_proteger boolean) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
DECLARE slot public.slots_agenda%ROWTYPE; politica cupos.politicas_cupo%ROWTYPE;
    intervalo cupos.intervalos_cupo%ROWTYPE;
BEGIN
    PERFORM cupos.validar_actor(public.actor_actual(),ARRAY['ROL004']);
    SELECT * INTO slot FROM public.slots_agenda WHERE cod_slot=p_slot;
    IF NOT FOUND THEN RAISE EXCEPTION 'Cupo inexistente.' USING ERRCODE='P4040'; END IF;
    PERFORM public.bloquear_agenda_medico(slot.cod_med);
    SELECT * INTO politica FROM cupos.politicas_cupo WHERE cod_med=slot.cod_med;
    IF NOT FOUND THEN RAISE EXCEPTION 'Falta la política del médico.' USING ERRCODE='P4090'; END IF;

    IF p_proteger THEN
        IF NOT politica.preventivos OR NOT EXISTS (
            SELECT 1 FROM public.v_agenda_disponibilidad WHERE cod_slot=p_slot AND estado_disponibilidad='Disponible'
        ) THEN RAISE EXCEPTION 'Intervalo no disponible para protección.' USING ERRCODE='P4090'; END IF;
        INSERT INTO cupos.intervalos_cupo VALUES(p_slot,'Preventivo',true)
        ON CONFLICT (cod_slot) DO UPDATE SET protegido=true
        WHERE NOT cupos.intervalos_cupo.protegido
        RETURNING * INTO intervalo;
    ELSE
        IF NOT politica.liberacion_manual OR EXISTS (
            SELECT 1 FROM cupos.solicitudes_cupo WHERE cod_slot_autorizado=p_slot AND estado='Autorizada'
              AND vence_en>clock_timestamp()
        ) THEN RAISE EXCEPTION 'La política o una autorización vigente impide liberar el cupo.' USING ERRCODE='P4090'; END IF;
        UPDATE cupos.intervalos_cupo SET protegido=false
        WHERE cod_slot=p_slot AND protegido RETURNING * INTO intervalo;
    END IF;
    IF NOT FOUND THEN RAISE EXCEPTION 'El cupo no admite ese cambio.' USING ERRCODE='P4090'; END IF;
    RETURN to_jsonb(intervalo);
END;
$$;

CREATE FUNCTION cupos.franja_ordinaria_saturada(p_medico text,p_especialidad text,p_fecha date,p_inicio time,p_fin time)
RETURNS boolean LANGUAGE sql VOLATILE SET search_path = pg_catalog, public AS $$
    SELECT COALESCE(bool_or(v.estado_disponibilidad='Ocupado'),false)
           AND NOT COALESCE(bool_or(v.estado_disponibilidad='Disponible'),false)
    FROM public.v_agenda_disponibilidad v
    WHERE v.cod_med=p_medico AND v.cod_esp=p_especialidad AND v.fecha=p_fecha
      AND v.hora_inicio>=p_inicio AND v.hora_fin<=p_fin;
$$;

CREATE FUNCTION cupos.crear_solicitud(p_paciente text,p_medico text,p_especialidad text,p_fecha date,
    p_inicio time,p_fin time,p_tipo text,p_motivo text) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
DECLARE solicitud cupos.solicitudes_cupo%ROWTYPE; politica cupos.politicas_cupo%ROWTYPE;
BEGIN
    PERFORM cupos.validar_actor(public.actor_actual(),ARRAY['ROL002']);
    IF p_fecha NOT BETWEEN public.fecha_clinica() AND public.fecha_clinica()+14 OR p_inicio>=p_fin
       OR p_fecha+p_fin<=public.ahora_clinica() OR p_tipo NOT IN ('Extraordinario','Preventivo') THEN
        RAISE EXCEPTION 'Franja solicitada inválida.' USING ERRCODE='P4000';
    END IF;
    PERFORM public.bloquear_agenda_medico(p_medico);
    SELECT * INTO politica FROM cupos.politicas_cupo WHERE cod_med=p_medico;
    IF NOT FOUND OR (p_tipo='Extraordinario' AND NOT politica.extraordinarios)
        OR (p_tipo='Preventivo' AND NOT politica.preventivos) THEN
        RAISE EXCEPTION 'Falta una política habilitada.' USING ERRCODE='P4090';
    END IF;
    IF NOT cupos.paciente_reservable(p_paciente) THEN
        RAISE EXCEPTION 'Paciente no habilitado.' USING ERRCODE='P4030';
    END IF;
    IF p_tipo='Extraordinario' THEN
        IF NOT cupos.franja_ordinaria_saturada(p_medico,p_especialidad,p_fecha,p_inicio,p_fin) THEN
            RAISE EXCEPTION 'La franja no acredita saturación ordinaria.' USING ERRCODE='P4090';
        END IF;
    ELSIF NOT EXISTS (
        SELECT 1 FROM cupos.intervalos_cupo i JOIN cupos.v_disponibilidad_base v USING(cod_slot)
        WHERE i.protegido AND v.cod_med=p_medico AND v.cod_esp=p_especialidad AND v.fecha=p_fecha
          AND v.hora_inicio>=p_inicio AND v.hora_fin<=p_fin AND v.estado_disponibilidad='Disponible'
          AND cupos.horario_compatible(v.cod_slot,true)
    ) THEN RAISE EXCEPTION 'La franja no contiene un preventivo libre.' USING ERRCODE='P4090';
    END IF;

    UPDATE cupos.solicitudes_cupo SET estado='Expirada'
    WHERE cod_med=p_medico AND estado='Autorizada' AND vence_en<=clock_timestamp();
    INSERT INTO cupos.solicitudes_cupo(cod_pac,cod_med,cod_esp,fecha,hora_inicio,hora_fin,tipo,motivo_administrativo,solicitado_por)
    VALUES (p_paciente,p_medico,p_especialidad,p_fecha,p_inicio,p_fin,p_tipo,btrim(p_motivo),public.actor_actual())
    RETURNING * INTO solicitud;
    RETURN to_jsonb(solicitud);
END;
$$;

CREATE FUNCTION cupos.autorizar(p_codigo text,p_horario text,p_inicio timestamp,p_fin timestamp,p_slot text,p_motivo text)
RETURNS jsonb LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
DECLARE solicitud cupos.solicitudes_cupo%ROWTYPE; politica cupos.politicas_cupo%ROWTYPE;
    slot public.slots_agenda%ROWTYPE; horario public.horarios%ROWTYPE; duracion integer;
    usada_dia bigint; usada_turno bigint; momento timestamptz; vencimiento timestamptz;
BEGIN
    PERFORM cupos.validar_actor(public.actor_actual(),ARRAY['ROL003']);
    solicitud := cupos.bloquear_solicitud(p_codigo);
    IF NOT EXISTS (SELECT 1 FROM public.medicos WHERE cod_med=solicitud.cod_med AND cod_usu=public.actor_actual() AND estado='Activo') THEN
        RAISE EXCEPTION 'La solicitud corresponde a otro médico.' USING ERRCODE='P4030';
    END IF;
    IF solicitud.estado<>'Pendiente' OR NOT cupos.paciente_reservable(solicitud.cod_pac) THEN
        RAISE EXCEPTION 'Solicitud no autorizable.' USING ERRCODE='P4090';
    END IF;
    SELECT * INTO politica FROM cupos.politicas_cupo WHERE cod_med=solicitud.cod_med;
    IF NOT FOUND OR (solicitud.tipo='Extraordinario' AND NOT politica.extraordinarios)
        OR (solicitud.tipo='Preventivo' AND NOT politica.preventivos) THEN
        RAISE EXCEPTION 'Falta una política habilitada.' USING ERRCODE='P4090';
    END IF;
    IF solicitud.tipo='Preventivo' THEN
        IF p_horario IS NOT NULL OR p_inicio IS NOT NULL OR p_fin IS NOT NULL THEN
            RAISE EXCEPTION 'Use el cupo preventivo exacto.' USING ERRCODE='P4000';
        END IF;
        SELECT s.* INTO slot FROM public.slots_agenda s JOIN cupos.intervalos_cupo i USING(cod_slot)
        WHERE s.cod_slot=p_slot AND i.protegido AND s.cod_med=solicitud.cod_med AND s.cod_esp=solicitud.cod_esp
          AND s.fecha=solicitud.fecha AND s.hora_inicio>=solicitud.hora_inicio AND s.hora_fin<=solicitud.hora_fin
          AND cupos.horario_compatible(s.cod_slot,true);
        IF NOT FOUND THEN RAISE EXCEPTION 'Preventivo incompatible.' USING ERRCODE='P4090'; END IF;
    ELSE
        IF NOT cupos.franja_ordinaria_saturada(solicitud.cod_med,solicitud.cod_esp,solicitud.fecha,
                                              solicitud.hora_inicio,solicitud.hora_fin) THEN
            RAISE EXCEPTION 'La franja ya ofrece disponibilidad ordinaria.' USING ERRCODE='P4090';
        END IF;
        IF p_slot IS NOT NULL OR p_inicio IS NULL OR p_fin IS NULL OR p_inicio>=p_fin
           OR p_inicio::date<>solicitud.fecha OR p_fin::date<>solicitud.fecha
           OR p_inicio::time<politica.ampliacion_inicio OR p_fin::time>politica.ampliacion_fin THEN
            RAISE EXCEPTION 'El intervalo no cumple la política de ampliación.' USING ERRCODE='P4090';
        END IF;
        SELECT * INTO horario FROM public.horarios
        WHERE cod_hor=p_horario AND cod_med=solicitud.cod_med AND estado='Activo'
          AND dia_semana=extract(isodow FROM solicitud.fecha)
          AND hora_inicio<solicitud.hora_fin AND hora_fin>solicitud.hora_inicio;
        IF NOT FOUND THEN RAISE EXCEPTION 'Se requiere un horario semanal real de la franja solicitada.' USING ERRCODE='P4090'; END IF;
        SELECT COALESCE(me.duracion_consulta_min,m.duracion_consulta_min,e.duracion_consulta_min) INTO duracion
        FROM public.medico_especialidades me JOIN public.medicos m USING(cod_med)
        JOIN public.especialidades e USING(cod_esp)
        WHERE me.cod_med=solicitud.cod_med AND me.cod_esp=solicitud.cod_esp
          AND me.estado='Activo' AND m.estado='Activo' AND e.estado='Activo';
        IF NOT FOUND OR p_fin-p_inicio<>make_interval(mins=>duracion) THEN
            RAISE EXCEPTION 'Especialidad o duración incompatible.' USING ERRCODE='P4090';
        END IF;
        -- Nunca convertir un cupo semanal preexistente en extraordinario.
        SELECT s.* INTO slot FROM public.slots_agenda s
        JOIN cupos.intervalos_cupo i USING(cod_slot)
        WHERE s.cod_hor=p_horario AND s.cod_esp=solicitud.cod_esp AND s.inicio_at=p_inicio AND s.fin_at=p_fin
          AND i.tipo='Extraordinario';
        IF NOT FOUND THEN
            INSERT INTO public.slots_agenda(cod_hor,cod_med,cod_esp,inicio_at,fin_at)
            VALUES (p_horario,solicitud.cod_med,solicitud.cod_esp,p_inicio,p_fin)
            ON CONFLICT ON CONSTRAINT uq_slots_agenda_version DO NOTHING RETURNING * INTO slot;
            IF NOT FOUND THEN RAISE EXCEPTION 'El intervalo pertenece a un cupo ordinario.' USING ERRCODE='P4090'; END IF;
            INSERT INTO cupos.intervalos_cupo VALUES (slot.cod_slot,'Extraordinario',false);
        END IF;
        IF cupos.horario_compatible(slot.cod_slot,true) THEN
            RAISE EXCEPTION 'El intervalo pertenece al horario ordinario vigente.' USING ERRCODE='P4090';
        END IF;
        SELECT count(*), count(*) FILTER (WHERE s.cod_hor=slot.cod_hor) INTO usada_dia,usada_turno
        FROM cupos.solicitudes_cupo q JOIN public.slots_agenda s ON s.cod_slot=q.cod_slot_autorizado
        WHERE q.cod_med=solicitud.cod_med AND q.fecha=solicitud.fecha AND q.tipo='Extraordinario'
          AND (q.estado='Agendada' OR (q.estado='Autorizada' AND q.vence_en>clock_timestamp()));
        IF usada_dia>=politica.limite_dia OR usada_turno>=politica.limite_turno THEN
            RAISE EXCEPTION 'Límite de ampliaciones alcanzado.' USING ERRCODE='P4090';
        END IF;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM cupos.v_disponibilidad_base WHERE cod_slot=slot.cod_slot AND estado_disponibilidad='Disponible')
       OR cupos.intervalo_protegido(slot.cod_med,slot.inicio_at,slot.fin_at,NULL,
            CASE WHEN solicitud.tipo='Preventivo' THEN slot.cod_slot END)
       OR EXISTS (
          SELECT 1 FROM public.citas c WHERE c.cod_pac=solicitud.cod_pac AND c.estado NOT IN ('Cancelada','Reprogramada')
            AND tsrange(slot.inicio_at,slot.fin_at,'[)') && tsrange(c.fecha+c.hora_inicio,c.fecha+c.hora_fin,'[)')
       ) THEN RAISE EXCEPTION 'El intervalo no está disponible.' USING ERRCODE='P4090'; END IF;
    momento := clock_timestamp();
    vencimiento := least(momento + make_interval(mins=>politica.vigencia_minutos),
                         slot.inicio_at AT TIME ZONE 'America/La_Paz');
    IF vencimiento<=momento THEN RAISE EXCEPTION 'El intervalo ya comenzó.' USING ERRCODE='P4090'; END IF;
    UPDATE cupos.solicitudes_cupo SET estado='Autorizada',decidido_por=public.actor_actual(),decidido_en=momento,
        motivo_decision=btrim(p_motivo),vence_en=vencimiento,cod_slot_autorizado=slot.cod_slot
    WHERE cod_sol=p_codigo RETURNING * INTO solicitud;
    RETURN to_jsonb(solicitud);
END;
$$;

CREATE FUNCTION cupos.validar_transicion() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
BEGIN
    IF TG_OP='INSERT' THEN
        IF NEW.estado='Pendiente' THEN RETURN NEW; END IF;
    ELSIF (OLD.estado='Pendiente' AND NEW.estado IN ('Autorizada','Rechazada','Cancelada'))
        OR (OLD.estado='Autorizada' AND NEW.estado IN ('Agendada','Expirada','Cancelada')) THEN
        RETURN NEW;
    END IF;
    RAISE EXCEPTION 'Transición de solicitud no permitida.' USING ERRCODE='P4090';
END;
$$;

CREATE TRIGGER trg_validar_solicitud_cupo BEFORE INSERT OR UPDATE ON cupos.solicitudes_cupo
    FOR EACH ROW EXECUTE FUNCTION cupos.validar_transicion();
CREATE TRIGGER trg_auditar_solicitud_cupo AFTER INSERT OR UPDATE ON cupos.solicitudes_cupo
    FOR EACH ROW EXECUTE FUNCTION cupos.auditar('cod_sol');
CREATE TRIGGER trg_auditar_politica_cupo AFTER INSERT OR UPDATE ON cupos.politicas_cupo
    FOR EACH ROW EXECUTE FUNCTION cupos.auditar('cod_med');
CREATE TRIGGER trg_auditar_intervalo_cupo AFTER INSERT OR UPDATE ON cupos.intervalos_cupo
    FOR EACH ROW EXECUTE FUNCTION cupos.auditar('cod_slot');

CREATE FUNCTION cupos.validar_actor(p_actor text, p_roles text[]) RETURNS text
LANGUAGE plpgsql STABLE SET search_path = pg_catalog, public AS $$
DECLARE v_rol text;
BEGIN
    SELECT u.cod_rol INTO v_rol
      FROM public.usuarios u JOIN public.roles r USING(cod_rol)
      WHERE u.cod_usu=p_actor AND u.estado='Activo' AND r.estado='Activo' AND u.cod_rol=ANY(p_roles)
        AND (u.cod_rol <> 'ROL002' OR EXISTS (SELECT 1 FROM public.secretarias s WHERE s.cod_usu=u.cod_usu AND s.estado='Activo'))
        AND (u.cod_rol <> 'ROL003' OR EXISTS (SELECT 1 FROM public.medicos m WHERE m.cod_usu=u.cod_usu AND m.estado='Activo'));
    IF v_rol IS NULL THEN RAISE EXCEPTION 'Actor no autorizado.' USING ERRCODE='P4030'; END IF;
    RETURN v_rol;
END;
$$;

CREATE FUNCTION cupos.paciente_reservable(p_paciente text) RETURNS boolean
LANGUAGE sql VOLATILE SET search_path = pg_catalog, public AS $$
    SELECT EXISTS (
        SELECT 1 FROM public.pacientes p JOIN public.usuarios u ON u.cod_usu=p.cod_usu
        JOIN public.roles r ON r.cod_rol=u.cod_rol
        WHERE p.cod_pac=p_paciente AND p.email_verificado
          AND public.estado_reserva_paciente(p_paciente)='Activo'
          AND (p.bloqueado_hasta IS NULL OR p.bloqueado_hasta <= clock_timestamp())
          AND u.cod_rol='ROL001' AND u.estado='Activo' AND r.estado='Activo'
    );
$$;

CREATE FUNCTION cupos.horario_compatible(p_slot text,p_solo_semanal boolean) RETURNS boolean
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public AS $$
    SELECT EXISTS (
        SELECT 1 FROM public.slots_agenda s
        JOIN public.horarios h ON h.cod_hor=s.cod_hor AND h.cod_med=s.cod_med
        JOIN public.medicos m ON m.cod_med=s.cod_med
        JOIN public.especialidades e ON e.cod_esp=s.cod_esp
        JOIN public.medico_especialidades me ON me.cod_med=s.cod_med AND me.cod_esp=s.cod_esp
        LEFT JOIN cupos.intervalos_cupo i ON i.cod_slot=s.cod_slot
        WHERE h.estado='Activo' AND h.dia_semana=extract(isodow FROM s.fecha)::integer
          AND m.estado='Activo' AND e.estado='Activo' AND me.estado='Activo'
          AND (s.fin_at-s.inicio_at)=make_interval(mins=>COALESCE(me.duracion_consulta_min,m.duracion_consulta_min,e.duracion_consulta_min))
          AND (
              (s.inicio_at >= s.fecha+h.hora_inicio AND s.fin_at <= s.fecha+h.hora_fin
               AND mod(extract(epoch FROM (s.inicio_at-(s.fecha+h.hora_inicio))),
                       COALESCE(me.duracion_consulta_min,m.duracion_consulta_min,e.duracion_consulta_min)*60)=0
               AND (h.pausa_inicio IS NULL OR NOT (
                   tsrange(s.inicio_at,s.fin_at,'[)') && tsrange(s.fecha+h.pausa_inicio,s.fecha+h.pausa_fin,'[)'))))
              OR (NOT p_solo_semanal AND i.tipo='Extraordinario' AND NOT EXISTS (
                  SELECT 1 FROM public.horarios otro
                  WHERE otro.cod_med=s.cod_med AND otro.estado='Activo' AND otro.dia_semana=h.dia_semana
                    AND tsrange(s.inicio_at,s.fin_at,'[)') &&
                        tsrange(s.fecha+otro.hora_inicio,s.fecha+otro.hora_fin,'[)')
              ))
          )
          AND s.cod_slot=p_slot
    );
$$;

CREATE FUNCTION cupos.intervalo_protegido(p_medico text, p_inicio timestamp, p_fin timestamp,
    p_omitir_solicitud text DEFAULT NULL, p_omitir_preventivo text DEFAULT NULL) RETURNS boolean
LANGUAGE sql VOLATILE SECURITY DEFINER SET search_path = pg_catalog, public AS $$
    SELECT EXISTS (
        SELECT 1 FROM cupos.intervalos_cupo i JOIN public.slots_agenda s USING(cod_slot)
        WHERE i.protegido AND i.cod_slot IS DISTINCT FROM p_omitir_preventivo AND s.cod_med=p_medico
          AND s.fecha=p_inicio::date AND tsrange(s.inicio_at,s.fin_at,'[)') && tsrange(p_inicio,p_fin,'[)')
    ) OR EXISTS (
        SELECT 1 FROM cupos.solicitudes_cupo q JOIN public.slots_agenda s ON s.cod_slot=q.cod_slot_autorizado
        WHERE q.cod_med=p_medico AND q.fecha=p_inicio::date AND q.estado='Autorizada'
          AND q.vence_en>clock_timestamp() AND q.cod_sol IS DISTINCT FROM p_omitir_solicitud
          AND tsrange(s.inicio_at,s.fin_at,'[)') && tsrange(p_inicio,p_fin,'[)')
    );
$$;

CREATE VIEW cupos.v_disponibilidad_base AS
SELECT s.cod_slot,s.cod_med,m.cod_usu AS cod_usu_medico,u.nombre_completo AS nombre_medico,
       s.cod_esp,e.nombre_especialidad,s.fecha,s.hora_inicio,s.hora_fin,
       CASE
         WHEN s.inicio_at <= public.ahora_clinica() THEN 'Expirado'
         WHEN u.estado<>'Activo' OR u.cod_rol<>'ROL003' OR r.estado<>'Activo'
              OR NOT cupos.horario_compatible(s.cod_slot,false) THEN 'No Disponible'
         WHEN EXISTS (
             SELECT 1 FROM public.bloqueos_agenda b
             WHERE b.cod_med=s.cod_med AND b.fecha_bloqueo=s.fecha
               AND (b.hora_inicio IS NULL OR tsrange(s.inicio_at,s.fin_at,'[)') &&
                    tsrange(s.fecha+b.hora_inicio,s.fecha+b.hora_fin,'[)'))
         ) THEN 'Bloqueado'
         WHEN EXISTS (
             SELECT 1 FROM public.citas c WHERE c.cod_med=s.cod_med
               AND c.estado NOT IN ('Cancelada','Reprogramada')
               AND tsrange(s.inicio_at,s.fin_at,'[)') && tsrange(c.fecha+c.hora_inicio,c.fecha+c.hora_fin,'[)')
         ) THEN 'Ocupado'
         ELSE 'Disponible'
       END AS estado_disponibilidad
FROM public.slots_agenda s
JOIN public.medicos m ON m.cod_med=s.cod_med
JOIN public.usuarios u ON u.cod_usu=m.cod_usu
JOIN public.roles r ON r.cod_rol=u.cod_rol
JOIN public.especialidades e ON e.cod_esp=s.cod_esp
JOIN public.medico_especialidades me ON me.cod_med=s.cod_med AND me.cod_esp=s.cod_esp
WHERE s.fecha BETWEEN public.fecha_clinica() AND public.fecha_clinica()+14;

CREATE OR REPLACE VIEW public.v_agenda_disponibilidad AS
SELECT v.cod_slot,v.cod_med,v.cod_usu_medico,v.nombre_medico,v.cod_esp,v.nombre_especialidad,
       v.fecha,v.hora_inicio,v.hora_fin,
       CASE WHEN v.estado_disponibilidad='Disponible'
                  AND cupos.intervalo_protegido(v.cod_med,v.fecha+v.hora_inicio,v.fecha+v.hora_fin)
            THEN 'Bloqueado' ELSE v.estado_disponibilidad END AS estado_disponibilidad
FROM cupos.v_disponibilidad_base v
WHERE NOT EXISTS (SELECT 1 FROM cupos.intervalos_cupo i WHERE i.cod_slot=v.cod_slot AND i.tipo='Extraordinario')
   OR cupos.horario_compatible(v.cod_slot,true);

-- Los dos canales autorizados reutilizan el motor de reserva de V10.
CREATE FUNCTION cupos.reservar_cita_nucleo(
    p_cod_pac text,
    p_cod_slot text,
    p_cod_actor text,
    p_canal text,
    p_cod_der text,
    p_cod_solicitud text
) RETURNS text
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
DECLARE
    v_slot public.slots_agenda%ROWTYPE;
    v_rol text; v_pac_usu text; v_cod_cit text; v_med_actor text;
    v_der public.derivaciones%ROWTYPE;
    v_pac public.pacientes%ROWTYPE;
BEGIN
    IF p_cod_der IS NOT NULL THEN p_canal := 'Derivacion'; END IF;
    IF p_canal='Derivacion' AND p_cod_der IS NULL THEN
        RAISE EXCEPTION 'Una reserva por derivación requiere cod_der.';
    END IF;
    PERFORM set_config('app.cod_usu',p_cod_actor,true);
    SELECT u.cod_rol INTO v_rol FROM public.usuarios u WHERE u.cod_usu=p_cod_actor AND u.estado='Activo';
    IF NOT FOUND THEN RAISE EXCEPTION 'El actor no existe o está inactivo.' USING ERRCODE = 'P4030'; END IF;
    IF v_rol='ROL002' AND NOT EXISTS (
        SELECT 1 FROM public.secretarias WHERE cod_usu=p_cod_actor AND estado='Activo'
    ) THEN
        RAISE EXCEPTION 'El perfil de secretaría no está habilitado.' USING ERRCODE = 'P4030';
    END IF;
    SELECT cod_usu INTO v_pac_usu FROM public.pacientes WHERE cod_pac=p_cod_pac;
    IF NOT FOUND THEN RAISE EXCEPTION 'Paciente inexistente.' USING ERRCODE = 'P4040'; END IF;
    IF p_canal='Web' AND v_pac_usu <> p_cod_actor THEN
        RAISE EXCEPTION 'Una reserva web solo puede realizarse para la cuenta autenticada.';
    ELSIF p_canal='Ventanilla' AND v_rol NOT IN ('ROL002','ROL004') THEN
        RAISE EXCEPTION 'Solo secretaría o administración pueden reservar por ventanilla.';
    ELSIF p_canal NOT IN ('Web','Ventanilla','Derivacion','Admin') THEN
        RAISE EXCEPTION 'Canal de reserva no válido.';
    ELSIF p_canal IN ('Derivacion','Admin') AND v_rol <> 'ROL004'
          AND NOT (p_canal='Derivacion' AND v_rol IN ('ROL002','ROL003')) THEN
        RAISE EXCEPTION 'El actor no está autorizado para ese canal de reserva.';
    END IF;
    PERFORM public.bloquear_agenda_medico((SELECT cod_med FROM public.slots_agenda WHERE cod_slot=p_cod_slot));
    SELECT * INTO v_slot FROM public.slots_agenda WHERE cod_slot=p_cod_slot FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'Slot no encontrado.' USING ERRCODE = 'P4040'; END IF;
    IF v_slot.fecha < public.fecha_clinica() OR v_slot.fecha > public.fecha_clinica()+14
       OR v_slot.inicio_at <= public.ahora_clinica() THEN
        RAISE EXCEPTION 'El turno debe ser futuro y estar entre hoy y D+14.' USING ERRCODE = 'P4000';
    END IF;
    SELECT * INTO v_pac FROM public.pacientes WHERE cod_pac=p_cod_pac FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'Paciente inexistente.' USING ERRCODE = 'P4040'; END IF;
    IF NOT cupos.paciente_reservable(p_cod_pac) THEN
        RAISE EXCEPTION 'El paciente no está habilitado para nuevas reservas.' USING ERRCODE = 'P4030';
    END IF;
    IF p_cod_solicitud IS NULL THEN
        IF NOT EXISTS (SELECT 1 FROM public.v_agenda_disponibilidad
                       WHERE cod_slot=p_cod_slot AND estado_disponibilidad='Disponible') THEN
            RAISE EXCEPTION 'El slot ya no está disponible.' USING ERRCODE = 'P4090';
        END IF;
    ELSE
        IF v_rol<>'ROL002' OR p_canal<>'Ventanilla' OR p_cod_der IS NOT NULL
           OR NOT EXISTS (SELECT 1 FROM cupos.solicitudes_cupo q
                          WHERE q.cod_sol=p_cod_solicitud AND q.cod_slot_autorizado=p_cod_slot
                            AND q.cod_pac=p_cod_pac AND q.cod_med=v_slot.cod_med AND q.cod_esp=v_slot.cod_esp
                            AND q.estado='Autorizada' AND q.vence_en>clock_timestamp()) THEN
            RAISE EXCEPTION 'Autorización de cupo incompatible.' USING ERRCODE='P4090';
        END IF;
        IF NOT EXISTS (SELECT 1 FROM cupos.v_disponibilidad_base
                       WHERE cod_slot=p_cod_slot AND estado_disponibilidad='Disponible')
           OR cupos.intervalo_protegido(v_slot.cod_med,v_slot.inicio_at,v_slot.fin_at,p_cod_solicitud,p_cod_slot) THEN
            RAISE EXCEPTION 'El intervalo autorizado ya no está disponible.' USING ERRCODE='P4090';
        END IF;
    END IF;
    IF p_cod_der IS NOT NULL THEN
        SELECT * INTO v_der FROM public.derivaciones
        WHERE cod_der=p_cod_der AND estado='Pendiente' AND cod_cit_hija IS NULL FOR UPDATE;
        IF NOT FOUND THEN RAISE EXCEPTION 'La derivación no está disponible.' USING ERRCODE='P4094'; END IF;
        IF v_rol='ROL003' THEN
            SELECT cod_med INTO v_med_actor FROM public.medicos WHERE cod_usu=p_cod_actor AND estado='Activo';
            IF v_med_actor IS NULL OR v_der.cod_med_emisor <> v_med_actor THEN
                RAISE EXCEPTION 'Solo el médico emisor puede agendar desde su derivación.';
            END IF;
        END IF;
        IF v_der.cod_esp_destino <> v_slot.cod_esp THEN
            RAISE EXCEPTION 'Destino incompatible.' USING ERRCODE='P4094';
        END IF;
        IF v_der.cod_med_destino IS NOT NULL AND v_der.cod_med_destino <> v_slot.cod_med THEN
            RAISE EXCEPTION 'Destino incompatible.' USING ERRCODE='P4094';
        END IF;
        IF (SELECT cod_pac FROM public.citas WHERE cod_cit=v_der.cod_cit_origen) <> p_cod_pac THEN
            RAISE EXCEPTION 'Paciente incompatible.' USING ERRCODE='P4094';
        END IF;
        p_canal := 'Derivacion';
    END IF;
    BEGIN
        INSERT INTO public.citas(cod_pac,cod_slot,estado,canal_reserva,cod_sec,creado_por_usu,cod_cit_padre)
        VALUES (p_cod_pac,p_cod_slot,'Confirmada',p_canal,
                (SELECT s.cod_sec FROM public.secretarias s WHERE s.cod_usu=p_cod_actor),
                p_cod_actor, CASE WHEN p_cod_der IS NULL THEN NULL ELSE v_der.cod_cit_origen END)
        RETURNING cod_cit INTO v_cod_cit;
    EXCEPTION WHEN exclusion_violation OR unique_violation THEN
        RAISE EXCEPTION 'No se pudo reservar: el médico, paciente o cupo ya se solapó con otra reserva. Actualice la agenda.' USING ERRCODE = 'P4090';
    END;
    IF p_cod_der IS NOT NULL THEN
        UPDATE public.derivaciones SET cod_cit_hija=v_cod_cit, estado='Agendada' WHERE cod_der=p_cod_der;
    END IF;
    RETURN v_cod_cit;
END;
$$;

CREATE OR REPLACE FUNCTION public.reservar_cita(
    p_cod_pac text,
    p_cod_slot text,
    p_cod_actor text,
    p_canal text DEFAULT 'Web',
    p_cod_der text DEFAULT NULL
) RETURNS text
LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
    SELECT cupos.reservar_cita_nucleo(p_cod_pac,p_cod_slot,p_cod_actor,p_canal,p_cod_der,NULL);
$$;

-- El flujo de V11 conserva derivaciones, permisos y parentesco en los dos destinos.
CREATE FUNCTION cupos.reprogramar_cita_nucleo(
    p_cod_cit text,p_cod_slot_nuevo text,p_cod_actor text,p_motivo text,p_cod_solicitud text
) RETURNS text LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
DECLARE
    v_cita public.citas%ROWTYPE; v_rol text; v_pac_usu text;
    v_canal text; v_nueva_cita text; v_der public.derivaciones%ROWTYPE;
BEGIN
    PERFORM set_config('app.cod_usu',p_cod_actor,true);
    PERFORM cupos.bloquear_agendas_reprogramacion(p_cod_cit,
        (SELECT cod_med FROM public.slots_agenda WHERE cod_slot=p_cod_slot_nuevo));
    SELECT * INTO v_cita FROM public.citas WHERE cod_cit=p_cod_cit FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'Cita de origen inexistente.' USING ERRCODE='P4040'; END IF;
    IF v_cita.estado NOT IN ('Confirmada','Afectada/Pendiente Reprogramación') THEN
        RAISE EXCEPTION 'Solo se puede reprogramar una cita confirmada o afectada.' USING ERRCODE='P4090';
    END IF;
    SELECT u.cod_rol INTO v_rol FROM public.usuarios u WHERE u.cod_usu=p_cod_actor AND u.estado='Activo';
    IF NOT FOUND THEN RAISE EXCEPTION 'Actor inexistente o inactivo.'; END IF;
    SELECT p.cod_usu INTO v_pac_usu FROM public.pacientes p WHERE p.cod_pac=v_cita.cod_pac;
    IF NOT FOUND THEN RAISE EXCEPTION 'El paciente de la cita no tiene perfil.'; END IF;
    IF p_cod_actor=v_pac_usu THEN v_canal := 'Web';
    ELSIF v_rol='ROL002' THEN v_canal := 'Ventanilla';
    ELSIF v_rol='ROL004' THEN v_canal := 'Admin';
    ELSE RAISE EXCEPTION 'Solo el paciente propietario, secretaría o administración puede reprogramar.';
    END IF;
    SELECT * INTO v_der FROM public.derivaciones WHERE cod_cit_hija=p_cod_cit FOR UPDATE;
    IF FOUND THEN
        IF v_der.estado <> 'Agendada' OR NOT EXISTS (
            SELECT 1 FROM public.slots_agenda s WHERE s.cod_slot=p_cod_slot_nuevo
            AND s.cod_esp=v_der.cod_esp_destino
            AND (v_der.cod_med_destino IS NULL OR s.cod_med=v_der.cod_med_destino)
        ) THEN RAISE EXCEPTION 'Destino incompatible.' USING ERRCODE='P4094'; END IF;
    END IF;
    UPDATE public.citas SET estado='Reprogramada', motivo_reprogramacion=COALESCE(NULLIF(trim(p_motivo),''),'Reprogramación de cita')
    WHERE cod_cit=p_cod_cit;
    v_nueva_cita := cupos.reservar_cita_nucleo(v_cita.cod_pac,p_cod_slot_nuevo,p_cod_actor,v_canal,NULL,p_cod_solicitud);
    UPDATE public.citas SET cod_cit_padre=p_cod_cit,
        canal_reserva=CASE WHEN v_der.cod_der IS NULL THEN v_canal ELSE 'Derivacion' END
    WHERE cod_cit=v_nueva_cita;
    IF v_der.cod_der IS NOT NULL THEN
        UPDATE public.derivaciones SET cod_cit_hija=v_nueva_cita WHERE cod_der=v_der.cod_der;
    END IF;
    RETURN v_nueva_cita;
END;
$$;

CREATE OR REPLACE FUNCTION public.reprogramar_cita(
    p_cod_cit text,p_cod_slot_nuevo text,p_cod_actor text,p_motivo text
) RETURNS text LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
    SELECT cupos.reprogramar_cita_nucleo(p_cod_cit,p_cod_slot_nuevo,p_cod_actor,p_motivo,NULL);
$$;

CREATE OR REPLACE FUNCTION public.validar_cita() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
    v_slot public.slots_agenda%ROWTYPE;
    v_pac public.pacientes%ROWTYPE;
    v_necesita_validar boolean;
BEGIN
    v_necesita_validar := (TG_OP='INSERT');
    IF TG_OP='UPDATE' THEN
        v_necesita_validar := (NEW.cod_slot IS DISTINCT FROM OLD.cod_slot)
          OR (OLD.estado IN ('Cancelada','Reprogramada') AND NEW.estado NOT IN ('Cancelada','Reprogramada'));
    END IF;

    SELECT * INTO v_slot FROM public.slots_agenda WHERE cod_slot=NEW.cod_slot FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'El slot solicitado no existe.'; END IF;

    -- Fechas, médico, especialidad y rango siempre proceden del slot: evita datos falsos del cliente.
    NEW.cod_med := v_slot.cod_med;
    NEW.cod_esp := v_slot.cod_esp;
    NEW.fecha := v_slot.fecha;
    NEW.hora_inicio := v_slot.hora_inicio;
    NEW.hora_fin := v_slot.hora_fin;
    NEW.actualizado_en := now();

    IF TG_OP='UPDATE' AND NEW.estado IS DISTINCT FROM OLD.estado THEN
        IF NEW.estado='En Espera' AND OLD.estado <> 'Confirmada' THEN
            RAISE EXCEPTION 'Solo una cita confirmada puede pasar a En Espera.';
        ELSIF NEW.estado='Atendida' AND OLD.estado <> 'En Espera' THEN
            RAISE EXCEPTION 'Solo una cita en espera puede pasar a Atendida.';
        ELSIF NEW.estado='No Asistió' AND (OLD.estado <> 'Confirmada' OR NEW.hora_llegada_checkin IS NOT NULL OR (NEW.fecha+NEW.hora_fin) >= public.ahora_clinica()) THEN
            RAISE EXCEPTION 'Solo puede marcarse No Asistió una cita confirmada vencida y sin check-in.';
        ELSIF NEW.estado='Cancelada' AND OLD.estado IN ('Atendida','No Asistió','Cancelada','Reprogramada') THEN
            RAISE EXCEPTION 'No se puede cancelar una cita ya atendida, ausente o cerrada.';
        END IF;
    END IF;

    IF v_necesita_validar AND NEW.estado NOT IN ('Cancelada','Reprogramada') THEN
        IF v_slot.fecha < public.fecha_clinica() OR v_slot.fecha > public.fecha_clinica() + 14 THEN
            RAISE EXCEPTION 'Solo se admiten reservas desde hoy hasta D+14.';
        END IF;
        IF v_slot.inicio_at <= public.ahora_clinica() THEN RAISE EXCEPTION 'El slot ya pasó.'; END IF;
        SELECT * INTO v_pac FROM public.pacientes WHERE cod_pac=NEW.cod_pac FOR UPDATE;
        IF NOT FOUND THEN RAISE EXCEPTION 'Paciente inexistente.'; END IF;
        IF v_pac.estado_cuenta='Inactivo' THEN RAISE EXCEPTION 'La cuenta del paciente está inactiva.'; END IF;
        IF v_pac.bloqueado_hasta IS NOT NULL AND v_pac.bloqueado_hasta > now() THEN
            RAISE EXCEPTION 'El paciente tiene una sanción activa hasta %.', v_pac.bloqueado_hasta;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM public.usuarios u WHERE u.cod_usu=v_pac.cod_usu AND u.estado='Activo') THEN
            RAISE EXCEPTION 'El usuario del paciente está inactivo.';
        END IF;
        IF NOT EXISTS (SELECT 1 FROM public.medicos m WHERE m.cod_med=v_slot.cod_med AND m.estado='Activo') THEN
            RAISE EXCEPTION 'El médico no está activo para nuevas reservas.';
        END IF;
        IF NOT EXISTS (SELECT 1 FROM public.especialidades e WHERE e.cod_esp=v_slot.cod_esp AND e.estado='Activo') THEN
            RAISE EXCEPTION 'La especialidad no está activa para nuevas reservas.';
        END IF;
        IF NOT cupos.horario_compatible(v_slot.cod_slot,false) THEN
            RAISE EXCEPTION 'El slot ya no corresponde a una agenda/especialidad activa o cambió su duración.';
        END IF;
        IF EXISTS (
            SELECT 1 FROM public.bloqueos_agenda b
            WHERE b.cod_med=v_slot.cod_med AND b.fecha_bloqueo=v_slot.fecha
              AND (b.hora_inicio IS NULL OR tsrange(v_slot.inicio_at,v_slot.fin_at,'[)') &&
                   tsrange(v_slot.fecha+b.hora_inicio,v_slot.fecha+b.hora_fin,'[)'))
        ) THEN RAISE EXCEPTION 'El slot está bloqueado por una excepción de agenda.'; END IF;
    END IF;
    RETURN NEW;
END;
$$;

CREATE OR REPLACE FUNCTION public.serializar_reserva_agenda() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_slot public.slots_agenda%ROWTYPE;
BEGIN
    IF TG_OP = 'UPDATE' THEN
        IF NOT (NEW.cod_slot IS DISTINCT FROM OLD.cod_slot
            OR (OLD.estado IN ('Cancelada','Reprogramada') AND NEW.estado NOT IN ('Cancelada','Reprogramada'))) THEN
            RETURN NEW;
        END IF;
    END IF;
    SELECT * INTO v_slot FROM public.slots_agenda WHERE cod_slot = NEW.cod_slot;
    IF NOT FOUND THEN RETURN NEW; END IF;
    PERFORM public.bloquear_agenda_medico(v_slot.cod_med);
    IF NOT EXISTS (SELECT 1 FROM public.medicos m JOIN public.usuarios u ON u.cod_usu=m.cod_usu
        JOIN public.roles r ON r.cod_rol=u.cod_rol
        WHERE m.cod_med=v_slot.cod_med AND m.estado='Activo' AND u.estado='Activo'
          AND u.cod_rol='ROL003' AND r.estado='Activo') THEN
        RAISE EXCEPTION 'El profesional no está habilitado para nuevas reservas.';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM cupos.intervalos_cupo i WHERE i.cod_slot=v_slot.cod_slot AND i.tipo='Extraordinario')
        AND EXISTS (SELECT 1 FROM public.horarios h WHERE h.cod_hor=v_slot.cod_hor
        AND mod(extract(epoch FROM (v_slot.inicio_at-(v_slot.fecha+h.hora_inicio))),
            extract(epoch FROM (v_slot.fin_at-v_slot.inicio_at))) <> 0) THEN
        RAISE EXCEPTION 'El slot ya no coincide con el inicio de la agenda vigente.';
    END IF;
    RETURN NEW;
END;
$$;

CREATE FUNCTION cupos.rechazar(p_codigo text,p_motivo text,p_inicio timestamp,p_fin timestamp) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
DECLARE solicitud cupos.solicitudes_cupo%ROWTYPE;
BEGIN
    PERFORM cupos.validar_actor(public.actor_actual(),ARRAY['ROL003']);
    solicitud := cupos.bloquear_solicitud(p_codigo);
    IF NOT EXISTS (SELECT 1 FROM public.medicos WHERE cod_med=solicitud.cod_med AND cod_usu=public.actor_actual()) THEN
        RAISE EXCEPTION 'La solicitud corresponde a otro médico.' USING ERRCODE='P4030';
    END IF;
    IF solicitud.estado<>'Pendiente' THEN RAISE EXCEPTION 'Solicitud ya decidida.' USING ERRCODE='P4090'; END IF;
    IF (p_inicio IS NULL) <> (p_fin IS NULL) OR (p_inicio IS NOT NULL AND
        (p_inicio>=p_fin OR p_inicio<=public.ahora_clinica() OR p_inicio::date<>p_fin::date
            OR p_inicio::date>public.fecha_clinica()+14)) THEN
        RAISE EXCEPTION 'Alternativa fuera de la ventana o inválida.' USING ERRCODE='P4000';
    END IF;
    UPDATE cupos.solicitudes_cupo SET estado='Rechazada',decidido_por=public.actor_actual(),
        decidido_en=clock_timestamp(),motivo_decision=btrim(p_motivo),alternativa_inicio=p_inicio,alternativa_fin=p_fin
    WHERE cod_sol=p_codigo RETURNING * INTO solicitud;
    RETURN to_jsonb(solicitud);
END;
$$;

CREATE FUNCTION cupos.cancelar(p_codigo text) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
DECLARE solicitud cupos.solicitudes_cupo%ROWTYPE;
BEGIN
    PERFORM cupos.validar_actor(public.actor_actual(),ARRAY['ROL002']);
    solicitud := cupos.bloquear_solicitud(p_codigo);
    IF solicitud.estado NOT IN ('Pendiente','Autorizada') OR
        (solicitud.estado='Autorizada' AND solicitud.vence_en<=clock_timestamp()) THEN
        RAISE EXCEPTION 'Solicitud no cancelable.' USING ERRCODE='P4090';
    END IF;
    UPDATE cupos.solicitudes_cupo SET estado='Cancelada' WHERE cod_sol=p_codigo RETURNING * INTO solicitud;
    RETURN to_jsonb(solicitud);
END;
$$;

CREATE FUNCTION cupos.expirar(p_medico text) RETURNS integer
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
DECLARE actualizadas integer;
BEGIN
    PERFORM cupos.validar_actor(public.actor_actual(),ARRAY['ROL004']);
    PERFORM public.bloquear_agenda_medico(p_medico);
    UPDATE cupos.solicitudes_cupo SET estado='Expirada'
    WHERE cod_med=p_medico AND estado='Autorizada' AND vence_en<=clock_timestamp();
    GET DIAGNOSTICS actualizadas = ROW_COUNT;
    RETURN actualizadas;
END;
$$;

CREATE FUNCTION cupos.confirmar(p_codigo text,p_origen text) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
DECLARE solicitud cupos.solicitudes_cupo%ROWTYPE; cita text; politica cupos.politicas_cupo%ROWTYPE;
BEGIN
    PERFORM cupos.validar_actor(public.actor_actual(),ARRAY['ROL002']);
    IF p_origen IS NOT NULL THEN
        PERFORM cupos.bloquear_agendas_reprogramacion(p_origen,
            (SELECT cod_med FROM cupos.solicitudes_cupo WHERE cod_sol=p_codigo));
    END IF;
    solicitud := cupos.bloquear_solicitud(p_codigo);
    IF solicitud.estado='Agendada' THEN
        IF (SELECT cod_cit_padre FROM public.citas WHERE cod_cit=solicitud.cod_cit) IS DISTINCT FROM p_origen THEN
            RAISE EXCEPTION 'La autorización ya fue consumida.' USING ERRCODE='P4090';
        END IF;
        RETURN jsonb_build_object('codCit',solicitud.cod_cit,'creada',false);
    END IF;
    IF solicitud.estado<>'Autorizada' OR solicitud.vence_en<=clock_timestamp() THEN
        RAISE EXCEPTION 'La autorización no está vigente.' USING ERRCODE='P4090';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM public.medicos m JOIN public.usuarios u USING(cod_usu) JOIN public.roles r USING(cod_rol)
        WHERE m.cod_med=solicitud.cod_med AND u.cod_usu=solicitud.decidido_por AND m.estado='Activo'
          AND u.estado='Activo' AND u.cod_rol='ROL003' AND r.estado='Activo'
    ) THEN RAISE EXCEPTION 'El médico autorizador ya no está habilitado.' USING ERRCODE='P4090'; END IF;
    SELECT * INTO politica FROM cupos.politicas_cupo WHERE cod_med=solicitud.cod_med;
    IF NOT FOUND OR (solicitud.tipo='Preventivo' AND (NOT politica.preventivos OR NOT EXISTS (
        SELECT 1 FROM cupos.intervalos_cupo i WHERE i.cod_slot=solicitud.cod_slot_autorizado AND i.protegido
          AND cupos.horario_compatible(i.cod_slot,true)
    ))) OR (solicitud.tipo='Extraordinario' AND (NOT politica.extraordinarios OR NOT EXISTS (
        SELECT 1 FROM public.slots_agenda s WHERE s.cod_slot=solicitud.cod_slot_autorizado
          AND s.hora_inicio>=politica.ampliacion_inicio AND s.hora_fin<=politica.ampliacion_fin
    ))) THEN RAISE EXCEPTION 'La política actual impide confirmar.' USING ERRCODE='P4090'; END IF;

    IF p_origen IS NULL THEN
        cita := cupos.reservar_cita_nucleo(solicitud.cod_pac,solicitud.cod_slot_autorizado,
            public.actor_actual(),'Ventanilla',NULL,p_codigo);
    ELSE
        IF NOT EXISTS (SELECT 1 FROM public.citas WHERE cod_cit=p_origen AND cod_pac=solicitud.cod_pac) THEN
            RAISE EXCEPTION 'La cita de origen no pertenece al paciente autorizado.' USING ERRCODE='P4090';
        END IF;
        cita := cupos.reprogramar_cita_nucleo(p_origen,solicitud.cod_slot_autorizado,public.actor_actual(),
                                            'Reprogramación con cupo autorizado',p_codigo);
    END IF;
    UPDATE cupos.solicitudes_cupo SET estado='Agendada',cod_cit=cita WHERE cod_sol=p_codigo;
    RETURN jsonb_build_object('codCit',cita,'creada',true);
END;
$$;

CREATE FUNCTION cupos.consultar(p_actor text,p_codigo text,p_avisos boolean,p_offset integer) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
DECLARE rol text; datos jsonb;
BEGIN
    rol := cupos.validar_actor(p_actor,ARRAY['ROL002','ROL003','ROL004']);
    SELECT COALESCE(jsonb_agg(f.fila ORDER BY f.solicitado_en DESC, f.cod_sol DESC),'[]'::jsonb) INTO datos
    FROM (
        SELECT q.cod_sol,q.solicitado_en,
            CASE WHEN p_avisos THEN jsonb_build_object(
                'cod_sol',q.cod_sol,'tipo',q.tipo,'fecha',q.fecha,'solicitado_en',q.solicitado_en,
                'decidido_en',q.decidido_en,'vence_en',q.vence_en
            ) ELSE to_jsonb(q)-'secuencial' || jsonb_build_object(
                'paciente',up.nombre_completo,'medico',um.nombre_completo,'especialidad',e.nombre_especialidad,
                'autorizado_inicio',s.inicio_at,'autorizado_fin',s.fin_at
            ) END || jsonb_build_object('estado',CASE WHEN q.estado='Autorizada'
                 AND q.vence_en<=clock_timestamp() THEN 'Expirada' ELSE q.estado END) AS fila
        FROM cupos.solicitudes_cupo q
        JOIN public.pacientes pac ON pac.cod_pac=q.cod_pac JOIN public.usuarios up ON up.cod_usu=pac.cod_usu
        JOIN public.medicos m ON m.cod_med=q.cod_med JOIN public.usuarios um ON um.cod_usu=m.cod_usu
        JOIN public.especialidades e ON e.cod_esp=q.cod_esp
        LEFT JOIN public.slots_agenda s ON s.cod_slot=q.cod_slot_autorizado
        WHERE (p_codigo IS NULL OR q.cod_sol=p_codigo) AND (rol<>'ROL003' OR m.cod_usu=p_actor)
          AND (NOT p_avisos OR CASE WHEN rol='ROL003' THEN q.estado='Pendiente' AND q.fecha+q.hora_fin>public.ahora_clinica()
                                    ELSE q.estado IN ('Autorizada','Rechazada','Expirada') END)
        ORDER BY q.solicitado_en DESC,q.cod_sol DESC LIMIT 50 OFFSET greatest(0,p_offset)
    ) f;
    IF p_codigo IS NOT NULL THEN
        IF jsonb_array_length(datos)=0 THEN RAISE EXCEPTION 'Solicitud inexistente.' USING ERRCODE='P4040'; END IF;
        RETURN datos->0;
    END IF;
    RETURN datos;
END;
$$;

CREATE FUNCTION cupos.consultar_configuracion(p_actor text,p_medico text) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS $$
BEGIN
    PERFORM cupos.validar_actor(p_actor,ARRAY['ROL004']);
    IF NOT EXISTS (SELECT 1 FROM public.medicos WHERE cod_med=p_medico) THEN
        RAISE EXCEPTION 'Médico inexistente.' USING ERRCODE='P4040';
    END IF;
    RETURN jsonb_build_object(
        'politica',(SELECT to_jsonb(p) FROM cupos.politicas_cupo p WHERE p.cod_med=p_medico),
        'preventivos',COALESCE((
            SELECT jsonb_agg(jsonb_build_object('cod_slot',i.cod_slot,'cod_esp',s.cod_esp,'inicio',s.inicio_at,
                'fin',s.fin_at,'protegido',i.protegido) ORDER BY s.inicio_at)
            FROM cupos.intervalos_cupo i JOIN public.slots_agenda s USING(cod_slot)
            WHERE s.cod_med=p_medico AND s.fecha BETWEEN public.fecha_clinica() AND public.fecha_clinica()+14
              AND (i.tipo='Preventivo' OR i.protegido)
        ),'[]'::jsonb)
    );
END;
$$;

REVOKE ALL ON ALL FUNCTIONS IN SCHEMA cupos FROM PUBLIC, clinica_app;
GRANT USAGE ON SCHEMA cupos TO clinica_app;
GRANT EXECUTE ON FUNCTION cupos.horario_compatible(text,boolean),
    cupos.intervalo_protegido(text,timestamp,timestamp,text,text),
    cupos.configurar_politica(text,boolean,boolean,integer,integer,integer,time,time,boolean),
    cupos.gestionar_preventivo(text,boolean),cupos.crear_solicitud(text,text,text,date,time,time,text,text),
    cupos.autorizar(text,text,timestamp,timestamp,text,text),cupos.rechazar(text,text,timestamp,timestamp),
    cupos.cancelar(text),cupos.expirar(text),cupos.confirmar(text,text),cupos.consultar(text,text,boolean,integer),
    cupos.consultar_configuracion(text,text) TO clinica_app;
COMMIT;


