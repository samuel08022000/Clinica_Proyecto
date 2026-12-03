-- V21: Lógica directa de citas de emergencia con desplazamiento en cadena
-- y extensión automática al final del turno (máximo 2 extensiones por turno/fecha).
--
-- Reglas de negocio:
--   1. Solo Secretaría activa (ROL002) puede simular y registrar emergencias.
--   2. Si el horario objetivo está libre, la emergencia lo ocupa sin mover a nadie.
--   3. Si está ocupado, se desplazan únicamente las citas contiguas hacia adelante
--      hasta el primer hueco libre (citas posteriores a un hueco libre no se tocan).
--   4. Si el turno está lleno hasta el final, se crea automáticamente 1 slot extra
--      de +duracion_consulta_min solo para esa fecha (tope: máximo 2 extensiones
--      activas por médico/horario/fecha).
--   5. Las citas ya Atendidas, en atención activa (hora_inicio_atencion IS NOT NULL)
--      o No Asistió nunca se desplazan.
--   6. Las citas desplazadas conservan su mismo cod_cit y pase QR, reciben aviso
--      automático (`Cita_Desplazada`) y se actualizan en orden inverso dentro de
--      una única transacción atómica sin solapes.

BEGIN;
SET LOCAL ROLE clinica_owner;

-- ============================================================================
-- 1. Columnas aditivas mínimas en `slots_agenda` y `citas`
-- ============================================================================
ALTER TABLE public.slots_agenda
    ADD COLUMN IF NOT EXISTS es_extension_emergencia boolean NOT NULL DEFAULT false;

ALTER TABLE public.citas
    ADD COLUMN IF NOT EXISTS es_emergencia boolean NOT NULL DEFAULT false,
    ADD COLUMN IF NOT EXISTS motivo_emergencia varchar(500);

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
        WHERE conrelid = 'public.citas'::regclass
          AND conname = 'chk_citas_emergencia_motivo'
    ) THEN
        ALTER TABLE public.citas
            ADD CONSTRAINT chk_citas_emergencia_motivo
            CHECK (
                (NOT es_emergencia AND motivo_emergencia IS NULL)
                OR (es_emergencia AND motivo_emergencia IS NOT NULL AND length(btrim(motivo_emergencia)) BETWEEN 1 AND 500)
            );
    END IF;
END;
$$;

CREATE INDEX IF NOT EXISTS ix_slots_extension_emergencia
    ON public.slots_agenda(cod_med, cod_hor, fecha)
    WHERE es_extension_emergencia;

CREATE INDEX IF NOT EXISTS ix_citas_emergencia_fecha
    ON public.citas(cod_med, fecha)
    WHERE es_emergencia;

-- ============================================================================
-- 2. Actualizar `public.v_agenda_disponibilidad`
--    Los slots de extensión de emergencia nunca se ofrecen como `Disponible`
--    para reservas ordinarias (solo aparecen como `Ocupado` si tienen cita activa,
--    o `No Disponible` si quedaron libres). Se conservan las 10 columnas exactas.
-- ============================================================================
CREATE OR REPLACE VIEW public.v_agenda_disponibilidad AS
SELECT s.cod_slot, s.cod_med, m.cod_usu AS cod_usu_medico,
       u.nombre_completo AS nombre_medico,
       s.cod_esp, e.nombre_especialidad,
       s.fecha, s.hora_inicio, s.hora_fin,
       CASE
         WHEN s.inicio_at <= public.ahora_clinica() THEN 'Expirado'
         WHEN u.estado <> 'Activo' OR u.cod_rol <> 'ROL003' OR r.estado <> 'Activo'
              OR m.estado <> 'Activo' OR e.estado <> 'Activo' OR h.estado <> 'Activo'
              OR me.estado <> 'Activo' THEN 'No Disponible'
         WHEN EXISTS (
             SELECT 1 FROM public.citas c
             WHERE c.cod_med=s.cod_med
               AND c.estado NOT IN ('Cancelada','Reprogramada')
               AND tsrange(s.fecha+s.hora_inicio,s.fecha+s.hora_fin,'[)') &&
                   tsrange(c.fecha+c.hora_inicio,c.fecha+c.hora_fin,'[)')
         ) THEN 'Ocupado'
         WHEN s.es_extension_emergencia THEN 'No Disponible'
         WHEN mod(extract(epoch FROM (s.inicio_at-(s.fecha+h.hora_inicio))),
                  COALESCE(me.duracion_consulta_min,m.duracion_consulta_min,e.duracion_consulta_min)*60) <> 0
              OR h.dia_semana <> extract(isodow FROM s.fecha)::integer
              OR s.inicio_at < (s.fecha + h.hora_inicio)
              OR s.fin_at > (s.fecha + h.hora_fin)
              OR (s.fin_at-s.inicio_at) <> make_interval(mins => COALESCE(me.duracion_consulta_min,m.duracion_consulta_min,e.duracion_consulta_min))
              OR (h.pausa_inicio IS NOT NULL AND
                  tsrange(s.inicio_at,s.fin_at,'[)') &&
                  tsrange(s.fecha+h.pausa_inicio,s.fecha+h.pausa_fin,'[)')) THEN 'No Disponible'
         WHEN EXISTS (
             SELECT 1 FROM public.bloqueos_agenda b
             WHERE b.cod_med=s.cod_med AND b.fecha_bloqueo=s.fecha
               AND (b.hora_inicio IS NULL OR
                    tsrange(s.inicio_at,s.fin_at,'[)') &&
                    tsrange(s.fecha+b.hora_inicio,s.fecha+b.hora_fin,'[)'))
         ) THEN 'Bloqueado'
         ELSE 'Disponible'
       END AS estado_disponibilidad
FROM public.slots_agenda s
JOIN public.medicos m ON m.cod_med=s.cod_med
JOIN public.usuarios u ON u.cod_usu=m.cod_usu
JOIN public.roles r ON r.cod_rol=u.cod_rol
JOIN public.especialidades e ON e.cod_esp=s.cod_esp
JOIN public.horarios h ON h.cod_hor=s.cod_hor
JOIN public.medico_especialidades me ON me.cod_med=s.cod_med AND me.cod_esp=s.cod_esp
WHERE s.fecha BETWEEN public.fecha_clinica() AND public.fecha_clinica()+14;

