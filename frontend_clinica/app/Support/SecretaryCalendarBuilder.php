<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Construye estructuras de calendario (Mes, Semana y Día) para el panel de Secretaría
 * usando exclusivamente la zona clínica America/La_Paz y totales derivados de las citas reales.
 */
final class SecretaryCalendarBuilder
{
    public const TIMEZONE = 'America/La_Paz';

    public const VIEWS = ['mes', 'semana', 'dia'];

    private const MONTHS_ES = [
        1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril',
        5 => 'Mayo', 6 => 'Junio', 7 => 'Julio', 8 => 'Agosto',
        9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre',
    ];

    private const MONTHS_SHORT_ES = [
        1 => 'ene', 2 => 'feb', 3 => 'mar', 4 => 'abr',
        5 => 'may', 6 => 'jun', 7 => 'jul', 8 => 'ago',
        9 => 'sep', 10 => 'oct', 11 => 'nov', 12 => 'dic',
    ];

    private const DAYS_ES = [
        1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves',
        5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo',
    ];

    private const DAYS_SHORT_ES = [
        1 => 'Lun', 2 => 'Mar', 3 => 'Mié', 4 => 'Jue',
        5 => 'Vie', 6 => 'Sáb', 7 => 'Dom',
    ];

    /**
     * Calcula el rango de fechas [desde, hasta] necesario para consultar PostgreSQL.
     *
     * @return array{desde: string, hasta: string, start: CarbonImmutable, end: CarbonImmutable}
     */
    public static function rangeFor(CarbonImmutable $reference, string $view): array
    {
        [$start, $end] = match ($view) {
            'semana' => [$reference->startOfWeek(CarbonImmutable::MONDAY), $reference->endOfWeek(CarbonImmutable::SUNDAY)],
            'dia' => [$reference->startOfDay(), $reference->startOfDay()],
            default => [
                $reference->startOfMonth()->startOfWeek(CarbonImmutable::MONDAY),
                $reference->endOfMonth()->endOfWeek(CarbonImmutable::SUNDAY),
            ],
        };

        return [
            'desde' => $start->toDateString(),
            'hasta' => $end->toDateString(),
            'start' => $start,
            'end' => $end,
        ];
    }

    /**
     * Construye el modelo completo del calendario para renderizado en Blade y JS.
     *
     * @param  array<int, array<string, mixed>>  $appointments
     * @return array<string, mixed>
     */
    public static function build(
        array $appointments,
        CarbonImmutable $reference,
        CarbonImmutable $today,
        string $view,
        ?CarbonImmutable $selectedDay = null,
    ): array {
        $view = in_array($view, self::VIEWS, true) ? $view : 'mes';
        $range = self::rangeFor($reference, $view);
        $todayStr = $today->toDateString();

        $activeDay = $selectedDay ?? (
            $todayStr >= $range['desde'] && $todayStr <= $range['hasta'] ? $today : $reference
        );
        $activeDayStr = $activeDay->toDateString();

        $enriched = array_map(fn (array $item): array => self::enrichAppointment($item, $todayStr), $appointments);
        usort($enriched, static fn (array $a, array $b): int => [
            $a['fecha'] ?? '',
            $a['horaInicio'] ?? '',
            $a['codCit'] ?? '',
        ] <=> [
            $b['fecha'] ?? '',
            $b['horaInicio'] ?? '',
            $b['codCit'] ?? '',
        ]);

        /** @var array<string, array<int, array<string, mixed>>> $byDate */
        $byDate = [];
        foreach ($enriched as $item) {
            $date = (string) ($item['fecha'] ?? '');
            if ($date !== '') {
                $byDate[$date][] = $item;
            }
        }

        $weeks = self::buildMonthWeeks($range['start'], $range['end'], $reference->month, $todayStr, $activeDayStr, $byDate);
        $weekDays = self::buildWeekDays($reference, $todayStr, $activeDayStr, $byDate);
        $selectedAppointments = $byDate[$activeDayStr] ?? [];
        $hours = self::computeHourSlots($view === 'dia' ? $selectedAppointments : $enriched);

        $doctors = [];
        foreach ($enriched as $item) {
            if (filled($item['codMed'] ?? null) && filled($item['nombreMedico'] ?? null)) {
                $doctors[(string) $item['codMed']] = (string) $item['nombreMedico'];
            }
        }
        asort($doctors);

        return [
            'view' => $view,
            'referenceDate' => $reference->toDateString(),
            'todayDate' => $todayStr,
            'selectedDate' => $activeDayStr,
            'selectedDateLabel' => self::formatLongDate($activeDay),
            'selectedIsToday' => $activeDayStr === $todayStr,
            'periodLabel' => self::formatPeriodLabel($reference, $view, $range['start'], $range['end']),
            'prevDate' => self::shiftDate($reference, $view, -1),
            'nextDate' => self::shiftDate($reference, $view, 1),
            'weekdayHeaders' => array_values(self::DAYS_SHORT_ES),
            'range' => ['desde' => $range['desde'], 'hasta' => $range['hasta']],
            'weeks' => $weeks,
            'weekDays' => $weekDays,
            'hours' => $hours,
            'appointments' => $enriched,
            'appointmentsByDate' => $byDate,
            'selectedAppointments' => $selectedAppointments,
            'summary' => self::summarize($enriched),
            'selectedSummary' => self::summarize($selectedAppointments),
            'doctorsInRange' => $doctors,
            'legend' => self::legend(),
        ];
    }

