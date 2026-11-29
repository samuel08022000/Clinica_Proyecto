@php
    $num = static fn ($v) => $v === null ? 'No disponible' : number_format($v, 1, ',', '.').' min';
    $clock = static fn ($v) => $v === null ? '—' : (new DateTimeImmutable($v))->setTimezone(new DateTimeZone('America/La_Paz'))->format('d/m H:i:s');
@endphp
<p class="queue-track__note">Seguimiento de llegadas y atenciones. Captura: {{ $clock($tracking['captured_at']) }} · Hora de Bolivia.</p>
@if($tracking['role'] === 'ROL004' && !$tracking['exclusive_attention'])<p>Las estimaciones individuales no están disponibles en esta instancia. Puedes consultar los tiempos registrados.</p>@endif
@if($tracking['role'] === 'ROL004')
    @php($loads = array_map(fn ($d) => ['label' => $d['name'], 'value' => $d['counts']['elegibles']], $tracking['doctors']))
    <section><h3>Pacientes esperando por médico</h3><x-admin.dashboard-bars :rows="$loads" label="Pacientes con llegada registrada y hora cumplida" empty="No hay pacientes elegibles en esta captura." /></section>
@endif
@forelse($tracking['doctors'] as $d)
    <section class="queue-track__doctor" aria-label="Seguimiento {{ $d['name'] }}">
        <h3>{{ $d['name'] }}</h3>
        @if($d['inconsistent'])<p><strong>Información inconsistente: estimaciones suspendidas.</strong> Revisa las consultas abiertas sin cerrar registros automáticamente.</p>@endif
        <dl class="queue-track__metrics">
            <div><dt>Llegadas registradas</dt><dd>{{ $d['counts']['admitidos'] }}</dd></div>
            <div><dt>En espera a esta hora</dt><dd>{{ $d['counts']['elegibles'] }}</dd></div>
            <div><dt>Llegadas anticipadas</dt><dd>{{ $d['counts']['anticipados'] }}</dd></div>
            <div><dt>En atención</dt><dd>{{ $d['counts']['en_atencion'] }}</dd></div>
            <div><dt>Espera actual media / mayor</dt><dd>{{ $num($d['counts']['espera_media_actual']) }} / {{ $num($d['counts']['espera_maxima_actual']) }}</dd></div>
            <div><dt>Fuera de meta administrativa</dt><dd>{{ $d['counts']['fuera_meta'] }}</dd></div>
            <div><dt>Dentro de meta administrativa</dt><dd>{{ $d['counts']['dentro_meta'] }}</dd></div>
            <div><dt>Confirmadas sin llegada</dt><dd>{{ $d['counts']['confirmadas_sin_llegada'] }}</dd></div>
            <div><dt>Completadas</dt><dd>{{ $d['counts']['completadas'] }}</dd></div>
        </dl>
        <p>Proyección orientativa de cierre de los admitidos: {{ $clock($d['forecast']['cierre_admitidos']) }}. Posible sobretiempo: {{ $num($d['forecast']['sobretiempo']) }}. Demora de la siguiente cita elegible: {{ $num($d['forecast']['retraso_siguiente']) }}.</p>
        @if($residual = $d['forecast']['servicio_restante_actual'])<p>Tiempo restante orientativo de la consulta actual: {{ $num($residual['mean']) }}. Se consideran {{ $residual['tail_n'] }} consultas anteriores que superaron el tiempo ya transcurrido. @if($residual['mean'] === null)No hay suficientes registros comparables.@endif La duración de la atención la decide el médico.</p>@endif
        <p class="queue-track__note">Las confirmadas sin llegada no se cuentan como personas en sala. Los cupos reservados se respetan.@if($tracking['role'] === 'ROL004') Los márgenes sugeridos en Agendas no reservan tiempo.@endif</p>
        @if(count($d['appointments']))
            <div class="queue-track__table" role="region" tabindex="0" aria-label="Citas autorizadas de {{ $d['name'] }}">
                <table><thead><tr><th>Cita</th><th>Programada</th><th>Estado</th><th>Llegada</th><th>Espera actual / concluida</th><th>Consulta transcurrida / final</th><th>Posición condicionada</th><th>Espera restante orientativa</th></tr></thead><tbody>
                @foreach($d['appointments'] as $a)
                    <tr><th scope="row">{{ $a['appointment'] }}</th><td>{{ $clock($a['scheduled_at'] ?? null) }}</td><td>{{ $a['state'] }}<small>{{ $a['capacity_type'] ? 'Cupo '.$a['capacity_type'] : 'Ordinario o sin etiqueta de cupo' }}</small></td><td>{{ $clock($a['observed']['arrival']) }}</td><td>
                        @if($a['observed']['waitingCurrent'] !== null)<span data-queue-counter="{{ $a['observed']['waitingCurrent'] * 60 }}" data-queue-clock-kind="waiting">{{ $num($a['observed']['waitingCurrent']) }}</span>@else {{ $num($a['observed']['waitingCompleted']) }} @endif
                    </td><td>
                        @if($a['observed']['serviceCurrent'] !== null)<span data-queue-counter="{{ $a['observed']['serviceCurrent'] * 60 }}" data-queue-clock-kind="service">{{ $num($a['observed']['serviceCurrent']) }}</span>@else {{ $num($a['observed']['serviceCompleted']) }} @endif
                        <small>Referencia nominal: {{ $num($a['nominal_duration']) }}@if($a['observed']['serviceCurrent'] !== null && $a['nominal_duration'] !== null && $a['observed']['serviceCurrent'] > $a['nominal_duration']) · Supera la referencia nominal; no es un límite clínico.@endif</small>
                    </td><td>{{ $a['position'] ?? 'Desconocida' }}</td><td>{{ $num($a['estimate']['remaining']) }}<small>{{ match($a['estimate']['source']) { 'configuracion_nominal' => 'Referencia de duración configurada', 'observado_descriptivo_no_calibrado' => 'Referencia de atenciones anteriores', default => 'Sin estimación temporal' } }} · {{ $a['estimate']['observations'] }} registros · orientativa</small></td></tr>
                @endforeach
                </tbody></table>
            </div>
        @endif
    </section>
@empty
    <p>No hay citas para mostrar en este ámbito.</p>
@endforelse
<p class="queue-track__note">La posición orientativa considera la llegada registrada y la hora de la cita. El médico conserva la decisión sobre el orden y la duración de la atención. Los cupos no implican prioridad clínica.</p>
