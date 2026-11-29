@extends('layouts.administracion')
@section('admin_title', 'Agendas y horarios')
@section('breadcrumb', 'Agendas y horarios')
@section('admin_content')
    <x-admin.heading title="Agendas y horarios" description="Revisa la atención registrada y organiza la jornada del profesional.">
        @if($doctor)
            @if(app(\App\Services\Clinical\CupoService::class)->disponible(request()))
                <x-admin.button variant="secondary" :href="route('administracion.cupos.configuration', $doctor['codMed'])">Política y preventivos</x-admin.button>
            @endif
            <x-admin.button :href="route('administracion.agendas.create', $doctor['codMed'])"><x-admin.icon name="plus" />Agregar horario</x-admin.button>
        @endif
    </x-admin.heading>
    <form method="GET" action="{{ route('administracion.agendas.index') }}" class="a-agenda-filters" data-agenda-filters aria-describedby="agenda-filter-status">
        <x-admin.field name="medico" label="Profesional" type="select" :value="$doctor['codMed'] ?? ''" :options="['' => 'Selecciona un médico'] + collect($doctors)->pluck('nombreCompleto', 'codMed')->all()" />
        @if(count($specialties) > 0)
            <x-admin.field name="especialidad" label="Especialidad" type="select" :value="$selectedSpecialty['code'] ?? ''" :options="collect($specialties)->pluck('name', 'code')->all()" />
        @endif
        <x-admin.field name="periodo" label="Atenciones registradas" type="select" :value="$period['days']" :options="[7 => 'Últimos 7 días', 30 => 'Últimos 30 días', 90 => 'Últimos 90 días']" />
        @if($doctor)
            <x-admin.field name="fecha" label="Jornada para revisar" type="date" :value="$planningDate" :min="$capturedAt->format('Y-m-d')" :max="$capturedAt->modify('+14 days')->format('Y-m-d')" />
        @endif
        <noscript><x-admin.button variant="secondary">Consultar agenda</x-admin.button></noscript>
    </form>
    <div class="a-agenda-section-heading"><p class="a-help" id="agenda-filter-status" role="status">La información se actualiza al cambiar la selección.</p>@if($doctor)<a class="a-small" href="{{ route('administracion.agendas.index', ['medico' => $doctor['codMed'], 'especialidad' => $selectedSpecialty['code'] ?? null, 'periodo' => $period['days'], 'fecha' => $planningDate]) }}">Actualizar información</a>@endif</div>
    @if($doctor)
        <section class="a-agenda-profile" aria-labelledby="professional-title">
            <div><h2 id="professional-title">{{ $doctor['nombreCompleto'] }}</h2><p>{{ $selectedSpecialty['name'] ?? 'Sin especialidad activa' }} · <x-admin.badge :value="$doctor['estado']" /></p></div>
            <div><span class="a-muted a-small">Turno de la especialidad</span><strong>{{ $selectedSpecialty ? $selectedSpecialty['duration'].' min' : 'Sin configurar' }}</strong><a href="#configuracion-actual">Gestionar horarios y duración</a></div>
        </section>
        @if($statistics)
            @include('administracion.agendas.insights')
            @include('administracion.agendas.recommendation')
        @else
            <p class="a-panel">Vincula una especialidad activa para consultar estadísticas y revisar una jornada.</p>
        @endif
        <section class="a-stack a-agenda-management" id="configuracion-actual" aria-labelledby="week-title">
            <div class="a-actions"><div><h2 id="week-title">Configuración actual de la semana</h2><p class="a-help">Los cambios se realizan manualmente con los formularios habituales.</p></div><x-admin.button variant="secondary" :href="route('administracion.agendas.create', $doctor['codMed'])">Agregar horario</x-admin.button></div>
            <div class="a-week">
                @foreach([1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'] as $day => $label)
                    <div class="a-day"><h3>{{ $label }}</h3><div class="a-stack">
                        @forelse(collect($schedules)->where('diaSemana', $day)->sortBy('horaInicio') as $schedule)
                            <div>
                                <div class="a-shift"><span>{{ substr($schedule['horaInicio'], 0, 5) }} – {{ substr($schedule['horaFin'], 0, 5) }}</span><span class="a-muted">{{ $schedule['pausaInicio'] ? 'Descanso '.substr($schedule['pausaInicio'], 0, 5).' – '.substr($schedule['pausaFin'], 0, 5) : 'Sin descanso' }}</span><x-admin.badge :value="$schedule['estado']" /><a href="{{ route('administracion.agendas.edit', [$doctor['codMed'], $schedule['codHor']]) }}" aria-label="Editar horario del {{ strtolower($label) }} a las {{ substr($schedule['horaInicio'], 0, 5) }}">Editar</a></div>
                                <x-admin.state :action="route('administracion.agendas.estado', [$doctor['codMed'], $schedule['codHor']])" :state="$schedule['estado']" :name="'horario '.$schedule['codHor']" impact="El cambio modifica la disponibilidad futura. Si afecta reservas vigentes, el servicio informará el conflicto y conservará el horario." />
                            </div>
                        @empty<p class="a-muted a-small">Sin horario registrado.</p>@endforelse
                    </div></div>
                @endforeach
            </div>
        </section>
        <section class="a-panel a-stack" aria-labelledby="duration-title">
            <h2 id="duration-title">Duración general de consulta</h2>
            <p class="a-muted">Actual: {{ $doctor['duracionConsultaMin'] ? $doctor['duracionConsultaMin'].' minutos' : 'sin duración general' }}. El cambio también alinea la duración de sus vínculos activos por especialidad. Las citas vigentes pueden impedirlo.</p>
            <x-admin.form :action="route('administracion.agendas.duracion', $doctor['codMed'])" method="PUT" confirm="Cambiará la duración general de consulta. Las citas anteriores no se modificarán silenciosamente. ¿Deseas continuar?">
                <x-admin.field name="duracionConsultaMin" label="Nueva duración" type="select" :value="$doctor['duracionConsultaMin'] ?? 30" required :options="[20 => '20 minutos', 30 => '30 minutos', 45 => '45 minutos', 60 => '60 minutos']" />
                <x-admin.confirmation message="Confirmo el cambio de duración general de consulta." />
                <div><x-admin.button variant="secondary">Guardar duración</x-admin.button></div>
            </x-admin.form>
        </section>
    @else<x-admin.empty title="Selecciona un médico" description="Consulta su semana, revisa sus atenciones y recibe sugerencias para organizar la jornada." />@endif
@endsection
