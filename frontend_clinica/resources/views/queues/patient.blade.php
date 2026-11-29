@php
    $o = $item['observed'];
    $e = $item['estimate'];
    $num = static fn ($v) => $v === null ? 'No disponible' : number_format($v, 1, ',', '.').' min';
    $clock = static fn ($v) => $v === null ? 'No registrada' : (new DateTimeImmutable($v))->setTimezone(new DateTimeZone('America/La_Paz'))->format('H:i:s');
@endphp
<div data-queue-observed-state="{{ $item['state'] }}">
    <p class="queue-track__state"><strong>{{ $item['state'] }}</strong></p>
    @if($item['state'] === 'Inconsistente')<p>Hay marcas temporales incoherentes. Se conservan los datos válidos de tu llegada y las estimaciones afectadas no están disponibles.</p>@endif
    @if($o['arrival'] !== null)
        <p>Llegada registrada a las {{ $clock($o['arrival']) }}.</p>
        <dl class="queue-track__metrics">
            @if($o['waitingCurrent'] !== null)
                <div><dt>Tiempo que llevas esperando</dt><dd><span data-queue-counter="{{ $o['waitingCurrent'] * 60 }}" data-queue-clock-kind="waiting">{{ $num($o['waitingCurrent']) }}</span></dd></div>
            @endif
            @if($o['waitingCompleted'] !== null)<div><dt>Espera real hasta el inicio</dt><dd>{{ $num($o['waitingCompleted']) }}</dd></div>@endif
            @if($o['serviceCurrent'] !== null)<div><dt>Consulta en curso</dt><dd><span data-queue-counter="{{ $o['serviceCurrent'] * 60 }}" data-queue-clock-kind="service">{{ $num($o['serviceCurrent']) }}</span></dd></div>@endif
            @if($o['serviceCompleted'] !== null)<div><dt>Duración real de consulta</dt><dd>{{ $num($o['serviceCompleted']) }}</dd></div>@endif
            @if($o['totalCompleted'] !== null)<div><dt>Tiempo total desde la llegada al cierre</dt><dd>{{ $num($o['totalCompleted']) }}</dd></div>@endif
            @if($item['position'] !== null)<div><dt>Posición orientativa</dt><dd>{{ $item['position'] }} · {{ $item['ahead'] }} pacientes estimados por delante</dd></div>@endif
        </dl>
        @if($item['state'] === 'Admitido anticipadamente')<p>Llegaste antes de tu hora programada. Tu posición orientativa se mostrará al llegar la hora de tu cita; el médico conserva la decisión sobre la atención.</p>@endif
        @if(in_array($item['state'], ['En Espera', 'Admitido anticipadamente'], true))
            @if($e['lower'] !== null && $e['upper'] !== null)
                <p><strong>Espera restante orientativa: {{ number_format(floor($e['lower']), 0, ',', '.') }} a {{ number_format(ceil($e['upper']), 0, ',', '.') }} min.</strong> El tiempo real puede quedar fuera de este rango.</p>
            @else
                <p>Tu llegada está registrada. Todavía no hay información suficiente para estimar el tiempo restante.</p>
            @endif
            <p class="queue-track__note">El tiempo es estimado y puede variar según la duración de las consultas y las necesidades de atención. La posición considera tu llegada y la hora reservada; el médico decide el orden de atención.</p>
        @endif
        @if($o['start'] !== null)<p>Inicio real: {{ $clock($o['start']) }}. @if($o['finish'] !== null) Cierre real: {{ $clock($o['finish']) }}.@endif</p>@endif
        @if($o['delay'] !== null)<p class="queue-track__note">Retraso respecto a tu hora programada: {{ $num($o['delay']) }}. La espera incluye el tiempo transcurrido si llegaste antes de tu cita.</p>@endif
    @elseif($item['state'] === 'Confirmada')
        <p>El seguimiento de espera estará disponible después de registrar tu llegada. Conserva tu pase QR.</p>
    @elseif($item['state'] === 'Inconsistente')
        <p>No hay información temporal coherente para mostrar estos tiempos. Consulta con Secretaría.</p>
    @else
        <p>Solo se muestran tiempos cuando existen marcas válidas; los datos ausentes permanecen desconocidos.</p>
    @endif
    <p class="queue-track__note">Última actualización: <time datetime="{{ $item['captured_at'] }}">{{ $clock($item['captured_at']) }}</time> · Hora de Bolivia. Los tiempos reales usan los registros de llegada, inicio y cierre.</p>
</div>
