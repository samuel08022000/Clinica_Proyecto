@extends('cupos.shell', ['area' => 'administracion'])
@section('cupos_content')
    @php
        $politica = $configuracion['politica'];
        $hora = fn($valor) => substr($valor ?? '', 0, 5);
        $existentes = $configuracion['preventivos'];
        $turnosPreventivos = collect($agenda['preventivos'])->filter(fn ($turno) => $altasDisponibles || $turno['protegido']);
    @endphp
    <x-admin.heading title="Política y preventivos" :description="$profesional['nombre']">
        <x-admin.button variant="secondary" :href="route('administracion.cupos.index', ['codMed' => $medico])">Ver solicitudes del médico</x-admin.button>
    </x-admin.heading>
    <section class="a-panel a-stack" aria-labelledby="cupos-politica">
        <h2 id="cupos-politica">Política del médico</h2>
        @unless($politica)<x-admin.notice type="warning">Este médico aún no tiene una política. Las ampliaciones y los preventivos requieren una configuración explícita.</x-admin.notice>@endunless
        @if($altasDisponibles)
        <x-admin.form :action="route('administracion.cupos.policy', $medico)" method="PUT" confirm="La política se aplicará a las solicitudes y confirmaciones de este médico. ¿Deseas guardarla?">
            <fieldset><legend>Habilitación</legend><div class="a-form-grid">
                @foreach(['extraordinarios' => 'Cupos extraordinarios', 'preventivos' => 'Cupos preventivos', 'liberacionManual' => 'Liberación manual de preventivos'] as $campo => $etiqueta)
                    <x-admin.field :name="$campo" :label="$etiqueta" type="select" :value="$politica ? (int) $politica[$campo === 'liberacionManual' ? 'liberacion_manual' : $campo] : ''" :options="['' => 'Selecciona una regla', 1 => 'Habilitada', 0 => 'Deshabilitada']" required />
                @endforeach
            </div></fieldset>
            <fieldset><legend>Capacidad y vigencia</legend><div class="a-form-grid">
                <x-admin.field name="limiteDia" label="Máximo de ampliaciones por fecha" type="number" :value="$politica['limite_dia'] ?? ''" min="1" required />
                <x-admin.field name="limiteTurno" label="Máximo de ampliaciones por turno" type="number" :value="$politica['limite_turno'] ?? ''" min="1" required />
                <x-admin.field name="vigenciaMinutos" label="Vigencia de autorización (minutos)" type="number" :value="$politica['vigencia_minutos'] ?? ''" min="1" required />
                <x-admin.field name="ampliacionInicio" label="Inicio permitido de ampliación" type="time" :value="$hora($politica['ampliacion_inicio'] ?? null)" required />
                <x-admin.field name="ampliacionFin" label="Fin permitido de ampliación" type="time" :value="$hora($politica['ampliacion_fin'] ?? null)" required />
            </div></fieldset>
            <div><x-admin.button>Guardar política</x-admin.button></div>
        </x-admin.form>
        @elseif($politica)
            <p class="a-help">Política vigente: hasta {{ $politica['limite_dia'] }} ampliaciones por fecha y {{ $politica['limite_turno'] }} por turno. Edición pausada.</p>
        @endif
    </section>
    <section class="a-panel a-stack" aria-labelledby="cupos-preventivos">
        <h2 id="cupos-preventivos">Cupos preventivos</h2>
        <p class="a-help">La protección abarca todas las especialidades que atiende el médico en ese intervalo.</p>
        <form method="GET" class="a-filter a-filter--compact" action="{{ route('administracion.cupos.configuration', $medico) }}">
            <x-admin.field name="fecha" label="Fecha de la agenda" type="date" :value="$fecha" :min="$hoy" :max="$hasta" required />
            <x-admin.button variant="secondary">Consultar intervalos</x-admin.button>
        </form>
        @if(!$politica || !$politica['preventivos'])
            <x-admin.notice type="warning">La política impide proteger nuevos preventivos.</x-admin.notice>
        @endif
        @if($turnosPreventivos->isNotEmpty())
            <div class="cupos-table"><x-admin.table :headings="['Intervalo', 'Especialidad', 'Protección', 'Acción']" caption="Intervalos preventivos de la fecha">
                @foreach($turnosPreventivos as $turno)
                    <tr>
                        <td data-label="Intervalo">{{ $hora($turno['inicio']) }}–{{ $hora($turno['fin']) }}</td>
                        <td data-label="Especialidad">{{ $turno['especialidad'] }}</td>
                        <td data-label="Protección"><x-admin.badge :value="$turno['protegido'] ? 'Protegido' : 'Libre'" /></td>
                        <td data-label="Acción">
                            @if(!$turno['protegido'] || $turno['liberable'])
                                <x-admin.form :action="route('administracion.cupos.preventive', $turno['slot'])" method="PUT" :confirm="$turno['protegido'] ? '¿Deseas liberar el intervalo preventivo?' : 'El intervalo dejará de ofrecerse para reserva ordinaria. ¿Deseas protegerlo?'">
                                    <input type="hidden" name="codMed" value="{{ $medico }}"><input type="hidden" name="fecha" value="{{ $fecha }}"><input type="hidden" name="protegido" value="{{ (int) !$turno['protegido'] }}">
                                    <div><x-admin.button variant="secondary">{{ $turno['protegido'] ? 'Liberar' : 'Proteger' }}</x-admin.button></div>
                                </x-admin.form>
                            @else<p class="a-help">La política o una autorización vigente impide liberar el intervalo.</p>@endif
                        </td>
                    </tr>
                @endforeach
            </x-admin.table></div>
        @else<p class="a-help">No hay intervalos admisibles para esta fecha.</p>@endif
        @if($existentes)
            <details class="cupos-disclosure"><summary>Preventivos registrados en la ventana de agenda</summary>
                <ul class="cupos-compact-list">
                    @foreach($existentes as $item)
                        <li><a href="{{ route('administracion.cupos.configuration', ['medico' => $medico, 'fecha' => substr($item['inicio'],0,10)]) }}">{{ substr($item['inicio'],0,10) }} · {{ substr($item['inicio'],11,5) }}–{{ substr($item['fin'],11,5) }}</a> <x-admin.badge :value="$item['protegido'] ? 'Protegido' : 'Liberado'" /></li>
                    @endforeach
                </ul>
            </details>
        @endif
    </section>
    <section class="a-panel a-stack" aria-labelledby="cupos-vencimientos">
        <h2 id="cupos-vencimientos">Vencimientos</h2>
        <x-admin.form :action="route('administracion.cupos.expire', $medico)" confirm="Se registrarán las autorizaciones de este médico cuyo plazo ya terminó. ¿Deseas continuar?">
            <div><x-admin.button variant="secondary">Registrar vencimientos</x-admin.button></div>
        </x-admin.form>
    </section>
@endsection
