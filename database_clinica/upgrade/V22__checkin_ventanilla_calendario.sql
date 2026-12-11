-- V22: Confirmación presencial de turno (check-in de ventanilla desde calendario)
-- para Secretaría activa (ROL002), reutilizando bloqueos transaccionales de V5/V7
-- y trazabilidad completa en bitácora sin modificar migraciones previas.
--
-- Reglas de negocio:
--   1. Solo Secretaría activa (ROL002, usuario activo, rol activo) puede ejecutarla.
--   2. Toma bloqueo de agenda por médico (bloquear_agenda_medico) antes de bloquear la cita FOR UPDATE.
--   3. Valida las mismas condiciones de public.cita_admite_checkin(p_cod_cit):
--      estado 'Confirmada', fecha = public.fecha_clinica(), sin llegada previa ni bloqueo de agenda.
--   4. Pasa la cita a 'En Espera', registra hora_llegada_checkin = clock_timestamp() y checkin_por_usu.
--   5. Dispara trg_auditar_citas con app.cod_usu = usuario secretario.
--   6. Conserva intacto public.registrar_checkin(p_token_qr, p_cod_sec) para Check-in QR.

BEGIN;
SET LOCAL ROLE clinica_owner;

CREATE OR REPLACE FUNCTION public.registrar_checkin_ventanilla(
    p_cod_cit text,
    p_cod_sec text
) RETURNS text
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = public, pg_temp
AS $$
DECLARE
    v_usuario text;
    v_med text;
    v_cita public.citas%ROWTYPE;
    v_llegada timestamptz;
BEGIN
    SELECT s.cod_usu INTO v_usuario
    FROM public.secretarias s
    JOIN public.usuarios u ON u.cod_usu = s.cod_usu
    JOIN public.roles r ON r.cod_rol = u.cod_rol
    WHERE s.cod_sec = p_cod_sec
      AND s.estado = 'Activo'
      AND u.estado = 'Activo'
      AND u.cod_rol = 'ROL002'
      AND r.estado = 'Activo';

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Secretaría no habilitada.' USING ERRCODE = 'P4031';
    END IF;

    PERFORM set_config('app.cod_usu', v_usuario, true);

    IF p_cod_cit IS NULL OR btrim(p_cod_cit) = '' OR p_cod_cit !~ '^[A-Za-z0-9]{1,64}$' THEN
        RAISE EXCEPTION 'El código de cita no es válido.' USING ERRCODE = 'P4001';
    END IF;

    SELECT c.cod_med INTO v_med
    FROM public.citas c
    WHERE c.cod_cit = p_cod_cit;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'La cita solicitada no existe.' USING ERRCODE = 'P4041';
    END IF;

    -- Mismo orden de bloqueo que V5 y V7 para prevenir deadlocks ante operaciones concurrentes.
    PERFORM public.bloquear_agenda_medico(v_med);

    SELECT * INTO v_cita
    FROM public.citas c
    WHERE c.cod_cit = p_cod_cit
    FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'La cita solicitada no existe.' USING ERRCODE = 'P4041';
    END IF;

    IF v_cita.estado = 'En Espera' OR v_cita.hora_llegada_checkin IS NOT NULL THEN
        RAISE EXCEPTION 'La llegada de este paciente ya está registrada.' USING ERRCODE = 'P4091';
    END IF;

    IF v_cita.estado <> 'Confirmada' THEN
        RAISE EXCEPTION 'Esta cita está % y no admite confirmación de turno.', v_cita.estado USING ERRCODE = 'P4091';
    END IF;

    IF v_cita.fecha <> public.fecha_clinica() THEN
        RAISE EXCEPTION 'Esta cita corresponde al %. Solo se puede confirmar el turno el día de la cita.', v_cita.fecha USING ERRCODE = 'P4091';
    END IF;

    IF NOT public.cita_admite_checkin(v_cita.cod_cit) THEN
        RAISE EXCEPTION 'La cita no admite confirmación de turno: revisa los bloqueos de agenda.' USING ERRCODE = 'P4091';
    END IF;

    v_llegada := clock_timestamp();

    UPDATE public.citas
    SET estado = 'En Espera',
        hora_llegada_checkin = v_llegada,
        checkin_por_usu = v_usuario
    WHERE cod_cit = v_cita.cod_cit;

    RETURN v_cita.cod_cit;
END;
$$;

REVOKE ALL ON FUNCTION public.registrar_checkin_ventanilla(text, text) FROM PUBLIC, clinica_app;
GRANT EXECUTE ON FUNCTION public.registrar_checkin_ventanilla(text, text) TO clinica_app;

COMMIT;
