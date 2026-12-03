@props(['title', 'home', 'area', 'role', 'navigation', 'validationErrors' => null])
@php
    $userName = (string) session('nombre_usuario', '');
    $initials = collect(preg_split('/\s+/u', trim($userName)) ?: [])
        ->filter()
        ->take(2)
        ->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))
        ->implode('') ?: 'CL';
@endphp
<aside class="a-sidebar">
    <div class="a-sidebar-brand">
        <x-workspace-brand :home="$home" :area="$area" />
    </div>
    <div class="a-sidebar-user">
        <span class="a-avatar" aria-hidden="true">{{ $initials }}</span>
        <div class="a-sidebar-user__meta">
            <strong>{{ $userName ?: $role }}</strong>
            <small>{{ $role }}</small>
        </div>
    </div>
    <div class="a-sidebar-nav-wrap">
        <span class="a-nav-caption" aria-hidden="true">Navegación</span>
        @include($navigation)
    </div>
    <div class="a-sidebar-bottom"><form method="POST" action="{{ route('logout') }}">@csrf<x-admin.button variant="text" class="a-sidebar-logout"><x-admin.icon name="logout" />Cerrar sesión</x-admin.button></form></div>
</aside>
<div class="a-workspace" data-queue-sensitive>
    <header class="a-topbar">
        {{ $mobileHeader ?? '' }}
        <x-admin.button type="button" variant="secondary" class="a-mobile-toggle" data-open-admin-menu aria-haspopup="dialog" aria-controls="admin-mobile-menu" aria-expanded="false"><x-admin.icon name="menu" />Menú</x-admin.button>
        <span class="a-topbar-title">{{ $title }}</span>
        <div class="a-topbar-tools">
            {{ $headerActions ?? '' }}
            <x-theme-toggle />
            <div class="a-account">
                <span class="a-account__avatar" aria-hidden="true">{{ $initials }}</span>
                <div>
                    {{ session('nombre_usuario') }}
                    <small>{{ session('email_usuario') }} · {{ $role }}</small>
                </div>
            </div>
        </div>
    </header>
    <main id="contenido-principal" class="a-sheet" tabindex="-1">
        <div class="a-canvas">
            <nav aria-label="Ruta de navegación" class="a-breadcrumb"><a href="{{ route($home) }}">{{ $area }}</a><span aria-hidden="true">/</span>{{ $breadcrumb ?? 'Inicio' }}</nav>
            <x-admin.alerts :validation-errors="$validationErrors" />
            {{ $slot }}
        </div>
    </main>
</div>
<dialog id="admin-mobile-menu" class="a-mobile-dialog" aria-label="Navegación de {{ $area }}">
    <div class="a-mobile-dialog__head">
        <x-workspace-brand :home="$home" :area="$area" />
        <div class="a-actions">
            <x-theme-toggle compact />
            <x-admin.button type="button" variant="secondary" data-close-dialog autofocus>Cerrar menú</x-admin.button>
        </div>
    </div>
    @include($navigation)
    <div class="a-mobile-dialog__foot">
        <form method="POST" action="{{ route('logout') }}">@csrf<x-admin.button variant="text"><x-admin.icon name="logout" />Cerrar sesión</x-admin.button></form>
    </div>
</dialog>
<dialog data-admin-confirm aria-labelledby="admin-confirm-title" aria-describedby="admin-confirm-description">
    <div class="a-dialog-content">
        <h2 id="admin-confirm-title">Confirmar operación</h2>
        <p id="admin-confirm-description" data-confirm-message></p>
        <div class="a-actions"><x-admin.button type="button" variant="secondary" data-close-dialog autofocus>Volver</x-admin.button><x-admin.button type="button" data-confirm-accept>Confirmar y continuar</x-admin.button></div>
    </div>
</dialog>
