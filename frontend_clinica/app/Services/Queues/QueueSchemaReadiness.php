<?php

namespace App\Services\Queues;

use Illuminate\Database\Connection;

/** Independent of priority-slot compatibility. Never infers V19 from an index name alone. */
final class QueueSchemaReadiness
{
    // LF-normalized prosrc of versioned V19; the regression test verifies this fingerprint.
    public const V19_BODY_MD5 = '46450a7016c491679ba837a9f769e8ee';

    public function inspect(Connection $db): array
    {
        $r = $db->selectOne(<<<'SQL'
            SELECT EXISTS (
                SELECT 1 FROM pg_index i JOIN pg_class idx ON idx.oid=i.indexrelid
                JOIN pg_am am ON am.oid=idx.relam JOIN pg_attribute a ON a.attrelid=i.indrelid AND a.attname='cod_med'
                WHERE i.indexrelid=to_regclass('public.uq_citas_medico_atencion_abierta')
                  AND i.indrelid=to_regclass('public.citas') AND i.indisunique AND i.indisvalid AND i.indisready
                  AND i.indislive AND i.indimmediate AND i.indnatts=1 AND i.indnkeyatts=1
                  AND i.indkey[0]=a.attnum AND i.indexprs IS NULL AND am.amname='btree'
                  AND pg_get_expr(i.indpred,i.indrelid)=?
            ) AS index_valid,
            EXISTS (
                SELECT 1 FROM pg_proc p WHERE p.oid=to_regprocedure('public.iniciar_atencion_cita(text,text)')
                  AND p.prorettype='boolean'::regtype AND p.prosecdef AND NOT p.proretset AND p.prokind='f'
                  AND p.proconfig=ARRAY['search_path=public, pg_temp']::text[]
                  AND md5(replace(p.prosrc,chr(13),''))=?
                  AND has_function_privilege('clinica_app',p.oid,'EXECUTE')
                  AND NOT EXISTS(SELECT 1 FROM aclexplode(COALESCE(p.proacl,acldefault('f',p.proowner))) acl
                                 WHERE acl.grantee=0 AND acl.privilege_type='EXECUTE')
            ) AS function_valid
            SQL, ["(((estado)::text = 'En Espera'::text) AND (hora_inicio_atencion IS NOT NULL) AND (fecha_atencion IS NULL))", self::V19_BODY_MD5]);

        $index = (bool) ($r?->index_valid ?? false);
        $function = (bool) ($r?->function_valid ?? false);

        return ['v19_verified' => $index && $function, 'index_valid' => $index, 'function_valid' => $function,
            'status' => $index && $function ? 'exclusividad_verificada' : 'exclusividad_no_verificada',
            'note' => 'Verificación conservadora de definición PostgreSQL 16, no solo de nombre. Compatible_cupos es un diagnóstico independiente.'];
    }
}
