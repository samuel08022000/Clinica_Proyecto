<?php

namespace App\Http\Controllers\Administracion;

use App\Http\Requests\Administracion\AgendaInsightsRequest;
use App\Http\Requests\Administracion\DuracionRequest;
use App\Http\Requests\Administracion\EstadoRequest;
use App\Http\Requests\Administracion\HorarioRequest;
use App\Services\Administration\AgendaPlanningService;

class AgendaController extends AdminController
{
    public function index(AgendaInsightsRequest $request, AgendaPlanningService $planning)
    {
        return view('administracion.agendas.index', $planning->page($request->validated()));
    }

    public function create(string $medico)
    {
        return $this->form($medico);
    }

    public function edit(string $medico, string $horario)
    {
        return $this->form($medico, $horario);
    }

    private const DAY_LABELS = [
        1 => 'Lunes',
        2 => 'Martes',
        3 => 'Miércoles',
        4 => 'Jueves',
        5 => 'Viernes',
        6 => 'Sábado',
        7 => 'Domingo',
    ];

    private function form(string $medico, ?string $horario = null)
    {
        $doctor = $this->backend->request('GET', 'personal/medicos/'.$medico);
        $schedules = $this->backend->request('GET', 'administracion/medicos/'.$medico.'/horarios');
        $record = [];
        if ($horario) {
            $record = collect($schedules)->firstWhere('codHor', $horario);
            abort_unless($record, 404);
        }

        return view('administracion.agendas.form', [
            'doctor' => $doctor,
            'record' => $record,
            'schedules' => $schedules,
            'dayLabels' => self::DAY_LABELS,
        ]);
    }

    public function store(HorarioRequest $request, string $medico)
    {
        $data = $request->validated();

        if (isset($data['diasSemana']) && is_array($data['diasSemana'])) {
            $days = array_values(array_unique(array_map('intval', $data['diasSemana'])));
            sort($days);

            $base = collect($data)->except(['diaSemana', 'diasSemana'])->all();

            if (count($days) === 1) {
                $base['diaSemana'] = $days[0];

                return $this->save('POST', 'administracion/medicos/'.$medico.'/horarios', $base, 'administracion.agendas.index', ['medico' => $medico]);
            }

            $base['diasSemana'] = $days;
            $this->backend->request('POST', 'administracion/medicos/'.$medico.'/horarios', $base);
            $names = collect($days)->map(fn (int $day): string => self::DAY_LABELS[$day] ?? (string) $day)->join(', ');

            return redirect()
                ->route('administracion.agendas.index', ['medico' => $medico])
                ->with('success', 'Se agregaron '.count($days).' horarios correctamente ('.$names.').');
        }

        $data['diaSemana'] = (int) $data['diaSemana'];

        return $this->save('POST', 'administracion/medicos/'.$medico.'/horarios', $data, 'administracion.agendas.index', ['medico' => $medico]);
    }

    public function update(HorarioRequest $request, string $medico, string $horario)
    {
        $this->assertSchedule($medico, $horario);
        $data = $request->validated();
        $data['diaSemana'] = (int) $data['diaSemana'];

        return $this->save('PUT', 'administracion/horarios/'.$horario, $data, 'administracion.agendas.index', ['medico' => $medico]);
    }

    public function estado(EstadoRequest $request, string $medico, string $horario)
    {
        $this->assertSchedule($medico, $horario);

        return $this->save('PUT', 'administracion/horarios/'.$horario.'/estado', $request->safe()->only('estado'), 'administracion.agendas.index', ['medico' => $medico]);
    }

    private function assertSchedule(string $medico, string $horario): void
    {
        $rows = $this->backend->request('GET', 'administracion/medicos/'.$medico.'/horarios');
        abort_unless(collect($rows)->contains('codHor', $horario), 404);
    }

    public function duracion(DuracionRequest $request, string $medico)
    {
        return $this->save('PUT', 'administracion/medicos/'.$medico.'/duracion', ['duracionConsultaMin' => (int) $request->validated('duracionConsultaMin')],
            'administracion.agendas.index', ['medico' => $medico]);
    }
}
