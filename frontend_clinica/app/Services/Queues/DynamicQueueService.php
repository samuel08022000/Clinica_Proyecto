<?php

namespace App\Services\Queues;

use App\Exceptions\ClinicalOperationException;
use App\Services\Clinical\ClinicalRoleGuard;
use App\Services\Clinical\ClinicalSqlException;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;

/** A request-scoped, READ ONLY capture; no cross-user response cache and no planning simulation. */
final class DynamicQueueService
{
    public function __construct(private DatabaseManager $database, private ClinicalRoleGuard $roles,
        private DynamicQueueRepository $repository = new DynamicQueueRepository,
        private DynamicQueueProjector $projector = new DynamicQueueProjector,
        private DurationStatisticsService $statistics = new DurationStatisticsService,
        private ResourceCalendarService $calendar = new ResourceCalendarService) {}

    public function capture(string $role, array $filters = []): array
    {
        if (! config('queues.dynamic_enabled', true)) {
            throw new ClinicalOperationException(503, 'El seguimiento está deshabilitado temporalmente.', 'COLA_DESHABILITADA');
        }
        if (! in_array($role, ['ROL001', 'ROL002', 'ROL003', 'ROL004'], true)) {
            throw new ClinicalOperationException(403, 'Rol no autorizado.', 'PROHIBIDO');
        }
        $user = $this->roles->require($role);
        $db = $this->database->connection('clinical');
        if ($db->transactionLevel() !== 0) {
            throw new \LogicException('El seguimiento requiere su propia captura de solo lectura.');
        }
        try {
            return $db->transaction(function (Connection $db) use ($role, $user, $filters): array {
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                $db->statement('SET LOCAL statement_timeout = 5000');
                $db->statement('SET LOCAL jit = off');
                $active = (bool) $db->scalar("SELECT EXISTS(SELECT 1 FROM public.usuarios u JOIN public.roles r USING(cod_rol) WHERE u.cod_usu=? AND u.cod_rol=? AND u.estado='Activo' AND r.estado='Activo')", [$user->cod_usu, $role]);
                if (! $active) {
                    throw new ClinicalOperationException(403, 'La cuenta ya no está habilitada.', 'PERFIL_INACTIVO');
                }
                $capture = (new DateTimeImmutable($db->scalar('SELECT transaction_timestamp()::text'), new DateTimeZone('America/La_Paz')))->setTimezone(new DateTimeZone('America/La_Paz'));
                $date = $filters['fecha'] ?? $capture->format('Y-m-d');
                $owned = [];
                $doctorFilter = $filters['medico'] ?? null;
                if ($role === 'ROL001') {
                    $codes = $filters['citas'] ?? [];
                    if (! $codes || count($codes) > 50) {
                        throw new ClinicalOperationException(422, 'Selecciona entre una y 50 citas propias.', 'VALIDACION');
                    }
                    $marks = implode(',', array_fill(0, count($codes), '?'));
                    $own = $db->select("SELECT c.cod_cit,c.cod_pac,c.cod_med,c.cod_esp,c.fecha::text,c.hora_inicio::text,c.hora_fin::text,c.estado,
                        c.hora_llegada_checkin::text,c.checkin_por_usu,c.hora_inicio_atencion::text,c.fecha_atencion::text,
                        NULL::float AS duration FROM public.citas c JOIN public.pacientes p USING(cod_pac)
                        WHERE p.cod_usu=? AND p.estado_cuenta<>'Inactivo' AND p.email_verificado AND c.cod_cit IN ($marks)", array_merge([$user->cod_usu], $codes));
                    if (count($own) !== count(array_unique($codes))) {
                        throw new ClinicalOperationException(404, 'No existe la cita solicitada.', 'NO_ENCONTRADO');
                    }
                    foreach ($own as $r) {
                        $owned[$r->cod_cit] = ['doctor' => $r->cod_med, 'date' => $r->fecha, 'row' => (array) $r];
                    }
                    $doctors = array_values(array_unique(array_column($owned, 'doctor')));
                    $names = [];
                } else {
                    if ($role === 'ROL003') {
                        $mine = $db->scalar("SELECT cod_med FROM public.medicos WHERE cod_usu=? AND estado='Activo'", [$user->cod_usu]);
                        if (! $mine || ($doctorFilter !== null && $doctorFilter !== $mine)) {
                            throw new ClinicalOperationException(404, 'No existe la cola para este médico.', 'NO_ENCONTRADO');
                        }
                        $doctorFilter = $mine;
                    }
                    $names = $db->select("SELECT m.cod_med,u.nombre_completo FROM public.medicos m JOIN public.usuarios u USING(cod_usu)
                        JOIN public.roles r USING(cod_rol) WHERE m.estado='Activo' AND u.estado='Activo' AND r.estado='Activo'
                        AND u.cod_rol='ROL003' ".($doctorFilter !== null ? 'AND m.cod_med=?' : "AND EXISTS(SELECT 1 FROM public.citas c WHERE c.cod_med=m.cod_med AND (c.fecha=?::date OR(c.estado='En Espera' AND c.hora_inicio_atencion IS NOT NULL AND c.fecha_atencion IS NULL)))").
                        ' ORDER BY m.cod_med LIMIT 21', [$doctorFilter ?? $date]);
                    $doctors = array_column($names, 'cod_med');
                    if ($doctorFilter !== null && ! $doctors) {
                        throw new ClinicalOperationException(404, 'El médico no está disponible.', 'NO_ENCONTRADO');
                    }
                }
                $capable = (new QueueSchemaReadiness)->inspect($db)['v19_verified'];
                $dates = $role === 'ROL001' ? array_values(array_unique(array_column($owned, 'date'))) : [$date];

                $specialties = [];
                $snapshots = [];
                $ownResults = [];
                $memo = [];
                foreach ($dates as $day) {
                    if ($role === 'ROL001' && $day !== $capture->format('Y-m-d')) {
                        $past = [];
                        foreach ($owned as $o) {
                            if ($o['date'] === $day) {
                                $past[$o['doctor']][] = $o['row'];
                            }
                        }
                        foreach ($past as $doctor => $ownRows) {
                            $snapshot = $this->projector->project(new QueueProjectionInput($doctor, $day, $capture, $ownRows, []));
                            $memo[$doctor.'|'.$day] = $snapshot;
                            $snapshots[] = $snapshot;
                        }

                        continue;
                    }
                    $dayDoctors = $role === 'ROL001' ? array_values(array_unique(array_column(array_filter($owned, fn ($r) => $r['date'] === $day), 'doctor'))) : $doctors;
                    $data = $this->repository->load($db, $dayDoctors, $day, $capture);
                    if (! $data) {
                        continue;
                    }
                    $types = [];
                    if ($role === 'ROL003' && $data['rows']) {
                        $types = json_decode($db->scalar('SELECT cupos.etiquetas_panel(?,ARRAY(SELECT jsonb_array_elements_text(?::jsonb)))',
                            [$user->cod_usu, json_encode(array_column($data['rows'], 'cod_cit'), JSON_THROW_ON_ERROR)]), true, 512, JSON_THROW_ON_ERROR);
                    } elseif (in_array($role, ['ROL002', 'ROL004'], true) && $data['rows']) {
                        // Existing role-aware API; at most 500 same-day capacity labels, never direct cupos grants.
                        $types = json_decode($db->scalar("SELECT labels FROM (WITH first AS MATERIALIZED (
                            SELECT cupos.bandeja_panel(?,?::date,'Agendada',NULL,0,false) AS v
                        ), pages AS (
                            SELECT v FROM first UNION ALL
                            SELECT cupos.bandeja_panel(?,?::date,'Agendada',NULL,n,false) FROM first,
                                LATERAL generate_series(25,least((v->>'total')::integer,500)-1,25) n
                        )
                        SELECT COALESCE(jsonb_object_agg(r->>'cod_cit',r->>'tipo') FILTER (WHERE r->>'cod_cit' IS NOT NULL),'{}') AS labels
                        FROM pages,LATERAL jsonb_array_elements(v->'filas') r) capacity_labels",
                            [$user->cod_usu, $day, $user->cod_usu, $day]), true, 512, JSON_THROW_ON_ERROR);
                    }
                    foreach ($data['rows'] as &$r) {
                        $r['capacity_type'] = $types[$r['cod_cit']] ?? null;
                    } unset($r);
                    foreach ($data['rows'] as $r) {
                        $specialties[$r['cod_esp']] = $r['nombre_especialidad'];
                    }
                    $history = [];
                    foreach ($data['history'] as $r) {
                        $history[$r['cod_med']][$r['cod_esp']][] = $r;
                    }
                    foreach ($dayDoctors as $doctor) {
                        $rows = array_values(array_filter($data['rows'], fn ($r) => $r['cod_med'] === $doctor));
                        foreach ($rows as &$r) {
                            $r['duration'] = $r['duration'] === null ? null : (float) $r['duration'];
                            if ($r['compatible'] && ! $r['weekly']) {
                                $r['extraordinary'] = [$this->calendar->minute($r['hora_inicio']), $this->calendar->minute($r['hora_fin'])];
                            }
                        }unset($r);
                        $hours = array_values(array_filter($data['schedules'], fn ($r) => $r['cod_med'] === $doctor));
                        $blocks = array_values(array_filter($data['blocks'], fn ($r) => $r['cod_med'] === $doctor));
                        $calendar = $this->calendar->day($hours, $blocks, $day);
                        $protections = [];
                        foreach ($data['protected'] as $p) {
                            if ($p['cod_med'] === $doctor) {
                                $protections[] = ['start' => $this->calendar->minute($p['hora_inicio']), 'end' => $this->calendar->minute($p['hora_fin']), 'appointment' => $p['cod_cit']];
                            }
                        }
                        $sampleData = [];
                        foreach ($history[$doctor] ?? [] as $specialty => $items) {
                            $quality = $this->statistics->analyze($items, $capture, ['inicio' => $capture->modify('-90 days')->format('Y-m-d'), 'fin' => $capture->format('Y-m-d')]);
                            $sampleData[$specialty] = ['samples' => $quality['valores_consulta'], 'days' => $quality['metricas']['consulta']['dias']];
                        }
                        $snapshot = $this->projector->project(new QueueProjectionInput($doctor, $day, $capture, $rows, $calendar['available'],
                            array_merge($calendar['pauses'], $calendar['blocks']), $protections, $sampleData,
                            (bool) config('queues.projections_enabled', false), $capable && $data['helpers'], (float) config('queues.wait_target_minutes', 30), minimumObservations: (int) config('queues.minimum_observations', 30), minimumDays: (int) config('queues.minimum_days', 5), minimumTail: (int) config('queues.minimum_tail', 5)));
                        $memo[$doctor.'|'.$day] = $snapshot;
                        $snapshots[] = $snapshot;
                    }
                }
                foreach ($owned as $code => $scope) {
                    $result = $memo[$scope['doctor'].'|'.$scope['date']]->appointments[$code] ?? null;
                    if (! $result) {
                        throw new ClinicalOperationException(404, 'No existe la cita en esta captura.', 'NO_ENCONTRADO');
                    }
                    $ownResults[$code] = $result;
                }

                return ['captured_at' => $capture, 'role' => $role, 'own' => $ownResults, 'snapshots' => $snapshots,
                    'names' => array_column($names, 'nombre_completo', 'cod_med'), 'exclusive_attention' => $capable,
                    'specialties' => $specialties, 'specialty' => $filters['especialidad'] ?? null, 'model_version' => QueueProjectionResult::VERSION,
                    'responded_at' => $db->scalar('SELECT clock_timestamp()::text'), 'read_only' => $db->scalar("SELECT current_setting('transaction_read_only')") === 'on'];
            });
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '57014') {
                throw new ClinicalOperationException(503, 'La captura excedió el tiempo permitido; selecciona un médico y reintenta.', 'LIMITE_COLA');
            }
            throw ClinicalSqlException::fromQuery($e);
        }
    }
}
