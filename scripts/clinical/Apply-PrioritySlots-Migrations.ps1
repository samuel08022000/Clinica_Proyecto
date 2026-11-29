[CmdletBinding(DefaultParameterSetName='Inspect')]
param(
    [Parameter(ParameterSetName='Inspect')][Parameter(ParameterSetName='Apply')][switch]$TestDatabase,
    [Parameter(Mandatory,ParameterSetName='Apply')][switch]$Apply,
    [Parameter(ParameterSetName='Apply')][switch]$ApprovedMain,
    [Parameter(Mandatory,ParameterSetName='Plan')][switch]$PlanSql
)
. "$PSScriptRoot/Common.ps1"

$folder = Join-Path $ClinicalRoot 'database_clinica/upgrade'
$versions = @('V16__cupos_prioritarios.sql', 'V17__consultas_paneles_cupos.sql', 'V18__mantenimiento_cupos.sql')
$manifestParts = @()
$scripts = foreach ($version in $versions) {
    $source = [IO.File]::ReadAllText((Join-Path $folder $version)).Replace("`r`n", "`n")
    $hash = [BitConverter]::ToString([Security.Cryptography.SHA256]::Create().ComputeHash([Text.Encoding]::UTF8.GetBytes($source))).Replace('-', '')
    $manifestParts += "$version=$hash"
    $body = [regex]::Match($source, '(?s)\ABEGIN;\s*SET LOCAL ROLE clinica_owner;\s*(.*?)\s*COMMIT;\s*\z')
    if (!$body.Success) { throw "Formato transaccional inesperado en $version." }
    $body.Groups[1].Value
}
$manifest = 'clinical-upgrades '+($manifestParts -join ' ')

$required = @{
    procesar_evento_cita = 'V15__vigencia_recordatorios.sql'
    iniciar_atencion_cita = 'V14__inicio_real_atencion.sql'
    reprogramar_cita = 'V11__permisos_notificaciones.sql'
}
$functionChecks = foreach ($entry in $required.GetEnumerator()) {
    $source = [IO.File]::ReadAllText((Join-Path $folder $entry.Value)).Replace("`r`n", "`n")
    $definition = [regex]::Match($source, '(?si)CREATE (?:OR REPLACE )?FUNCTION public\.'+$entry.Key+'\(.*?\bAS \$\$(.*?)\$\$;')
    if (!$definition.Success) { throw "Definición versionada ausente en $($entry.Value)." }
    $hash = [BitConverter]::ToString([Security.Cryptography.MD5]::Create().ComputeHash([Text.Encoding]::UTF8.GetBytes($definition.Groups[1].Value))).Replace('-', '').ToLowerInvariant()
    "AND EXISTS (SELECT 1 FROM pg_proc WHERE pronamespace='public'::regnamespace AND proname='$($entry.Key)' AND md5(replace(prosrc,chr(13),''))='$hash')"
}
$agendaChecks = @'
       OR NOT EXISTS (SELECT 1 FROM pg_attribute a WHERE a.attrelid='public.slots_agenda'::regclass
           AND a.attname='cod_hor' AND a.attnotnull AND EXISTS (
               SELECT 1 FROM pg_constraint c WHERE c.conrelid=a.attrelid AND c.contype='f' AND c.convalidated
                 AND c.confrelid='public.horarios'::regclass AND c.conkey=ARRAY[a.attnum]
           ))
       OR (SELECT count(*) FROM pg_constraint WHERE conrelid='public.citas'::regclass AND contype='x'
           AND conname IN ('ex_citas_medico_sin_solape','ex_citas_paciente_sin_solape') AND convalidated)<>2
'@
$preflight = @"
    IF current_setting('server_version_num')::integer NOT BETWEEN 160000 AND 169999
       OR NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname='clinica_app')
$agendaChecks
       OR NOT (true $($functionChecks -join "`n")) THEN
        RAISE EXCEPTION 'El esquema anterior o las invariantes clínicas no coinciden con el destino esperado hasta V15.';
    END IF;
"@
$verify = @"
DO `$verify`$
BEGIN
    IF obj_description(to_regnamespace('cupos'),'pg_namespace') IS DISTINCT FROM '$manifest'
       OR (SELECT array_agg(tablename::text ORDER BY tablename) FROM pg_tables WHERE schemaname='cupos')
          IS DISTINCT FROM ARRAY['intervalos_cupo','politicas_cupo','solicitudes_cupo']
$agendaChecks
       OR to_regprocedure('cupos.confirmar(text,text)') IS NULL
       OR to_regprocedure('cupos.agenda_panel(text,text,text,date,text,text)') IS NULL
       OR to_regprocedure('cupos.expirar_vencidas()') IS NULL
       OR NOT has_function_privilege('clinica_app',to_regprocedure('cupos.expirar_vencidas()'),'EXECUTE')
       OR EXISTS (SELECT 1 FROM pg_class c WHERE c.relnamespace=to_regnamespace('cupos') AND c.relkind='r'
          AND has_table_privilege('clinica_app',c.oid,'SELECT,INSERT,UPDATE,DELETE')) THEN
        RAISE EXCEPTION 'Registro o configuración de cupos diferente de los archivos versionados.';
    END IF;
END;
`$verify`$;
"@
$applySql = @"
BEGIN;
SELECT pg_advisory_xact_lock(734962016);
SELECT (to_regnamespace('cupos') IS NULL)::text AS instalar \gset
\if :instalar
DO `$preflight`$
BEGIN
$preflight
END;
`$preflight`$;
SET LOCAL ROLE clinica_owner;
$($scripts -join "`n`n")
COMMENT ON SCHEMA cupos IS '$manifest';
\endif
$verify
COMMIT;
SELECT 'Versiones aplicadas y verificadas: V16, V17 y V18.';
"@

if ($PlanSql) { $applySql; return }
$state = Get-ClinicalState
$target = if ($TestDatabase) { $state.tests } else { $state.database }
if ($Apply) {
    if (!$TestDatabase -and !$ApprovedMain) { throw 'La base principal requiere aprobación explícita mediante -ApprovedMain.' }
    if ($TestDatabase -and $ApprovedMain) { throw 'Elija un solo destino.' }
    Invoke-ClinicalSql $applySql $target
    return
}
if ((Invoke-ClinicalSql "SELECT (to_regnamespace('cupos') IS NOT NULL)::text" $target) -eq 'true') {
    Invoke-ClinicalSql "BEGIN READ ONLY; $verify COMMIT; SELECT 'Versiones registradas: V16, V17 y V18.';" $target
} else {
    Invoke-ClinicalSql "BEGIN READ ONLY; DO `$check`$ BEGIN $preflight END; `$check`$; COMMIT; SELECT 'Esquema hasta V15 verificado. Cupos sin instalar.';" $target
}