-- ============================================================================
-- 3. Actualizar `public.validar_cita()` y `public.serializar_reserva_agenda()`
--    para admitir:
--      a) Citas de emergencia en el turno actual mientras aún no haya terminado (`fin_at > ahora_clinica()`).
--      b) Slots de extensión de emergencia (`es_extension_emergencia = true`) hasta +2 bloques tras `h.hora_fin`.
--      c) Desplazamiento interno de citas existentes (`app.emergencia_desplazamiento = '1'`).
-- ============================================================================
CREATE OR REPLACE FUNCTION public.validar_cita() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
    v_slot public.slots_agenda%ROWTYPE;
    v_pac public.pacientes%ROWTYPE;
    v_necesita_validar boolean;
    v_en_desplazamiento boolean := (COALESCE(current_setting('app.emergencia_desplazamiento', true), '0') = '1');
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
        IF NEW.es_emergencia THEN
            IF v_slot.fin_at <= public.ahora_clinica() THEN
                RAISE EXCEPTION 'El slot de emergencia ya finalizó.';
            END IF;
        ELSIF NOT v_en_desplazamiento THEN
            IF v_slot.inicio_at <= public.ahora_clinica() THEN
                RAISE EXCEPTION 'El slot ya pasó.';
            END IF;
        ELSE
            IF v_slot.fin_at <= public.ahora_clinica() THEN
                RAISE EXCEPTION 'El slot destino del desplazamiento ya finalizó.';
            END IF;
        END IF;

        SELECT * INTO v_pac FROM public.pacientes WHERE cod_pac=NEW.cod_pac FOR UPDATE;
        IF NOT FOUND THEN RAISE EXCEPTION 'Paciente inexistente.'; END IF;
        IF NOT v_en_desplazamiento THEN
            IF v_pac.estado_cuenta='Inactivo' THEN RAISE EXCEPTION 'La cuenta del paciente está inactiva.'; END IF;
            IF v_pac.bloqueado_hasta IS NOT NULL AND v_pac.bloqueado_hasta > now() THEN
                RAISE EXCEPTION 'El paciente tiene una sanción activa hasta %.', v_pac.bloqueado_hasta;
            END IF;
            IF NOT EXISTS (SELECT 1 FROM public.usuarios u WHERE u.cod_usu=v_pac.cod_usu AND u.estado='Activo') THEN
                RAISE EXCEPTION 'El usuario del paciente está inactivo.';
            END IF;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM public.medicos m WHERE m.cod_med=v_slot.cod_med AND m.estado='Activo') THEN
            RAISE EXCEPTION 'El médico no está activo para nuevas reservas.';
        END IF;
        IF NOT EXISTS (SELECT 1 FROM public.especialidades e WHERE e.cod_esp=v_slot.cod_esp AND e.estado='Activo') THEN
            RAISE EXCEPTION 'La especialidad no está activa para nuevas reservas.';
        END IF;
        IF NOT EXISTS (
            SELECT 1 FROM public.medico_especialidades me
            JOIN public.especialidades e ON e.cod_esp=me.cod_esp
            JOIN public.medicos m ON m.cod_med=me.cod_med
            JOIN public.horarios h ON h.cod_med=m.cod_med
            WHERE me.cod_med=v_slot.cod_med AND me.cod_esp=v_slot.cod_esp
              AND me.estado='Activo' AND e.estado='Activo' AND m.estado='Activo'
              AND h.cod_hor=v_slot.cod_hor AND h.estado='Activo'
              AND h.dia_semana=extract(isodow FROM v_slot.fecha)::integer
              AND (v_slot.fin_at-v_slot.inicio_at) = make_interval(mins => COALESCE(me.duracion_consulta_min,m.duracion_consulta_min,e.duracion_consulta_min))
              AND (
                  (
                      NOT v_slot.es_extension_emergencia
                      AND v_slot.inicio_at >= v_slot.fecha+h.hora_inicio
                      AND v_slot.fin_at <= v_slot.fecha+h.hora_fin
                      AND (h.pausa_inicio IS NULL OR NOT (
                           tsrange(v_slot.inicio_at,v_slot.fin_at,'[)') &&
                           tsrange(v_slot.fecha+h.pausa_inicio,v_slot.fecha+h.pausa_fin,'[)')))
                  )
                  OR (
                      v_slot.es_extension_emergencia
                      AND v_slot.inicio_at >= v_slot.fecha+h.hora_fin
                      AND v_slot.fin_at <= v_slot.fecha+h.hora_fin
                          + make_interval(mins => 2 * COALESCE(me.duracion_consulta_min,m.duracion_consulta_min,e.duracion_consulta_min))
                      AND NOT EXISTS (
                          SELECT 1 FROM public.horarios otro
                          WHERE otro.cod_med=v_slot.cod_med AND otro.cod_hor<>h.cod_hor
                            AND otro.estado='Activo' AND otro.dia_semana=h.dia_semana
                            AND tsrange(v_slot.inicio_at,v_slot.fin_at,'[)') &&
                                tsrange(v_slot.fecha+otro.hora_inicio,v_slot.fecha+otro.hora_fin,'[)')
                      )
                  )
              )
        ) THEN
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
    IF NOT v_slot.es_extension_emergencia
       AND EXISTS (SELECT 1 FROM public.horarios h WHERE h.cod_hor=v_slot.cod_hor
        AND mod(extract(epoch FROM (v_slot.inicio_at-(v_slot.fecha+h.hora_inicio))),
            extract(epoch FROM (v_slot.fin_at-v_slot.inicio_at))) <> 0) THEN
        RAISE EXCEPTION 'El slot ya no coincide con el inicio de la agenda vigente.';
    END IF;
    RETURN NEW;
END;
$$;

