@extends('layouts.secretaria')
@section('reception_title', 'Detalle de cita')
@section('breadcrumb')
    <a href="{{ route('secretaria.citas.index') }}">Gestión de citas</a><span aria-hidden="true">/</span>{{ $appointment['codCit'] }}
@endsection
@section('reception_content')
    <div data-clinical-live-content>
    <x-admin.heading :title="$appointment['codCit']" description="Información administrativa de la cita." />
    <section class="a-panel"><h2>Detalle de la reserva</h2><x-appointment-summary :appointment="$appointment" /></section>
    <x-clinical-progress :state="\App\Support\AppointmentPresentation::operationalState($appointment)" />
    @if(in_array($appointment['estado'], ['Confirmada', 'Afectada/Pendiente Reprogramación'], true))
        <x-admin.button variant="secondary" :href="route('secretaria.citas.reprogramar', $appointment['codCit'])">Reprogramar cita</x-admin.button>
    @endif
    @if(session('emergency_result'))
        @php($emgRes = session('emergency_result'))
        <section class="a-panel a-stack">
            <h2>Resumen del registro de emergencia</h2>
            <p class="a-help">
                Citas desplazadas: <strong>{{ $emgRes['cantidad_desplazados'] ?? 0 }}</strong> ·
                Extensiones del turno: <strong>{{ $emgRes['extensiones_usadas_despues'] ?? 0 }}/{{ $emgRes['extensiones_maximo'] ?? 2 }}</strong>
                @if(!empty($emgRes['requiere_extension']) && !empty($emgRes['extension_intervalo']))
                    · Nuevo bloque extendido: <span class="a-number">{{ $emgRes['extension_intervalo']['hora_inicio'] }}–{{ $emgRes['extension_intervalo']['hora_fin'] }}</span>
                @endif
            </p>
            @if(!empty($emgRes['desplazados']))
                <x-admin.table :headings="['Cita', 'Paciente', 'Horario anterior', 'Nuevo horario']" caption="Citas recorridas por esta emergencia">
                    @foreach($emgRes['desplazados'] as $moved)
                        <tr>
                            <td><a href="{{ route('secretaria.citas.show', $moved['cod_cit']) }}">{{ $moved['cod_cit'] }}</a></td>
                            <td>{{ $moved['nombre_paciente'] }}</td>
                            <td class="r-time">{{ $moved['hora_inicio_actual'] }}–{{ $moved['hora_fin_actual'] }}</td>
                            <td class="r-time"><strong>{{ $moved['hora_inicio_nueva'] }}–{{ $moved['hora_fin_nueva'] }}</strong>@if(!empty($moved['es_extension'])) <x-admin.badge value="Extensión" />@endif</td>
                        </tr>
                    @endforeach
                </x-admin.table>
            @endif
        </section>
    @endif
    @if(session('appointment_result'))
        <section class="a-panel"><h2>Resultado de la operación</h2><dl class="a-details">
            @foreach(['estado' => 'Estado informado', 'motivoCancelacion' => 'Motivo de cancelación', 'canceladoPorUsu' => 'Cancelado por', 'canceladoEn' => 'Fecha de cancelación', 'codInc' => 'Incidencia', 'registradoPorUsu' => 'Registrado por', 'fechaRegistro' => 'Fecha de registro', 'motivo' => 'Motivo administrativo'] as $key => $label)
                @if(filled(session('appointment_result.'.$key)))<div><dt>{{ $label }}</dt><dd>{{ session('appointment_result.'.$key) }}</dd></div>@endif
            @endforeach
        </dl></section>
    @endif
    <section class="a-stack"><h2>Recepción y asistencia</h2>
        <p>{{ $attendance['checkinRegistrado'] ? 'Llegada registrada: '.$attendance['horaLlegadaCheckin'] : 'No hay check-in registrado.' }}</p>
        <div class="a-actions">
            @if(!empty($canConfirmTurn))
                <form method="POST" action="{{ route('secretaria.citas.confirmar-turno', $appointment['codCit']) }}">
                    @csrf
                    <button type="submit" class="r-cal-confirm-btn"><x-admin.icon name="check" /><span>Confirmar turno (ventanilla)</span></button>
                </form>
            @endif
            <x-admin.button variant="secondary" :href="route('secretaria.citas.asistencia', $appointment['codCit'])">Consultar asistencia</x-admin.button>
            <x-admin.button variant="secondary" :href="route('secretaria.citas.acreditacion', $appointment['codCit'])">Consultar acreditación</x-admin.button>
            <x-admin.button variant="text" :href="route('secretaria.historial.show', $appointment['codPac'])">Historial del paciente</x-admin.button>
        </div>
        <p class="a-help">{{ $appointment['qrDisponible'] ? 'La cita dispone de QR. Su contenido no se entrega en esta consulta.' : 'La cita no tiene un QR disponible.' }}</p>
    </section>
    <section class="a-sensitive a-stack"><h2>Gestión de incidencias</h2>
        <div class="a-actions">
            @if($canCancel)<x-admin.button variant="secondary" :href="route('secretaria.citas.cancelar', $appointment['codCit'])">Cancelar cita</x-admin.button>@else<p class="a-help">La cancelación no está disponible para el estado o asistencia actual.</p>@endif
            @if($canMarkAbsence)<x-admin.button variant="secondary" :href="route('secretaria.citas.inasistencia', $appointment['codCit'])">Registrar inasistencia</x-admin.button>@else<p class="a-help">La inasistencia requiere una cita confirmada, finalizada y sin check-in.</p>@endif
        </div>
    </section>
    </div>
@endsection
