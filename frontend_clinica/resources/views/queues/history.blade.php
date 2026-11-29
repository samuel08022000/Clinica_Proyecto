@php
    $labels = ['espera' => 'Espera concluida hasta inicio', 'consulta' => 'Duración real de consulta', 'retraso' => 'Retraso respecto a la cita'];
@endphp
<details class="queue-track">
    <summary>Evolución observada, distribución y cobertura</summary>
    <p class="a-help">Muestras independientes del periodo seleccionado. Últimos 14 días con datos por serie; los días sin muestra permanecen desconocidos. Una asociación entre retrasos y carga no demuestra su causa.</p>
    <div class="queue-agendas">
        @foreach($labels as $key => $label)
            @php
                $points = array_slice(array_filter($quality['evolucion_observada'][$key] ?? [], fn ($p) => $p['n'] > 0), -14, null, true);
                $rows = [];
                foreach($points as $date => $point) $rows[] = ['label' => $date.' · n='.$point['n'], 'value' => $point['mean']];
                $distribution = $quality['distribuciones'][$key] ?? ['n'=>0, 'buckets'=>[]];
                $buckets = [];
                if($distribution['n'] > 0) foreach($distribution['buckets'] as $bucket => $count) $buckets[] = ['label'=>$bucket, 'value'=>$count];
            @endphp
            <section><h3>{{ $label }} · media diaria</h3><x-admin.dashboard-bars :rows="$rows" :decimals="1" unit="min" :label="$label.' por fecha'" empty="No hay marcas válidas para esta evolución." /></section>
            <section><h3>{{ $label }} · distribución</h3><x-admin.dashboard-bars :rows="$buckets" :label="$label.' por intervalos de minutos'" empty="Distribución no disponible: no hay muestras válidas." /></section>
        @endforeach
        @php
            $coverage = [];
            if(($quality['total_registros'] ?? 0) > 0) foreach($quality['metricas'] as $metric => $s) $coverage[] = ['label'=>$metric.' · válidas/examinadas '.$s['n'].'/'.$quality['total_registros'], 'value'=>100*$s['n']/$quality['total_registros']];
            $target = $quality['cumplimiento_historico'] ?? ['meta'=>30,'n'=>0];
            $targetRows = $target['n'] ? [['label'=>'Dentro de meta','value'=>$target['dentro']],['label'=>'Fuera de meta','value'=>$target['fuera']]] : [];
        @endphp
        <section><h3>Cobertura de marcas</h3><x-admin.dashboard-bars :rows="$coverage" :decimals="1" unit="%" label="Cobertura por medición del periodo" empty="Sin registros para evaluar cobertura." /></section>
        <section><h3>Meta administrativa de espera: {{ $target['meta'] }} min</h3><x-admin.dashboard-bars :rows="$targetRows" label="Esperas concluidas dentro y fuera de la meta" empty="No hay esperas concluidas válidas para evaluar la meta." /><p class="a-help">Es una referencia configurable; no califica desempeño clínico ni define un óptimo universal.</p></section>
    </div>
</details>
