<?php

namespace App\Console\Commands;

use App\Services\Queues\QueueSchemaReadiness;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Throwable;

final class ClinicalCheck extends Command
{
    private const BASE_SCRIPTS = [
        'B9__instalacion_sin_datos_demo.sql',
        'V10__derivaciones_recepcion_enlazadas.sql',
        'R__verificacion_email_otp.sql',
    ];

    private const PRIORITY_SCRIPTS = [
        'V16__cupos_prioritarios.sql',
        'V17__consultas_paneles_cupos.sql',
        'V18__mantenimiento_cupos.sql',
    ];

    protected $signature = 'clinical:check';

    protected $description = 'Comprueba en solo lectura la conexión y el esquema PostgreSQL clínico';

    public function handle(DatabaseManager $database): int
    {
        if (! extension_loaded('pdo_pgsql')) {
            $this->error('Falta pdo_pgsql.');

            return self::FAILURE;
        }
        try {
            $report = $database->connection('clinical')->transaction(function (Connection $db): array {
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

                return $this->inspect($db);
            });
            $this->line(json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return $report['schema_issues'] === [] && $report['queues']['configuration_issues'] === [] ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            // No imprimir QueryException: puede contener SQL, bindings o configuración privada.
            $this->error('No se pudo verificar la conexión clínica. Revise el entorno privado y PostgreSQL.');

            return self::FAILURE;
        }
    }

    private function inspect(Connection $db): array
    {
        $info = $db->selectOne(<<<'SQL'
            SELECT current_database() AS database, current_user AS role,
                   current_setting('server_version') AS version, current_setting('TimeZone') AS timezone,
                   to_regnamespace('cupos') IS NOT NULL AS priority_schema,
                   obj_description(to_regnamespace('cupos'), 'pg_namespace') AS priority_manifest
            SQL);
        $hasPriority = $info->priority_schema;
        $priorityEnabled = (bool) config('clinic.features.priority_slots');
        $manifest = $info->priority_manifest;
        unset($info->priority_schema, $info->priority_manifest);

        $issues = $this->missingRequirements($db, $hasPriority);
        $history = $db->selectOne(<<<'SQL'
            SELECT coalesce(has_table_privilege(c.oid, 'SELECT'), false) AS readable
            FROM pg_class c
            WHERE c.oid = to_regclass('public.flyway_schema_history') AND c.relkind = 'r'
            SQL);
        $baseScripts = $history?->readable
            ? array_intersect(self::BASE_SCRIPTS, $db->table('public.flyway_schema_history')->where('success', true)->pluck('script')->all())
            : [];
        if ($history === null) {
            $issues[] = 'Falta la tabla public.flyway_schema_history.';
        } elseif ($history->readable) {
            foreach (array_diff(self::BASE_SCRIPTS, $baseScripts) as $script) {
                $issues[] = "Flyway: falta instalación exitosa de {$script}";
            }
        }

        $priorityScripts = [];
        if ($hasPriority) {
            $entries = str_starts_with($manifest ?? '', 'clinical-upgrades ') ? explode(' ', $manifest) : [];
            foreach (self::PRIORITY_SCRIPTS as $script) {
                $pattern = '/^'.preg_quote($script, '/').'=[0-9a-f]{64}$/iD';
                if (preg_grep($pattern, $entries)) {
                    $priorityScripts[] = $script;
                } else {
                    $issues[] = "Esquema cupos: falta registro de {$script}";
                }
            }
        } elseif ($priorityEnabled || $db->scalar(<<<'SQL'
            SELECT EXISTS (
                SELECT 1 FROM pg_proc
                WHERE oid IN (to_regprocedure('public.reservar_cita(text,text,text,text,text)'),
                              to_regprocedure('public.reprogramar_cita(text,text,text,text)'))
                  AND strpos(prosrc, 'cupos.') > 0
            )
            SQL)) {
            $issues[] = 'Falta el esquema cupos requerido por la configuración o por las funciones de agenda.';
        }

        $info->clinical_date = in_array('Función public.fecha_clinica()', $issues, true)
            ? null
            : $db->scalar('SELECT public.fecha_clinica()');

        $queueSchema = (new QueueSchemaReadiness)->inspect($db);
        $dynamic = (bool) config('queues.dynamic_enabled', true);
        $projections = (bool) config('queues.projections_enabled', false);
        $queueSchema['dynamic_enabled'] = $dynamic;
        $queueSchema['projections_requested'] = $projections;
        $queueSchema['projections_available'] = $dynamic && $projections && $queueSchema['v19_verified'] && $issues === [];
        $queueSchema['calibration'] = 'no_calibrado';
        $queueSchema['configuration_issues'] = $dynamic && $projections && ! $queueSchema['v19_verified']
            ? ['Proyecciones solicitadas sin exclusividad V19 verificada; el motor debe abstenerse.'] : [];

        return [
            'pdo_pgsql' => true,
            'connection' => $info,
            'domain_tables' => (int) $db->scalar("SELECT count(*) FROM pg_tables WHERE schemaname='public' AND tablename <> 'flyway_schema_history'"),
            'views' => (int) $db->scalar("SELECT count(*) FROM pg_views WHERE schemaname='public'"),
            'priority_tables' => (int) $db->scalar("SELECT count(*) FROM pg_tables WHERE schemaname='cupos'"),
            'priority_enabled' => $priorityEnabled,
            'schema_status' => $issues !== [] ? 'incompleto' : ($hasPriority ? 'compatible_cupos' : 'compatible_base'),
            'flyway_history' => match ($history?->readable) {
                true => 'consultado',
                false => 'sin_permiso_de_lectura',
                null => 'ausente',
            },
            'installed_scripts' => [...array_values($baseScripts), ...$priorityScripts],
            'schema_issues' => $issues,
            'queues' => $queueSchema,
        ];
    }

    private function missingRequirements(Connection $db, bool $hasPriority): array
    {
        // Los objetos internos de cupos deben existir. Solo la API de la aplicación exige EXECUTE.
        return array_column($db->select(<<<'SQL'
            WITH relations(scope, name, kind) AS (
                SELECT 'public', unnest(ARRAY[
                    'roles', 'usuarios', 'pacientes', 'secretarias', 'medicos', 'especialidades',
                    'medico_especialidades', 'horarios', 'bloqueos_agenda', 'slots_agenda', 'citas',
                    'derivaciones', 'incidencias_sanciones', 'analisis', 'verificaciones_otp',
                    'tokens_recuperacion', 'configuracion_seguridad', 'notificaciones', 'bitacora',
                    'usuarios_identidades_externas', 'bloqueos_citas_afectadas'
                ]), 'r'
                UNION ALL VALUES
                    ('public', 'v_agenda_disponibilidad', 'v'), ('public', 'v_historial_citas', 'v'),
                    ('cupos', 'politicas_cupo', 'r'), ('cupos', 'intervalos_cupo', 'r'),
                    ('cupos', 'solicitudes_cupo', 'r'), ('cupos', 'v_disponibilidad_base', 'v')
            ), routines(scope, signature, app_execute) AS (VALUES
                ('public', 'fecha_clinica()', true), ('public', 'ahora_clinica()', true),
                ('public', 'actor_actual()', true), ('public', 'reservar_cita(text,text,text,text,text)', true),
                ('public', 'reprogramar_cita(text,text,text,text)', true),
                ('public', 'generar_slots_agenda(date,date)', true),
                ('public', 'marcar_inasistencias_vencidas()', true),
                ('public', 'desbloquear_sanciones_vencidas()', true),
                ('public', 'tomar_notificaciones(integer)', true),
                ('public', 'finalizar_notificacion(bigint,boolean,text)', true),
                ('cupos', 'crear_solicitud(text,text,text,date,time,time,text,text)', true),
                ('cupos', 'autorizar(text,text,timestamp,timestamp,text,text)', true),
                ('cupos', 'rechazar(text,text,timestamp,timestamp)', true),
                ('cupos', 'cancelar(text)', true), ('cupos', 'confirmar(text,text)', true),
                ('cupos', 'expirar(text)', true),
                ('cupos', 'consultar(text,text,boolean,integer)', true),
                ('cupos', 'configurar_politica(text,boolean,boolean,integer,integer,integer,time,time,boolean)', true),
                ('cupos', 'consultar_configuracion(text,text)', true),
                ('cupos', 'gestionar_preventivo(text,boolean)', true),
                ('cupos', 'reservar_cita_nucleo(text,text,text,text,text,text)', false),
                ('cupos', 'reprogramar_cita_nucleo(text,text,text,text,text)', false),
                ('cupos', 'bandeja_panel(text,date,text,text,integer,boolean)', true),
                ('cupos', 'agenda_panel(text,text,text,date,text,text)', true),
                ('cupos', 'etiquetas_panel(text,text[])', true),
                ('cupos', 'opciones_extra_panel(text,text,date,text,text)', false),
                ('cupos', 'expirar_vencidas()', true)
            ), constraints(scope, table_name, name, kind, referenced_table) AS (VALUES
                ('public', 'citas', 'ex_citas_medico_sin_solape', 'x', NULL),
                ('public', 'citas', 'ex_citas_paciente_sin_solape', 'x', NULL),
                ('public', 'slots_agenda', 'uq_slots_agenda_version', 'u', NULL),
                ('cupos', 'intervalos_cupo', 'intervalos_cupo_cod_slot_fkey', 'f', 'public.slots_agenda'),
                ('cupos', 'solicitudes_cupo', 'solicitudes_cupo_cod_slot_autorizado_fkey', 'f', 'cupos.intervalos_cupo'),
                ('cupos', 'solicitudes_cupo', 'solicitudes_cupo_cod_cit_fkey', 'f', 'public.citas'),
                ('cupos', 'solicitudes_cupo', 'solicitudes_cupo_cod_cit_key', 'u', NULL),
                ('cupos', 'solicitudes_cupo', 'solicitudes_cupo_estado_check', 'c', NULL)
            ), triggers(scope, table_name, name) AS (VALUES
                ('public', 'citas', 'trg_00_serializar_reserva'), ('public', 'citas', 'trg_validar_cita'),
                ('public', 'citas', 'trg_procesar_evento_cita'),
                ('cupos', 'solicitudes_cupo', 'trg_validar_solicitud_cupo'),
                ('cupos', 'solicitudes_cupo', 'trg_auditar_solicitud_cupo')
            ), scopes(name) AS (
                SELECT 'public' UNION ALL SELECT 'cupos' WHERE CAST(? AS boolean)
            ), missing AS (
                SELECT r.scope, 'Relación ' || r.scope || '.' || r.name AS issue
                FROM relations r JOIN scopes s ON s.name = r.scope
                WHERE NOT EXISTS (
                    SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                    WHERE n.nspname = r.scope AND c.relname = r.name AND c.relkind::text = r.kind
                )
                UNION ALL
                SELECT r.scope, 'Función ' || r.scope || '.' || r.signature
                FROM routines r JOIN scopes s ON s.name = r.scope
                WHERE NOT EXISTS (
                    SELECT 1 FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
                    WHERE n.nspname = r.scope AND p.prokind = 'f'
                      AND p.oid = CASE WHEN has_schema_privilege(n.oid, 'USAGE')
                                       THEN to_regprocedure(r.scope || '.' || r.signature) END
                      AND (NOT r.app_execute OR has_function_privilege(p.oid, 'EXECUTE'))
                )
                UNION ALL
                SELECT r.scope, 'Restricción ' || r.scope || '.' || r.table_name || '.' || r.name
                FROM constraints r JOIN scopes s ON s.name = r.scope
                WHERE NOT EXISTS (
                    SELECT 1 FROM pg_constraint c JOIN pg_class t ON t.oid = c.conrelid
                    JOIN pg_namespace n ON n.oid = t.relnamespace
                    LEFT JOIN pg_class parent ON parent.oid = c.confrelid
                    LEFT JOIN pg_namespace parent_schema ON parent_schema.oid = parent.relnamespace
                    WHERE n.nspname = r.scope AND t.relname = r.table_name AND c.conname = r.name
                      AND c.contype::text = r.kind AND c.convalidated
                      AND (r.referenced_table IS NULL OR parent_schema.nspname || '.' || parent.relname = r.referenced_table)
                )
                UNION ALL
                SELECT r.scope, 'Trigger ' || r.scope || '.' || r.table_name || '.' || r.name
                FROM triggers r JOIN scopes s ON s.name = r.scope
                WHERE NOT EXISTS (
                    SELECT 1 FROM pg_trigger g JOIN pg_class t ON t.oid = g.tgrelid
                    JOIN pg_namespace n ON n.oid = t.relnamespace
                    WHERE n.nspname = r.scope AND t.relname = r.table_name AND g.tgname = r.name
                      AND NOT g.tgisinternal AND g.tgenabled IN ('O', 'A')
                )
                UNION ALL
                SELECT 'public', 'Restricción public.slots_agenda.cod_hor → public.horarios.cod_hor (NOT NULL y FK)'
                WHERE NOT EXISTS (
                    SELECT 1 FROM pg_constraint c
                    JOIN pg_attribute a ON a.attrelid = c.conrelid AND c.conkey = ARRAY[a.attnum]
                    JOIN pg_attribute b ON b.attrelid = c.confrelid AND c.confkey = ARRAY[b.attnum]
                    WHERE c.conrelid = to_regclass('public.slots_agenda') AND a.attname = 'cod_hor' AND a.attnotnull
                      AND c.confrelid = to_regclass('public.horarios') AND b.attname = 'cod_hor'
                      AND c.contype = 'f' AND c.convalidated
                )
            )
            SELECT issue FROM missing ORDER BY scope, issue
            SQL, [$hasPriority]), 'issue');
    }
}
