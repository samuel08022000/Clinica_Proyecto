@extends('cupos.shell')
@section('cupos_content')
    @php
        $codigo = $detalle['cod_sol'];
        $estado = $detalle['estado'];
        $hora = fn($valor) => substr($valor, 0, 5);
        $clinica = fn($valor) => \Carbon\CarbonImmutable::parse($valor, 'America/La_Paz')->setTimezone('America/La_Paz')->format('d/m/Y H:i');
        $politica = $agenda['politica'] ?? null;
    @endphp
    <x-admin.heading :title="'Solicitud '.$codigo" :description="$detalle['tipo'].' · Prioridad administrativa'">
        <x-admin.button variant="secondary" :href="route($area.'.cupos.index')">Volver a solicitudes</x-admin.button>
    </x-admin.heading>
    <section class="a-panel a-stack" aria-labelledby="cupos-datos">
        <div class="a-actions"><h2 id="cupos-datos">Datos de la solicitud</h2><x-admin.badge :value="$estado" /></div>
        <dl class="cupos-facts">
            <div><dt>Paciente</dt><dd>{{ $detalle['paciente'] }}</dd></div>
            <div><dt>Médico</dt><dd>{{ $detalle['medico'] }}</dd></div>
            <div><dt>Especialidad</dt><dd>{{ $detalle['especialidad'] }}</dd></div>
            <div><dt>Turno solicitado</dt><dd>{{ $detalle['fecha'] }} · {{ $hora($detalle['hora_inicio']) }}–{{ $hora($detalle['hora_fin']) }}</dd></div>
            <div><dt>Registrada</dt><dd>{{ $clinica($detalle['solicitado_en']) }}</dd></div>
            @if($detalle['autorizado_inicio'])
                <div><dt>Intervalo autorizado</dt><dd>{{ $clinica($detalle['autorizado_inicio']) }}–{{ substr($detalle['autorizado_fin'], 11, 5) }}</dd></div>
                <div><dt>Vencimiento de la autorización</dt><dd>{{ $clinica($detalle['vence_en']) }}</dd></div>
            @endif
            @if($detalle['alternativa_inicio'])
                <div><dt>Alternativa sugerida</dt><dd>{{ $clinica($detalle['alternativa_inicio']) }}–{{ substr($detalle['alternativa_fin'], 11, 5) }} · Informativa</dd></div>
            @endif
            @if($detalle['cod_cit'])
                <div><dt>Cita vinculada</dt><dd>
                    @if($area === 'administracion'){{ $detalle['cod_cit'] }}
                    @else<a href="{{ route($area.'.citas.show', $detalle['cod_cit']) }}">{{ $detalle['cod_cit'] }}</a>@endif
                </dd></div>
            @endif
            <div class="cupos-fact-wide"><dt>Motivo administrativo</dt><dd>{{ $detalle['motivo_administrativo'] }}</dd></div>
            @if($detalle['motivo_decision'])<div class="cupos-fact-wide"><dt>Motivo de la decisión</dt><dd>{{ $detalle['motivo_decision'] }}</dd></div>@endif
        </dl>
    </section>

    @if($area === 'secretaria' && in_array($estado, ['Pendiente', 'Autorizada'], true))
        <section class="a-panel a-stack" aria-labelledby="cupos-acciones">
            <h2 id="cupos-acciones">Gestionar solicitud</h2>
            @if($estado === 'Autorizada' && $agenda['confirmable'])
                <x-admin.form :action="route('secretaria.cupos.confirm', $codigo)" confirm="Se confirmará el intervalo aprobado para este paciente. Si elegiste una cita de origen, se reprogramará. ¿Deseas continuar?" :data-cupo-deadline="$detalle['vence_en']">
                    <fieldset data-cupo-confirm-fields>
                        <legend class="sr-only">Confirmación de la cita</legend>
                        @if($agenda['origenes'])
                            <x-admin.field name="codCitaOrigen" label="Cita de origen (opcional)" type="select" :options="['' => 'Crear una cita nueva'] + collect($agenda['origenes'])->mapWithKeys(fn($c) => [$c['cita'] => $c['cita'].' · '.$c['fecha'].' '.$hora($c['inicio'])])->all()" help="Selecciona una cita del mismo paciente para reprogramarla al intervalo autorizado." />
                        @endif
                        <div><x-admin.button>Confirmar cita</x-admin.button></div>
                    </fieldset>
                    <p class="a-help" role="status" data-cupo-expired hidden>La autorización venció. <a href="{{ route('secretaria.cupos.show', $codigo) }}">Actualizar detalle</a></p>
                </x-admin.form>
            @elseif($estado === 'Autorizada')
                <x-admin.notice type="warning">El intervalo autorizado dejó de estar disponible. Actualiza el detalle para consultar la agenda o cancela la solicitud.</x-admin.notice>
                <a href="{{ route('secretaria.cupos.show', $codigo) }}">Actualizar detalle</a>
            @else
                <p class="a-help">La solicitud está pendiente de la decisión del médico.</p>
            @endif
            <x-admin.form :action="route('secretaria.cupos.cancel', $codigo)" confirm="La solicitud se cerrará y su autorización, si existe, dejará de estar vigente. ¿Deseas continuar?">
                <div><x-admin.button variant="secondary">Cancelar solicitud</x-admin.button></div>
            </x-admin.form>
        </section>
    @elseif($area === 'secretaria' && $estado === 'Expirada')
        <x-admin.notice type="warning">La autorización venció. Consulta la disponibilidad actual para iniciar otra solicitud si corresponde.</x-admin.notice>
        <x-admin.button variant="secondary" :href="route('secretaria.reservas.create', ['codPac' => $detalle['cod_pac'], 'codMed' => $detalle['cod_med'], 'codEsp' => $detalle['cod_esp'], 'fecha' => $detalle['fecha']])">Consultar agenda</x-admin.button>
    @endif

    @if($area === 'medico')
        <section class="a-panel a-stack" aria-labelledby="cupos-agenda">
            <div class="a-actions"><h2 id="cupos-agenda">Agenda de la fecha solicitada</h2><a href="{{ route('medico.agenda.index', ['fecha' => $detalle['fecha']]) }}">Ver agenda completa</a></div>
            <div class="cupos-columns">
                <div class="a-stack"><h3>Turnos ordinarios de la franja</h3>
                    @if($agenda['ordinarios'])
                        <ul class="cupos-compact-list">@foreach($agenda['ordinarios'] as $turno)<li>{{ $hora($turno['inicio']) }}–{{ $hora($turno['fin']) }} <x-admin.badge :value="$turno['estado']" /></li>@endforeach</ul>
                    @else<p class="a-help">Sin turnos ordinarios en esta franja.</p>@endif
                </div>
                <div class="a-stack"><h3>Bloqueos del día</h3>
                    @if($agenda['bloqueos'])
                        <ul class="cupos-compact-list">@foreach($agenda['bloqueos'] as $bloqueo)<li>{{ $bloqueo['inicio'] ? $hora($bloqueo['inicio']).'–'.$hora($bloqueo['fin']) : 'Bloqueo de día completo' }}</li>@endforeach</ul>
                    @else<p class="a-help">Sin bloqueos administrativos.</p>@endif
                </div>
                <div class="a-stack"><h3>Política vigente</h3>
                    @if($politica)
                        <p class="a-help">Ampliaciones {{ $politica['extraordinarios'] ? 'habilitadas' : 'deshabilitadas' }} · Preventivos {{ $politica['preventivos'] ? 'habilitados' : 'deshabilitados' }}.</p>
                        <p class="a-help">Máximo {{ $politica['limite_dia'] }} por fecha y {{ $politica['limite_turno'] }} por turno. Ventana {{ $hora($politica['ampliacion_inicio']) }}–{{ $hora($politica['ampliacion_fin']) }}. Vigencia de hasta {{ $politica['vigencia_minutos'] }} min.</p>
                    @else<p class="a-help">No hay una política definida para tu agenda.</p>@endif
                </div>
            </div>
        </section>
        @if($estado === 'Pendiente')
            <div class="cupos-columns cupos-columns--decisions">
                <section class="a-panel a-stack" aria-labelledby="cupos-autorizar">
                    <h2 id="cupos-autorizar">Autorizar intervalo</h2>
                    @php
                        $opciones = $detalle['tipo'] === 'Extraordinario'
                            ? collect($agenda['opciones'])->mapWithKeys(fn($o) => [$o['horario'].'|'.$o['inicio'].'|'.$o['fin'] => substr($o['inicio'],11,5).'–'.substr($o['fin'],11,5).' · Turno '.$hora($o['anclaInicio']).'–'.$hora($o['anclaFin'])])->all()
                            : collect($agenda['preventivos'])->mapWithKeys(fn($o) => [$o['slot'] => $hora($o['inicio']).'–'.$hora($o['fin']).' · '.$o['especialidad']])->all();
                    @endphp
                    @if(!$altasDisponibles)
                        <p class="a-help">La autorización de nuevos intervalos está pausada.</p>
                    @elseif($opciones)
                        <x-admin.form :action="route('medico.cupos.authorize', $codigo)" confirm="Secretaría podrá confirmar esta cita en el intervalo elegido. ¿Deseas autorizarlo?">
                            <x-admin.field name="intervalo" label="Intervalo viable" type="select" :options="['' => 'Selecciona un intervalo'] + $opciones" required />
                            <x-admin.field name="motivo" id="cupo-motivo-autorizar" label="Motivo de autorización" type="textarea" maxlength="500" rows="3" required />
                            <div><x-admin.button>Autorizar intervalo</x-admin.button></div>
                        </x-admin.form>
                    @else<p class="a-help">La agenda y la política vigentes no ofrecen intervalos autorizables para esta solicitud.</p>@endif
                </section>
                <section class="a-panel a-stack" aria-labelledby="cupos-rechazar">
                    <h2 id="cupos-rechazar">Rechazar solicitud</h2>
                    <x-admin.form :action="route('medico.cupos.reject', $codigo)" confirm="Se enviará la decisión a Secretaría. ¿Deseas rechazar la solicitud?">
                        <x-admin.field name="motivo" id="cupo-motivo-rechazar" label="Motivo del rechazo" type="textarea" maxlength="500" rows="3" required />
                        <details class="cupos-disclosure" @if($errors->hasAny(['inicioAlternativa', 'finAlternativa'])) open @endif>
                            <summary>Sugerir una alternativa</summary>
                            <p class="a-help">La sugerencia es informativa y deja libre la agenda.</p>
                            <x-admin.field name="inicioAlternativa" label="Inicio sugerido" type="datetime-local" />
                            <x-admin.field name="finAlternativa" label="Fin sugerido" type="datetime-local" />
                        </details>
                        <div><x-admin.button variant="secondary">Rechazar solicitud</x-admin.button></div>
                    </x-admin.form>
                </section>
            </div>
        @endif
    @endif
@endsection
