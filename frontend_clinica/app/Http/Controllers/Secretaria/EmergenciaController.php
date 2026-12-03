<?php

namespace App\Http\Controllers\Secretaria;

use App\Exceptions\ClinicalOperationException;
use App\Http\Requests\Secretaria\EmergencyBrowseRequest;
use App\Http\Requests\Secretaria\EmergencyStoreRequest;
use App\Services\Notifications\AppointmentNotificationService;
use App\Services\Reception\EmergenciaService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class EmergenciaController extends ReceptionController
{
    public function create(EmergencyBrowseRequest $request, EmergenciaService $emergencias): View
    {
        $filters = array_filter($request->validated(), fn ($value) => $value !== null && $value !== '');
        $patient = isset($filters['codPac']) ? $this->read('pacientes/'.$filters['codPac']) : null;
        $patients = ! $patient && isset($filters['q']) ? $this->read('pacientes', ['q' => $filters['q']])['pacientes'] : null;
        $specialties = $patient && $patient['habilitadoParaReservar'] ? $this->read('especialidades') : [];
        $specialty = collect($specialties)->firstWhere('codEsp', $filters['codEsp'] ?? null);
        $doctors = $specialty ? $this->read('medicos', ['codEsp' => $specialty['codEsp']]) : [];
        $doctor = $specialty && isset($filters['codMed'])
            ? collect($doctors)->firstWhere('codMed', $filters['codMed'])
            : null;

        $today = CarbonImmutable::now('America/La_Paz')->toDateString();
        $lastDay = CarbonImmutable::now('America/La_Paz')->addDays(14)->toDateString();
        $date = $filters['fecha'] ?? $today;

        $agenda = null;
        $simulation = null;
        $simulationError = null;

        if ($patient && $patient['habilitadoParaReservar'] && $specialty && $doctor && $date >= $today && $date <= $lastDay) {
            try {
                $agenda = $emergencias->agendaDia($doctor['codMed'], $specialty['codEsp'], $date);
            } catch (ClinicalOperationException $exception) {
                if (! in_array($exception->status, [400, 404, 409, 422, 503], true)) {
                    throw $exception;
                }
                $simulationError = $exception->getMessage();
            }

            if ($agenda !== null && ! empty($filters['horaInicio'])) {
                try {
                    $simulation = $emergencias->simular(
                        $patient['codPac'],
                        $doctor['codMed'],
                        $specialty['codEsp'],
                        $date,
                        $filters['horaInicio'],
                    );
                } catch (ClinicalOperationException $exception) {
                    if (! in_array($exception->status, [400, 403, 404, 409, 422, 503], true)) {
                        throw $exception;
                    }
                    $simulationError = $exception->getMessage();
                }
            }
        }

        return view('secretaria.emergencias.create', compact(
            'patient', 'patients', 'specialties', 'specialty', 'doctors', 'doctor',
            'filters', 'today', 'lastDay', 'date', 'agenda', 'simulation', 'simulationError',
        ));
    }

    public function store(EmergencyStoreRequest $request, EmergenciaService $emergencias, AppointmentNotificationService $notifications): RedirectResponse
    {
        $data = $request->validated();

        try {
            $result = $emergencias->registrar(
                $data['codPac'],
                $data['codMed'],
                $data['codEsp'],
                $data['fecha'],
                $data['horaInicio'],
                $data['motivo'],
            );
        } catch (ClinicalOperationException $exception) {
            if (! in_array($exception->status, [400, 403, 404, 409, 422, 503], true)) {
                throw $exception;
            }

            return redirect()->route('secretaria.emergencias.create', array_intersect_key($data, array_flip(['codPac', 'codEsp', 'codMed', 'fecha', 'horaInicio'])))
                ->withInput($request->only(['motivo']))
                ->withErrors(['api' => $exception->getMessage()])
                ->with('api_status', $exception->status);
        }

        $mailState = $notifications->sendConfirmation($result['cod_cit']);
        foreach ($result['desplazados'] ?? [] as $moved) {
            if (! empty($moved['cod_cit'])) {
                $notifications->sendDisplacementNotification($moved['cod_cit']);
            }
        }

        $movedCount = (int) ($result['cantidad_desplazados'] ?? 0);
        $summary = match (true) {
            $movedCount === 0 => 'Emergencia registrada en un espacio libre sin mover otras citas.',
            ! empty($result['requiere_extension']) => sprintf(
                'Emergencia registrada. Se recorrieron %d %s y se agregó una extensión al final del turno (%s–%s · %d/%d).',
                $movedCount,
                $movedCount === 1 ? 'cita' : 'citas',
                $result['extension_intervalo']['hora_inicio'] ?? '',
                $result['extension_intervalo']['hora_fin'] ?? '',
                (int) ($result['extensiones_usadas_despues'] ?? 0),
                (int) ($result['extensiones_maximo'] ?? 2),
            ),
            default => sprintf(
                'Emergencia registrada. Se recorrieron %d %s hasta el siguiente espacio libre (sin extender el turno).',
                $movedCount,
                $movedCount === 1 ? 'cita' : 'citas',
            ),
        };

        $mailNote = $mailState === 'Enviada'
            ? ' El pase QR fue enviado por correo.'
            : ' El pase QR queda disponible en el portal del paciente.';

        return redirect()->route('secretaria.citas.show', $result['cod_cit'])
            ->with('success', $summary.$mailNote)
            ->with('emergency_result', $result);
    }
}
