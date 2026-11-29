# Auditoría y despliegue de cupos prioritarios · Fase 4

## Destino identificado

La aplicación Laravel usa `clinica_laravel` en `clinica-laravel-fase1-pg16`, PostgreSQL 16.15, zona `America/La_Paz`, puerto local `35443` y volumen `clinica_laravel_fase1_pg16_data`. `Common.ps1` verifica el contenedor, etiqueta, volumen y puerto. `Backup-Habitual.ps1` y `Test-HabitualBackup.ps1` corresponden al volumen histórico de PostgreSQL 15. Para este destino se usa un respaldo lógico completo de PostgreSQL 16.

La consulta de catálogo de solo lectura encontró B9, V10 y R en `public.flyway_schema_history`. Las versiones V11–V15 se administran por `Apply-Notifications-Migration.ps1`. Las definiciones de catálogo de reprogramación, inicio de atención y eventos de cita coinciden respectivamente con V11, V14 y V15. El esquema `cupos` está ausente en la base habitual.

## Cambios y estado de la auditoría

- V16 reemplaza `public.reservar_cita`, `public.reprogramar_cita`, `public.validar_cita` y `public.serializar_reserva_agenda` con sus firmas existentes, y adapta `public.v_agenda_disponibilidad`. V17 añade `cupos.bandeja_panel`, `cupos.agenda_panel`, `cupos.etiquetas_panel` y `cupos.opciones_extra_panel`. V16 y V17 conservan exactamente los archivos de la fase anterior.
- El ensayo sobre una copia representativa pasó de **24 a 27 tablas**. Se conservaron claves primarias y foráneas, restricciones `CHECK`, exclusiones GiST, `slots_agenda.cod_hor NOT NULL`, su FK, triggers e índices previos. Coincidieron 600 entradas del catálogo público cotejado y el hash del volcado de datos de `public` con una muestra sintética. El rol `clinica_app` conserva cero privilegios directos sobre las tres tablas de `cupos` y carece de `INSERT` directo en `citas`.
- **V18** integra la materialización periódica de vencimientos. Trabaja sobre autorizaciones vencidas, serializa por médico y conserva la auditoría. La vigencia sigue siendo efectiva en PostgreSQL aunque el scheduler esté detenido. Un preventivo solo se libera mediante la operación administrativa permitida por la política. Su protección se limita al intervalo fechado y se conserva su historial. Las funciones `SECURITY DEFINER` de `cupos` fijan `pg_catalog, public, pg_temp`. `PUBLIC` carece de ejecución y de permiso de creación en `public`.
- La bandera pausa la creación de solicitudes, nuevas autorizaciones, cambios de política y nuevas protecciones, incluidos los endpoints JSON. Las rutas de gestión que ya existen siguen permitiendo consultar y cerrar solicitudes, completar autorizaciones vigentes, registrar vencimientos y liberar preventivos según política. Durante una pausa, se accede a la gestión por `/secretaria/cupos`, `/medico/cupos` y `/administracion/cupos`. Las citas ya confirmadas mantienen su flujo ordinario de consulta, check-in, atención y reprogramación.
- La gestión comprueba las tres funciones de lectura públicas para el rol técnico y la función de confirmación de V16. La activación de altas y de campanas exige además V18. Con V16 sola o sin ambas versiones, las pantallas de cupos muestran indisponibilidad y las altas quedan bloqueadas. Las rutas ordinarias y las derivaciones conservan sus propias comprobaciones.
- El indicador administrativo de cupos utilizados cuenta solicitudes con cita vinculada. La teoría de colas conserva una base de capacidad por horario semanal y bloqueos. Una ampliación no se suma como un segundo horario ordinario. El sondeo conserva el coordinador y los ocho segundos de la Fase 3.

### Cotejo específico de V18

