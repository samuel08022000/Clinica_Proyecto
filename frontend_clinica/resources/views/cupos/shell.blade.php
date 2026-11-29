@extends('layouts.'.$area)
@section(match($area) { 'secretaria' => 'reception_title', 'medico' => 'medico_title', default => 'admin_title' }, 'Cupos prioritarios')
@section('breadcrumb', 'Cupos prioritarios')
@section(match($area) { 'secretaria' => 'reception_content', 'medico' => 'medico_content', default => 'admin_content' })
    <div class="a-stack cupos-panel" data-ui>
        @if(!($altasDisponibles ?? false) && !($esquemaIncompleto ?? false))
            <x-admin.notice type="warning">La creación de nuevos cupos está pausada. Las solicitudes, citas y protecciones existentes siguen disponibles para su gestión.</x-admin.notice>
        @endif
        @yield('cupos_content')
    </div>
@endsection