-- ============================================================================
-- 4. Actualizar `public.procesar_evento_cita()` (sobre V15)
--    Cuando `app.emergencia_desplazamiento = '1'`, la cita desplazada conserva
--    su `token_qr` vigente sin rotarlo, y el procedimiento de emergencia emite
--    la notificación específica `Cita_Desplazada` + recordatorio ajustado.
-- ============================================================================
CREATE OR REPLACE FUNCTION public.procesar_evento_cita() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
    v_usu text; v_email text; v_msg text; v_recordatorio timestamptz;
    v_es_nueva_confirmacion boolean := false;
    v_en_desplazamiento boolean := (COALESCE(current_setting('app.emergencia_desplazamiento', true), '0') = '1');
BEGIN
    IF TG_OP='UPDATE' AND v_en_desplazamiento
       AND OLD.estado = NEW.estado
       AND OLD.cod_slot IS DISTINCT FROM NEW.cod_slot THEN
        RETURN NEW;
    END IF;

    IF TG_OP='INSERT' THEN
        v_es_nueva_confirmacion := (NEW.estado='Confirmada');
    ELSE
        v_es_nueva_confirmacion := NEW.estado='Confirmada' AND
           (OLD.estado IS DISTINCT FROM NEW.estado OR OLD.cod_slot IS DISTINCT FROM NEW.cod_slot);
    END IF;

    SELECT p.cod_usu,u.email INTO v_usu,v_email
    FROM public.pacientes p JOIN public.usuarios u ON u.cod_usu=p.cod_usu
    WHERE p.cod_pac=NEW.cod_pac;

    IF v_es_nueva_confirmacion THEN
        UPDATE public.citas SET token_qr=public.crear_token_qr(NEW.cod_cit,NEW.fecha)
        WHERE cod_cit=NEW.cod_cit;
        UPDATE public.notificaciones SET estado='Cancelada', en_proceso_desde=NULL
        WHERE cod_cit=NEW.cod_cit AND tipo_alerta IN ('Confirmacion','Recordatorio_24h')
          AND (estado IN ('Pendiente','EnProceso') OR (tipo_alerta='Recordatorio_24h' AND canal='Web' AND estado='Enviada'));
        v_msg := CASE WHEN NEW.es_emergencia THEN 'Confirmación de cita de emergencia ' ELSE 'Confirmación de cita ' END
                 || NEW.cod_cit || ' para ' || to_char(NEW.fecha,'YYYY-MM-DD') ||
                 ' de ' || NEW.hora_inicio::text || ' a ' || NEW.hora_fin::text || '.';
        INSERT INTO public.notificaciones(cod_usu,cod_cit,canal,tipo_alerta,destinatario,mensaje,fecha_programada)
        VALUES (v_usu,NEW.cod_cit,'Web','Confirmacion',v_usu,v_msg,now()),
               (v_usu,NEW.cod_cit,'Email', 'Confirmacion',v_email,v_msg,now());
        v_recordatorio := (NEW.fecha + NEW.hora_inicio) AT TIME ZONE 'America/La_Paz' - interval '24 hours';
        v_msg := 'Recordatorio: tiene la cita ' || NEW.cod_cit || ' el ' || to_char(NEW.fecha,'YYYY-MM-DD') ||
                 ' de ' || NEW.hora_inicio::text || ' a ' || NEW.hora_fin::text || '.';
        INSERT INTO public.notificaciones(cod_usu,cod_cit,canal,tipo_alerta,destinatario,mensaje,fecha_programada)
        VALUES (v_usu,NEW.cod_cit,'Web','Recordatorio_24h',v_usu,v_msg,GREATEST(v_recordatorio,now()));
        IF v_recordatorio >= now() THEN
            INSERT INTO public.notificaciones(cod_usu,cod_cit,canal,tipo_alerta,destinatario,mensaje,fecha_programada)
            VALUES (v_usu,NEW.cod_cit,'Email','Recordatorio_24h',v_email,v_msg,v_recordatorio);
        END IF;
    ELSIF TG_OP='UPDATE' AND NEW.estado='Cancelada' AND OLD.estado <> 'Cancelada' THEN
        UPDATE public.notificaciones SET estado='Cancelada'
        WHERE cod_cit=NEW.cod_cit AND tipo_alerta IN ('Confirmacion','Recordatorio_24h') AND estado='Pendiente';
        INSERT INTO public.notificaciones(cod_usu,cod_cit,canal,tipo_alerta,destinatario,mensaje,fecha_programada)
        VALUES (v_usu,NEW.cod_cit,'Web','Cita_Cancelada',v_usu,
                'La cita '||NEW.cod_cit||' fue cancelada. Motivo: '||COALESCE(NEW.motivo_cancelacion,'No especificado'),now()),
               (v_usu,NEW.cod_cit,'Email','Cita_Cancelada',v_email,
                'La cita '||NEW.cod_cit||' fue cancelada. Motivo: '||COALESCE(NEW.motivo_cancelacion,'No especificado'),now());
        UPDATE public.analisis SET estado='Cancelado'
        WHERE cod_cit=NEW.cod_cit AND estado='Pendiente';
        INSERT INTO public.incidencias_sanciones(cod_pac,cod_cit,registrado_por_usu,tipo_incidencia,motivo)
        VALUES (NEW.cod_pac,NEW.cod_cit,COALESCE(NEW.cancelado_por_usu,public.actor_actual()),
                'CANCELACION',COALESCE(NEW.motivo_cancelacion,'Cancelación de cita'));
    ELSIF TG_OP='UPDATE' AND NEW.estado='No Asistió' AND OLD.estado <> 'No Asistió' THEN
        INSERT INTO public.incidencias_sanciones(cod_pac,cod_cit,registrado_por_usu,tipo_incidencia,motivo)
        VALUES (NEW.cod_pac,NEW.cod_cit,public.actor_actual(),'INASISTENCIA_NO_SHOW','Inasistencia sin check-in antes del fin de la cita.');
    ELSIF TG_OP='UPDATE' AND NEW.estado='Afectada/Pendiente Reprogramación'
          AND OLD.estado IS DISTINCT FROM NEW.estado THEN
        UPDATE public.notificaciones SET estado='Cancelada'
        WHERE cod_cit=NEW.cod_cit AND tipo_alerta IN ('Confirmacion','Recordatorio_24h') AND estado='Pendiente';
        INSERT INTO public.notificaciones(cod_usu,cod_cit,canal,tipo_alerta,destinatario,mensaje,fecha_programada)
        VALUES (v_usu,NEW.cod_cit,'Web','Cita_Afectada',v_usu,
                'La cita '||NEW.cod_cit||' fue afectada por un bloqueo de agenda. Contacte a la clínica para reprogramar.',now()),
               (v_usu,NEW.cod_cit,'Email','Cita_Afectada',v_email,
                'La cita '||NEW.cod_cit||' fue afectada por un bloqueo de agenda. Contacte a la clínica para reprogramar.',now());
    ELSIF TG_OP='UPDATE' AND NEW.estado='En Espera' AND OLD.estado IS DISTINCT FROM NEW.estado THEN
        UPDATE public.citas SET hora_llegada_checkin=COALESCE(NEW.hora_llegada_checkin,now())
        WHERE cod_cit=NEW.cod_cit AND hora_llegada_checkin IS NULL;
        v_msg := 'Registramos tu llegada para la cita '||NEW.cod_cit||'.';
        INSERT INTO public.notificaciones(cod_usu,cod_cit,canal,tipo_alerta,destinatario,mensaje,fecha_programada)
        VALUES (v_usu,NEW.cod_cit,'Web','Cita_En_Espera',v_usu,v_msg,now()),
               (v_usu,NEW.cod_cit,'Email','Cita_En_Espera',v_email,v_msg,now());
    ELSIF TG_OP='UPDATE' AND NEW.estado='Atendida' AND OLD.estado IS DISTINCT FROM NEW.estado THEN
        UPDATE public.citas SET fecha_atencion=COALESCE(NEW.fecha_atencion,now())
        WHERE cod_cit=NEW.cod_cit AND fecha_atencion IS NULL;
    END IF;
    IF TG_OP='UPDATE' AND NEW.estado IS DISTINCT FROM OLD.estado THEN
        IF NEW.estado IN ('Reprogramada','En Espera','Atendida','Cancelada','No Asistió','Afectada/Pendiente Reprogramación') THEN
            UPDATE public.notificaciones SET estado='Cancelada', en_proceso_desde=NULL
            WHERE cod_cit=NEW.cod_cit AND tipo_alerta IN ('Confirmacion','Recordatorio_24h')
              AND estado IN ('Pendiente','EnProceso');
        END IF;
        IF NEW.estado IN ('Atendida','Cancelada') THEN
            UPDATE public.derivaciones
               SET estado=CASE WHEN NEW.estado='Atendida' THEN 'Completada' ELSE 'Cancelada' END
             WHERE cod_cit_hija=NEW.cod_cit AND estado='Agendada';
        END IF;
    END IF;
    RETURN NEW;
