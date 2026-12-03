@props(['home', 'area'])
<a class="a-brand" href="{{ route($home) }}">
    <img class="a-brand__logo" src="{{ asset('images/sedemed-escudo.png') }}" alt="" width="34" height="34">
    <span>{{ config('clinic.identity.short_name') }}<small>{{ $area }}</small></span>
</a>