`cupos.expirar_vencidas()` toma una sola hora de corte, recorre en orden los médicos con autorizaciones vencidas, bloquea cada agenda con el mismo mecanismo de las reservas y revalida estado y vencimiento al actualizar. Devuelve el número de cambios. Una segunda ejecución sobre el mismo estado devuelve cero. Las transiciones pasan por los triggers existentes y dejan una entrada en `bitacora`. La función exige una conexión de servicio sin actor clínico y conserva la protección de los preventivos.

El cotejo directo de V17 con V18 coincidió en **638 entradas** de relaciones, restricciones, triggers, cuerpos de funciones y permisos preexistentes. V18 agrega **una función**, concede ejecución a `clinica_app` y la revoca para `PUBLIC`. Las 19 funciones `SECURITY DEFINER` de `cupos`, incluida la nueva, tienen `pg_catalog, public, pg_temp` como ruta de búsqueda. Se conservaron los 32 triggers públicos y los cuatro de cupos, el permiso de escritura restringido y el total de **27 tablas**. Las tres tablas agregadas pertenecen a V16. V17 y V18 agregan cero tablas.

### Pruebas y verificación operativa

- El resultado completo de la ejecución previa fue **482/482 Laravel** y **94/94 PostgreSQL**, sin omisiones. La suite real incluyó las ocho carreras de concurrencia solicitadas, la comprobación de D+14 y de los límites de fecha clínica, la cita extraordinaria atendida por el flujo QR y la repetición de confirmación. Se ejercitó la caída del transporte y el reintento simulado de correo. El QR, la cita y los recordatorios se conservaron.
- En Chrome se verificaron los cuatro roles con sesiones separadas, a 1440 y 390 px. Secretaría mantuvo búsqueda, reserva, avisos, confirmación y check-in. Médico recibió su solicitud y autorizó desde la agenda. Administración guardó una política, protegió un preventivo y revisó sus indicadores. Paciente consultó la cita y el QR sin acceso a los motivos internos. Se comprobó la conservación del foco, la entrada QR y una cámara simulada durante el sondeo. Los escenarios con base previa, V16 sola, V16 y V17 sin V18, esquema completo y pausa posterior a la confirmación se ejecutaron con bases sintéticas. Las capturas locales están en `.local/clinical-phase1/fase4-preview`.
- `schedule:list` muestra el mantenimiento de cupos cada cinco minutos. Se ejecutó dos veces el evento registrado `schedule:test --name="clinical:maintenance cupos"` en la copia aislada, con la bandera apagada. La autorización pasó de `Autorizada` a `Expirada`, se mantuvo el preventivo y quedó exactamente un evento de auditoría. El cron o `schedule:work` del entorno habitual queda pendiente de la activación aprobada.
- La prueba de caché conservó el valor `false` tras cambiar la variable a `true`. Después de `config:clear`, Laravel leyó `true`. Se usó una ruta de caché aislada. El `.env` habitual se conservó y `.env.example` incluye la bandera en `false`.
- Vite compiló los assets y emitió el aviso conocido por `fontaine`. El plugin omite la optimización de la tipografía de respaldo cuando falta ese paquete y conserva los archivos de Instrument Sans en el build. Se conservaron las dependencias.

En la reanudación, el contenedor habitual ya estaba activo en `35443`. Se conservó ese servicio y se volvió a levantar el clúster aislado en `35444`. El arnés de PostgreSQL admite `CLINICAL_PG_TEST_PORT` y exige que el host, el puerto y el nombre de la conexión coincidan con el destino de pruebas. Las conexiones de escritura comprueban el marcador `laravel-phase1-isolated`. La repetición nocturna detectó un turno de respaldo sintético que quedaba fuera de su horario semanal. La prueba de punta a punta pasó al usar un turno generado por la agenda, y el caso extraordinario puede usar una franja sintética más corta hasta el cierre del día. La repetición dirigida de ambos casos pasó **2/2**, con 146 aserciones.