END;
$$;

-- ============================================================================
-- 5. Planificador interno de desplazamiento en cadena (compartido por
--    `simular_cita_emergencia` y `registrar_cita_emergencia`)
-- ============================================================================
CREATE OR REPLACE FUNCTION public.planificar_cita_emergencia(
    p_cod_pac text,
    p_cod_med text,
    p_cod_esp text,
    p_fecha date,
    p_hora_inicio time,
    p_cod_actor text
) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
    v_max_extensiones constant integer := 2;
    v_dur_emg integer;
    v_hor public.horarios%ROWTYPE;
    v_pac public.pacientes%ROWTYPE;
    v_inicio_emg timestamp;
    v_fin_emg timestamp;
    v_turno_fin timestamp;
    v_ext_usadas integer := 0;
    v_ext_nuevas integer := 0;
    v_cursor_inicio timestamp;
    v_cursor_fin timestamp;
    v_cita record;
    v_dur_c integer;
    v_dest_inicio timestamp;
    v_dest_fin timestamp;
    v_bloqueo record;
    v_es_ext boolean;
    v_origen_es_ext boolean;
    v_ext_intervalo jsonb := NULL;
    v_vistos text[] := ARRAY[]::text[];
    v_desplazados jsonb := '[]'::jsonb;
    v_iter integer := 0;
