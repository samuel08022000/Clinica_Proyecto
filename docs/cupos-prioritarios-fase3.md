# Cupos prioritarios · Fase 3

## Flujo por rol

- **Secretaría** reutiliza la búsqueda por paciente, especialidad, médico y fecha. Con un médico concreto, el servidor distingue turnos agotados, bloqueados, vencidos, inexistentes o sin política de ampliación. El formulario conserva la información elegida y envía una solicitud con motivo administrativo. La bandeja filtra por fecha solicitada, médico y estado. El detalle muestra el intervalo autorizado, la vigencia y el resultado de confirmar o reprogramar. La campana de decisiones convive con la de derivaciones.
- **Médico** recibe solicitudes pendientes de su propia agenda. La bandeja conserva todos los estados. El detalle muestra la franja solicitada, los turnos ordinarios, bloqueos y política. Los intervalos se proponen desde PostgreSQL y se revalidan al autorizar. El rechazo admite una alternativa informativa. La cita vinculada se distingue en la agenda por su tipo de cupo.
- **Administración** configura la política y gestiona preventivos desde Agendas y horarios. La lista solo ofrece protección para intervalos libres y liberación cuando la política y las autorizaciones vigentes lo permiten. El resumen cuenta los estados reales y las solicitudes con citas vinculadas por tipo. Los indicadores de capacidad ordinaria y teoría de colas conservan su cálculo.
- **Paciente** recibe la cita por el flujo existente y la consulta en próximas citas, historial y detalle. Conserva correo, QR, cancelación y reprogramación ordinaria. La consulta del paciente se limita a la información habitual de su cita.

Las pantallas usan los layouts de cada rol y los componentes `workspace`, `x-admin.heading`, `x-admin.field`, `x-admin.form`, `x-admin.button`, `x-admin.table`, `x-admin.badge`, `x-admin.empty` y `x-admin.notice`. `x-admin.form` reutiliza el diálogo de confirmación, el indicador de envío y la prevención de envíos repetidos. El sondeo de avisos se ejecuta en `clinical-live.js` de forma secuencial y cada ocho segundos. Recuperar visibilidad o conexión solicita una actualización. El sondeo de derivaciones conserva la sesión de solo lectura, igual que los dos endpoints de avisos de cupos.

## Rutas y contrato

Se reutilizan las 17 rutas, sus métodos HTTP y los permisos documentados en la Fase 2. Los GET de bandeja, detalle y configuración muestran Blade con `Accept: text/html`. Las operaciones recibidas desde formularios HTML redirigen a la vista correspondiente con el resultado o el error. Los consumidores JSON conservan `data` y los códigos de estado. Con la interfaz habilitada, los dos GET `/cupos/avisos` añaden `meta.total` y `meta.claves` a la respuesta paginada para contar y detectar cambios más allá de la primera página. La clave de aviso combina el código de solicitud y el estado efectivo.

| Panel | GET | Escrituras |
| --- | --- | --- |
| Secretaría | `/secretaria/cupos`, `/secretaria/cupos/avisos`, `/secretaria/cupos/{solicitud}` | `POST /secretaria/cupos`, `POST /secretaria/cupos/{solicitud}/cancelar`, `POST /secretaria/cupos/{solicitud}/confirmar` |
| Médico | `/medico/cupos`, `/medico/cupos/avisos`, `/medico/cupos/{solicitud}` | `POST /medico/cupos/{solicitud}/autorizar`, `POST /medico/cupos/{solicitud}/rechazar` |
| Administración | `/administracion/cupos`, `/administracion/cupos/{solicitud}`, `/administracion/cupos/medicos/{medico}/configuracion` | `PUT /administracion/cupos/medicos/{medico}/politica`, `POST /administracion/cupos/medicos/{medico}/vencimientos`, `PUT /administracion/cupos/preventivos/{slot}` |

Las rutas de búsqueda, agenda, detalle de cita, acceso del paciente y check-in se usan sin nuevas rutas. `CupoRequest` descompone las selecciones del formulario en los campos que valida el contrato existente. Los códigos de paciente, médico, especialidad e intervalo de la confirmación provienen de la autorización ya registrada.

## Archivos de esta fase

