@extends('layouts.administracion')
@php
    $editing = ! empty($record);
    $title = $editing ? 'Editar horario' : 'Agregar horario';
    $days = $dayLabels ?? [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];
    $existingByDay = collect($schedules ?? [])
        ->where('estado', 'Activo')
        ->sortBy('horaInicio')
        ->groupBy('diaSemana');

    if (session()->hasOldInput()) {
        $oldDays = old('diasSemana');
        if (is_array($oldDays)) {
            $selectedDays = array_map('intval', $oldDays);
        } elseif (filled(old('diaSemana'))) {
            $selectedDays = [(int) old('diaSemana')];
        } else {
            $selectedDays = [];
        }
    } else {
        $selectedDays = [];
    }

    $dayError = $errors->first('diasSemana') ?: $errors->first('diasSemana.*') ?: $errors->first('diaSemana');
@endphp
@section('admin_title', $title)
@section('breadcrumb')<a href="{{ route('administracion.agendas.index', ['medico' => $doctor['codMed']]) }}">Agenda de {{ $doctor['nombreCompleto'] }}</a><span aria-hidden="true">/</span>{{ $title }}@endsection
@section('admin_content')
    <x-admin.heading :title="$title" :description="$doctor['nombreCompleto'].' · Los campos con * son obligatorios.'" />
    <x-admin.form :action="$editing ? route('administracion.agendas.update', [$doctor['codMed'], $record['codHor']]) : route('administracion.agendas.store', $doctor['codMed'])" :method="$editing ? 'PUT' : 'POST'">
        @if($editing)
            <x-admin.field name="diaSemana" label="Día de atención" type="select" :value="$record['diaSemana'] ?? 1" required :options="$days" />
        @else
            <fieldset id="diasSemana" class="a-day-picker" data-day-picker @if($dayError) aria-describedby="diasSemana-error" @endif>
                <legend>Días de atención <span aria-hidden="true">*</span><span class="sr-only"> (obligatorio)</span></legend>
                <div class="a-day-picker__header">
                    <p class="a-help">Marca uno o varios días para aplicar el mismo horario de una sola vez.</p>
                    <div class="a-day-presets" role="group" aria-label="Selección rápida de días">
                        <button type="button" class="a-day-preset" data-day-preset="1,2,3,4,5">Lun – Vie</button>
                        <button type="button" class="a-day-preset" data-day-preset="1,2,3,4,5,6">Lun – Sáb</button>
                        <button type="button" class="a-day-preset" data-day-preset="1,2,3,4,5,6,7">Todos</button>
                        <button type="button" class="a-day-preset a-day-preset--clear" data-day-preset="">Limpiar</button>
                    </div>
                </div>

                <div class="a-day-grid">
                    @foreach($days as $dayNumber => $dayLabel)
                        @php
                            $dayShifts = $existingByDay->get($dayNumber, collect());
                            $checked = in_array($dayNumber, $selectedDays, true);
                        @endphp
                        <label class="a-day-chip {{ $checked ? 'is-selected' : '' }}">
                            <input
                                type="checkbox"
                                name="diasSemana[]"
                                value="{{ $dayNumber }}"
                                data-day-name="{{ $dayLabel }}"
                                @checked($checked)
                                @if($dayError) aria-invalid="true" @endif
                            >
                            <span class="a-day-chip__content">
                                <strong>{{ $dayLabel }}</strong>
                                @if($dayShifts->isNotEmpty())
                                    <small>{{ $dayShifts->map(fn ($s) => substr($s['horaInicio'], 0, 5).'–'.substr($s['horaFin'], 0, 5))->join(', ') }}</small>
                                @else
                                    <small class="a-day-chip__free">Sin turnos</small>
                                @endif
                            </span>
                        </label>
                    @endforeach
                </div>

                <p class="a-day-summary" data-day-summary role="status" aria-live="polite">
                    @if(count($selectedDays) > 0)
                        {{ count($selectedDays) }} {{ count($selectedDays) === 1 ? 'día seleccionado' : 'días seleccionados' }}: {{ collect($selectedDays)->map(fn ($d) => $days[$d] ?? $d)->join(', ') }}.
                    @else
                        Selecciona al menos un día para aplicar este horario.
                    @endif
                </p>

                @if($dayError)
                    <p id="diasSemana-error" class="a-field-error">{{ $dayError }}</p>
                @endif
            </fieldset>
        @endif

        <fieldset><legend>Horario de atención</legend><div class="a-form-grid">
            <x-admin.field name="horaInicio" label="Hora de inicio" type="time" :value="substr($record['horaInicio'] ?? '', 0, 5)" required />
            <x-admin.field name="horaFin" label="Hora de fin" type="time" :value="substr($record['horaFin'] ?? '', 0, 5)" required />
        </div></fieldset>
        <fieldset><legend>Descanso opcional</legend><p class="a-help">Completa ambas horas de descanso o deja ambas vacías. El descanso debe quedar dentro del horario.</p><div class="a-form-grid">
            <x-admin.field name="pausaInicio" label="Inicio del descanso" type="time" :value="substr($record['pausaInicio'] ?? '', 0, 5)" />
            <x-admin.field name="pausaFin" label="Fin del descanso" type="time" :value="substr($record['pausaFin'] ?? '', 0, 5)" />
        </div></fieldset>
        <x-admin.notice>Los horarios superpuestos o los cambios incompatibles con citas futuras se rechazan y se informa el motivo. Al seleccionar varios días, todos se validan en conjunto antes de guardarse.</x-admin.notice>
        <div class="a-actions">
            <x-admin.button data-day-submit>{{ $editing ? 'Guardar horario' : 'Guardar horarios' }}</x-admin.button>
            <x-admin.button variant="secondary" :href="route('administracion.agendas.index', ['medico' => $doctor['codMed']])">Cancelar</x-admin.button>
        </div>
    </x-admin.form>
@endsection
