@extends('cupos.shell')
@section('cupos_content')
    <x-admin.heading title="Cupos prioritarios" />
    <x-admin.notice type="warning">El módulo estará disponible cuando se complete la actualización de la base clínica. Puedes seguir trabajando desde tu panel habitual.</x-admin.notice>
    <x-admin.button variant="secondary" :href="route($area.'.home')">Volver al inicio</x-admin.button>
@endsection