Para usar este puerto en una repetición local, definir en PowerShell `CLINICAL_PG_TEST_PORT=35444` y `CLINICAL_DB_PORT=35444` como variables de entorno del proceso. El puerto predeterminado del arnés continúa siendo `35443`. El nombre `clinica_laravel_phase1_tests`, las credenciales y el marcador de la base de pruebas son obligatorios.

| Verificación final | Referencia de Fase 3 | Resultado de la reanudación |
| --- | --- | --- |
| Laravel | 482/482 | **482/482**, 3 727 aserciones |
| PostgreSQL aislado | 87/87 | **94/94**, 2 257 aserciones, sin pruebas omitidas |
| JavaScript | 12/12 | **12/12** |
| `npm run build` | Aprobado | **Aprobado**, aviso opcional de `fontaine` |
| `git diff --check` | Sin incidencias | **Sin incidencias** |

La base habitual `clinica_laravel` permaneció en servicio durante la reanudación. Una consulta de solo lectura confirmó PostgreSQL 16.15, 24 tablas en `public` y ausencia del esquema `cupos`. La configuración habitual y las migraciones pendientes quedaron intactas. Al cierre se detuvo únicamente el clúster aislado de esta auditoría.

## Procedimiento para Windows y PowerShell 7

Ejecutar desde la raíz del repositorio y únicamente después de que el responsable apruebe el destino. Mantener `CLINIC_PRIORITY_SLOTS_ENABLED=false` en el proceso de la aplicación durante la actualización. Liberar el puerto `35443` si un ensayo local lo está usando. El respaldo de esta auditoría se guardó en `.local/clinical-phase1/backups`, que se excluye de Git. Antes del despliegue se debe crear otro respaldo completo con el estado vigente.

### 1. Verificar y respaldar

```powershell
& ./scripts/clinical/Start-Database.ps1
& ./scripts/clinical/Apply-PrioritySlots-Migrations.ps1

. ./scripts/clinical/Common.ps1
Assert-ClinicalContainer
$clinical = Get-ClinicalState
$pg = 'C:/Program Files/PostgreSQL/16/bin'
$backupDir = Join-Path $ClinicalPrivate 'backups'
New-Item -ItemType Directory -Force -Path $backupDir | Out-Null
$stamp = Get-Date -Format 'yyyyMMdd-HHmmss-fff'
$archive = Join-Path $backupDir "clinica-laravel-pg16-completo-$stamp.dump"
if (Test-Path -LiteralPath $archive) { throw 'El respaldo ya existe.' }

$previousPassword = $env:PGPASSWORD
$previousOptions = $env:PGOPTIONS
try {
    $env:PGPASSWORD = (Get-Content -LiteralPath (Join-Path $ClinicalPrivate 'bootstrap-password.txt') -Raw).Trim()
    $env:PGOPTIONS = '-c default_transaction_read_only=on'
    & "$pg/pg_dump.exe" -h $clinical.host -p $clinical.port -U clinica_bootstrap -d $clinical.database -Fc -f $archive
    if ($LASTEXITCODE) { throw 'Falló pg_dump.' }
    $toc = & "$pg/pg_restore.exe" --list $archive
    if ($LASTEXITCODE -or !($toc | Select-String ' TABLE DATA ')) { throw 'El archivo no es un respaldo completo legible.' }
    & "$pg/pg_restore.exe" --exit-on-error --file=NUL $archive
    if ($LASTEXITCODE) { throw 'Falló la lectura completa del archivo.' }
    "$((Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash)  $(Split-Path -Leaf $archive)" |
        Set-Content -LiteralPath ($archive + '.sha256') -Encoding utf8
} finally {
    $env:PGPASSWORD = $previousPassword
    $env:PGOPTIONS = $previousOptions
}
```

Los archivos completos contienen información clínica y deben permanecer bajo permisos privados. `pg_restore --list` comprueba el catálogo y `--file=NUL` comprueba la lectura del archivo completo. La recuperación ensayada restaura un archivo de **esquema y datos sintéticos** en una base aislada nueva. Para una recuperación operativa autorizada, el procedimiento es restaurar el respaldo real en una base paralela con acceso restringido y verificar sus datos antes de decidir un cambio de conexión. Mantener la base anterior y reconciliar operaciones registradas después del respaldo. El formato completo permite conservar triggers y restricciones durante la recuperación sin deshabilitarlos.

