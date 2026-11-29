# Cupos extraordinarios y preventivos · Fase 2

## Comportamiento y compatibilidad

Secretaría registra una solicitud administrativa en la franja de agenda saturada o sobre un preventivo libre. Una cuenta activa de Secretaría tiene el mismo ámbito central de recepción que para las reservas ordinarias. Cada médico decide únicamente en su propia agenda. Administración configura la política por médico, protege o libera preventivos y registra vencimientos. Paciente conserva el flujo ordinario y recibe la cita confirmada por los canales existentes.

La solicitud empieza `Pendiente`. Puede pasar a `Autorizada`, `Rechazada` o `Cancelada`. Una autorización puede pasar a `Agendada`, `Expirada` o `Cancelada`. La alternativa se guarda con el rechazo y deja libre la agenda. Las solicitudes pendientes se conservan para consulta y auditoría. Dejan de aparecer en avisos médicos al terminar su franja y solo se pueden autorizar si todavía existe capacidad válida. La vigencia de una autorización es efectiva en las consultas y confirmaciones. Administración o una nueva solicitud del mismo médico registra los vencimientos en la tabla y en la bitácora.

La ampliación nace en una fecha concreta dentro de `D…D+14`. `slots_agenda.cod_hor` mantiene `NOT NULL` y su clave foránea. La ampliación referencia un horario semanal activo real del médico, del mismo día de la semana y relacionado con la franja solicitada. El intervalo extraordinario vive en `cupos.intervalos_cupo` y queda fuera de la agenda semanal, incluidas sus pausas. Si una edición semanal posterior incorpora exactamente ese intervalo, vuelve al circuito ordinario cuando termina la protección. La solicitud y su cita vinculada conservan el historial. Los cambios en el horario ancla pueden quedar impedidos por las validaciones preexistentes mientras haya citas vigentes incompatibles.

Se requiere política explícita por médico. Esta fija habilitación, franja de ampliación, vigencia y límites para ampliaciones por fecha y horario ancla. Se cuentan las autorizaciones vigentes y las ya consumidas del día para conservar el límite de capacidad. Un preventivo se protege por médico e intervalo en todas sus especialidades. Su liberación exige política explícita y ausencia de autorizaciones vigentes. Si aparece un bloqueo administrativo tras autorizar, la confirmación devuelve conflicto y Secretaría puede cancelar la solicitud. En confirmación y reprogramación, la agenda, la solicitud, la nueva cita y la auditoría quedan en una transacción. La reprogramación conserva la cita de origen y su parentesco, y el correo se envía después del commit.

## Inventario PostgreSQL

La instalación base auditada contiene 21 tablas clínicas y `flyway_schema_history`. Conserva las 22 y llega a 25 con V16. La copia representativa del esquema habitual contiene además `auth_challenges` y `migrations`. Conserva sus 24 tablas y llega a 27. Se actualizó esa copia en PostgreSQL 16 con una cita sintética creada antes de V16. La cita conservó su estado `Confirmada`.

Las 21 tablas clínicas comparadas fueron `analisis`, `bitacora`, `bloqueos_agenda`, `bloqueos_citas_afectadas`, `citas`, `configuracion_seguridad`, `derivaciones`, `especialidades`, `horarios`, `incidencias_sanciones`, `medico_especialidades`, `medicos`, `notificaciones`, `pacientes`, `roles`, `secretarias`, `slots_agenda`, `tokens_recuperacion`, `usuarios`, `usuarios_identidades_externas` y `verificaciones_otp`.

