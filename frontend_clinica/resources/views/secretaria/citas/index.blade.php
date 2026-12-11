@extends('layouts.secretaria')
@section('reception_title', 'Gestión de citas')
@section('breadcrumb', 'Gestión de citas')
@section('reception_content')
    @php($mode = $mode ?? 'tabla')
    <x-admin.heading title="Gestión de citas" description="Visualiza la agenda en calendario por día y hora, confirma turnos en ventanilla o consulta la vista tabular.">
        <nav class="r-view-switch" aria-label="Modo de visualización de citas">
            <a class="r-view-switch__item"
               href="{{ route('secretaria.citas.index', ['modo' => 'calendario']) }}"
               @if($mode === 'calendario') aria-current="page" @endif>
                <x-admin.icon name="calendar" />
                <span>Calendario</span>
            </a>
            <a class="r-view-switch__item"
               href="{{ route('secretaria.citas.index', ['modo' => 'tabla']) }}"
               @if($mode === 'tabla') aria-current="page" @endif>
                <x-admin.icon name="table" />
                <span>Tabla</span>
            </a>
        </nav>
        <x-admin.button variant="danger" :href="route('secretaria.emergencias.create')"><x-admin.icon name="emergency" />Registrar emergencia</x-admin.button>
        <x-admin.button :href="route('secretaria.reservas.create')">Nueva reserva</x-admin.button>
    </x-admin.heading>

    @if($mode === 'calendario' && $calendar)
        <div data-clinical-live-content>
            @include('secretaria.partials.calendar')
        </div>
    @else
        @include('secretaria.partials.appointment-filters')
        @if(!isset($filters['fecha']) && !isset($filters['desde']) && !isset($filters['hasta']))<p class="a-help">Agenda del día clínico actual.</p>@endif
        <div data-clinical-live-content>
            <x-appointments-table :appointments="$page['citas']" />
            <x-admin.pagination :page="$page" :count="count($page['citas'])" />
        </div>
    @endif

<x-queue-tracker :endpoint="route('secretaria.seguimiento', array_filter(['medico' => request('codMed'), 'fecha' => request('fecha')]))" />
@endsection