    /**
     * @param  array<string, mixed>  $appointment
     * @return array<string, mixed>
     */
    public static function enrichAppointment(array $appointment, string $todayStr): array
    {
        $operational = AppointmentPresentation::operationalState($appointment);
        $isEmergency = ! empty($appointment['esEmergencia']);
        $colorKey = self::colorKeyFor($operational, $isEmergency);
        $start = substr((string) ($appointment['horaInicio'] ?? '00:00'), 0, 5);
        $end = substr((string) ($appointment['horaFin'] ?? '00:00'), 0, 5);
        $startMinutes = self::toMinutes($start);
        $endMinutes = max($startMinutes + 15, self::toMinutes($end));

        $checkinRegistered = filled($appointment['horaLlegadaCheckin'] ?? null);
        $isToday = ($appointment['fecha'] ?? '') === $todayStr;
        $allowsCheckin = array_key_exists('admiteCheckin', $appointment)
            ? (bool) $appointment['admiteCheckin']
            : ($appointment['estado'] === 'Confirmada' && $isToday && ! $checkinRegistered);

        $canConfirmTurn = $appointment['estado'] === 'Confirmada'
            && $isToday
            && ! $checkinRegistered
            && $allowsCheckin;

        $arrivalShort = null;
        if ($checkinRegistered) {
            try {
                $arrivalShort = CarbonImmutable::parse((string) $appointment['horaLlegadaCheckin'])
                    ->setTimezone(self::TIMEZONE)
                    ->format('H:i');
            } catch (\Throwable) {
                $arrivalShort = substr((string) $appointment['horaLlegadaCheckin'], 11, 5) ?: null;
            }
        }

        return $appointment + [
            'estadoOperativo' => $operational,
            'colorKey' => $colorKey,
            'horaInicioCorta' => $start,
            'horaFinCorta' => $end,
            'horaCorta' => $start.'–'.$end,
            'startMinutes' => $startMinutes,
            'endMinutes' => $endMinutes,
            'durationMinutes' => $endMinutes - $startMinutes,
            'esHoy' => $isToday,
            'checkinRegistrado' => $checkinRegistered,
            'horaLlegadaCorta' => $arrivalShort,
            'puedeConfirmarTurno' => $canConfirmTurn,
            'puedeReprogramar' => in_array($appointment['estado'] ?? '', ['Confirmada', 'Afectada/Pendiente Reprogramación'], true),
            'puedeCancelar' => AppointmentPresentation::canCancel($appointment, ['checkinRegistrado' => $checkinRegistered]),
            'puedeInasistencia' => AppointmentPresentation::canMarkAbsence($appointment, ['checkinRegistrado' => $checkinRegistered]),
        ];
    }

