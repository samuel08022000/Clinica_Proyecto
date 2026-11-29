<section class="a-agenda-recommendation a-stack" aria-labelledby="agenda-recommendation-title" data-agenda-recommendation data-state="{{ $recommendation['state'] }}">
    <div class="a-agenda-section-heading"><h2 id="agenda-recommendation-title">Sugerencia para organizar la jornada</h2><span class="a-agenda-proposal-label">Revisión manual · Sin aplicar</span></div>
    <div><h3>{{ $recommendation['title'] }}</h3><p>{{ $recommendation['message'] }}</p></div>
    @if($recommendation['state'] === 'ready')
        @php
            $base = $recommendation['baseline']; $plan = $recommendation['suggested'];
            $clock = fn ($minute) => sprintf('%02d:%02d', (int) floor($minute / 60), (int) floor(fmod($minute, 60)));
            $names = ['consulta' => 'Consulta', 'recuperacion' => 'Recuperación sugerida', 'pausa' => 'Descanso registrado', 'bloqueo' => 'Bloqueo registrado', 'protegido' => 'Intervalo reservado', 'fragmento' => 'Tiempo sin asignar', 'extraordinario' => 'Cupo extraordinario autorizado'];
        @endphp
        <p>{{ $recommendation['reason'] }} Basado en {{ $recommendation['sample'] }} atenciones válidas de {{ $recommendation['days'] }} días, para {{ $selectedSpecialty['name'] }}.</p>
        <p>{{ $recommendation['benefit'] }}</p>
        <div class="ad-data-scroll"><table class="a-agenda-comparison"><caption>Comparación para el {{ $planningDate }}</caption><thead><tr><th scope="col">Organización</th><th scope="col">Actual</th><th scope="col">Sugerida</th></tr></thead><tbody>
            <tr><th scope="row">Duración del turno</th><td>{{ $base['duracion'] }} min</td><td>{{ $plan['duracion'] }} min</td></tr>
            <tr><th scope="row">Plazas ordinarias</th><td>{{ (int) $base['metricas']['capacidad'] }}</td><td>{{ (int) $plan['metricas']['capacidad'] }}</td></tr>
            <tr><th scope="row">Recuperación entre consultas</th><td>Sin margen específico</td><td>{{ $plan['margen'] > 0 ? $plan['margen'].' min cada '.$plan['frecuencia'].' consultas' : 'Sin margen adicional' }}</td></tr>
        </tbody></table></div>
        <p><strong>{{ $recommendation['coverage_note'] }}</strong> La demanda de referencia es de {{ $recommendation['reference_demand'] }} citas; no es una garantía de pacientes atendidos.</p>
        <details class="a-agenda-day" data-agenda-day><summary>Ver jornada completa actual y sugerida · {{ $planningDate }}</summary>
            <p class="a-help">Los descansos, bloqueos e intervalos reservados se conservan. Las consultas de otras especialidades ocupan el mismo tiempo físico del profesional.</p>
            <div class="a-agenda-day-grid">@foreach(['Actual' => $base, 'Sugerida' => $plan] as $label => $day)
                <section><h3>{{ $label }}</h3><ol class="a-agenda-timeline">@foreach($day['horario'] as $slot)
                    <li data-kind="{{ $slot['type'] }}"><time>{{ $clock($slot['start']) }}–{{ $clock($slot['end']) }}</time><span>{{ $names[$slot['type']] ?? 'Intervalo reservado' }}</span></li>
                @endforeach</ol></section>
            @endforeach</div>
            <p class="a-agenda-recovery-note">Los márgenes de recuperación son sugerencias: todavía no están protegidos contra nuevas reservas. No sustituyen descansos, bloqueos ni cupos preventivos.</p>
        </details>
        <details class="a-agenda-conflicts"><summary>Revisar compatibilidad con las citas · {{ $plan['revision']['blocking_conflicts'] }} {{ $plan['revision']['blocking_conflicts'] === 1 ? 'conflicto' : 'conflictos' }}</summary>
            <p>{{ $plan['revision']['preserved_appointments'] }} {{ $plan['revision']['preserved_appointments'] === 1 ? 'cita vigente conserva' : 'citas vigentes conservan' }} su intervalo. La información corresponde a esta consulta; debe revisarse nuevamente antes de modificar horarios.</p>
            @forelse($plan['revision']['issues'] as $issue)<p>@if(isset($issue['appointment']))<strong>Cita {{ $issue['appointment'] }}.</strong> @endif{{ $issue['message'] }}</p>@empty<p>Sin conflictos detectados con los compromisos consultados.</p>@endforelse
        </details>
        <p class="a-help">Esta sugerencia corresponde solo a {{ $selectedSpecialty['name'] }}. El formulario de duración general cambia al médico y a todos sus vínculos activos. Revisa el efecto completo antes de usarlo.</p>
    @else
        <p class="a-help">{{ $recommendation['sample'] }} atenciones válidas en {{ $recommendation['days'] }} días. La configuración actual sigue disponible para su gestión.</p>
    @endif
    <div><a class="ad-text-link" href="#configuracion-actual">Revisar configuración actual <x-admin.icon /></a></div>
</section>
