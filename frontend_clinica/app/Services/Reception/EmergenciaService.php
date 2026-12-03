<?php

namespace App\Services\Reception;

use App\Exceptions\ClinicalOperationException;
use App\Services\Clinical\ClinicalRoleGuard;
use App\Services\Clinical\ClinicalSqlException;
use App\Services\Clinical\ClinicalTransaction;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;

/**
 * Gestión directa de citas de emergencia (solo Secretaría ROL002).
 * Delega el desplazamiento en cascada y las extensiones (máx. 2) a las funciones V21 de PostgreSQL.
 */
class EmergenciaService
{
    private const MAX_EXTENSIONES = 2;

    public function __construct(
        private DatabaseManager $database,
        private ClinicalTransaction $transactions,
        private ClinicalRoleGuard $roles,
    ) {}

    public static function schemaReady(Connection $db): bool
    {
        return (bool) $db->scalar(
            "SELECT to_regprocedure('public.simular_cita_emergencia(text,text,text,date,time,text)') IS NOT NULL
                AND to_regprocedure('public.registrar_cita_emergencia(text,text,text,date,time,text,text)') IS NOT NULL"
        );
    }

    public static function hasEmergencyColumns(Connection $db): bool
    {
        return (bool) $db->scalar(
            "SELECT EXISTS (
                SELECT 1 FROM information_schema.columns
                WHERE table_schema = 'public' AND table_name = 'citas' AND column_name = 'es_emergencia'
            )"
        );
    }

    /**
     * Construye la grilla del día para un médico/especialidad/fecha indicando:
     * - huecos libres,
     * - citas ocupadas desplazables,
     * - citas en atención/atendidas (inmovibles),
     * - pausas/bloqueos y extensiones ya usadas (tope 2).
     */
    public function agendaDia(string $codMed, string $codEsp, string $fecha): array
    {
        $this->roles->require('ROL002');

        try {
            $db = $this->db();
            $ready = self::schemaReady($db);
            $hasCols = self::hasEmergencyColumns($db);

            $duration = $db->scalar(<<<'SQL'
                SELECT COALESCE(me.duracion_consulta_min, m.duracion_consulta_min, e.duracion_consulta_min)
                FROM public.medico_especialidades me
                JOIN public.medicos m ON m.cod_med = me.cod_med
                JOIN public.especialidades e ON e.cod_esp = me.cod_esp
                JOIN public.usuarios u ON u.cod_usu = m.cod_usu
                JOIN public.roles r ON r.cod_rol = u.cod_rol
                WHERE me.cod_med = ? AND me.cod_esp = ?
                  AND me.estado = 'Activo' AND m.estado = 'Activo' AND e.estado = 'Activo'
                  AND u.estado = 'Activo' AND u.cod_rol = 'ROL003' AND r.estado = 'Activo'
                SQL, [$codMed, $codEsp]);

            if ($duration === null) {
                throw new ClinicalOperationException(409, 'El médico no está habilitado para esta especialidad.', 'MEDICO_NO_HABILITADO');
            }
            $durationMin = max(1, (int) $duration);

            $nowStr = (string) $db->scalar("SELECT to_char(public.ahora_clinica(), 'YYYY-MM-DD HH24:MI:SS')");
            $tz = new DateTimeZone('America/La_Paz');
            $now = new DateTimeImmutable($nowStr, $tz);

            $schedules = $db->select(<<<'SQL'
                SELECT cod_hor, hora_inicio::text AS hora_inicio, hora_fin::text AS hora_fin,
                       pausa_inicio::text AS pausa_inicio, pausa_fin::text AS pausa_fin
                FROM public.horarios
                WHERE cod_med = ? AND estado = 'Activo'
                  AND dia_semana = extract(isodow FROM ?::date)::integer
                ORDER BY hora_inicio
                SQL, [$codMed, $fecha]);

            $blocks = $db->select(<<<'SQL'
                SELECT hora_inicio::text AS hora_inicio, hora_fin::text AS hora_fin, motivo
                FROM public.bloqueos_agenda
                WHERE cod_med = ? AND fecha_bloqueo = ?::date
                ORDER BY hora_inicio NULLS FIRST
                SQL, [$codMed, $fecha]);

            $emergencySelect = $hasCols
                ? 'c.es_emergencia AS es_emergencia, s.es_extension_emergencia AS es_extension'
                : 'false AS es_emergencia, false AS es_extension';

            $appointments = $db->select(<<<SQL
                SELECT c.cod_cit, c.cod_pac, c.cod_esp, c.estado,
                       c.hora_inicio::text AS hora_inicio, c.hora_fin::text AS hora_fin,
                       c.hora_inicio_atencion, u.nombre_completo AS nombre_paciente,
                       e.nombre_especialidad, s.cod_hor, {$emergencySelect}
                FROM public.citas c
                JOIN public.slots_agenda s ON s.cod_slot = c.cod_slot
                JOIN public.pacientes p ON p.cod_pac = c.cod_pac
                JOIN public.usuarios u ON u.cod_usu = p.cod_usu
                JOIN public.especialidades e ON e.cod_esp = c.cod_esp
                WHERE c.cod_med = ? AND c.fecha = ?::date
                  AND c.estado NOT IN ('Cancelada', 'Reprogramada')
                ORDER BY c.hora_inicio, c.cod_cit
                SQL, [$codMed, $fecha]);

            $fullDayBlock = null;
            foreach ($blocks as $block) {
                if ($block->hora_inicio === null) {
                    $fullDayBlock = $block->motivo ?: 'Bloqueo de jornada completa';
                    break;
                }
            }

            $shifts = [];
            foreach ($schedules as $hor) {
                $shiftStart = new DateTimeImmutable($fecha.' '.$hor->hora_inicio, $tz);
                $shiftEnd = new DateTimeImmutable($fecha.' '.$hor->hora_fin, $tz);
                $pauseStart = $hor->pausa_inicio ? new DateTimeImmutable($fecha.' '.$hor->pausa_inicio, $tz) : null;
                $pauseEnd = $hor->pausa_fin ? new DateTimeImmutable($fecha.' '.$hor->pausa_fin, $tz) : null;

                $extUsadas = 0;
                $extAppointments = [];
                foreach ($appointments as $apt) {
                    if ($apt->cod_hor === $hor->cod_hor && (bool) $apt->es_extension) {
                        $extUsadas++;
                        $extAppointments[] = [
                            'codCit' => $apt->cod_cit,
                            'nombrePaciente' => $apt->nombre_paciente,
                            'horaInicio' => substr($apt->hora_inicio, 0, 5),
                            'horaFin' => substr($apt->hora_fin, 0, 5),
                            'estado' => $apt->estado,
                            'esEmergencia' => (bool) $apt->es_emergencia,
                        ];
                    }
                }

                $slots = [];
                $cursor = $shiftStart;
                while ($cursor->modify("+{$durationMin} minutes") <= $shiftEnd) {
                    $slotEnd = $cursor->modify("+{$durationMin} minutes");
                    $startHm = $cursor->format('H:i');
                    $endHm = $slotEnd->format('H:i');

                    // Omitir franjas que caen en la pausa del turno
                    if ($pauseStart && $pauseEnd && $cursor < $pauseEnd && $slotEnd > $pauseStart) {
                        $cursor = $slotEnd;
                        continue;
                    }

                    $blocked = $fullDayBlock !== null;
                    if (! $blocked) {
                        foreach ($blocks as $block) {
                            if ($block->hora_inicio !== null && $block->hora_fin !== null) {
                                $bStart = new DateTimeImmutable($fecha.' '.$block->hora_inicio, $tz);
                                $bEnd = new DateTimeImmutable($fecha.' '.$block->hora_fin, $tz);
                                if ($cursor < $bEnd && $slotEnd > $bStart) {
                                    $blocked = true;
                                    break;
                                }
                            }
                        }
                    }

                    $occupant = null;
                    foreach ($appointments as $apt) {
                        $aStart = new DateTimeImmutable($fecha.' '.$apt->hora_inicio, $tz);
                        $aEnd = new DateTimeImmutable($fecha.' '.$apt->hora_fin, $tz);
                        if ($cursor < $aEnd && $slotEnd > $aStart) {
                            $occupant = $apt;
                            break;
                        }
                    }

                    $expired = $slotEnd <= $now;
                    $inProgress = $occupant && $occupant->estado === 'En Espera' && $occupant->hora_inicio_atencion !== null;
                    $lockedState = $occupant && (in_array($occupant->estado, ['Atendida', 'No Asistió'], true) || $inProgress);

                    if ($blocked) {
                        $kind = 'blocked';
                        $selectable = false;
                        $label = 'Bloqueado';
                    } elseif ($expired) {
                        $kind = 'expired';
                        $selectable = false;
                        $label = 'Finalizado';
                    } elseif ($lockedState) {
                        $kind = 'locked';
                        $selectable = false;
                        $label = $inProgress ? 'En atención' : $occupant->estado;
                    } elseif ($occupant) {
                        $kind = 'movable';
                        $selectable = true;
                        $label = 'Ocupado · desplazable';
                    } else {
                        $kind = 'free';
                        $selectable = true;
                        $label = 'Libre · ingreso directo';
                    }

                    $slots[] = [
                        'horaInicio' => $startHm,
                        'horaFin' => $endHm,
                        'kind' => $kind,
                        'selectable' => $selectable,
                        'label' => $label,
                        'cita' => $occupant ? [
                            'codCit' => $occupant->cod_cit,
                            'codPac' => $occupant->cod_pac,
                            'nombrePaciente' => $occupant->nombre_paciente,
                            'nombreEspecialidad' => $occupant->nombre_especialidad,
                            'estado' => $inProgress ? 'En Atención' : $occupant->estado,
                            'esEmergencia' => (bool) $occupant->es_emergencia,
                        ] : null,
                    ];

                    $cursor = $slotEnd;
                }

                $shifts[] = [
                    'codHor' => $hor->cod_hor,
                    'horaInicio' => substr($hor->hora_inicio, 0, 5),
                    'horaFin' => substr($hor->hora_fin, 0, 5),
                    'pausa' => $hor->pausa_inicio ? substr($hor->pausa_inicio, 0, 5).'–'.substr($hor->pausa_fin, 0, 5) : null,
                    'extensionesUsadas' => $extUsadas,
                    'extensionesMaximo' => self::MAX_EXTENSIONES,
                    'extensiones' => $extAppointments,
                    'slots' => $slots,
                ];
            }

            return [
                'v21Disponible' => $ready,
                'duracionMin' => $durationMin,
                'bloqueoDia' => $fullDayBlock,
                'turnos' => $shifts,
            ];
        } catch (QueryException $error) {
            throw $this->translateSqlError($error);
        }
    }

    /**
     * Simula en solo lectura el impacto exacto de una emergencia sin modificar la BD.
     */
    public function simular(string $codPac, string $codMed, string $codEsp, string $fecha, string $horaInicio): array
    {
        $user = $this->roles->require('ROL002');
        $db = $this->db();
        if (! self::schemaReady($db)) {
            throw new ClinicalOperationException(
                503,
                'El módulo de emergencias requiere aplicar las migraciones V20 y V21 en PostgreSQL.',
                'EMERGENCIA_NO_DISPONIBLE'
            );
        }

        try {
            $json = $db->scalar(
                'SELECT public.simular_cita_emergencia(?, ?, ?, ?::date, ?::time, ?)::text',
                [$codPac, $codMed, $codEsp, $fecha, $this->normalizeTime($horaInicio), $user->cod_usu]
            );

            return json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);
        } catch (QueryException $error) {
            throw $this->translateSqlError($error);
        }
    }

    /**
     * Registra atómicamente la cita de emergencia, desplaza las citas contiguas y extiende el turno si hace falta.
     */
    public function registrar(string $codPac, string $codMed, string $codEsp, string $fecha, string $horaInicio, string $motivo): array
    {
        $user = $this->roles->require('ROL002');
        if (! self::schemaReady($this->db())) {
            throw new ClinicalOperationException(
                503,
                'El módulo de emergencias requiere aplicar las migraciones V20 y V21 en PostgreSQL.',
                'EMERGENCIA_NO_DISPONIBLE'
            );
        }

        return $this->transactions->run(function (Connection $db) use ($codPac, $codMed, $codEsp, $fecha, $horaInicio, $motivo, $user): array {
            try {
                $json = $db->scalar(
                    'SELECT public.registrar_cita_emergencia(?, ?, ?, ?::date, ?::time, ?, ?)::text',
                    [$codPac, $codMed, $codEsp, $fecha, $this->normalizeTime($horaInicio), $user->cod_usu, trim($motivo)]
                );
            } catch (QueryException $error) {
                throw $this->translateSqlError($error);
            }

            return json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);
        }, 'reception.emergency.registered', ['doctor' => $codMed, 'fecha' => $fecha]);
    }

    private function db(): Connection
    {
        return $this->database->connection('clinical');
    }

    private function normalizeTime(string $time): string
    {
        $clean = trim($time);

        return strlen($clean) === 5 ? $clean.':00' : $clean;
    }

    /**
     * Conserva los mensajes seguros de dominio lanzados por PostgreSQL en códigos P4000/P4030/P4040/P4090
     * (nunca expone SQL, bindings ni detalles técnicos).
     */
    private function translateSqlError(QueryException $error): ClinicalOperationException
    {
        $state = (string) ($error->errorInfo[0] ?? $error->getCode());
        $domainStatus = match ($state) {
            'P4000' => [400, 'VALIDACION'],
            'P4030' => [403, 'PROHIBIDO'],
            'P4040' => [404, 'NO_ENCONTRADO'],
            'P4090' => [409, 'CONFLICTO_EMERGENCIA'],
            default => null,
        };

        if ($domainStatus !== null) {
            $raw = (string) ($error->errorInfo[2] ?? '');
            if (preg_match('/ERROR:\s*([^\r\n]+)/u', $raw, $match)) {
                $clean = trim($match[1]);
                if ($clean !== '' && ! preg_match('/\b(SELECT|INSERT|UPDATE|DELETE|FROM|WHERE)\b/i', $clean)) {
                    return new ClinicalOperationException($domainStatus[0], $clean, $domainStatus[1]);
                }
            }
        }

        return ClinicalSqlException::fromQuery($error);
    }
}
