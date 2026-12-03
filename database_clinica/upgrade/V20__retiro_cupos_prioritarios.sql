-- V20: Retiro del esquema legacy `cupos` (V16, V17 y V18) y restauración limpia
-- de los objetos en `public` como Fase 1 previa a la lógica directa de emergencias
-- con desplazamiento en cadena (Fase 2).
--
-- Historial conservado (Opción B): V16, V17 y V18 permanecen en `upgrade/` como
-- trazabilidad histórica; V20 desvincula `public` primero y elimina `cupos` sin
-- afectar tablas, citas históricas, permisos de `clinica_app` ni V19.

BEGIN;
SET LOCAL ROLE clinica_owner;

-- 1. Restaurar la vista `public.v_agenda_disponibilidad` (definición limpia pre-V16)
--    ANTES de eliminar `cupos`, para evitar que `DROP SCHEMA cupos CASCADE` arrastre
--    la vista o sus privilegios existentes.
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
         WHEN EXISTS (
             SELECT 1 FROM public.citas c
             WHERE c.cod_med=s.cod_med
               AND c.estado NOT IN ('Cancelada','Reprogramada')
               AND tsrange(s.fecha+s.hora_inicio,s.fecha+s.hora_fin,'[)') &&
                   tsrange(c.fecha+c.hora_inicio,c.fecha+c.hora_fin,'[)')
         ) THEN 'Ocupado'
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

-- 2. Restaurar `public.validar_cita()` sin dependencia de `cupos.horario_compatible`.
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
        IF NOT EXISTS (
            SELECT 1 FROM public.medico_especialidades me
            JOIN public.especialidades e ON e.cod_esp=me.cod_esp
            JOIN public.medicos m ON m.cod_med=me.cod_med
            JOIN public.horarios h ON h.cod_med=m.cod_med
            WHERE me.cod_med=v_slot.cod_med AND me.cod_esp=v_slot.cod_esp
              AND me.estado='Activo' AND e.estado='Activo' AND m.estado='Activo'
              AND h.cod_hor=v_slot.cod_hor AND h.estado='Activo'
              AND h.dia_semana=extract(isodow FROM v_slot.fecha)::integer
              AND v_slot.inicio_at >= v_slot.fecha+h.hora_inicio
              AND v_slot.fin_at <= v_slot.fecha+h.hora_fin
              AND (h.pausa_inicio IS NULL OR NOT (
                   tsrange(v_slot.inicio_at,v_slot.fin_at,'[)') &&
                   tsrange(v_slot.fecha+h.pausa_inicio,v_slot.fecha+h.pausa_fin,'[)')))
              AND (v_slot.fin_at-v_slot.inicio_at) = make_interval(mins => COALESCE(me.duracion_consulta_min,m.duracion_consulta_min,e.duracion_consulta_min))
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

-- 3. Restaurar `public.serializar_reserva_agenda()` sin dependencia de `cupos.intervalos_cupo`.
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
    IF EXISTS (SELECT 1 FROM public.horarios h WHERE h.cod_hor=v_slot.cod_hor
        AND mod(extract(epoch FROM (v_slot.inicio_at-(v_slot.fecha+h.hora_inicio))),
            extract(epoch FROM (v_slot.fin_at-v_slot.inicio_at))) <> 0) THEN
        RAISE EXCEPTION 'El slot ya no coincide con el inicio de la agenda vigente.';
    END IF;
    RETURN NEW;
END;
$$;

-- 4. Restaurar `public.reservar_cita(...)` (definición V10) sin delegar en `cupos.reservar_cita_nucleo`.
CREATE OR REPLACE FUNCTION public.reservar_cita(
    p_cod_pac text,
    p_cod_slot text,
    p_cod_actor text,
    p_canal text DEFAULT 'Web',
    p_cod_der text DEFAULT NULL
) RETURNS text
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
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
    IF public.estado_reserva_paciente(p_cod_pac) <> 'Activo' OR v_pac.bloqueado_hasta > clock_timestamp()
       OR NOT v_pac.email_verificado OR NOT EXISTS (
           SELECT 1 FROM public.usuarios u JOIN public.roles r ON r.cod_rol=u.cod_rol
           WHERE u.cod_usu=v_pac.cod_usu AND u.cod_rol='ROL001' AND u.estado='Activo' AND r.estado='Activo'
       ) THEN
        RAISE EXCEPTION 'El paciente no está habilitado para nuevas reservas.' USING ERRCODE = 'P4030';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM public.v_agenda_disponibilidad
                   WHERE cod_slot=p_cod_slot AND estado_disponibilidad='Disponible') THEN
        RAISE EXCEPTION 'El slot ya no está disponible. Actualice la agenda y seleccione otro horario.' USING ERRCODE = 'P4090';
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

