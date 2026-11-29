param(
    [Parameter(Mandatory=$true)][string]$OutputDirectory,
    [ValidateSet(25,27)][int]$ExpectedTableCount=27
)
# PREPARATION ONLY. This script never connects to PostgreSQL and never applies SQL.
$ErrorActionPreference='Stop'
$planRoot=[IO.Path]::GetFullPath((Join-Path $PSScriptRoot '../..'))
$planOutput=[IO.Path]::GetFullPath($OutputDirectory)
if($planOutput.Equals($planRoot,[StringComparison]::OrdinalIgnoreCase) -or $planOutput.StartsWith($planRoot.TrimEnd('\','/')+[IO.Path]::DirectorySeparatorChar,[StringComparison]::OrdinalIgnoreCase)){
    throw 'El plan y sus evidencias deben quedar fuera del repositorio.'
}
if(!(Test-Path -LiteralPath $planOutput)){New-Item -ItemType Directory -Path $planOutput | Out-Null}
$planDestination=Join-Path $planOutput 'V19-habitual-pendiente.sql'
if(Test-Path -LiteralPath $planDestination){throw 'No se sobrescribe un plan previo; use un directorio nuevo.'}
$planSources=@{}
foreach($planFile in @('V14__inicio_real_atencion.sql','V16__cupos_prioritarios.sql','V17__consultas_paneles_cupos.sql','V18__mantenimiento_cupos.sql','V19__exclusividad_atencion_medica.sql')){
    $planSources[$planFile]=[IO.File]::ReadAllText((Join-Path $planRoot "database_clinica/upgrade/$planFile")).Replace("`r`n","`n")
}
$planV19=$planSources['V19__exclusividad_atencion_medica.sql']
$planBody=[regex]::Match($planV19,'(?s)\ABEGIN;\s*(.*?)\s*COMMIT;\s*\z')
if(!$planBody.Success){
    # V19 begins with version comments; strip only leading SQL comment lines.
    $planWithoutComments=[regex]::Replace($planV19,'\A(?:--[^\n]*\n)*','')
    $planBody=[regex]::Match($planWithoutComments,'(?s)\ABEGIN;\s*(.*?)\s*COMMIT;\s*\z')
}
if(!$planBody.Success){throw 'Formato transaccional V19 inesperado.'}
$planKnown=@()
foreach($planFile in @('V14__inicio_real_atencion.sql','V19__exclusividad_atencion_medica.sql')){
    $planFunction=[regex]::Match($planSources[$planFile],'(?s)CREATE OR REPLACE FUNCTION public\.iniciar_atencion_cita\(.*?AS \$\$(.*?)\$\$;')
    if(!$planFunction.Success){throw 'Función versionada ausente.'}
    $planKnown+=[BitConverter]::ToString([Security.Cryptography.MD5]::Create().ComputeHash([Text.Encoding]::UTF8.GetBytes($planFunction.Groups[1].Value))).Replace('-', '').ToLowerInvariant()
}
$planManifestChecks=foreach($planFile in @('V16__cupos_prioritarios.sql','V17__consultas_paneles_cupos.sql','V18__mantenimiento_cupos.sql')){
    $planHash=[BitConverter]::ToString([Security.Cryptography.SHA256]::Create().ComputeHash([Text.Encoding]::UTF8.GetBytes($planSources[$planFile]))).Replace('-', '').ToLowerInvariant()
    "OR strpos(lower(COALESCE(obj_description(to_regnamespace('cupos'),'pg_namespace'),'')),'$($planFile.ToLowerInvariant())=$planHash')=0"
}
$planV19Hash=[BitConverter]::ToString([Security.Cryptography.SHA256]::Create().ComputeHash([Text.Encoding]::UTF8.GetBytes($planV19))).Replace('-', '').ToLowerInvariant()
$planSql=@"
-- PREPARADO, NO EJECUTADO. Requiere autorización y procedimiento de respaldo/restauración.
-- Huella SHA256 LF del archivo fuente V19: $planV19Hash
BEGIN;
SET LOCAL lock_timeout='5s';
SET LOCAL statement_timeout='60s';
SELECT pg_advisory_xact_lock(734962019);
DO `$preflight`$
BEGIN
    IF current_database()<>'clinica_laravel' OR current_user<>'clinica_bootstrap'
       OR current_setting('server_version_num')::integer NOT BETWEEN 160000 AND 169999
       OR (SELECT count(*) FROM pg_tables WHERE schemaname IN ('public','cupos'))<>$ExpectedTableCount
       OR EXISTS(SELECT 1 FROM pg_stat_activity WHERE datname=current_database() AND pid<>pg_backend_pid())
       OR NOT EXISTS(SELECT 1 FROM pg_proc WHERE oid=to_regprocedure('public.iniciar_atencion_cita(text,text)')
          AND md5(replace(prosrc,chr(13),'')) IN ('$($planKnown -join "','")'))
       OR (SELECT count(*) FROM pg_constraint WHERE conrelid='public.citas'::regclass AND contype='x' AND convalidated
          AND conname IN ('ex_citas_medico_sin_solape','ex_citas_paciente_sin_solape'))<>2
       OR NOT EXISTS(SELECT 1 FROM pg_attribute WHERE attrelid='public.slots_agenda'::regclass AND attname='cod_hor' AND attnotnull)
       $($planManifestChecks -join "`n       ")
    THEN RAISE EXCEPTION 'Destino, versión, conexiones, función o invariantes no acreditados. No se aplica V19.'; END IF;
END;
`$preflight`$;
$($planBody.Groups[1].Value)
COMMENT ON INDEX public.uq_citas_medico_atencion_abierta IS 'clinical-upgrades V19__exclusividad_atencion_medica.sql=$planV19Hash';
COMMIT;
"@
[IO.File]::WriteAllText($planDestination,$planSql,[Text.UTF8Encoding]::new($false))
$planDigest=(Get-FileHash -LiteralPath $planDestination -Algorithm SHA256).Hash
[IO.File]::WriteAllText(($planDestination+'.sha256'),"$planDigest  V19-habitual-pendiente.sql`n",[Text.UTF8Encoding]::new($false))
Write-Output "Plan preparado sin conexión ni aplicación: $planDestination"