El respaldo habitual creado en esta auditoría fue `clinica-laravel-pg16-fase4-completo-20261126-130221.dump`, con 240 163 bytes, 24 entradas `TABLE DATA` y SHA-256 `479192D11D0B6A6E045D0D5989C925C32D74C262B809E9367A258A1009E073A5`. El archivo, su comprobante y la copia de esquema quedaron con permisos para la cuenta local y `SYSTEM`. El contenido del respaldo habitual se verificó por lectura y nunca se cargó como datos de pruebas.

Para repetir el ensayo de recuperación, usar un puerto de PostgreSQL 16 aislado, con los roles del proyecto creados de antemano y los datos de acceso de esa instancia en el proceso. Crear una base vacía con nombre exclusivo y restaurar el respaldo sintético completo:

```powershell
$qaPort = 35444
$qaDatabase = 'clinica_fase4_recuperacion_' + (Get-Date -Format 'yyyyMMddHHmmss')
$qaConnection = @('-h', '127.0.0.1', '-p', "$qaPort", '-U', 'clinica_bootstrap')
# $syntheticArchive apunta al respaldo completo que se generó en la instancia de pruebas.
& "$pg/createdb.exe" @qaConnection -O clinica_owner $qaDatabase
if ($LASTEXITCODE) { throw 'No se creó la base vacía de recuperación.' }
& "$pg/pg_restore.exe" @qaConnection --exit-on-error -d $qaDatabase $syntheticArchive
if ($LASTEXITCODE) { throw 'Falló la restauración aislada.' }
& "$pg/psql.exe" -X @qaConnection -d $qaDatabase -v ON_ERROR_STOP=1 -c 'SELECT current_database(), count(*) FROM public.citas;'
```

El cotejo posterior al ensayo se hace con recuentos, restricciones y hashes del volcado de datos. Verificar previamente el servidor, la base y el hash del respaldo operativo si se autoriza una recuperación real. Mantener la aplicación conectada al destino anterior hasta aprobar el cambio.

### 2. Ensayar y aplicar

La instalación base sigue usando `Install-Schema.ps1`. El plan de cupos usa el mecanismo incremental PowerShell, `docker exec` y `psql -X -v ON_ERROR_STOP=1`. `Apply-PrioritySlots-Migrations.ps1 -PlanSql` emite el SQL para un destino aislado. En el ensayo V16, V17 y V18 se aplicaron en ese orden dentro de una transacción. Las tres versiones y sus SHA-256 se registraron en el comentario de `cupos`, sin alterar el historial Flyway heredado. El bloqueo transaccional serializa aplicaciones concurrentes. Una repetición valida el registro y el esquema. Un esquema parcial preexistente o un registro diferente requiere diagnóstico en una copia antes de continuar.

```powershell
# Después de validar el respaldo y autorizar expresamente la base principal
& ./scripts/clinical/Apply-PrioritySlots-Migrations.ps1 -Apply -ApprovedMain
& ./scripts/clinical/Apply-PrioritySlots-Migrations.ps1
& ./scripts/clinical/Invoke-Laravel.ps1 artisan clinical:check
```

Para una base de pruebas preparada hasta V15 dentro del contenedor del proyecto, usar `-Apply -TestDatabase` e inspeccionar con `-TestDatabase`. `Verify-Database.ps1` comprueba un esquema histórico de Fase 1 y exige cero usuarios. Para este cambio, usar la verificación del script de cupos y `clinical:check`, que comprueba la conexión de ejecución. Si una ejecución falla antes de confirmar, PostgreSQL revierte la transacción completa. Después de confirmar, cualquier recuperación debe preservar autorizaciones, cupos protegidos y citas vinculadas, conforme al procedimiento de Fase 2.

