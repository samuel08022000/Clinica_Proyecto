param([switch]$PlanSql,[string]$Container='clinica-queues-fase2-pg16')
$ErrorActionPreference='Stop'
$queueRoot=[IO.Path]::GetFullPath((Join-Path $PSScriptRoot '../..'))
$queueSql=[IO.File]::ReadAllText((Join-Path $queueRoot 'database_clinica/upgrade/V19__exclusividad_atencion_medica.sql'))
if($PlanSql){Write-Output $queueSql;return}
$queueInfo=@((& docker inspect $Container | ConvertFrom-Json))[0]
if($queueInfo.Config.Image -ne 'postgres:16-alpine' -or $queueInfo.HostConfig.PortBindings.'5432/tcp'[0].HostIp -ne '127.0.0.1' -or $queueInfo.HostConfig.PortBindings.'5432/tcp'[0].HostPort -ne '35444'){throw 'Se admite exclusivamente el PostgreSQL aislado en 127.0.0.1:35444.'}
$queueDatabase='clinica_laravel_phase1_tests'
$queueMarker=& docker exec $Container psql -X -U clinica_bootstrap -d $queueDatabase -Atc "SELECT shobj_description(oid,'pg_database') FROM pg_database WHERE datname=current_database()"
if($LASTEXITCODE -ne 0 -or $queueMarker -ne 'laravel-phase1-isolated'){throw 'Marcador de aislamiento incorrecto.'}
# No reemplazar una función ajena: aceptar únicamente V14 o esta V19.
$queueV14=[IO.File]::ReadAllText((Join-Path $queueRoot 'database_clinica/upgrade/V14__inicio_real_atencion.sql'))
$queueKnown=foreach($source in @($queueV14,$queueSql)){
    $body=[regex]::Match($source,'CREATE OR REPLACE FUNCTION public\.iniciar_atencion_cita\(.*?AS \$\$(.*?)\$\$;','Singleline').Groups[1].Value.Replace([string][char]13,'')
    if(!$body){throw 'No se encontró el cuerpo SQL versionado.'}
    [BitConverter]::ToString([Security.Cryptography.MD5]::Create().ComputeHash([Text.Encoding]::UTF8.GetBytes($body))).Replace('-', '').ToLowerInvariant()
}
$queueActual=& docker exec $Container psql -X -U clinica_bootstrap -d $queueDatabase -Atc "SELECT md5(replace(prosrc,chr(13),'')) FROM pg_proc WHERE oid='public.iniciar_atencion_cita(text,text)'::regprocedure"
if($LASTEXITCODE -ne 0 -or $queueActual -notin $queueKnown){throw 'La función de inicio tiene una definición ajena; no se reemplaza.'}
$queueDigest=[BitConverter]::ToString([Security.Cryptography.SHA256]::Create().ComputeHash([Text.Encoding]::UTF8.GetBytes($queueSql.Replace("`r`n","`n")))).Replace('-', '').ToLowerInvariant()
$queueSql=$queueSql -replace 'COMMIT;\s*\z',"COMMENT ON INDEX public.uq_citas_medico_atencion_abierta IS 'clinical-upgrades V19__exclusividad_atencion_medica.sql=$queueDigest';`nCOMMIT;"
$prevPref=$ErrorActionPreference; $ErrorActionPreference='Continue'
$queueAnswer=$queueSql | & docker exec -i $Container psql -X -q -U clinica_bootstrap -d $queueDatabase -v ON_ERROR_STOP=1 -At 2>&1
$ErrorActionPreference=$prevPref
if($LASTEXITCODE -ne 0){throw "V19 no se instaló. Si existen atenciones incompatibles, deben conservarse y revisarse. $queueAnswer"}
Write-Output 'V19 instalada exclusivamente en PostgreSQL aislado; tablas y registros conservados.'
