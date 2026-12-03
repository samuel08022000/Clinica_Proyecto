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
                   current_setting('server_version') AS version, current_setting('TimeZone') AS timezone
            SQL);

        $issues = $this->missingRequirements($db);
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
            'schema_status' => $issues !== [] ? 'incompleto' : 'compatible_base',
            'flyway_history' => match ($history?->readable) {
                true => 'consultado',
                false => 'sin_permiso_de_lectura',
                null => 'ausente',
            },
            'installed_scripts' => array_values($baseScripts),
            'schema_issues' => $issues,
            'queues' => $queueSchema,
        ];
    }

    private function missingRequirements(Connection $db): array
    {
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
                    ('public', 'v_agenda_disponibilidad', 'v'), ('public', 'v_historial_citas', 'v')
            ), routines(scope, signature, app_execute) AS (VALUES
                ('public', 'fecha_clinica()', true), ('public', 'ahora_clinica()', true),
                ('public', 'actor_actual()', true), ('public', 'reservar_cita(text,text,text,text,text)', true),
                ('public', 'reprogramar_cita(text,text,text,text)', true),
                ('public', 'generar_slots_agenda(date,date)', true),
                ('public', 'marcar_inasistencias_vencidas()', true),
                ('public', 'desbloquear_sanciones_vencidas()', true),
                ('public', 'tomar_notificaciones(integer)', true),
                ('public', 'finalizar_notificacion(bigint,boolean,text)', true)
            ), constraints(scope, table_name, name, kind, referenced_table) AS (VALUES
                ('public', 'citas', 'ex_citas_medico_sin_solape', 'x', NULL),
                ('public', 'citas', 'ex_citas_paciente_sin_solape', 'x', NULL),
                ('public', 'slots_agenda', 'uq_slots_agenda_version', 'u', NULL)
            ), triggers(scope, table_name, name) AS (VALUES
                ('public', 'citas', 'trg_00_serializar_reserva'), ('public', 'citas', 'trg_validar_cita'),
                ('public', 'citas', 'trg_procesar_evento_cita')
            ), missing AS (
                SELECT r.scope, 'Relación ' || r.scope || '.' || r.name AS issue
                FROM relations r
                WHERE NOT EXISTS (
                    SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                    WHERE n.nspname = r.scope AND c.relname = r.name AND c.relkind::text = r.kind
                )
                UNION ALL
                SELECT r.scope, 'Función ' || r.scope || '.' || r.signature
                FROM routines r
                WHERE NOT EXISTS (
                    SELECT 1 FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
                    WHERE n.nspname = r.scope AND p.prokind = 'f'
                      AND p.oid = CASE WHEN has_schema_privilege(n.oid, 'USAGE')
                                       THEN to_regprocedure(r.scope || '.' || r.signature) END
                      AND (NOT r.app_execute OR has_function_privilege(p.oid, 'EXECUTE'))
                )
                UNION ALL
                SELECT r.scope, 'Restricción ' || r.scope || '.' || r.table_name || '.' || r.name
                FROM constraints r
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
                FROM triggers r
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
            SQL), 'issue');
    }
}