### 3. Activar Laravel y sus tareas

```powershell
Push-Location frontend_clinica
try {
    npm run build
    if ($LASTEXITCODE) { throw 'Falló la compilación.' }
    php artisan config:clear
} finally { Pop-Location }

# En cada consola que levante la aplicación o el scheduler tras aprobar la activación
$env:CLINIC_PRIORITY_SLOTS_ENABLED = 'true'
& ./scripts/clinical/Invoke-Laravel.ps1 artisan clinical:notifications --check
& ./scripts/clinical/Invoke-Laravel.ps1 artisan schedule:list
```

Iniciar en consolas separadas desde la raíz:

```powershell
# Servidor web local
& ./scripts/clinical/Invoke-Laravel.ps1 artisan serve --host=127.0.0.1

# Scheduler local, una sola instancia
& ./scripts/clinical/Invoke-Laravel.ps1 artisan schedule:work
```

En Windows, una alternativa a `schedule:work` es programar `artisan schedule:run` cada minuto mediante el Programador de tareas y el mismo entorno Laravel. La configuración cacheada conserva el valor anterior hasta `php artisan config:clear` y el reinicio de los procesos. El lanzador local `Invoke-Laravel.ps1` exige configuración sin caché. Si otro despliegue usa `config:cache`, reconstruirla con la bandera y conexión correctas antes de reiniciar servicios.

El scheduler genera slots a las 00:00 de `America/La_Paz`, procesa recepción y vencimientos cada cinco minutos y procesa notificaciones cada minuto. `clinical:maintenance cupos` permite ejecutar el mantenimiento de vencimientos en el destino verificado. El reintento individual de correo se consulta con `clinical:notifications --appointment=CIT... --inspect` y se solicita omitiendo `--inspect`. Un fallo de correo conserva la cita y el QR. `--check` valida configuración y extensiones, con la entrega real pendiente de un buzón de prueba. El módulo usa la outbox existente y no requiere un worker adicional para cupos.

## Validación manual final

- Probar con un buzón expresamente autorizado y el lector QR físico. Verificar un correo, una cita y un check-in. El ensayo automatizado usa datos ficticios y transporte simulado.
- Repetir un caso con dos cuentas de Secretaría, autorización cercana a vencer y bloqueo administrativo posterior. Probar los formularios y campanas en un teléfono real.
- Revisar las políticas explícitas para cada médico antes de activar. Los cupos son para citas prioritarias no emergentes. Una emergencia médica real sigue el circuito de atención de emergencia.

## Inventario para Git

El conjunto local revisado contiene 64 archivos entre las fases de derivaciones y cupos. Las rutas son relativas a la raíz del repositorio. Se conservaron los 51 archivos locales registrados al comienzo de la Fase 4. V16 y V17 coinciden con sus hashes anteriores. `main` y `origin/main` apuntan a `a69a64c`, el índice está vacío y los cambios siguen locales. Los respaldos, credenciales, capturas, configuraciones privadas y archivos de ejecución permanecen en las rutas ignoradas.

**Migraciones, procedimiento e informes**

- `database_clinica/upgrade/V16__cupos_prioritarios.sql`
- `database_clinica/upgrade/V17__consultas_paneles_cupos.sql`
- `database_clinica/upgrade/V18__mantenimiento_cupos.sql`
- `docs/cupos-prioritarios-fase2.md`
- `docs/cupos-prioritarios-fase3.md`
- `docs/cupos-prioritarios-fase4.md`
- `scripts/clinical/Apply-PrioritySlots-Migrations.ps1`

**Configuración y backend Laravel**

