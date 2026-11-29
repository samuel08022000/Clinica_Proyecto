@php
    $scope = $queues['resumen_global'];
    $minutes = fn ($value) => $value === null ? '—' : number_format($value, 1, ',', '.').' min';
@endphp
<div class="ad-reports-grid">
    <section class="a-panel ad-chart-panel" aria-labelledby="waiting-trend-title">
        <div class="ad-panel-heading"><div><h3 id="waiting-trend-title">Evolución de la espera observada</h3><p>Minutos promedio desde el check-in hasta el inicio de atención · {{ $period['label'] }}</p></div></div>
        @if(count($queues['evolucion_espera']))
            <x-admin.dashboard-trend :rows="$queues['evolucion_espera']" unit="min" title="Evolución diaria de la espera observada" />
            <details class="ad-data-table"><summary>Ver datos por día</summary><div class="ad-data-scroll"><table>
                <caption>Espera observada por fecha de la cita</caption>
                <thead><tr><th scope="col">Fecha</th><th scope="col">Promedio</th><th scope="col">Muestra</th></tr></thead>
                <tbody>@foreach($queues['evolucion_espera'] as $row)<tr><th scope="row">{{ $row['date'] }}</th><td>{{ $minutes($row['value']) }}</td><td>{{ $row['sample'] }}</td></tr>@endforeach</tbody>
            </table></div></details>
        @else
            <p class="ad-empty">Sin registros válidos de inicio de atención en el período.</p>
        @endif
    </section>
    <section class="a-panel ad-chart-panel" aria-labelledby="agenda-review-title">
        <div class="ad-panel-heading"><div><h3 id="agenda-review-title">Organización de la atención</h3><p>Revisa la jornada de cada profesional antes de modificar horarios.</p></div></div>
        <p>Consulta sus tiempos registrados, ocupación y sugerencias de distribución en Agendas y horarios.</p>
        <a class="ad-text-link" href="{{ route('administracion.agendas.index') }}">Consultar agendas<x-admin.icon /></a>
    </section>
</div>
