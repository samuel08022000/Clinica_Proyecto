@props(['endpoint', 'appointment' => null])
@if(config('queues.dynamic_enabled', true))
<section class="queue-track" data-queue-stream data-queue-endpoint="{{ $endpoint }}" data-queue-key="{{ $appointment ?? 'staff' }}" @if($appointment) data-queue-appointment="{{ $appointment }}" @endif aria-label="{{ $appointment ? 'Seguimiento de tu cita' : 'Seguimiento de la jornada' }}">
    <div class="queue-track__heading"><h2>{{ $appointment ? 'Seguimiento de tu atención' : 'Seguimiento de la jornada' }}</h2><span class="queue-track__freshness" data-queue-freshness>Consultando al servidor…</span></div>
    <p class="queue-track__notice" data-queue-notice role="status" hidden></p>
    @unless($appointment)
    <form class="queue-track__filters" data-queue-filters>
        <label>Médico<select name="medico" data-queue-doctor><option value="">Todos en mi ámbito</option></select></label>
        <label>Especialidad de la lista<select name="especialidad" data-queue-specialty><option value="">Todas</option></select></label>
        <button type="submit">Filtrar seguimiento</button>
    </form>
    @endunless
    <div data-queue-content><p>El seguimiento se actualizará con la información registrada en la clínica.</p></div>
    <a href="{{ route('login') }}" data-queue-login hidden>Iniciar sesión nuevamente</a>
    <noscript><p>Activa JavaScript para actualizar el seguimiento. Tus datos y operaciones habituales siguen disponibles.</p></noscript>
</section>
@endif
