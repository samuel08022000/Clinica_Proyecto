@php
    $minutes = fn ($value) => $value === null ? 'Sin datos' : number_format($value, 1, ',', '.').' min';
    $percentage = fn ($value) => number_format($value, 0, ',', '.').' %';
    $punctuality = $statistics['punctuality'];
    $occupation = $statistics['occupation'];
@endphp
<section class="a-stack" aria-labelledby="agenda-statistics-title" data-agenda-insights>
    <div class="a-agenda-section-heading"><h2 id="agenda-statistics-title">Atención registrada</h2><p class="a-help">{{ $period['from'] }} al {{ $period['to'] }} · Consulta {{ $capturedAt->format('H:i') }} · Hora de Bolivia</p></div>
    <dl class="a-agenda-totals">
        <div><dt>Consultas finalizadas</dt><dd>{{ $statistics['completed'] }}</dd><small>{{ $statistics['unique_patients'] }} {{ $statistics['unique_patients'] === 1 ? 'paciente con cierre registrado' : 'pacientes distintos con cierre registrado' }}</small></div>
        <div><dt>Espera promedio</dt><dd>{{ $minutes($statistics['wait']['media']) }}</dd><small>Desde el check-in hasta el inicio · {{ $statistics['wait']['n'] }} registros válidos</small></div>
        <div><dt>Duración promedio</dt><dd>{{ $minutes($statistics['service']['media']) }}</dd><small>Desde el inicio hasta el cierre · {{ $statistics['service']['n'] }} registros válidos</small></div>
    </dl>
    <div class="a-agenda-charts">
        <section class="a-agenda-chart" aria-labelledby="agenda-punctuality-title">
            <h3 id="agenda-punctuality-title">Inicio a la hora reservada</h3>
            @if($punctuality['n'] > 0)
                <x-admin.dashboard-donut :rows="[['label' => 'A tiempo', 'value' => $punctuality['within']], ['label' => 'Después de la hora', 'value' => $punctuality['outside']]]" label="inicios" title="Puntualidad del inicio de atención" :center="$percentage($punctuality['percent'])" center-label="a tiempo" />
                <p class="a-help">{{ $punctuality['n'] }} inicios válidos. A tiempo: inicio a la hora reservada o antes, sin tolerancia adicional. Es una referencia informativa.</p>
            @else<p class="a-agenda-unknown">Sin inicios válidos para calcular puntualidad.</p>@endif
        </section>
        <section class="a-agenda-chart" aria-labelledby="agenda-states-title">
            <h3 id="agenda-states-title">Estado de las citas</h3>
            @if($statistics['appointment_count'] > 0)
                <x-admin.dashboard-donut :rows="$statistics['states']" label="citas" title="Estados registrados de las citas" :center="$percentage(100 * $statistics['states'][0]['value'] / $statistics['appointment_count'])" center-label="atendidas" />
                <p class="a-help">{{ $statistics['appointment_count'] }} citas del período. Las pendientes no se consideran inasistencias.</p>
                <details class="ad-data-table"><summary>Ver todos los estados</summary><dl class="a-agenda-state-list">@foreach($statistics['state_counts'] as $state => $count)<div><dt>{{ $state }}</dt><dd>{{ $count }}</dd></div>@endforeach</dl></details>
            @else<p class="a-agenda-unknown">Sin citas registradas en este período.</p>@endif
        </section>
        <section class="a-agenda-chart" aria-labelledby="agenda-occupation-title">
            <h3 id="agenda-occupation-title">Ocupación de la jornada</h3>
            @if($occupation['percent'] !== null)
                <x-admin.dashboard-donut :rows="[['label' => 'Reservadas', 'value' => $occupation['occupied']], ['label' => 'Disponibles', 'value' => $occupation['capacity'] - $occupation['occupied']]]" label="plazas" title="Ocupación ordinaria de la jornada seleccionada" :center="$percentage($occupation['percent'])" center-label="reservadas" />
                <p class="a-help">{{ $planningDate }} · {{ $occupation['occupied'] }} de {{ $occupation['capacity'] }} plazas ordinarias verificables de esta especialidad. Excluye otras especialidades e intervalos protegidos.@if($planningDate === $capturedAt->format('Y-m-d')) Solo se consideran los intervalos restantes de hoy.@endif</p>
            @else<p class="a-agenda-unknown">Sin plazas ordinarias verificables en la jornada seleccionada. No se calcula un porcentaje.</p>@endif
        </section>
    </div>
    @if($statistics['excluded']['wait'] || $statistics['excluded']['service'] || $statistics['pending_outcomes'])
        <p class="a-help">La espera omite {{ $statistics['excluded']['wait'] }} registros y la duración {{ $statistics['excluded']['service'] }} por datos incompletos o no válidos. Hay {{ $statistics['pending_outcomes'] }} desenlaces pendientes de registrar.</p>
    @endif
    <details class="a-panel a-agenda-evolution"><summary>Evolución de la espera y duración</summary><div class="a-agenda-evolution-grid">
        @foreach(['espera' => 'Espera promedio por día', 'consulta' => 'Duración promedio por día'] as $key => $title)
            <section><h3>{{ $title }}</h3>
                @if($statistics['series'][$key])
                    <x-admin.dashboard-trend :rows="$statistics['series'][$key]" unit="min" :title="$title" />
                    @if($key === 'consulta')<p class="a-help">Duración reservada actualmente: {{ $selectedSpecialty['duration'] }} min por turno.</p>@endif
                    <details class="ad-data-table"><summary>Ver datos por día</summary><div class="ad-data-scroll"><table><caption>{{ $title }}</caption><thead><tr><th scope="col">Fecha</th><th scope="col">Promedio</th><th scope="col">Registros válidos</th></tr></thead><tbody>@foreach($statistics['series'][$key] as $point)<tr><th scope="row">{{ $point['date'] }}</th><td>{{ $minutes($point['value']) }}</td><td>{{ $point['sample'] }}</td></tr>@endforeach</tbody></table></div></details>
                @else<p class="a-help">Sin observaciones válidas. Las fechas sin datos no se representan como cero.</p>@endif
            </section>
        @endforeach
    </div></details>
</section>
