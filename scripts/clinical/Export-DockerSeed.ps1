[CmdletBinding()]
param(
    [string]$SourceContainer = 'clinica-laravel-fase1-pg16',
    [string]$Database = 'clinica_laravel',
    [string]$OutputPath = ''
)

$ErrorActionPreference = 'Stop'

if ([string]::IsNullOrWhiteSpace($OutputPath)) {
    $repoRoot = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '../..'))
    $OutputPath = Join-Path $repoRoot 'docker/postgres/seed/clinica_dump.sql'
}

$running = & docker inspect -f '{{.State.Running}}' $SourceContainer 2>$null
if ($LASTEXITCODE -ne 0 -or $running -ne 'true') {
    throw "El contenedor origen '$SourceContainer' no está en ejecución. Inícialo primero con scripts/clinical/Start-Database.ps1."
}

$outputDir = Split-Path -Parent $OutputPath
if (!(Test-Path -LiteralPath $outputDir)) {
    New-Item -ItemType Directory -Path $outputDir -Force | Out-Null
}

Write-Host "Exportando respaldo limpio de '$Database' desde '$SourceContainer'..." -ForegroundColor Cyan

# Ejecutar pg_dump dentro del contenedor y escribir UTF-8 puro (sin BOM ni CRLF)
$tempInContainer = '/tmp/sedemed_docker_seed.sql'
& docker exec $SourceContainer pg_dump -U clinica_bootstrap -d $Database --no-tablespaces --encoding=UTF8 -f $tempInContainer
if ($LASTEXITCODE -ne 0) {
    throw 'pg_dump falló al exportar la base de datos.'
}

try {
    & docker cp "${SourceContainer}:${tempInContainer}" $OutputPath
    if ($LASTEXITCODE -ne 0) {
        throw 'No se pudo copiar el archivo SQL exportado desde el contenedor.'
    }
} finally {
    & docker exec $SourceContainer rm -f $tempInContainer 2>$null | Out-Null
}

$sizeKb = [Math]::Round((Get-Item -LiteralPath $OutputPath).Length / 1KB, 1)
Write-Host "Respaldo listo en: $OutputPath ($sizeKb KB)" -ForegroundColor Green
Write-Host "Nota: este archivo está en .gitignore para evitar subir datos reales a GitHub." -ForegroundColor Yellow
