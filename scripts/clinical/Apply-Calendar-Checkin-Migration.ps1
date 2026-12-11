[CmdletBinding(DefaultParameterSetName='Inspect')]
param(
    [Parameter(ParameterSetName='Inspect')][Parameter(ParameterSetName='Apply')][switch]$TestDatabase,
    [Parameter(Mandatory,ParameterSetName='Apply')][switch]$Apply,
    [Parameter(ParameterSetName='Apply')][switch]$ApprovedMain,
    [Parameter(Mandatory,ParameterSetName='Plan')][switch]$PlanSql
)
. "$PSScriptRoot/Common.ps1"

$folder = Join-Path $ClinicalRoot 'database_clinica/upgrade'
$version = 'V22__checkin_ventanilla_calendario.sql'

$source = [IO.File]::ReadAllText((Join-Path $folder $version)).Replace("`r`n", "`n")
$body = [regex]::Match($source, '(?s)\A(?:--[^\n]*\n|\s)*BEGIN;\s*SET LOCAL ROLE clinica_owner;\s*(.*?)\s*COMMIT;\s*\z')
if (!$body.Success) { throw "Formato transaccional inesperado en $version." }
$scriptBody = $body.Groups[1].Value

$verify = @'
DO $verify$
BEGIN
    IF to_regprocedure('public.registrar_checkin_ventanilla(text,text)') IS NULL
       OR NOT has_function_privilege('clinica_app', to_regprocedure('public.registrar_checkin_ventanilla(text,text)'), 'EXECUTE') THEN
        RAISE EXCEPTION 'La verificación de V22 falló: falta public.registrar_checkin_ventanilla(text,text) o su permiso EXECUTE para clinica_app.';
    END IF;
END;
$verify$;
'@

$applySql = @"
BEGIN;
SELECT pg_advisory_xact_lock(734962022);
SET LOCAL ROLE clinica_owner;
$scriptBody
$verify
COMMIT;
SELECT 'Versión aplicada y verificada: V22 (confirmación presencial de turno desde calendario).';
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

$installed = Invoke-ClinicalSql "SELECT (to_regprocedure('public.registrar_checkin_ventanilla(text,text)') IS NOT NULL)::text" $target
if ($installed -eq 'true') {
    Invoke-ClinicalSql "BEGIN READ ONLY; $verify COMMIT; SELECT 'V22 ya instalada y verificada en $target.';" $target
} else {
    Write-Output "Pendiente de aplicar V22 en $target. Ejecute con -TestDatabase -Apply o -Apply -ApprovedMain."
}