    public static function colorKeyFor(string $operationalState, bool $isEmergency = false): string
    {
        if ($isEmergency && ! in_array($operationalState, ['Cancelada', 'Reprogramada', 'Atendida'], true)) {
            return 'emergency';
        }

        return match ($operationalState) {
            'Confirmada' => 'confirmed',
            'En Espera' => 'waiting',
            'En Atención' => 'inprogress',
            'Atendida' => 'done',
            'No Asistió', 'Afectada/Pendiente Reprogramación' => 'warning',
            'Cancelada', 'Reprogramada' => 'cancelled',
            default => 'confirmed',
        };
    }

    /**
     * @return array<int, array{key: string, label: string, hint: string}>
     */
    public static function legend(): array
    {
        return [
            ['key' => 'confirmed', 'label' => 'Confirmada', 'hint' => 'Por llegar'],
            ['key' => 'waiting', 'label' => 'En Espera', 'hint' => 'Turno confirmado'],
            ['key' => 'inprogress', 'label' => 'En Atención', 'hint' => 'Con médico'],
            ['key' => 'done', 'label' => 'Atendida', 'hint' => 'Finalizada'],
            ['key' => 'warning', 'label' => 'Incidencia / Reprog.', 'hint' => 'Atención requerida'],
            ['key' => 'cancelled', 'label' => 'Cancelada', 'hint' => 'Sin vigencia'],
            ['key' => 'emergency', 'label' => 'Emergencia', 'hint' => 'Prioridad clínica'],
        ];
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $byDate
     * @return array<int, array<int, array<string, mixed>>>
     */
    private static function buildMonthWeeks(
        CarbonImmutable $start,
        CarbonImmutable $end,
        int $targetMonth,
        string $todayStr,
        string $selectedStr,
        array $byDate,
    ): array {
        $weeks = [];
        $cursor = $start;
        while ($cursor->lessThanOrEqualTo($end)) {
            $week = [];
            for ($i = 0; $i < 7; $i++) {
                $dateStr = $cursor->toDateString();
                $dayAppointments = $byDate[$dateStr] ?? [];
                $week[] = [
                    'date' => $dateStr,
                    'dayNumber' => $cursor->day,
                    'dayLabel' => self::formatLongDate($cursor),
                    'shortLabel' => self::DAYS_SHORT_ES[$cursor->isoWeekday()].' '.$cursor->day,
                    'inCurrentMonth' => $cursor->month === $targetMonth,
                    'isToday' => $dateStr === $todayStr,
                    'isSelected' => $dateStr === $selectedStr,
                    'isWeekend' => $cursor->isWeekend(),
                    'appointments' => $dayAppointments,
                    'total' => count($dayAppointments),
                    'pendingConfirmCount' => count(array_filter($dayAppointments, fn (array $a): bool => (bool) ($a['puedeConfirmarTurno'] ?? false))),
                    'waitingCount' => count(array_filter($dayAppointments, fn (array $a): bool => ($a['estadoOperativo'] ?? '') === 'En Espera')),
                ];
                $cursor = $cursor->addDay();
            }
            $weeks[] = $week;
        }

        return $weeks;
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $byDate
     * @return array<int, array<string, mixed>>
     */
    private static function buildWeekDays(
        CarbonImmutable $reference,
        string $todayStr,
        string $selectedStr,
        array $byDate,
    ): array {
        $start = $reference->startOfWeek(CarbonImmutable::MONDAY);
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $day = $start->addDays($i);
            $dateStr = $day->toDateString();
            $dayAppointments = $byDate[$dateStr] ?? [];
            $days[] = [
                'date' => $dateStr,
                'dayNumber' => $day->day,
                'dayName' => self::DAYS_ES[$day->isoWeekday()],
                'dayShort' => self::DAYS_SHORT_ES[$day->isoWeekday()],
                'monthShort' => self::MONTHS_SHORT_ES[$day->month],
                'isToday' => $dateStr === $todayStr,
                'isSelected' => $dateStr === $selectedStr,
                'isWeekend' => $day->isWeekend(),
                'appointments' => $dayAppointments,
                'total' => count($dayAppointments),
            ];
        }

        return $days;
    }

    /**
     * @param  array<int, array<string, mixed>>  $appointments
     * @return array<int, array{hour: int, label: string, startMinutes: int}>
     */
    private static function computeHourSlots(array $appointments): array
    {
        $minHour = 7;
        $maxHour = 19;

        foreach ($appointments as $item) {
            $startHour = intdiv((int) ($item['startMinutes'] ?? 480), 60);
            $endHour = intdiv(max(0, ((int) ($item['endMinutes'] ?? 510)) - 1), 60);
            $minHour = min($minHour, max(0, $startHour));
            $maxHour = max($maxHour, min(23, $endHour));
        }

        $slots = [];
        for ($h = $minHour; $h <= $maxHour; $h++) {
            $slots[] = [
                'hour' => $h,
                'label' => sprintf('%02d:00', $h),
                'startMinutes' => $h * 60,
            ];
        }

        return $slots;
    }

    /**
     * @param  array<int, array<string, mixed>>  $appointments
     * @return array{total: int, porConfirmar: int, enEspera: int, enAtencion: int, atendidas: int, emergencias: int}
     */
    private static function summarize(array $appointments): array
    {
        $summary = [
            'total' => count($appointments),
            'porConfirmar' => 0,
            'enEspera' => 0,
            'enAtencion' => 0,
            'atendidas' => 0,
            'emergencias' => 0,
        ];

        foreach ($appointments as $item) {
            $state = (string) ($item['estadoOperativo'] ?? '');
            if ($state === 'Confirmada') {
                $summary['porConfirmar']++;
            } elseif ($state === 'En Espera') {
                $summary['enEspera']++;
            } elseif ($state === 'En Atención') {
                $summary['enAtencion']++;
            } elseif ($state === 'Atendida') {
                $summary['atendidas']++;
            }
            if (! empty($item['esEmergencia']) && ! in_array($state, ['Cancelada', 'Reprogramada'], true)) {
                $summary['emergencias']++;
            }
        }

        return $summary;
    }

    private static function shiftDate(CarbonImmutable $reference, string $view, int $direction): string
    {
        return match ($view) {
            'semana' => $reference->addWeeks($direction)->toDateString(),
            'dia' => $reference->addDays($direction)->toDateString(),
            default => $reference->startOfMonth()->addMonths($direction)->toDateString(),
        };
    }

    private static function formatPeriodLabel(
        CarbonImmutable $reference,
        string $view,
        CarbonImmutable $start,
        CarbonImmutable $end,
    ): string {
        if ($view === 'dia') {
            return self::formatLongDate($reference);
        }
        if ($view === 'semana') {
            if ($start->month === $end->month) {
                return sprintf('%d – %d de %s %d', $start->day, $end->day, strtolower(self::MONTHS_ES[$start->month]), $end->year);
            }

            return sprintf('%d %s – %d %s %d', $start->day, self::MONTHS_SHORT_ES[$start->month], $end->day, self::MONTHS_SHORT_ES[$end->month], $end->year);
        }

        return self::MONTHS_ES[$reference->month].' '.$reference->year;
    }

    public static function formatLongDate(CarbonImmutable $date): string
    {
        return sprintf(
            '%s %d de %s de %d',
            self::DAYS_ES[$date->isoWeekday()],
            $date->day,
            strtolower(self::MONTHS_ES[$date->month]),
            $date->year,
        );
    }

    private static function toMinutes(string $hhmm): int
    {
        $parts = explode(':', $hhmm);
        $hours = (int) ($parts[0] ?? 0);
        $minutes = (int) ($parts[1] ?? 0);

        return max(0, min(24 * 60, ($hours * 60) + $minutes));
    }
}