| Objeto | Diferencia verificada |
| --- | --- |
| Tablas y columnas | Cero cambios en tablas y columnas previas. Nuevo esquema `cupos` con tres tablas y 33 columnas. |
| Restricciones existentes | Conservadas las 40 claves foráneas, las dos exclusiones `ex_citas_medico_sin_solape` y `ex_citas_paciente_sin_solape`, la unicidad `uq_slots_agenda_version`, las claves de las citas y los `CHECK` originales. |
| Funciones `public` | Se actualizan `reservar_cita(text,text,text,text,text)`, `reprogramar_cita(text,text,text,text)`, `validar_cita()` y `serializar_reserva_agenda()`. Sus firmas se conservan. |
| Vistas | Se actualiza `public.v_agenda_disponibilidad` con sus columnas originales y se crea `cupos.v_disponibilidad_base`. `public.v_historial_citas` se conserva. |
| Triggers | Los 32 anteriores conservan sus definiciones. Se añaden `trg_validar_solicitud_cupo`, `trg_auditar_solicitud_cupo`, `trg_auditar_intervalo_cupo` y `trg_auditar_politica_cupo`. |
| Índices | Se conservan los originales. Se añaden `ix_solicitudes_medico_estado`, `ix_solicitudes_estado_fecha`, `ix_solicitudes_slot_vigencia` y `uq_solicitudes_abiertas`, además de los cinco índices de claves de las tablas nuevas. |
| Permisos | ACL de objetos previos conservadas. `PUBLIC` queda sin acceso al esquema y sin ejecución en las funciones nuevas. `clinica_app` recibe `USAGE` en `cupos` y `EXECUTE` en 12 funciones. El dueño conserva las tablas, la vista interna, la secuencia y los núcleos de escritura. |

### Columnas y restricciones nuevas

| Tabla | Columnas |
| --- | --- |
| `cupos.politicas_cupo` | `cod_med`, `extraordinarios`, `preventivos`, `limite_dia`, `limite_turno`, `vigencia_minutos`, `ampliacion_inicio`, `ampliacion_fin`, `liberacion_manual` |
| `cupos.intervalos_cupo` | `cod_slot`, `tipo`, `protegido` |
| `cupos.solicitudes_cupo` | `secuencial`, `cod_sol`, `cod_pac`, `cod_med`, `cod_esp`, `fecha`, `hora_inicio`, `hora_fin`, `tipo`, `motivo_administrativo`, `solicitado_por`, `solicitado_en`, `estado`, `decidido_por`, `decidido_en`, `motivo_decision`, `alternativa_inicio`, `alternativa_fin`, `vence_en`, `cod_slot_autorizado`, `cod_cit` |

- **Cinco claves primarias o únicas** `politicas_cupo_pkey`, `intervalos_cupo_pkey`, `solicitudes_cupo_pkey`, `solicitudes_cupo_secuencial_key` y `solicitudes_cupo_cod_cit_key`. `solicitudes_cupo_secuencial_seq` alimenta la identidad. El índice parcial `uq_solicitudes_abiertas` evita duplicar una solicitud abierta para la misma franja, paciente, médico, especialidad y tipo.
- **Nueve claves foráneas** `politicas_cupo.cod_med → medicos`, `intervalos_cupo.cod_slot → slots_agenda` y siete en `solicitudes_cupo` para `cod_pac → pacientes`, `cod_med → medicos`, `cod_esp → especialidades`, `solicitado_por` y `decidido_por → usuarios`, `cod_slot_autorizado → intervalos_cupo` y `cod_cit → citas`.
- **Dieciocho `CHECK`** `politicas_cupo_limite_dia_check`, `politicas_cupo_vigencia_minutos_check`, `politicas_cupo_check`, `politicas_cupo_check1`, `intervalos_cupo_tipo_check`, `solicitudes_cupo_tipo_check`, `solicitudes_cupo_estado_check`, `solicitudes_cupo_motivo_administrativo_check`, `solicitudes_cupo_motivo_decision_check` y la serie `solicitudes_cupo_check` a `solicitudes_cupo_check8`. Las restricciones verifican franja, decisión completa, alternativa, vigencia y coherencia de la cita y la autorización según el estado.

### Funciones nuevas

- **Con `EXECUTE` para `clinica_app`** `autorizar`, `cancelar`, `configurar_politica`, `confirmar`, `consultar`, `consultar_configuracion`, `crear_solicitud`, `expirar`, `gestionar_preventivo`, `horario_compatible`, `intervalo_protegido` y `rechazar`.
- **Internas** `auditar`, `bloquear_agendas_reprogramacion`, `bloquear_solicitud`, `franja_ordinaria_saturada`, `paciente_reservable`, `reprogramar_cita_nucleo`, `reservar_cita_nucleo`, `validar_actor` y `validar_transicion`.

## Preparación y recuperación no destructiva