-- 5. Restaurar `public.reprogramar_cita(...)` (definición V11) sin delegar en `cupos.reprogramar_cita_nucleo`.
CREATE OR REPLACE FUNCTION public.reprogramar_cita(
    p_cod_cit text, p_cod_slot_nuevo text, p_cod_actor text, p_motivo text
) RETURNS text
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
    v_cita public.citas%ROWTYPE; v_rol text; v_pac_usu text;
    v_canal text; v_nueva_cita text; v_der public.derivaciones%ROWTYPE;
BEGIN
    PERFORM set_config('app.cod_usu',p_cod_actor,true);
    SELECT * INTO v_cita FROM public.citas WHERE cod_cit=p_cod_cit FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'Cita de origen inexistente.'; END IF;
    IF v_cita.estado NOT IN ('Confirmada','Afectada/Pendiente Reprogramación') THEN
        RAISE EXCEPTION 'Solo se puede reprogramar una cita confirmada o afectada.' USING ERRCODE='P4090';
    END IF;
    SELECT u.cod_rol INTO v_rol FROM public.usuarios u
    WHERE u.cod_usu=p_cod_actor AND u.estado='Activo';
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
    v_nueva_cita := public.reservar_cita(v_cita.cod_pac,p_cod_slot_nuevo,p_cod_actor,v_canal,NULL);
    UPDATE public.citas SET cod_cit_padre=p_cod_cit,
        canal_reserva=CASE WHEN v_der.cod_der IS NULL THEN v_canal ELSE 'Derivacion' END
    WHERE cod_cit=v_nueva_cita;
    IF v_der.cod_der IS NOT NULL THEN
        UPDATE public.derivaciones SET cod_cit_hija=v_nueva_cita WHERE cod_der=v_der.cod_der;
    END IF;
    RETURN v_nueva_cita;
END;
$$;

-- 6. Eliminar completamente el esquema `cupos` (tablas politicas_cupo, intervalos_cupo,
--    solicitudes_cupo, triggers, vistas internas y funciones de V16, V17 y V18).
--    Al haber desvinculado `public` en los pasos 1-5, CASCADE no toca ningún objeto de `public`.
DROP SCHEMA IF EXISTS cupos CASCADE;

-- 7. Reafirmar privilegios mínimos para `clinica_app` sobre los objetos restaurados.
REVOKE ALL ON FUNCTION public.reservar_cita(text,text,text,text,text),
    public.reprogramar_cita(text,text,text,text) FROM PUBLIC;
GRANT SELECT ON public.v_agenda_disponibilidad TO clinica_app;
GRANT EXECUTE ON FUNCTION public.reservar_cita(text,text,text,text,text),
    public.reprogramar_cita(text,text,text,text) TO clinica_app;

-- 8. Verificación transaccional de limpieza completa.
DO $$
BEGIN
    IF to_regnamespace('cupos') IS NOT NULL THEN
        RAISE EXCEPTION 'El esquema cupos todavía existe después de V20.';
    END IF;
    IF pg_get_viewdef('public.v_agenda_disponibilidad'::regclass) ILIKE '%cupos.%' THEN
        RAISE EXCEPTION 'public.v_agenda_disponibilidad conserva referencias al esquema cupos.';
    END IF;
    IF EXISTS (
        SELECT 1 FROM pg_proc p
        JOIN pg_namespace n ON n.oid = p.pronamespace
        WHERE n.nspname = 'public'
          AND p.proname IN ('validar_cita', 'serializar_reserva_agenda', 'reservar_cita', 'reprogramar_cita')
          AND p.prosrc ILIKE '%cupos.%'
    ) THEN
        RAISE EXCEPTION 'Una función restaurada en public todavía referencia el esquema cupos.';
    END IF;
END;
$$;

COMMIT;