| Estado | Rutas desde la raíz del repositorio |
| --- | --- |
| Nuevos | `database_clinica/upgrade/V17__consultas_paneles_cupos.sql`, `docs/cupos-prioritarios-fase3.md`, `frontend_clinica/resources/css/cupos.css`, `frontend_clinica/resources/js/cupo-notices.js` |
| Vistas nuevas | `frontend_clinica/resources/views/cupos/bell.blade.php`, `frontend_clinica/resources/views/cupos/configuration.blade.php`, `frontend_clinica/resources/views/cupos/index.blade.php`, `frontend_clinica/resources/views/cupos/reservation.blade.php`, `frontend_clinica/resources/views/cupos/shell.blade.php`, `frontend_clinica/resources/views/cupos/show.blade.php`, `frontend_clinica/resources/views/cupos/unavailable.blade.php` |
| Backend integrado | `frontend_clinica/app/Exceptions/ClinicalOperationException.php`, `frontend_clinica/app/Http/Controllers/CupoController.php`, `frontend_clinica/app/Http/Controllers/Medico/AgendaController.php`, `frontend_clinica/app/Http/Controllers/Secretaria/ReservaController.php`, `frontend_clinica/app/Http/Middleware/AdministrativeResponses.php`, `frontend_clinica/app/Http/Middleware/ReceptionResponses.php`, `frontend_clinica/app/Http/Requests/CupoRequest.php`, `frontend_clinica/app/Services/Clinical/CupoService.php`, `frontend_clinica/config/clinic.php` |
| Vistas integradas | `frontend_clinica/resources/views/administracion/agendas/index.blade.php`, `frontend_clinica/resources/views/administracion/partials/navigation.blade.php`, `frontend_clinica/resources/views/layouts/medico.blade.php`, `frontend_clinica/resources/views/layouts/secretaria.blade.php`, `frontend_clinica/resources/views/medico/partials/appointments-table.blade.php`, `frontend_clinica/resources/views/medico/partials/navigation.blade.php`, `frontend_clinica/resources/views/secretaria/partials/navigation.blade.php`, `frontend_clinica/resources/views/secretaria/reservas/create.blade.php` |
| Assets y pruebas integrados | `frontend_clinica/resources/css/app.css`, `frontend_clinica/resources/js/clinical-live.js`, `frontend_clinica/tests/Postgres/ClinicalInfrastructureTest.php`, `frontend_clinica/tests/Postgres/CuposPrioritariosTest.php`, `frontend_clinica/tests/Unit/ClinicalLive.test.mjs` |

## Esquema y despliegue coordinado

V16 se conserva byte por byte. V17 añade cuatro funciones de lectura en el esquema `cupos`. Tres son invocables por `clinica_app` y la cuarta es interna. No crea tablas, columnas, índices ni triggers. No cambia escrituras, exclusiones, claves foráneas, estados de cita ni `slots_agenda.cod_hor NOT NULL`. La proyección de candidatos filtra duración, agenda semanal, pausas, límites, bloqueos, citas, protección y vigencia. La autorización y confirmación conservan la validación de V16 bajo bloqueo. Si la agenda cambia entre la lectura y la decisión, la escritura puede devolver conflicto y el detalle se vuelve a consultar.

1. Mantén `CLINIC_PRIORITY_SLOTS_ENABLED=false` durante la preparación. Los paneles ordinarios siguen disponibles. En una base sin V16, las pantallas de cupos muestran indisponibilidad y sus operaciones JSON responden `503`.
2. Después de aprobar el despliegue, crea un respaldo privado completo y pruébalo en una base separada. Confirma que están instaladas las actualizaciones hasta V15. Ensaya V16 y después V17 en esa copia con `psql -X -v ON_ERROR_STOP=1 -f RUTA_DEL_ARCHIVO_SQL`. Revisa la guía de recuperación de la Fase 2 antes de ejecutar las actualizaciones en el destino aprobado.
3. Despliega los archivos Laravel y los assets de `npm run build`. Verifica ambos scripts SQL en el destino aprobado antes de activar `CLINIC_PRIORITY_SLOTS_ENABLED=true`. Reconstruye la caché de configuración si el entorno la usa. Configura las políticas explícitamente por médico.
4. Si aparece un problema, vuelve a `CLINIC_PRIORITY_SLOTS_ENABLED=false` y conserva el estado de PostgreSQL. Las rutas JSON de Fase 2 con V16 instalado mantienen su contrato. Sigue la recuperación documentada para cualquier corrección de la base.

## Validación manual antes de aprobar

La suite final pasó 482 de 482 pruebas de Laravel, 87 de 87 de PostgreSQL y 12 de 12 de JavaScript. El punto de referencia validado en Fase 2 fue 482, 84 y 11 respectivamente. La compilación de Vite completó con un aviso sobre `fontaine`, un paquete opcional para optimizar fuentes de respaldo.

En Chrome se usaron sesiones separadas de Administración, Secretaría, Médico y Paciente con datos sintéticos. Se guardó una política, se protegió un preventivo y se recorrió la solicitud extraordinaria hasta la cita con QR en Paciente. Los avisos llegaron sin recargar. Durante la decisión se conservó el foco y el valor de la entrada QR con la cámara simulada activa. Se revisaron escritorio a 1440 px y móvil a 390 px, incluidas campanas, tablas, formularios, agenda, diálogo e indicadores. Una copia adicional sin V16 devolvió `503` para cupos y conservó los flujos de check-in y derivaciones. El cotejo de 386 definiciones de columnas, restricciones y triggers de `public` coincidió antes y después de V16 y V17.

- Recorre una solicitud extraordinaria y una preventiva desde dos cuentas de Secretaría y una cuenta médica. Comprueba el vencimiento, una decisión con alternativa y un bloqueo posterior a la autorización.
- Confirma una cita con un buzón de pruebas y registra la llegada mediante el lector QR físico. Comprueba que el panel del paciente conserve su historial, QR y notificaciones, y que la agenda médica mantenga el flujo de atención.
- Verifica en teléfono y escritorio los avisos de derivaciones y cupos con un formulario abierto, y confirma que los intervalos y los indicadores coincidan con los datos de prueba.
