<#
.SYNOPSIS
    Expone el portal SEDEMED mediante un túnel rápido de Cloudflare usando Docker (cloudflared).
.DESCRIPTION
    1. Elimina public/hot para evitar que usuarios externos intenten cargar Vite desde localhost:5173.
    2. Compila los assets de producción con `npm run build` (salvo que se pase -SkipBuild y ya exista manifest.json).
    3. Inicia `php artisan serve --host=0.0.0.0 --port=<Port>` si no hay nada escuchando en ese puerto (salvo -NoServe).
    4. Levanta `cloudflare/cloudflared:latest` en Docker apuntando a `http://host.docker.internal:<Port>` y muestra el enlace público `https://*.trycloudflare.com`.
.EXAMPLE
    .\scripts\clinical\Start-CloudflareTunnel.ps1
.EXAMPLE
    .\scripts\clinical\Start-CloudflareTunnel.ps1 -SkipBuild -Port 8000
#>
param(
    [int]$Port = 8000,
    [switch]$SkipBuild,
    [switch]$NoServe
)

$ErrorActionPreference = 'Stop'
$Root = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '../..'))
$FrontendDir = Join-Path $Root 'frontend_clinica'
$HotFile = Join-Path $FrontendDir 'public/hot'
$ManifestFile = Join-Path $FrontendDir 'public/build/manifest.json'

# 1. Verificar Docker disponible
& docker info *> $null
if ($LASTEXITCODE -ne 0) {
    throw 'Docker Desktop no está ejecutándose. Ábrelo e intenta nuevamente.'
}

# 2. Quitar public/hot si quedó de Vite dev server
if (Test-Path -LiteralPath $HotFile) {
    Remove-Item -LiteralPath $HotFile -Force
    Write-Host '[SEDEMED] Se eliminó frontend_clinica/public/hot para usar los assets compilados.' -ForegroundColor Yellow
}

# 3. Compilar assets de producción si es necesario
if (-not $SkipBuild -or -not (Test-Path -LiteralPath $ManifestFile)) {
    Write-Host '[SEDEMED] Compilando assets de producción (npm run build)...' -ForegroundColor Cyan
    Push-Location $FrontendDir
    try {
        & npm run build
        if ($LASTEXITCODE -ne 0) { throw 'Falló npm run build.' }
    } finally {
        Pop-Location
    }
}

# 4. Verificar o iniciar servidor Laravel en 0.0.0.0:$Port (accesible desde Docker host.docker.internal)
$laravelProc = $null
$listening = $false
try {
    $tcp = New-Object System.Net.Sockets.TcpClient
    $async = $tcp.BeginConnect('127.0.0.1', $Port, $null, $null)
    if ($async.AsyncWaitHandle.WaitOne(500, $false) -and $tcp.Connected) {
        $listening = $true
    }
    $tcp.Close()
} catch {
    $listening = $false
}

if (-not $listening -and -not $NoServe) {
    Write-Host "[SEDEMED] Iniciando Laravel en http://0.0.0.0:$Port ..." -ForegroundColor Cyan
    $laravelProc = Start-Process -FilePath 'php' `
        -ArgumentList @('artisan', 'serve', '--host=0.0.0.0', "--port=$Port") `
        -WorkingDirectory $FrontendDir `
        -PassThru `
        -NoNewWindow

    # Esperar hasta 10s a que Laravel abra el puerto
    $ready = $false
    for ($i = 0; $i -lt 20; $i++) {
        Start-Sleep -Milliseconds 500
        if ($laravelProc.HasExited) {
            throw "php artisan serve terminó inesperadamente (código $($laravelProc.ExitCode))."
        }
        try {
            $t = New-Object System.Net.Sockets.TcpClient
            $a = $t.BeginConnect('127.0.0.1', $Port, $null, $null)
            if ($a.AsyncWaitHandle.WaitOne(300, $false) -and $t.Connected) {
                $ready = $true
                $t.Close()
                break
            }
            $t.Close()
        } catch {}
    }
    if (-not $ready) {
        throw "Laravel no respondió en el puerto $Port."
    }
} elseif ($listening) {
    Write-Host "[SEDEMED] Ya existe un servidor escuchando en el puerto $Port." -ForegroundColor Yellow
    Write-Host '          Asegúrate de que esté escuchando en 0.0.0.0 (no solo 127.0.0.1) para que Docker pueda conectarse.' -ForegroundColor Yellow
}

# 5. Limpiar contenedor previo con el mismo nombre si existiera
& docker rm -f sedemed-cloudflared *> $null

Write-Host ''
Write-Host '[SEDEMED] Iniciando túnel de Cloudflare vía Docker...' -ForegroundColor Green
Write-Host '          Copia el enlace https://*.trycloudflare.com que aparecerá abajo y compártelo.' -ForegroundColor Green
Write-Host '          (Si usas "Continuar con Google", recuerda actualizar GOOGLE_REDIRECT_URI en .env y en Google Cloud Console.)' -ForegroundColor DarkGray
Write-Host '          Presiona Ctrl+C para cerrar el túnel.' -ForegroundColor Green
Write-Host ''

try {
    & docker run --rm `
        --name sedemed-cloudflared `
        --add-host=host.docker.internal:host-gateway `
        cloudflare/cloudflared:latest `
        tunnel --no-autoupdate --url "http://host.docker.internal:$Port"
} finally {
    & docker rm -f sedemed-cloudflared *> $null
    if ($null -ne $laravelProc -and -not $laravelProc.HasExited) {
        Write-Host "`n[SEDEMED] Deteniendo servidor Laravel temporal (PID $($laravelProc.Id))..." -ForegroundColor Yellow
        Stop-Process -Id $laravelProc.Id -Force -ErrorAction SilentlyContinue
    }
}
