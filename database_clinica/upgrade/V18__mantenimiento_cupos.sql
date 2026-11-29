BEGIN;
SET LOCAL ROLE clinica_owner;

CREATE FUNCTION cupos.expirar_vencidas() RETURNS integer
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp AS $$
DECLARE medico text; procesadas integer; total integer := 0; corte timestamptz := clock_timestamp();
BEGIN
    IF public.actor_actual() IS NOT NULL THEN
        RAISE EXCEPTION 'El mantenimiento de cupos requiere una sesión de servicio.' USING ERRCODE='P4030';
    END IF;

    FOR medico IN SELECT DISTINCT cod_med FROM cupos.solicitudes_cupo
        WHERE estado='Autorizada' AND vence_en<=corte ORDER BY cod_med
    LOOP
        PERFORM public.bloquear_agenda_medico(medico);
        UPDATE cupos.solicitudes_cupo SET estado='Expirada'
        WHERE cod_med=medico AND estado='Autorizada' AND vence_en<=corte;
        GET DIAGNOSTICS procesadas = ROW_COUNT;
        total := total + procesadas;
    END LOOP;
    RETURN total;
END;
$$;

REVOKE ALL ON FUNCTION cupos.expirar_vencidas() FROM PUBLIC;
GRANT EXECUTE ON FUNCTION cupos.expirar_vencidas() TO clinica_app;

-- Los nombres de tablas y funciones clínicas están calificados. Fija también
-- pg_temp al final para las resoluciones implícitas de relaciones y tipos.
DO $$
DECLARE funcion record;
BEGIN
    FOR funcion IN SELECT p.oid::regprocedure AS firma FROM pg_proc p
        WHERE p.pronamespace='cupos'::regnamespace AND p.prosecdef
    LOOP
        EXECUTE format('ALTER FUNCTION %s SET search_path = pg_catalog, public, pg_temp', funcion.firma);
    END LOOP;
END;
$$;

COMMIT;
