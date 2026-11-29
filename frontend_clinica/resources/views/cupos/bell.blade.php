@php($tituloCupos = $area === 'medico' ? 'Solicitudes de cupos' : 'Decisiones de cupos')
<div class="cupos-bell" data-cupos-notices="{{ route($area.'.cupos.notices') }}" data-cupos-list="{{ route($area.'.cupos.index') }}"
    data-cupos-label="{{ $tituloCupos }}">
    <details>
        <summary class="a-button a-button--secondary cupos-toggle" aria-label="{{ $tituloCupos }}">
            <x-admin.icon name="bell" /><span aria-hidden="true" class="cupos-bell-word">Cupos</span>
            <span class="cupos-count" data-cupos-count aria-hidden="true" hidden></span>
        </summary>
        <section class="a-panel a-stack cupos-menu" aria-labelledby="cupos-bell-title">
            <h2 id="cupos-bell-title">{{ $tituloCupos }}</h2>
            <span class="a-badge a-badge--warning">Prioridad administrativa</span>
            <p class="a-help" data-cupos-status role="status">Consultando avisos…</p>
            <ul class="cupos-notice-list" data-cupos-items></ul>
            <a data-cupos-sign-in href="{{ route('login') }}" hidden>Iniciar sesión</a>
            <a href="{{ route($area.'.cupos.index') }}">Ver todas las solicitudes</a>
        </section>
    </details>
    <div class="cupos-toast" data-cupos-toast role="status" aria-atomic="true"></div>
</div>
