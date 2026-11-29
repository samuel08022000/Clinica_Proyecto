<?php

namespace App\Services\Administration;

use App\Exceptions\ClinicalOperationException;
use App\Services\Clinical\ClinicalRoleGuard;
use App\Services\Clinical\ClinicalSqlException;
use App\Services\Queues\QueueAnalysisService;
use App\Services\Queues\ResourceCalendarService;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;

/** Read-only application facade; statistics and planning remain in the existing queue engine. */
class AgendaPlanningService
{
    public function __construct(private DatabaseManager $database, private ClinicalRoleGuard $roles,
        private QueueAnalysisService $analysis, private ResourceCalendarService $calendar,
        private AgendaPlanningPresenter $presenter) {}

    public function page(array $filters): array
    {
        try {
            return $this->snapshot($filters);
        } catch (QueryException $error) {
            throw ClinicalSqlException::fromQuery($error);
        }
    }

    private function snapshot(array $filters): array
    {
        $actor = $this->roles->require('ROL004');
        $db = $this->database->connection('clinical');
        if ($db->transactionLevel() !== 0) {
            throw new ClinicalOperationException(503, 'La consulta requiere una captura de lectura independiente.', 'CAPTURA_NO_DISPONIBLE');
        }

        return $db->transaction(function (Connection $db) use ($filters, $actor) {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $capture = (new DateTimeImmutable($db->scalar('SELECT transaction_timestamp()::text')))->setTimezone(new DateTimeZone('America/La_Paz'));
            if (! $db->table('usuarios as u')->join('roles as r', 'r.cod_rol', '=', 'u.cod_rol')->where('u.cod_usu', $actor->cod_usu)
                ->where('u.cod_rol', 'ROL004')->where('u.estado', 'Activo')->where('r.estado', 'Activo')->exists()) {
                throw new ClinicalOperationException(403, 'La cuenta ya no está habilitada.', 'PERFIL_INACTIVO');
            }
            $period = (int) ($filters['periodo'] ?? 30);
            if (! in_array($period, [7, 30, 90], true)) {
                throw new ClinicalOperationException(422, 'Selecciona 7, 30 o 90 días.', 'PERIODO_INVALIDO');
            }
            $today = $capture->format('Y-m-d');
            $from = $capture->modify('-'.($period - 1).' days')->format('Y-m-d');
            $doctors = $this->rows($db->select('SELECT m.cod_med AS "codMed",u.nombre_completo AS "nombreCompleto",m.estado,
                m.duracion_consulta_min AS "duracionConsultaMin",(m.estado=\'Activo\' AND u.estado=\'Activo\' AND u.cod_rol=\'ROL003\' AND r.estado=\'Activo\') AS habilitado
                FROM public.medicos m JOIN public.usuarios u USING(cod_usu) JOIN public.roles r USING(cod_rol) ORDER BY u.nombre_completo,m.cod_med'));
            $data = ['doctors' => $doctors, 'doctor' => null, 'schedules' => [], 'specialties' => [], 'selectedSpecialty' => null,
                'statistics' => null, 'recommendation' => null, 'planningDate' => null, 'capturedAt' => $capture,
                'period' => ['days' => $period, 'from' => $from, 'to' => $today], 'filters' => $filters];
            if (empty($filters['medico'])) {
                return $data;
            }
            $doctor = collect($doctors)->firstWhere('codMed', $filters['medico']);
            abort_unless($doctor, 404);
            $links = $this->rows($db->select('SELECT me.cod_esp AS code,e.nombre_especialidad AS name,
                COALESCE(me.duracion_consulta_min,m.duracion_consulta_min,e.duracion_consulta_min) AS duration
                FROM public.medico_especialidades me JOIN public.especialidades e USING(cod_esp) JOIN public.medicos m USING(cod_med)
                WHERE me.cod_med=? AND me.estado=\'Activo\' AND e.estado=\'Activo\' ORDER BY e.nombre_especialidad,me.cod_esp', [$doctor['codMed']]));
            $specialty = empty($filters['especialidad']) ? ($links[0] ?? null) : collect($links)->firstWhere('code', $filters['especialidad']);
            abort_if(! empty($filters['especialidad']) && ! $specialty, 404);
            $hours = $this->rows($db->select('SELECT cod_hor,cod_med,dia_semana,hora_inicio::text,hora_fin::text,pausa_inicio::text,pausa_fin::text,estado
                FROM public.horarios WHERE cod_med=? ORDER BY dia_semana,hora_inicio,cod_hor', [$doctor['codMed']]));
            $schedules = array_map(fn ($h) => ['codHor' => $h['cod_hor'], 'codMed' => $h['cod_med'], 'diaSemana' => $h['dia_semana'],
                'horaInicio' => $h['hora_inicio'], 'horaFin' => $h['hora_fin'], 'pausaInicio' => $h['pausa_inicio'], 'pausaFin' => $h['pausa_fin'], 'estado' => $h['estado']], $hours);
            $activeHours = array_values(array_filter($hours, fn ($h) => $h['estado'] === 'Activo'));
            $date = $filters['fecha'] ?? null;
            if ($date !== null && (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) || $date < $today || $date > $capture->modify('+14 days')->format('Y-m-d'))) {
                throw new ClinicalOperationException(422, 'Consulta una jornada entre hoy y los próximos 14 días.', 'FECHA_INVALIDA');
            }
            if ($date === null) {
                $date = $today;
                for ($offset = 1; $offset <= 14; $offset++) {
                    $candidate = $capture->modify('+'.$offset.' days')->format('Y-m-d');
                    if ($this->calendar->day($activeHours, [], $candidate)['available']) {
                        $date = $candidate;
                        break;
                    }
                }
            }
            $data = array_replace($data, ['doctor' => $doctor, 'schedules' => $schedules, 'specialties' => $links,
                'selectedSpecialty' => $specialty, 'planningDate' => $date]);
            if (! $specialty) {
                return $data;
            }
            $blocks = $this->rows($db->select('SELECT cod_med,fecha_bloqueo::text,hora_inicio::text,hora_fin::text FROM public.bloqueos_agenda
                WHERE cod_med=? AND fecha_bloqueo BETWEEN ?::date AND ?::date', [$doctor['codMed'], $from, $today]));
            $observed = $this->analysis->observe($db, ['fecha_inicio' => $from, 'fecha_fin' => $today, 'medico' => $doctor['codMed'], 'especialidad' => $specialty['code']], $activeHours, $blocks, $capture);
            $context = $this->analysis->planningContext($db, ['cod_med' => $doctor['codMed'], 'duracion_minutos' => $specialty['duration'],
                'estadistica' => $observed['quality']], $specialty['code'], $observed, $date, $actor->cod_usu);
            $data['statistics'] = $this->presenter->statistics($observed['rows'], $observed['quality'], $context, $capture);
            $data['recommendation'] = $this->presenter->proposal($context, $observed['quality'], $observed['rows'], $doctor['habilitado']);

            return $data;
        });
    }

    private function rows(array $rows): array
    {
        return array_map(fn ($row) => (array) $row, $rows);
    }
}
