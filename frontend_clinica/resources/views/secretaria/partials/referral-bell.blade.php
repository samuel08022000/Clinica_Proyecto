@php($total = $referrals === null ? null : count($referrals['pendingIds']))
<div class="r-referral-header" data-referral-notices="{{ route('secretaria.derivaciones.notices') }}"
    @if($referrals !== null) data-referral-baseline="{{ json_encode($referrals['pendingIds'], JSON_THROW_ON_ERROR) }}" @endif>
    <details class="r-referral-bell">
        <summary id="referral-bell-toggle" class="a-button a-button--secondary r-referral-toggle" aria-label="{{ $total === null ? 'Avisos de derivación' : 'Avisos de derivación, '.$total.' pendientes' }}">
            <x-admin.icon name="bell" />
            <span class="r-referral-counter" data-referral-count aria-hidden="true" @if($total === null) hidden @endif @if($total > 0) data-has-pending @endif>{{ $total }}</span>
        </summary>
        <section class="a-panel r-referral-menu" aria-labelledby="referral-bell-title">
            <h2 id="referral-bell-title">Avisos de derivación</h2>
            <p class="a-help" data-referral-status role="status" @if($referrals !== null) hidden @endif>Consultando las derivaciones pendientes…</p>
            <div data-referral-body data-referral-focus="referral-bell-toggle">
                @include('secretaria.partials.referral-notices')
            </div>
            <a class="r-referral-login" data-referral-sign-in href="{{ route('login') }}" hidden>Iniciar sesión</a>
        </section>
    </details>
    <div class="r-referral-toast" data-referral-toast role="status" aria-atomic="true"></div>
</div>