BEGIN
    -- 1. Solo Secretaría activa (ROL002)
    IF NOT EXISTS (
        SELECT 1
        FROM public.usuarios u
        JOIN public.roles r ON r.cod_rol = u.cod_rol
        JOIN public.secretarias s ON s.cod_usu = u.cod_usu
        WHERE u.cod_usu = p_cod_actor
          AND u.cod_rol = 'ROL002'
          AND u.estado = 'Activo'
          AND r.estado = 'Activo'
          AND s.estado = 'Activo'
    ) THEN
        RAISE EXCEPTION 'Solo una cuenta activa de Secretaría puede gestionar citas de emergencia.' USING ERRCODE = 'P4030';
    END IF;

    -- 2. Validar ventana de fecha (hoy hasta D+14)
    IF p_fecha IS NULL OR p_hora_inicio IS NULL THEN
        RAISE EXCEPTION 'Fecha y hora de inicio son obligatorias.' USING ERRCODE = 'P4000';
    END IF;
    IF p_fecha < public.fecha_clinica() OR p_fecha > public.fecha_clinica() + 14 THEN
        RAISE EXCEPTION 'Solo se admiten emergencias desde hoy hasta D+14.' USING ERRCODE = 'P4000';
    END IF;

    -- 3. Validar médico, especialidad y duración estándar
    SELECT COALESCE(me.duracion_consulta_min, m.duracion_consulta_min, e.duracion_consulta_min)
      INTO v_dur_emg
    FROM public.medico_especialidades me
    JOIN public.medicos m ON m.cod_med = me.cod_med
    JOIN public.usuarios u ON u.cod_usu = m.cod_usu
    JOIN public.roles r ON r.cod_rol = u.cod_rol
    JOIN public.especialidades e ON e.cod_esp = me.cod_esp
    WHERE me.cod_med = p_cod_med
      AND me.cod_esp = p_cod_esp
      AND me.estado = 'Activo'
      AND m.estado = 'Activo'
      AND u.estado = 'Activo'
      AND u.cod_rol = 'ROL003'
      AND r.estado = 'Activo'
      AND e.estado = 'Activo';
    IF NOT FOUND THEN
        RAISE EXCEPTION 'El médico o la especialidad no están activos para atención.' USING ERRCODE = 'P4040';
    END IF;

    -- 4. Validar paciente habilitado
    SELECT * INTO v_pac FROM public.pacientes WHERE cod_pac = p_cod_pac;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Paciente inexistente.' USING ERRCODE = 'P4040';
    END IF;
    IF public.estado_reserva_paciente(p_cod_pac) <> 'Activo'
       OR (v_pac.bloqueado_hasta IS NOT NULL AND v_pac.bloqueado_hasta > clock_timestamp())
       OR NOT EXISTS (
           SELECT 1 FROM public.usuarios u JOIN public.roles r ON r.cod_rol = u.cod_rol
           WHERE u.cod_usu = v_pac.cod_usu AND u.cod_rol = 'ROL001' AND u.estado = 'Activo' AND r.estado = 'Activo'
       ) THEN
        RAISE EXCEPTION 'El paciente no está habilitado para recibir una cita.' USING ERRCODE = 'P4030';
    END IF;

    -- 5. Calcular franja de emergencia y verificar que no haya finalizado
    v_inicio_emg := p_fecha + p_hora_inicio;
    v_fin_emg := v_inicio_emg + make_interval(mins => v_dur_emg);
    IF v_fin_emg::date <> p_fecha THEN
        RAISE EXCEPTION 'El horario de emergencia cruza la medianoche.' USING ERRCODE = 'P4000';
    END IF;
    IF v_fin_emg <= public.ahora_clinica() THEN
        RAISE EXCEPTION 'El horario seleccionado ya finalizó.' USING ERRCODE = 'P4000';
    END IF;

    -- 6. Localizar el horario semanal ancla del médico para esa fecha y franja
    SELECT h.* INTO v_hor
    FROM public.horarios h
    WHERE h.cod_med = p_cod_med
      AND h.estado = 'Activo'
      AND h.dia_semana = extract(isodow FROM p_fecha)::integer
      AND v_inicio_emg >= (p_fecha + h.hora_inicio)
      AND v_fin_emg <= (p_fecha + h.hora_fin)
      AND mod(extract(epoch FROM (v_inicio_emg - (p_fecha + h.hora_inicio))), v_dur_emg * 60) = 0
      AND (h.pausa_inicio IS NULL OR NOT (
           tsrange(v_inicio_emg, v_fin_emg, '[)') &&
           tsrange(p_fecha + h.pausa_inicio, p_fecha + h.pausa_fin, '[)')))
    ORDER BY h.hora_inicio
    LIMIT 1;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'La hora elegida no corresponde a un turno activo del médico en esa fecha.' USING ERRCODE = 'P4090';
    END IF;

    -- 7. Verificar bloqueos administrativos sobre la franja objetivo
    IF EXISTS (
        SELECT 1 FROM public.bloqueos_agenda b
        WHERE b.cod_med = p_cod_med
          AND b.fecha_bloqueo = p_fecha
          AND (b.hora_inicio IS NULL OR
               tsrange(v_inicio_emg, v_fin_emg, '[)') &&
               tsrange(p_fecha + b.hora_inicio, p_fecha + b.hora_fin, '[)'))
    ) THEN
        RAISE EXCEPTION 'La franja elegida está bloqueada por una excepción de agenda.' USING ERRCODE = 'P4090';
    END IF;

    -- 8. Verificar que el paciente de emergencia no tenga otra cita solapada
    IF EXISTS (
        SELECT 1 FROM public.citas c
        WHERE c.cod_pac = p_cod_pac
          AND c.estado NOT IN ('Cancelada', 'Reprogramada')
          AND tsrange(v_inicio_emg, v_fin_emg, '[)') &&
              tsrange(c.fecha + c.hora_inicio, c.fecha + c.hora_fin, '[)')
    ) THEN
        RAISE EXCEPTION 'El paciente ya tiene otra cita activa en ese horario.' USING ERRCODE = 'P4090';
    END IF;

    -- 9. Contar extensiones de emergencia ya ocupadas en este turno y fecha (tope: 2)
    v_turno_fin := p_fecha + v_hor.hora_fin;
    SELECT count(*) INTO v_ext_usadas
    FROM public.citas c
    JOIN public.slots_agenda s ON s.cod_slot = c.cod_slot
    WHERE c.cod_med = p_cod_med
      AND c.fecha = p_fecha
      AND s.cod_hor = v_hor.cod_hor
      AND s.es_extension_emergencia = true
      AND c.estado NOT IN ('Cancelada', 'Reprogramada');

    -- 10. Propagar desplazamiento en cadena hasta el primer hueco libre (o extensión al final)
    v_cursor_inicio := v_inicio_emg;
    v_cursor_fin := v_fin_emg;

    LOOP
        v_iter := v_iter + 1;
        IF v_iter > 64 THEN
            RAISE EXCEPTION 'Cadena de desplazamiento demasiado larga para el turno.' USING ERRCODE = 'P4090';
        END IF;

        SELECT c.cod_cit, c.cod_pac, c.cod_esp, c.estado, c.fecha,
               c.hora_inicio, c.hora_fin, c.hora_inicio_atencion,
               s.es_extension_emergencia, u.nombre_completo AS nombre_paciente
          INTO v_cita
        FROM public.citas c
        JOIN public.slots_agenda s ON s.cod_slot = c.cod_slot
        JOIN public.pacientes p ON p.cod_pac = c.cod_pac
        JOIN public.usuarios u ON u.cod_usu = p.cod_usu
        WHERE c.cod_med = p_cod_med
          AND c.fecha = p_fecha
          AND c.estado NOT IN ('Cancelada', 'Reprogramada')
          AND NOT (c.cod_cit = ANY(v_vistos))
          AND tsrange(v_cursor_inicio, v_cursor_fin, '[)') &&
              tsrange(c.fecha + c.hora_inicio, c.fecha + c.hora_fin, '[)')
        ORDER BY c.hora_inicio, c.cod_cit
        LIMIT 1;

        -- Si el hueco está libre, la cadena se detiene aquí (no toca citas posteriores).
        EXIT WHEN NOT FOUND;

        -- Nunca desplazar citas atendidas, ausentes o con consulta ya iniciada.
        IF v_cita.estado IN ('Atendida', 'No Asistió')
           OR (v_cita.estado = 'En Espera' AND v_cita.hora_inicio_atencion IS NOT NULL) THEN
            RAISE EXCEPTION 'No se puede desplazar la cita % porque ya está en atención o finalizada.', v_cita.cod_cit
                USING ERRCODE = 'P4090';
        END IF;

        IF v_cita.cod_pac = p_cod_pac THEN
            RAISE EXCEPTION 'El paciente de emergencia ya ocupa la cita % dentro de la cadena.', v_cita.cod_cit
                USING ERRCODE = 'P4090';
        END IF;

        -- Duración exacta de la cita desplazada (conserva su duración original)
        v_dur_c := GREATEST(1, (extract(epoch FROM (v_cita.hora_fin - v_cita.hora_inicio)) / 60)::integer);
        v_dest_inicio := v_cursor_fin;

        -- Saltar pausas del horario y bloqueos parciales si el siguiente cupo cae encima
        LOOP
            v_dest_fin := v_dest_inicio + make_interval(mins => v_dur_c);
            IF v_dest_fin::date <> p_fecha THEN
                RAISE EXCEPTION 'El desplazamiento excede el final del día.' USING ERRCODE = 'P4090';
            END IF;

            IF v_hor.pausa_inicio IS NOT NULL
               AND tsrange(v_dest_inicio, v_dest_fin, '[)') &&
                   tsrange(p_fecha + v_hor.pausa_inicio, p_fecha + v_hor.pausa_fin, '[)') THEN
                v_dest_inicio := p_fecha + v_hor.pausa_fin;
                CONTINUE;
            END IF;

            SELECT b.hora_inicio, b.hora_fin INTO v_bloqueo
            FROM public.bloqueos_agenda b
            WHERE b.cod_med = p_cod_med
              AND b.fecha_bloqueo = p_fecha
              AND (b.hora_inicio IS NULL OR
                   tsrange(v_dest_inicio, v_dest_fin, '[)') &&
                   tsrange(p_fecha + b.hora_inicio, p_fecha + b.hora_fin, '[)'))
            ORDER BY b.hora_inicio NULLS FIRST
            LIMIT 1;
            IF FOUND THEN
                IF v_bloqueo.hora_inicio IS NULL THEN
                    RAISE EXCEPTION 'La agenda del médico tiene un bloqueo de día completo.' USING ERRCODE = 'P4090';
                END IF;
                v_dest_inicio := p_fecha + v_bloqueo.hora_fin;
                CONTINUE;
            END IF;

            EXIT;
        END LOOP;

        v_es_ext := (v_dest_fin > v_turno_fin);
        v_origen_es_ext := COALESCE(v_cita.es_extension_emergencia, false) OR ((p_fecha + v_cita.hora_fin) > v_turno_fin);

        IF v_es_ext THEN
            IF NOT v_origen_es_ext THEN
                v_ext_nuevas := v_ext_nuevas + 1;
            END IF;
            IF (v_ext_usadas + v_ext_nuevas) > v_max_extensiones THEN
                RAISE EXCEPTION 'El turno ya alcanzó el máximo permitido de % extensiones de emergencia para esta fecha.', v_max_extensiones
                    USING ERRCODE = 'P4090';
            END IF;
            IF v_dest_fin > v_turno_fin + make_interval(mins => v_max_extensiones * v_dur_c) THEN
                RAISE EXCEPTION 'El desplazamiento supera la ventana máxima de % extensiones al final del turno.', v_max_extensiones
                    USING ERRCODE = 'P4090';
            END IF;
            IF EXISTS (
                SELECT 1 FROM public.horarios otro
                WHERE otro.cod_med = p_cod_med
                  AND otro.cod_hor <> v_hor.cod_hor
                  AND otro.estado = 'Activo'
                  AND otro.dia_semana = v_hor.dia_semana
                  AND tsrange(v_dest_inicio, v_dest_fin, '[)') &&
                      tsrange(p_fecha + otro.hora_inicio, p_fecha + otro.hora_fin, '[)')
            ) THEN
                RAISE EXCEPTION 'La extensión al final del turno se solapa con otro horario activo del médico.'
                    USING ERRCODE = 'P4090';
            END IF;
            v_ext_intervalo := jsonb_build_object(
                'hora_inicio', to_char(v_dest_inicio::time, 'HH24:MI'),
                'hora_fin', to_char(v_dest_fin::time, 'HH24:MI')
            );
        END IF;

        -- Verificar que el paciente desplazado no choque con otra cita propia (ej. con otro médico)
        IF EXISTS (
            SELECT 1 FROM public.citas otra
            WHERE otra.cod_pac = v_cita.cod_pac
              AND otra.cod_cit <> v_cita.cod_cit
              AND otra.estado NOT IN ('Cancelada', 'Reprogramada')
              AND tsrange(v_dest_inicio, v_dest_fin, '[)') &&
                  tsrange(otra.fecha + otra.hora_inicio, otra.fecha + otra.hora_fin, '[)')
        ) THEN
            RAISE EXCEPTION 'No se puede desplazar la cita % (%): el paciente ya tiene otra cita entre % y %.',
                v_cita.cod_cit, v_cita.nombre_paciente,
                to_char(v_dest_inicio::time, 'HH24:MI'), to_char(v_dest_fin::time, 'HH24:MI')
                USING ERRCODE = 'P4090';
        END IF;

        v_vistos := array_append(v_vistos, v_cita.cod_cit);
        v_desplazados := v_desplazados || jsonb_build_array(jsonb_build_object(
            'cod_cit', v_cita.cod_cit,
            'cod_pac', v_cita.cod_pac,
            'cod_esp', v_cita.cod_esp,
            'estado', v_cita.estado,
            'nombre_paciente', v_cita.nombre_paciente,
            'hora_inicio_actual', to_char(v_cita.hora_inicio, 'HH24:MI'),
            'hora_fin_actual', to_char(v_cita.hora_fin, 'HH24:MI'),
            'hora_inicio_nueva', to_char(v_dest_inicio::time, 'HH24:MI'),
            'hora_fin_nueva', to_char(v_dest_fin::time, 'HH24:MI'),
            'inicio_nuevo_at', to_char(v_dest_inicio, 'YYYY-MM-DD"T"HH24:MI:SS'),
            'fin_nuevo_at', to_char(v_dest_fin, 'YYYY-MM-DD"T"HH24:MI:SS'),
            'es_extension', v_es_ext
        ));

        v_cursor_inicio := v_dest_inicio;
        v_cursor_fin := v_dest_fin;
    END LOOP;

    RETURN jsonb_build_object(
        'cod_hor', v_hor.cod_hor,
        'cod_med', p_cod_med,
        'cod_esp', p_cod_esp,
        'cod_pac', p_cod_pac,
        'fecha', to_char(p_fecha, 'YYYY-MM-DD'),
        'duracion_min', v_dur_emg,
        'hora_inicio', to_char(p_hora_inicio, 'HH24:MI'),
        'hora_fin', to_char(v_fin_emg::time, 'HH24:MI'),
        'inicio_at', to_char(v_inicio_emg, 'YYYY-MM-DD"T"HH24:MI:SS'),
        'fin_at', to_char(v_fin_emg, 'YYYY-MM-DD"T"HH24:MI:SS'),
        'cantidad_desplazados', jsonb_array_length(v_desplazados),
        'requiere_extension', (v_ext_nuevas > 0),
        'extensiones_usadas_antes', v_ext_usadas,
        'extensiones_usadas_despues', v_ext_usadas + v_ext_nuevas,
        'extensiones_maximo', v_max_extensiones,
        'extension_intervalo', v_ext_intervalo,
        'desplazados', v_desplazados
    );