1. V16 pertenece a la cadena incremental de `database_clinica/upgrade`. El verificador base sigue comprobando B9, V10 y R. En una instalación desde cero, aplica B9, V10, R, los permisos de ejecución y V11 a V15 antes de V16. En una actualización, verifica los cambios de V15, el usuario destino y la base destino antes de ejecutar V16.
2. Tras la aprobación de despliegue, guarda un respaldo privado completo inmediatamente antes de actualizar y verifica que `pg_restore --list` lo pueda leer. Restaura el respaldo en una base diferente de la base en servicio y ensaya la aplicación con `psql -X -v ON_ERROR_STOP=1 -f database_clinica/upgrade/V16__cupos_prioritarios.sql`. Las credenciales deben provenir de la configuración privada del entorno. V16 abre y confirma su propia transacción.
3. Si V16 falla antes del `COMMIT`, conserva el servicio en la versión anterior y revisa la causa en la copia. Comprueba que `to_regnamespace('cupos')` siga vacío en el destino fallido antes de volver a probar. Un esquema `cupos` existente requiere diagnóstico antes de reintentar.
4. Ante una incidencia después del `COMMIT`, detén el acceso a las rutas de cupos y conserva una copia privada del estado actual. Mantén los módulos ordinarios y las protecciones de agenda. Haz inventario de autorizaciones vigentes, preventivos protegidos y citas ya confirmadas. Tramita cualquier cancelación o liberación desde las operaciones vigentes de los roles autorizados. Corrige hacia adelante sobre una copia. Si necesitas restaurar, usa una base paralela y reconcilia las operaciones posteriores antes de autorizar un cambio de conexión.

## Contrato para frontend y pruebas manuales

| Panel | Operaciones JSON |
| --- | --- |
| Secretaría | `GET /secretaria/cupos`, `GET /secretaria/cupos/{solicitud}`, `GET /secretaria/cupos/avisos`, `POST /secretaria/cupos`, `POST /secretaria/cupos/{solicitud}/cancelar`, `POST /secretaria/cupos/{solicitud}/confirmar` |
| Médico | `GET /medico/cupos`, `GET /medico/cupos/{solicitud}`, `GET /medico/cupos/avisos`, `POST /medico/cupos/{solicitud}/autorizar`, `POST /medico/cupos/{solicitud}/rechazar` |
| Administración | `GET /administracion/cupos`, `GET /administracion/cupos/{solicitud}`, `GET /administracion/cupos/medicos/{medico}/configuracion`, `PUT /administracion/cupos/medicos/{medico}/politica`, `POST /administracion/cupos/medicos/{medico}/vencimientos`, `PUT /administracion/cupos/preventivos/{slot}` |

Los endpoints usan sesión y CSRF en escrituras, formatean el resultado como `data` y devuelven respuestas privadas sin caché. Los avisos devuelven código, estado y fechas sin nombres ni motivos, y permiten `offset` en páginas de 50. La confirmación admite `codCitaOrigen` para reprogramar un turno del mismo paciente. Devuelve `201` al crear y `200` con el mismo `codCit` en un reintento idéntico. El frontend deberá presentar conflictos `409`, validaciones `422`, el estado de expiración y la acción de consultar los datos actuales después de un conflicto. Los motivos son administrativos y se excluyen de la bitácora de cupos.

La verificación final pasó 482 pruebas de Laravel, 84 de PostgreSQL y 11 de JavaScript. La línea base pasó 482 pruebas de Laravel y 77 de PostgreSQL. JavaScript pasó de 8 de 10 pruebas a 11 de 11 al corregir la carga de módulos y añadir el caso de sondeo lento con más de tres derivaciones. `npm run build` completó la compilación con un aviso de Vite sobre el paquete opcional `fontaine`.

Antes de aprobar la Fase 3, usa una copia aislada con cuentas sintéticas de los cuatro roles. Prueba una reserva ordinaria, un preventivo para un médico con dos especialidades, una autorización extraordinaria tras llenar el turno y una confirmación desde dos navegadores de Secretaría. Usa un correo de prueba y el lector QR real para confirmar entrega y check-in. Revisa que el aviso de derivación siga apareciendo mientras hay un formulario abierto y que el aviso de cupo conserve el mensaje de sesión. Valida también una expiración y un bloqueo administrativo entre autorización y confirmación.
