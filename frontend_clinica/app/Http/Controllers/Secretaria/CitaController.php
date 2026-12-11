<?php

namespace App\Http\Controllers\Secretaria;

use App\Exceptions\ClinicalOperationException;
use App\Http\Requests\Secretaria\AppointmentActionRequest;
use App\Http\Requests\Secretaria\AppointmentFiltersRequest;
use App\Http\Requests\Secretaria\RescheduleRequest;
use App\Http\Requests\Secretaria\ReservationBrowseRequest;
use App\Services\Notifications\AppointmentNotificationService;
use App\Support\AppointmentPresentation;
use App\Support\SecretaryCalendarBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CitaController extends ReceptionController
{
    public function index(AppointmentFiltersRequest $request): View
    {
        $filters = $request->filters();

        if (! $request->isCalendarMode()) {
            return view('secretaria.citas.index', [
                'mode' => 'tabla',
                'page' => $this->read('citas', $filters),
                'filters' => $filters,
                'calendar' => null,
                'specialties' => [],
                'calendarFilters' => [],
            ]);
        }

        $today = CarbonImmutable::now(SecretaryCalendarBuilder::TIMEZONE)->startOfDay();
        $view = $request->calendarView();
        $referenceRaw = $request->validated('fecha');
        $reference = is_string($referenceRaw) && $referenceRaw !== ''
            ? CarbonImmutable::createFromFormat('Y-m-d', $referenceRaw, SecretaryCalendarBuilder::TIMEZONE)->startOfDay()
            : $today;

        $selectedRaw = $request->validated('dia');
        $selectedDay = is_string($selectedRaw) && $selectedRaw !== ''
            ? CarbonImmutable::createFromFormat('Y-m-d', $selectedRaw, SecretaryCalendarBuilder::TIMEZONE)->startOfDay()
            : ($view === 'dia' ? $reference : null);

        $range = SecretaryCalendarBuilder::rangeFor($reference, $view);
        $calendarFilters = $request->calendarFilters();

        $query = array_filter([
            'desde' => $range['desde'],
            'hasta' => $range['hasta'],
            'calendario' => 1,
            'size' => 500,
        ] + $calendarFilters, static fn ($value): bool => $value !== null && $value !== '');

        $page = $this->read('citas', $query);

        $clinicToday = isset($page['fechaClinica']) && is_string($page['fechaClinica'])
            ? CarbonImmutable::createFromFormat('Y-m-d', $page['fechaClinica'], SecretaryCalendarBuilder::TIMEZONE)->startOfDay()
            : $today;

        $rawSpecialties = $this->read('especialidades');
        $specialties = array_values(array_filter(
            is_array($rawSpecialties) ? $rawSpecialties : [],
            static fn ($item): bool => is_array($item) && isset($item['codEsp'], $item['nombreEspecialidad']),
        ));

        $calendar = SecretaryCalendarBuilder::build(
            is_array($page['citas'] ?? null) ? $page['citas'] : [],
            $reference,
            $clinicToday,
            $view,
            $selectedDay,
        );

        return view('secretaria.citas.index', [
            'mode' => 'calendario',
            'page' => $page,
            'filters' => $filters,
            'calendar' => $calendar,
            'specialties' => $specialties,
            'calendarFilters' => $calendarFilters,
        ]);
    }

    public function confirmTurn(Request $request, string $cita): RedirectResponse|JsonResponse
    {
        try {
            $attendance = $this->write('citas/'.$cita.'/confirmar-turno', [], 'En Espera');
        } catch (ClinicalOperationException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $exception->getMessage(),
                    'error' => $exception->errorCode,
                ], $exception->status);
            }

            if (! in_array($exception->status, [400, 404, 409, 422, 502, 503], true)) {
                throw $exception;
            }

            return back()
                ->with('api_status', $exception->status)
                ->withErrors(['api' => $exception->getMessage()]);
        }

        app(AppointmentNotificationService::class)->sendCheckinNotification($attendance['codCit']);

        $message = 'Turno confirmado. El paciente pasó a En Espera.';
        if ($request->expectsJson()) {
            return response()->json($attendance + [
                'estadoOperativo' => 'En Espera',
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    public function show(string $cita): View
    {
        return view('secretaria.citas.show', $this->details($cita));
    }

    public function cancel(string $cita): View
    {
        return view('secretaria.citas.action', $this->details($cita) + ['action' => 'cancelar']);
    }

    public function absence(string $cita): View
    {
        return view('secretaria.citas.action', $this->details($cita) + ['action' => 'inasistencia']);
    }

    public function cancelStore(AppointmentActionRequest $request, string $cita): RedirectResponse
    {
        $result = $this->write('citas/'.$cita.'/cancelar', $request->safe()->only('motivo'), 'Cancelada');

        return redirect()->route('secretaria.citas.show', $cita)->with('success', 'La cancelación fue registrada.')->with('appointment_result', $result);
    }

    public function absenceStore(AppointmentActionRequest $request, string $cita): RedirectResponse
    {
        // The API accepts an empty object; no actor or manual timestamp is forwarded.
        $result = $this->write('citas/'.$cita.'/inasistencia', [], 'No Asistió');

        return redirect()->route('secretaria.citas.show', $cita)->with('success', 'La inasistencia fue registrada.')->with('appointment_result', $result);
    }

    public function rescheduleStore(RescheduleRequest $request, string $cita): RedirectResponse
    {
        $result = $this->write('citas/'.$cita.'/reprogramar', $request->safe()->only(['codSlot', 'motivo']), 'Confirmada');
        app(AppointmentNotificationService::class)->sendConfirmation($result['codCit']);

        return redirect()->route('secretaria.citas.show', $result['codCit'])
            ->with('success', 'La cita fue reprogramada conservando su trazabilidad.')
            ->with('appointment_result', $result);
    }

    public function reschedule(ReservationBrowseRequest $request, string $cita): View
    {
        $appointment = $this->read('citas/'.$cita);
        if (! in_array($appointment['estado'], ['Confirmada', 'Afectada/Pendiente Reprogramación'], true)) {
            throw new ClinicalOperationException(409, 'La cita ya no admite reprogramación. Actualiza su detalle.', 'CONFLICTO');
        }
        $filters = $request->validated();
        $doctors = $this->read('medicos', ['codEsp' => $appointment['codEsp']]);
        $slots = isset($filters['fecha']) ? $this->read('disponibilidad', array_filter([
            'codPac' => $appointment['codPac'], 'codEsp' => $appointment['codEsp'],
            'codMed' => $filters['codMed'] ?? null, 'fecha' => $filters['fecha'],
        ])) : [];
        $today = CarbonImmutable::now('America/La_Paz');

        return view('secretaria.citas.reprogramar', compact('appointment', 'doctors', 'slots', 'filters') + [
            'today' => $today->toDateString(), 'lastDay' => $today->addDays(14)->toDateString(),
        ]);
    }

    private function details(string $cita): array
    {
        $appointment = $this->read('citas/'.$cita);
        $attendance = $this->read('citas/'.$cita.'/asistencia');

        return compact('appointment', 'attendance') + [
            'canCancel' => AppointmentPresentation::canCancel($appointment, $attendance),
            'canMarkAbsence' => AppointmentPresentation::canMarkAbsence($appointment, $attendance),
            'canConfirmTurn' => $appointment['estado'] === 'Confirmada'
                && ! ($attendance['checkinRegistrado'] ?? filled($attendance['horaLlegadaCheckin'] ?? null))
                && ($appointment['fecha'] ?? '') === CarbonImmutable::now(SecretaryCalendarBuilder::TIMEZONE)->toDateString(),
        ];
    }
}
