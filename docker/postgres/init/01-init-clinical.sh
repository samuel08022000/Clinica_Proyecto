#!/bin/sh
set -eu

OWNER_PASS="${CLINICAL_OWNER_PASSWORD:-clinica_owner_local_2026}"
APP_PASS="${CLINICAL_DB_PASSWORD:-clinica_app_local_2026}"
DUMP_FILE="/docker-seed/clinica_dump.sql"

echo "[SEDEMED-DB] Configurando roles clinica_owner y clinica_app..."

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<-EOSQL
    BEGIN;
    SET LOCAL log_statement = 'none';
    SET LOCAL log_min_error_statement = 'panic';

    DO \$\$
    BEGIN
        IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'clinica_owner') THEN
            EXECUTE format(
                'CREATE ROLE clinica_owner LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE PASSWORD %L',
                '${OWNER_PASS}'
            );
        END IF;
        IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'clinica_app') THEN
            EXECUTE format(
                'CREATE ROLE clinica_app LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE PASSWORD %L',
                '${APP_PASS}'
            );
        END IF;
    END
    \$\$;

    ALTER DATABASE ${POSTGRES_DB} OWNER TO clinica_owner;
    COMMENT ON DATABASE ${POSTGRES_DB} IS 'laravel-phase1-isolated';
    REVOKE ALL ON DATABASE ${POSTGRES_DB} FROM PUBLIC;
    GRANT CONNECT ON DATABASE ${POSTGRES_DB} TO clinica_app;
    COMMIT;
EOSQL

if [ -s "$DUMP_FILE" ]; then
    echo "[SEDEMED-DB] Respaldo encontrado en ${DUMP_FILE}. Restaurando estructura y datos..."
    sed '1s/^\xef\xbb\xbf//' "$DUMP_FILE" | tr -d '\r' | psql -v ON_ERROR_STOP=1 -q --username "$POSTGRES_USER" --dbname "$POSTGRES_DB"
    echo "[SEDEMED-DB] Restauración desde respaldo completada correctamente."
    exit 0
fi

echo "[SEDEMED-DB] No se encontró respaldo en ${DUMP_FILE}. Instalando esquema clínico limpio (B9 -> V21)..."

MIG_DIR="/docker-sql/database_clinica/migration"
UPG_DIR="/docker-sql/database_clinica/upgrade"
PERM_DIR="/docker-sql/scripts_clinical"

run_as_owner() {
    sql_path="$1"
    echo "[SEDEMED-DB] Ejecutando (owner): $(basename "$sql_path")"
    {
        printf 'SET ROLE clinica_owner;\n'
        sed '1s/^\xef\xbb\xbf//' "$sql_path" | tr -d '\r'
        printf '\n'
    } | psql -v ON_ERROR_STOP=1 -q --username "$POSTGRES_USER" --dbname "$POSTGRES_DB"
}

run_as_bootstrap() {
    sql_path="$1"
    echo "[SEDEMED-DB] Ejecutando (bootstrap): $(basename "$sql_path")"
    sed '1s/^\xef\xbb\xbf//' "$sql_path" | tr -d '\r' | psql -v ON_ERROR_STOP=1 -q --username "$POSTGRES_USER" --dbname "$POSTGRES_DB"
}

# 1. Crear tabla flyway_schema_history como clinica_owner
psql -v ON_ERROR_STOP=1 -q --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<-'EOSQL'
    SET ROLE clinica_owner;
    CREATE TABLE public.flyway_schema_history (
        installed_rank integer NOT NULL,
        version character varying(50),
        description character varying(200) NOT NULL,
        type character varying(20) NOT NULL,
        script character varying(1000) NOT NULL,
        checksum integer,
        installed_by character varying(100) NOT NULL,
        installed_on timestamp without time zone DEFAULT now() NOT NULL,
        execution_time integer NOT NULL,
        success boolean NOT NULL,
        CONSTRAINT flyway_schema_history_pk PRIMARY KEY (installed_rank)
    );
    CREATE INDEX flyway_schema_history_s_idx ON public.flyway_schema_history USING btree (success);
EOSQL

# 2. Instalar base B9 + V10 + R
run_as_owner "${MIG_DIR}/B9__instalacion_sin_datos_demo.sql"
run_as_owner "${MIG_DIR}/V10__derivaciones_recepcion_enlazadas.sql"
run_as_owner "${MIG_DIR}/R__verificacion_email_otp.sql"

# 3. Registrar historial base en flyway_schema_history
psql -v ON_ERROR_STOP=1 -q --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<-'EOSQL'
    SET ROLE clinica_owner;
    INSERT INTO public.flyway_schema_history
        (installed_rank, version, description, type, script, checksum, installed_by, execution_time, success)
    VALUES
        (1, '9', 'instalacion sin datos demo', 'SQL_BASELINE', 'B9__instalacion_sin_datos_demo.sql', NULL, 'clinica_owner', 0, true),
        (2, '10', 'derivaciones recepcion enlazadas', 'SQL', 'V10__derivaciones_recepcion_enlazadas.sql', NULL, 'clinica_owner', 0, true),
        (3, NULL, 'verificacion email otp', 'SQL', 'R__verificacion_email_otp.sql', NULL, 'clinica_owner', 0, true);
EOSQL

# 4. Aplicar permisos mínimos por fase
for perm in runtime-permissions.sql phase2-permissions.sql phase3-permissions.sql phase4-permissions.sql; do
    run_as_bootstrap "${PERM_DIR}/${perm}"
done

# 5. Aplicar actualizaciones V11 a V15
for upg in \
    V11__permisos_notificaciones.sql \
    V12__envio_inmediato_qr.sql \
    V13__avisar_llegada_en_espera.sql \
    V14__inicio_real_atencion.sql \
    V15__vigencia_recordatorios.sql
do
    run_as_bootstrap "${UPG_DIR}/${upg}"
done

# 6. Aplicar V19 (exclusividad de atención médica), V20 (limpieza cupos), V21 (emergencias) y V22 (confirmación ventanilla)
run_as_owner "${UPG_DIR}/V19__exclusividad_atencion_medica.sql"
run_as_bootstrap "${UPG_DIR}/V20__retiro_cupos_prioritarios.sql"
run_as_bootstrap "${UPG_DIR}/V21__emergencias_desplazamiento_cupos.sql"
run_as_bootstrap "${UPG_DIR}/V22__checkin_ventanilla_calendario.sql"

echo "[SEDEMED-DB] Esquema clínico limpio (B9 -> V22) instalado correctamente."
