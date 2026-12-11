@props(['name' => 'arrow'])
<svg {{ $attributes->class('a-icon') }} viewBox="0 0 24 24" aria-hidden="true">
    @switch($name)
        @case('qr') <path d="M3 3h6v6H3zM15 3h6v6h-6zM3 15h6v6H3zM15 15h3v3h3v3h-6zM12 3v3m0 6v3m6-3h3M3 12h3m6 9v-3"/> @break
        @case('history') <path d="M3 12a9 9 0 1 0 3-6M3 3v5h5m4 0v5l3 2"/> @break
        @case('download') <path d="M12 3v12m-5-5 5 5 5-5M4 16v5h16v-5"/> @break
        @case('home') <path d="m3 10 9-7 9 7v10H3zM9 20v-7h6v7"/> @break
        @case('people') <path d="M16 21v-3a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v3m20 0v-3a4 4 0 0 0-3-3.87M12 3a4 4 0 1 1 0 8m7-7a4 4 0 0 1 0 7"/><circle cx="8" cy="7" r="4"/> @break
        @case('specialty') <path d="M9 3h6v6h6v6h-6v6H9v-6H3V9h6z"/> @break
        @case('calendar') <rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 11h18m-12 4h2m2 0h2"/> @break
        @case('block') <circle cx="12" cy="12" r="9"/><path d="m6 6 12 12"/> @break
        @case('shield') <path d="m12 3 8 3v6c0 5-8 9-8 9s-8-4-8-9V6zM12 8v5m0 3h.01"/> @break
        @case('logout') <path d="M9 21H3V3h6m7 4 5 5-5 5m-9-5h14"/> @break
        @case('menu') <path d="M4 6h16M4 12h16M4 18h16"/> @break
        @case('plus') <path d="M12 5v14M5 12h14"/> @break
        @case('bell') <path d="M18 8a6 6 0 0 0-12 0c0 6-3 8-3 9h18c0-1-3-3-3-9ZM10 20a2 2 0 0 0 4 0"/> @break
        @case('person') <circle cx="12" cy="7" r="4"/><path d="M4 21v-2a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v2"/> @break
        @case('clock') <circle cx="12" cy="12" r="9"/><path d="M12 6v6l4 2"/> @break
        @case('emergency') <path d="M12 2 2 20h20L12 2Zm0 7v5m0 3h.01"/> @break
        @case('check') <path d="m5 12.5 4.5 4.5L19 7.5"/> @break
        @case('chevron-left') <path d="m15 6-6 6 6 6"/> @break
        @case('chevron-right') <path d="m9 6 6 6-6 6"/> @break
        @case('table') <rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 10h18M9 4v16"/> @break
        @default <path d="M5 12h14m-6-6 6 6-6 6"/>
    @endswitch
</svg>