END;
$$;

-- ============================================================================
-- 6. Vista previa de emergencia (sin escribir cambios en BD)
-- ============================================================================
CREATE OR REPLACE FUNCTION public.simular_cita_emergencia(
    p_cod_pac text,
    p_cod_med text,
    p_cod_esp text,
    p_fecha date,
    p_hora_inicio time,
    p_cod_actor text
) RETURNS jsonb
LANGUAGE sql SECURITY DEFINER SET search_path = public, pg_temp AS $$
    SELECT public.planificar_cita_emergencia(
        p_cod_pac, p_cod_med, p_cod_esp, p_fecha, p_hora_inicio, p_cod_actor
    );
$$;

-- ============================================================================
-- 7. Registro atómico de cita de emergencia con desplazamiento en orden inverso
-- ============================================================================
CREATE OR REPLACE FUNCTION public.registrar_cita_emergencia(
    p_cod_pac text,
    p_cod_med text,
    p_cod_esp text,
    p_fecha date,
    p_hora_inicio time,
    p_cod_actor text,
    p_motivo text
) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
    v_motivo text := btrim(COALESCE(p_motivo, ''));
    v_plan jsonb;
    v_cod_hor text;
    v_desplazados jsonb;
    v_total integer;
    v_idx integer;
    v_item jsonb;
    v_dest_inicio timestamp;
    v_dest_fin timestamp;
    v_es_ext boolean;
    v_slot_dest text;
    v_slot_emg text;
    v_cod_cit_emg text;
    v_cod_sec text;
    v_usu_pac text;
    v_email_pac text;
    v_msg text;
    v_recordatorio timestamptz;
