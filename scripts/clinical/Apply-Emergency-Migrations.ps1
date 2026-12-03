[CmdletBinding(DefaultParameterSetName='Inspect')]
param(
    [Parameter(ParameterSetName='Inspect')][Parameter(ParameterSetName='Apply')][switch]$TestDatabase,
    [Parameter(Mandatory,ParameterSetName='Apply')][switch]$Apply,
    [Parameter(ParameterSetName='Apply')][switch]$ApprovedMain,
    [Parameter(Mandatory,ParameterSetName='Plan')][switch]$PlanSql
)
. "$PSScriptRoot/Common.ps1"

$folder = Join-Path $ClinicalRoot 'database_clinica/upgrade'
$versions = @(
    'V20__retiro_cupos_prioritarios.sql',
    'V21__emergencias_desplazamiento_cupos.sql'
)

$scripts = foreach ($version in $versions) {
    $source = [IO.File]::ReadAllText((Join-Path $folder $version)).Replace("`r`n", "`n")
    $body = [regex]::Match($source, '(?s)\A(?:--[^\n]*\n|\s)*BEGIN;\s*SET LOCAL ROLE clinica_owner;\s*(.*?)\s*COMMIT;\s*\z')
    if (!$body.Success) { throw "Formato transaccional inesperado en $version." }
    $body.Groups[1].Value
}

$verify = @'
DO $verify$
BEGIN
    IF to_regnamespace('cupos') IS NOT NULL
       OR to_regprocedure('public.simular_cita_emergencia(text,text,text,date,time,text)') IS NULL
       OR to_regprocedure('public.registrar_cita_emergencia(text,text,text,date,time,text,text)') IS NULL
       OR NOT has_function_privilege('clinica_app', to_regprocedure('public.simular_cita_emergencia(text,text,text,date,time,text)'), 'EXECUTE')
       OR NOT has_function_privilege('clinica_app', to_regprocedure('public.registrar_cita_emergencia(text,text,text,date,time,text,text)'), 'EXECUTE')
       OR NOT EXISTS (
           SELECT 1 FROM information_schema.columns
           WHERE table_schema='public' AND table_name='citas' AND column_name='es_emergencia'
       )
       OR NOT EXISTS (
           SELECT 1 FROM information_schema.columns
           WHERE table_schema='public' AND table_name='slots_agenda' AND column_name='es_extension_emergencia'
       ) THEN
        RAISE EXCEPTION 'La verificación de V20 y V21 falló: faltan funciones o columnas o persiste el esquema cupos.';
    END IF;
END;
$verify$;
'@

$applySql = @"
BEGIN;
SELECT pg_advisory_xact_lock(734962021);
SET LOCAL ROLE clinica_owner;
$($scripts -join "`n`n")
$verify
COMMIT;
SELECT 'Versiones aplicadas y verificadas: V20 (retiro cupos) y V21 (emergencias con desplazamiento).';
"@

if ($PlanSql) { $applySql; return }

$state = Get-ClinicalState
$target = if ($TestDatabase) { $state.tests } else { $state.database }

if ($Apply) {
    if (!$TestDatabase -and !$ApprovedMain) {
        throw 'La base principal requiere aprobación explícita mediante -ApprovedMain.'
    }
    if ($TestDatabase -and $ApprovedMain) {
        throw 'Elija un solo destino (-TestDatabase o -ApprovedMain).'
    }
    Invoke-ClinicalSql $applySql $target
    return
}

$installed = Invoke-ClinicalSql "SELECT (to_regnamespace('cupos') IS NULL AND to_regprocedure('public.registrar_cita_emergencia(text,text,text,date,time,text,text)') IS NOT NULL)::text" $target
if ($installed -eq 'true') {
    Invoke-ClinicalSql "BEGIN READ ONLY; $verify COMMIT; SELECT 'V20 y V21 ya instaladas y verificadas en $target.';" $target
} else {
    Write-Output "Pendiente de aplicar V20 y V21 en $target. Ejecute con -TestDatabase -Apply o -Apply -ApprovedMain."
}
