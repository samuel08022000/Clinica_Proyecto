@php
    $turnos = collect($cuposAgenda['turnos']);
    $solicitables = $turnos->filter(fn($turno) => $turno['extraordinario'] || $turno['preventivo']);
    $hayExtra = $solicitables->contains('extraordinario', true);
@endphp
@if($turnos->isEmpty() || $turnos->contains(fn($turno) => $turno['estado'] !== 'Disponible') || $solicitables->isNotEmpty())
    <section class="a-panel a-stack" aria-labelledby="cupos-reserva">
        <h2 id="cupos-reserva">Estado de la agenda</h2>
        @if($cuposAgenda['medicoEstado'] === 'Inactivo')
            <x-admin.notice type="warning">El médico está inactivo para nuevas reservas.</x-admin.notice>
        @elseif($turnos->isEmpty())
            <p class="a-help">El médico no tiene un turno programado para esta fecha.</p>
        @else
            <ul class="cupos-compact-list">
                @foreach($turnos as $turno)
                    <li><strong>{{ substr($turno['inicio'],0,5) }}–{{ substr($turno['fin'],0,5) }}</strong>
                        @switch($turno['estado'])
                            @case('Ocupado') Agenda ordinaria completamente ocupada.@break
                            @case('Bloqueado') {{ $turno['bloqueoAdministrativo'] ? 'Médico bloqueado en esta franja.' : 'Turnos protegidos.' }}@break
                            @case('Vencido') Horario vencido.@break
                            @case('Disponible') Hay capacidad ordinaria.@break
                            @default No hay turno válido para la especialidad.
                        @endswitch
                        @if($turno['bloqueoAdministrativo'] && $turno['estado'] !== 'Bloqueado') Bloqueo administrativo en parte del turno. @endif
                        @if($turno['estado'] === 'Ocupado' && !$turno['extraordinario'])
                            {{ !$cuposAgenda['habilitaExtra'] ? 'El médico no tiene una política de ampliación habilitada.' : 'La política y la agenda actual no permiten una ampliación.' }}
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
        @if($solicitables->isNotEmpty())
            <details class="cupos-disclosure" @if($errors->any()) open @endif>
                <summary class="a-button a-button--secondary">{{ $hayExtra ? 'Solicitar cupo extraordinario' : 'Solicitar cupo preventivo' }}</summary>
                <x-admin.form :action="route('secretaria.cupos.store')" confirm="Se enviará una solicitud al médico para su decisión. ¿Deseas continuar?">
                    <input type="hidden" name="codPac" value="{{ $patient['codPac'] }}">
                    <input type="hidden" name="codEsp" value="{{ $specialty['codEsp'] }}">
                    <input type="hidden" name="codMed" value="{{ collect($doctors)->firstWhere('codMed', $filters['codMed'] ?? null)['codMed'] ?? '' }}">
                    <input type="hidden" name="fecha" value="{{ $filters['fecha'] }}">
                    @php
                        $opciones = ['' => 'Selecciona el turno y tipo'];
                        foreach ($solicitables as $turno) {
                            $inicio = substr($turno['inicio'],0,5);
                            $fin = substr($turno['fin'],0,5);
                            foreach (['extraordinario' => 'Extraordinario', 'preventivo' => 'Preventivo'] as $campo => $tipo) {
                                if ($turno[$campo]) $opciones[$tipo.'|'.$inicio.'|'.$fin] = "{$inicio}–{$fin} · {$tipo}";
                            }
                        }
                    @endphp
                    <x-admin.field name="turnoCupo" label="Turno y tipo" type="select" :options="$opciones" required />
                    <x-admin.field name="motivo" id="cupos-solicitud-motivo" label="Motivo administrativo" type="textarea" maxlength="500" rows="3" required help="Describe la necesidad de coordinación sin incluir diagnósticos. Los cupos se destinan a citas prioritarias no emergentes." />
                    <div><x-admin.button>Enviar solicitud</x-admin.button></div>
                </x-admin.form>
            </details>
        @endif
    </section>
@endif
