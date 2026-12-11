@extends('layouts.secretaria')
@section('reception_title', 'Panel de Secretaría')
@section('reception_content')
    <x-admin.heading title="Panel de Secretaría" description="Recepción, reservas y llegadas en un mismo lugar.">
        <x-admin.button variant="danger" :href="route('secretaria.emergencias.create')"><x-admin.icon name="emergency" />Registrar emergencia</x-admin.button>
        <x-admin.button :href="route('secretaria.reservas.create')"><x-admin.icon name="plus" />Nueva reserva</x-admin.button>
    </x-admin.heading>
    <section class="a-panel a-stack r-referral-notices" aria-labelledby="referral-notices-title">
        <h2 id="referral-notices-title" tabindex="-1"><x-admin.icon name="bell" /> Avisos de derivación</h2>
        <p class="a-help" data-referral-status role="status" hidden></p>
        <a class="r-referral-login" data-referral-sign-in href="{{ route('login') }}" hidden>Iniciar sesión</a>
        <div data-referral-body data-referral-focus="referral-notices-title">
            @include('secretaria.partials.referral-notices')
        </div>
    </section>
    <div class="r-quick-actions a-actions" aria-label="Operaciones frecuentes">
        <x-admin.button variant="secondary" :href="route('secretaria.citas.index', ['modo' => 'calendario'])"><x-admin.icon name="calendar" />Abrir calendario de citas</x-admin.button>
        <x-admin.button variant="secondary" :href="route('secretaria.pacientes.index')">Buscar paciente</x-admin.button>
        <x-admin.button variant="secondary" :href="route('secretaria.checkin.index')">Registrar check-in</x-admin.button>
    </div>
    <section class="a-stack" aria-labelledby="today-title">
        <div><h2 id="today-title">Citas del día clínico</h2><p class="a-help">Consulta y gestiona las atenciones de hoy.</p></div>
        <x-appointments-table :appointments="$page['citas']" overview />
        @if(count($page['citas']))<p class="a-small a-muted">{{ count($page['citas']) }} citas mostradas en esta página. @if($page['hayMas'])Hay más citas disponibles. @endif</p>@endif
        <div class="a-actions"><x-admin.button variant="secondary" :href="route('secretaria.citas.index')">Consultar citas</x-admin.button><x-admin.button variant="text" :href="route('secretaria.historial.index')">Consultar historial</x-admin.button></div>
    </section>
<x-queue-tracker :endpoint="route('secretaria.seguimiento')" />
@endsection
