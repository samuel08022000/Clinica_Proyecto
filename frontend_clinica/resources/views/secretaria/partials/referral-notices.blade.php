@if($referrals !== null)
    @php
        $pendingCount = count($referrals['pendingIds']);
        $now = \Carbon\CarbonImmutable::now();
    @endphp
    <p class="r-referral-total"><strong>{{ $pendingCount }}</strong> {{ $pendingCount === 1 ? 'derivación pendiente' : 'derivaciones pendientes' }}</p>
    @if($referrals['derivaciones'])
        <ul class="r-referral-list" role="list">
            @foreach($referrals['derivaciones'] as $referral)
                @php($issuedAt = \Carbon\CarbonImmutable::parse($referral['fechaDerivacion'])->setTimezone(config('database.connections.clinical.timezone')))
                <li class="r-referral-row">
                    <div class="r-referral-info">
                        <div class="r-referral-patient">
                            <strong>{{ $referral['nombrePaciente'] }}</strong>
                            <span class="a-badge a-badge--danger">Prioridad administrativa alta</span>
                        </div>
                        <p class="a-help">{{ $referral['nombreEspecialidadDestino'] }} · Derivó {{ $referral['nombreMedicoEmisor'] }}</p>
                        <p class="a-help">
                            {{ $referral['codDer'] }} ·
                            <time datetime="{{ $issuedAt->toIso8601String() }}">{{ $issuedAt->format('d/m/Y H:i') }}</time>
                            <span> · {{ $issuedAt->greaterThan($now->subMinute()) ? 'hace menos de un minuto' : $issuedAt->locale('es')->diffForHumans($now, \Carbon\CarbonInterface::DIFF_RELATIVE_TO_NOW) }}</span>
                        </p>
                    </div>
                    <div class="r-referral-actions a-actions">
                        <x-admin.button variant="text" :href="route('secretaria.derivaciones.show', $referral['codDer'])" :aria-label="'Ver derivación '.$referral['codDer'].' de '.$referral['nombrePaciente']">Ver detalle</x-admin.button>
                        <x-admin.button variant="secondary" :href="route('secretaria.reservas.create', ['codDer' => $referral['codDer']])" :aria-label="'Agendar derivación '.$referral['codDer'].' de '.$referral['nombrePaciente']">Agendar cita</x-admin.button>
                    </div>
                </li>
            @endforeach
        </ul>
    @else
        <p class="a-help">No hay derivaciones pendientes de agendar.</p>
    @endif
@endif
<x-admin.button variant="text" :href="route('secretaria.derivaciones.index', ['estado' => 'Pendiente'])">Ver todas las pendientes</x-admin.button>