- `frontend_clinica/.env.example`
- `frontend_clinica/app/Console/Commands/ClinicalMaintenance.php`
- `frontend_clinica/app/Exceptions/ClinicalOperationException.php`
- `frontend_clinica/app/Http/Controllers/CupoController.php`
- `frontend_clinica/app/Http/Controllers/Medico/AgendaController.php`
- `frontend_clinica/app/Http/Controllers/Secretaria/DashboardController.php`
- `frontend_clinica/app/Http/Controllers/Secretaria/DerivacionController.php`
- `frontend_clinica/app/Http/Controllers/Secretaria/ReservaController.php`
- `frontend_clinica/app/Http/Middleware/AdministrativeResponses.php`
- `frontend_clinica/app/Http/Middleware/ReceptionResponses.php`
- `frontend_clinica/app/Http/Middleware/StartClinicalSession.php`
- `frontend_clinica/app/Http/Requests/CupoRequest.php`
- `frontend_clinica/app/Services/Clinical/ClinicalMaintenanceService.php`
- `frontend_clinica/app/Services/Clinical/CupoService.php`
- `frontend_clinica/app/Services/Reception/ReceptionService.php`
- `frontend_clinica/bootstrap/app.php`
- `frontend_clinica/config/clinic.php`
- `frontend_clinica/routes/console.php`
- `frontend_clinica/routes/web.php`

**Assets**

- `frontend_clinica/resources/css/app.css`
- `frontend_clinica/resources/css/cupos.css`
- `frontend_clinica/resources/css/secretaria.css`
- `frontend_clinica/resources/js/clinical-live.js`
- `frontend_clinica/resources/js/cupo-notices.js`
- `frontend_clinica/resources/js/referral-notices.js`

**Vistas**

- `frontend_clinica/resources/views/administracion/agendas/index.blade.php`
- `frontend_clinica/resources/views/administracion/partials/navigation.blade.php`
- `frontend_clinica/resources/views/components/workspace.blade.php`
- `frontend_clinica/resources/views/cupos/bell.blade.php`
- `frontend_clinica/resources/views/cupos/configuration.blade.php`
- `frontend_clinica/resources/views/cupos/index.blade.php`
- `frontend_clinica/resources/views/cupos/reservation.blade.php`
- `frontend_clinica/resources/views/cupos/shell.blade.php`
- `frontend_clinica/resources/views/cupos/show.blade.php`
- `frontend_clinica/resources/views/cupos/unavailable.blade.php`
- `frontend_clinica/resources/views/layouts/medico.blade.php`
- `frontend_clinica/resources/views/layouts/secretaria.blade.php`
- `frontend_clinica/resources/views/medico/partials/appointments-table.blade.php`
- `frontend_clinica/resources/views/medico/partials/navigation.blade.php`
- `frontend_clinica/resources/views/secretaria/dashboard.blade.php`
- `frontend_clinica/resources/views/secretaria/partials/navigation.blade.php`
- `frontend_clinica/resources/views/secretaria/partials/referral-bell.blade.php`
- `frontend_clinica/resources/views/secretaria/partials/referral-notices.blade.php`
- `frontend_clinica/resources/views/secretaria/reservas/create.blade.php`

**Pruebas**

- `frontend_clinica/tests/Feature/SecretariaPanelTest.php`
- `frontend_clinica/tests/Postgres/AdministrationReceptionMigrationTest.php`
- `frontend_clinica/tests/Postgres/AuthenticationMigrationTest.php`
- `frontend_clinica/tests/Postgres/BitacoraQueryTest.php`
- `frontend_clinica/tests/Postgres/ClinicalInfrastructureTest.php`
- `frontend_clinica/tests/Postgres/CuposPrioritariosTest.php`
- `frontend_clinica/tests/Postgres/DashboardMetricsTest.php`
- `frontend_clinica/tests/Postgres/EndToEndClinicWorkflowTest.php`
- `frontend_clinica/tests/Postgres/MedicoMigrationTest.php`
- `frontend_clinica/tests/Postgres/PatientBackendMigrationTest.php`
- `frontend_clinica/tests/Support/ConcurrentMedicalWorker.php`
- `frontend_clinica/tests/TestCase.php`
- `frontend_clinica/tests/Unit/ClinicalLive.test.mjs`