BEGIN
    IF length(v_motivo) < 3 OR length(v_motivo) > 500 THEN
        RAISE EXCEPTION 'El motivo de emergencia debe tener entre 3 y 500 caracteres.' USING ERRCODE = 'P4000';
    END IF;

    PERFORM set_config('app.cod_usu', p_cod_actor, true);
    PERFORM public.bloquear_agenda_medico(p_cod_med);

    -- Calcular el plan exacto bajo bloqueo exclusivo de la agenda del médico
    v_plan := public.planificar_cita_emergencia(
        p_cod_pac, p_cod_med, p_cod_esp, p_fecha, p_hora_inicio, p_cod_actor
    );
    v_cod_hor := v_plan->>'cod_hor';
    v_desplazados := v_plan->'desplazados';
    v_total := jsonb_array_length(v_desplazados);

    -- 1. Desplazar la cadena en ORDEN INVERSO (del último al primero) para evitar solapes
    IF v_total > 0 THEN
        PERFORM set_config('app.emergencia_desplazamiento', '1', true);

        FOR v_idx IN REVERSE (v_total - 1)..0 LOOP
            v_item := v_desplazados->v_idx;
            v_dest_inicio := (v_item->>'inicio_nuevo_at')::timestamp;
            v_dest_fin := (v_item->>'fin_nuevo_at')::timestamp;
            v_es_ext := (v_item->>'es_extension')::boolean;

            -- Buscar o crear el slot destino para la especialidad propia de la cita desplazada
            SELECT s.cod_slot INTO v_slot_dest
            FROM public.slots_agenda s
            WHERE s.cod_med = p_cod_med
              AND s.cod_esp = (v_item->>'cod_esp')
              AND s.inicio_at = v_dest_inicio
            FOR UPDATE;

            IF NOT FOUND THEN
                INSERT INTO public.slots_agenda(cod_hor, cod_med, cod_esp, inicio_at, fin_at, es_extension_emergencia)
                VALUES (v_cod_hor, p_cod_med, v_item->>'cod_esp', v_dest_inicio, v_dest_fin, v_es_ext)
                RETURNING cod_slot INTO v_slot_dest;
            ELSE
                UPDATE public.slots_agenda
                   SET cod_hor = v_cod_hor,
                       fin_at = v_dest_fin,
                       es_extension_emergencia = v_es_ext
                 WHERE cod_slot = v_slot_dest
                   AND (cod_hor IS DISTINCT FROM v_cod_hor
                        OR fin_at IS DISTINCT FROM v_dest_fin
                        OR es_extension_emergencia IS DISTINCT FROM v_es_ext);
            END IF;

            UPDATE public.citas
               SET cod_slot = v_slot_dest,
                   motivo_reprogramacion = 'Recorrida por atención de emergencia ('
                       || (v_item->>'hora_inicio_actual') || ' → ' || (v_item->>'hora_inicio_nueva') || ')'
             WHERE cod_cit = (v_item->>'cod_cit');

            -- Notificar al paciente desplazado manteniendo vigente su pase QR actual
            SELECT p.cod_usu, u.email INTO v_usu_pac, v_email_pac
            FROM public.pacientes p
            JOIN public.usuarios u ON u.cod_usu = p.cod_usu
            WHERE p.cod_pac = (v_item->>'cod_pac');

            v_msg := 'Tu cita ' || (v_item->>'cod_cit') || ' del ' || (v_plan->>'fecha')
                     || ' se recorrió de ' || (v_item->>'hora_inicio_actual')
                     || ' a ' || (v_item->>'hora_inicio_nueva')
                     || ' por una atención de emergencia. Tu pase QR sigue vigente.';

            INSERT INTO public.notificaciones(cod_usu, cod_cit, canal, tipo_alerta, destinatario, mensaje, fecha_programada)
            VALUES (v_usu_pac, v_item->>'cod_cit', 'Web', 'Cita_Desplazada', v_usu_pac, v_msg, now()),
                   (v_usu_pac, v_item->>'cod_cit', 'Email', 'Cita_Desplazada', v_email_pac, v_msg, now());

            -- Reajustar recordatorio 24h si la cita sigue Confirmada
            IF (v_item->>'estado') = 'Confirmada' THEN
                UPDATE public.notificaciones
                   SET estado = 'Cancelada', en_proceso_desde = NULL
                 WHERE cod_cit = (v_item->>'cod_cit')
                   AND tipo_alerta = 'Recordatorio_24h'
                   AND (estado IN ('Pendiente', 'EnProceso') OR (canal = 'Web' AND estado = 'Enviada'));

                v_recordatorio := v_dest_inicio AT TIME ZONE 'America/La_Paz' - interval '24 hours';
                v_msg := 'Recordatorio: tiene la cita ' || (v_item->>'cod_cit') || ' el ' || (v_plan->>'fecha')
                         || ' de ' || (v_item->>'hora_inicio_nueva') || ' a ' || (v_item->>'hora_fin_nueva') || '.';
                INSERT INTO public.notificaciones(cod_usu, cod_cit, canal, tipo_alerta, destinatario, mensaje, fecha_programada)
                VALUES (v_usu_pac, v_item->>'cod_cit', 'Web', 'Recordatorio_24h', v_usu_pac, v_msg, GREATEST(v_recordatorio, now()));
                IF v_recordatorio >= now() THEN
                    INSERT INTO public.notificaciones(cod_usu, cod_cit, canal, tipo_alerta, destinatario, mensaje, fecha_programada)
                    VALUES (v_usu_pac, v_item->>'cod_cit', 'Email', 'Recordatorio_24h', v_email_pac, v_msg, v_recordatorio);
                END IF;
            END IF;
        END LOOP;

        PERFORM set_config('app.emergencia_desplazamiento', '0', true);
    END IF;

    -- 2. Obtener o crear el slot objetivo (ahora libre) para la cita de emergencia
    SELECT s.cod_slot INTO v_slot_emg
    FROM public.slots_agenda s
    WHERE s.cod_med = p_cod_med
      AND s.cod_esp = p_cod_esp
      AND s.inicio_at = (v_plan->>'inicio_at')::timestamp
    FOR UPDATE;

    IF NOT FOUND THEN
        INSERT INTO public.slots_agenda(cod_hor, cod_med, cod_esp, inicio_at, fin_at, es_extension_emergencia)
        VALUES (v_cod_hor, p_cod_med, p_cod_esp, (v_plan->>'inicio_at')::timestamp, (v_plan->>'fin_at')::timestamp, false)
        RETURNING cod_slot INTO v_slot_emg;
    ELSE
        UPDATE public.slots_agenda
           SET cod_hor = v_cod_hor,
               fin_at = (v_plan->>'fin_at')::timestamp,
               es_extension_emergencia = false
         WHERE cod_slot = v_slot_emg
           AND (cod_hor IS DISTINCT FROM v_cod_hor
                OR fin_at IS DISTINCT FROM (v_plan->>'fin_at')::timestamp
                OR es_extension_emergencia IS DISTINCT FROM false);
    END IF;

    SELECT s.cod_sec INTO v_cod_sec
    FROM public.secretarias s
    WHERE s.cod_usu = p_cod_actor AND s.estado = 'Activo';

    -- 3. Insertar la cita de emergencia (dispara validar_cita, procesar_evento_cita y bitácora)
    BEGIN
        INSERT INTO public.citas(
            cod_pac, cod_slot, estado, canal_reserva, cod_sec,
            creado_por_usu, es_emergencia, motivo_emergencia
        )
        VALUES (
            p_cod_pac, v_slot_emg, 'Confirmada', 'Ventanilla', v_cod_sec,
            p_cod_actor, true, v_motivo
        )
        RETURNING cod_cit INTO v_cod_cit_emg;
    EXCEPTION WHEN exclusion_violation OR unique_violation THEN
        RAISE EXCEPTION 'No se pudo registrar la emergencia por un cambio simultáneo en la agenda. Actualice e intente nuevamente.'
            USING ERRCODE = 'P4090';
    END;

    RETURN v_plan || jsonb_build_object(
        'cod_cit', v_cod_cit_emg,
        'cod_slot', v_slot_emg,
        'motivo_emergencia', v_motivo
    );
END;
$$;

-- ============================================================================
-- 8. Privilegios mínimos para `clinica_app`
-- ============================================================================
REVOKE ALL ON FUNCTION
    public.planificar_cita_emergencia(text, text, text, date, time, text),
    public.simular_cita_emergencia(text, text, text, date, time, text),
    public.registrar_cita_emergencia(text, text, text, date, time, text, text)
    FROM PUBLIC, clinica_app;

GRANT SELECT ON public.v_agenda_disponibilidad TO clinica_app;
GRANT EXECUTE ON FUNCTION
    public.simular_cita_emergencia(text, text, text, date, time, text),
    public.registrar_cita_emergencia(text, text, text, date, time, text, text)
    TO clinica_app;

COMMIT;
