-- V19: un único recurso físico por consulta individual abierta.
-- Ejecución inicialmente autorizada solo en PostgreSQL aislado.
BEGIN;
LOCK TABLE public.citas IN SHARE ROW EXCLUSIVE MODE;

DO $$
BEGIN
    IF EXISTS (
        SELECT 1 FROM public.citas
        WHERE estado='En Espera' AND hora_inicio_atencion IS NOT NULL AND fecha_atencion IS NULL
        GROUP BY cod_med HAVING count(*)>1
    ) THEN
        RAISE EXCEPTION 'Existen consultas abiertas incompatibles. Conservar y revisar los registros antes de instalar V19.'
            USING ERRCODE='P4090';
    END IF;
END;
$$;

-- El índice cubre escrituras ajenas a la función y snapshots REPEATABLE READ.
-- No modifica filas ni crea estados; el cierre libera la exclusividad.
CREATE UNIQUE INDEX IF NOT EXISTS uq_citas_medico_atencion_abierta
ON public.citas(cod_med)
WHERE estado='En Espera' AND hora_inicio_atencion IS NOT NULL AND fecha_atencion IS NULL;
-- IF NOT EXISTS alone does not validate a colliding name or a partially invalid index.
DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_index i JOIN pg_class idx ON idx.oid=i.indexrelid
        JOIN pg_am am ON am.oid=idx.relam
        JOIN pg_attribute a ON a.attrelid=i.indrelid AND a.attname='cod_med'
        WHERE i.indexrelid='public.uq_citas_medico_atencion_abierta'::regclass
          AND i.indrelid='public.citas'::regclass AND i.indisunique AND i.indisvalid AND i.indisready
          AND i.indislive AND i.indimmediate AND i.indnatts=1 AND i.indnkeyatts=1
          AND i.indkey[0]=a.attnum AND i.indexprs IS NULL AND am.amname='btree'
          AND pg_get_expr(i.indpred,i.indrelid)=
              '(((estado)::text = ''En Espera''::text) AND (hora_inicio_atencion IS NOT NULL) AND (fecha_atencion IS NULL))'
    ) THEN
        RAISE EXCEPTION 'El índice de exclusividad existente no coincide con V19. No se reemplaza ni se elimina.'
            USING ERRCODE='P4090';
    END IF;
END;
$$;
COMMENT ON INDEX public.uq_citas_medico_atencion_abierta
IS 'clinical-upgrades V19 exclusividad de atencion individual';

CREATE OR REPLACE FUNCTION public.iniciar_atencion_cita(p_cod_cit text, p_cod_usu_doctor text)
RETURNS boolean
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE v_cod_med text; v_inicio timestamptz; v_constraint text;
BEGIN
    SELECT m.cod_med INTO v_cod_med FROM public.medicos m
    JOIN public.usuarios u USING (cod_usu) JOIN public.roles r USING (cod_rol)
    WHERE m.cod_usu=p_cod_usu_doctor AND m.estado='Activo' AND u.estado='Activo'
      AND u.cod_rol='ROL003' AND r.estado='Activo';
    IF NOT FOUND THEN RETURN false; END IF;

    PERFORM public.bloquear_agenda_medico(v_cod_med);
    IF EXISTS (
        SELECT 1 FROM public.citas
        WHERE cod_med=v_cod_med AND estado='En Espera'
          AND hora_inicio_atencion IS NOT NULL AND fecha_atencion IS NULL
    ) THEN RETURN false; END IF;

    PERFORM set_config('app.cod_usu',p_cod_usu_doctor,true);
    v_inicio := clock_timestamp();
    UPDATE public.citas SET hora_inicio_atencion=v_inicio
    WHERE cod_cit=p_cod_cit AND cod_med=v_cod_med AND estado='En Espera'
      AND hora_inicio_atencion IS NULL AND fecha_atencion IS NULL AND atendida_por_usu IS NULL
      AND hora_llegada_checkin <= v_inicio AND isfinite(hora_llegada_checkin) AND checkin_por_usu IS NOT NULL;
    RETURN FOUND;
EXCEPTION WHEN unique_violation THEN
    GET STACKED DIAGNOSTICS v_constraint=CONSTRAINT_NAME;
    IF v_constraint='uq_citas_medico_atencion_abierta' THEN RETURN false; END IF;
    RAISE;
END;
$$;

REVOKE ALL ON FUNCTION public.iniciar_atencion_cita(text,text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION public.iniciar_atencion_cita(text,text) TO clinica_app;
COMMIT;
