@extends('cupos.shell')
@section('cupos_content')
    @php
        $ruta = $area.'.cupos.index';
        $offset = (int) ($filtros['offset'] ?? 0);
        $filtroBase = \Illuminate\Support\Arr::except($filtros, ['offset']);
        $indicadores = $bandeja['indicadores'];
    @endphp
    <x-admin.heading title="Cupos prioritarios" :description="$area === 'medico' ? 'Revisa las solicitudes de tu agenda y decide el intervalo de atención.' : 'Consulta y da seguimiento a solicitudes de cita prioritarias.'">
        @if($area === 'secretaria')
            @if($altasDisponibles)<x-admin.button :href="route('secretaria.reservas.create')">Buscar turnos</x-admin.button>@endif
        @elseif($area === 'medico')
            <x-admin.button variant="secondary" :href="route('medico.agenda.index')">Ver mi agenda</x-admin.button>
        @elseif(filled($filtros['codMed'] ?? null))
            <x-admin.button :href="route('administracion.cupos.configuration', ['medico' => $filtros['codMed'], 'fecha' => $filtros['fecha'] ?? null])">Política y preventivos</x-admin.button>
        @else
            <x-admin.button variant="secondary" :href="route('administracion.agendas.index')">Agendas y horarios</x-admin.button>
        @endif
    </x-admin.heading>
    <form method="GET" class="a-filter" action="{{ route($ruta) }}">
        <x-admin.field name="fecha" label="Fecha solicitada" type="date" :value="$filtros['fecha'] ?? ''" />
        <x-admin.field name="estado" label="Estado" type="select" :value="$filtros['estado'] ?? ''"
            :options="['' => 'Todos'] + array_combine(\App\Http\Requests\CupoRequest::ESTADOS, \App\Http\Requests\CupoRequest::ESTADOS)" />
        @if($area !== 'medico')
            <x-admin.field name="codMed" label="Médico" type="select" :value="$filtros['codMed'] ?? ''"
                :options="['' => 'Todos los médicos'] + array_column($bandeja['medicos'], 'nombre', 'codigo')" />
        @endif
        <div class="a-actions"><x-admin.button variant="secondary">Filtrar</x-admin.button><x-admin.button variant="text" :href="route($ruta)">Limpiar</x-admin.button></div>
    </form>
    @if($indicadores !== null)
        <section class="a-panel a-stack" aria-labelledby="cupos-indicadores">
            <div><h2 id="cupos-indicadores">Actividad de cupos</h2><p class="a-help">Los utilizados son solicitudes con una cita vinculada. El resumen sigue los filtros de fecha y médico.</p></div>
            <dl class="cupos-metrics">
                @foreach(['Total','Pendientes','Autorizadas','Agendadas','Rechazadas','Expiradas','Canceladas','Preventivos utilizados','Extraordinarios utilizados'] as $nombre)
                    <div><dt>{{ $nombre }}</dt><dd>{{ number_format($indicadores[$nombre], 0, ',', '.') }}</dd></div>
                @endforeach
            </dl>
        </section>
    @endif
    <section class="a-stack" aria-labelledby="cupos-lista">
        <h2 id="cupos-lista">Solicitudes <span class="a-muted a-small">({{ $bandeja['total'] }})</span></h2>
        @if($bandeja['filas'])
            <div class="cupos-table">
                <x-admin.table :headings="['Solicitud', 'Paciente', 'Médico y especialidad', 'Turno solicitado', 'Estado y autorización', 'Acción']" caption="Solicitudes de cupos prioritarios">
                    @foreach($bandeja['filas'] as $fila)
                        <tr>
                            <td data-label="Solicitud"><strong>{{ $fila['cod_sol'] }}</strong><small>{{ \Carbon\CarbonImmutable::parse($fila['solicitado_en'])->setTimezone('America/La_Paz')->format('d/m/Y H:i') }}</small></td>
                            <td data-label="Paciente">{{ $fila['paciente'] }}</td>
                            <td data-label="Médico y especialidad">{{ $fila['medico'] }}<small>{{ $fila['especialidad'] }}</small></td>
                            <td data-label="Turno solicitado">{{ $fila['fecha'] }}<small>{{ substr($fila['hora_inicio'], 0, 5) }}–{{ substr($fila['hora_fin'], 0, 5) }} · {{ $fila['tipo'] }}</small></td>
                            <td data-label="Estado y autorización"><x-admin.badge :value="$fila['estado']" />
                                @if($fila['autorizado_inicio'])<small>{{ substr($fila['autorizado_inicio'], 11, 5) }}–{{ substr($fila['autorizado_fin'], 11, 5) }}</small>@endif
                                @if($fila['estado'] === 'Autorizada')<small>Vence {{ \Carbon\CarbonImmutable::parse($fila['vence_en'])->setTimezone('America/La_Paz')->format('d/m H:i') }}</small>@endif
                            </td>
                            <td data-label="Acción"><a href="{{ route($area.'.cupos.show', $fila['cod_sol']) }}" aria-label="Ver solicitud {{ $fila['cod_sol'] }}">Ver detalle</a></td>
                        </tr>
                    @endforeach
                </x-admin.table>
            </div>
        @else
            <x-admin.empty title="Sin solicitudes para esta consulta" description="Las solicitudes nuevas aparecerán aquí. Puedes cambiar los filtros para consultar otras fechas o estados." />
        @endif
        @if($offset > 0 || $offset + 25 < $bandeja['total'])
            <nav class="a-actions" aria-label="Páginas de solicitudes">
                @if($offset > 0)<x-admin.button variant="secondary" :href="route($ruta, $filtroBase + ['offset' => max(0, $offset - 25)])">Anterior</x-admin.button>@endif
                @if($offset + 25 < $bandeja['total'])<x-admin.button variant="secondary" :href="route($ruta, $filtroBase + ['offset' => $offset + 25])">Siguiente</x-admin.button>@endif
            </nav>
        @endif
    </section>
@endsection
