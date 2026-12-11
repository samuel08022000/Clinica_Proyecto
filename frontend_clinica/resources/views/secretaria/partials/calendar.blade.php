@php
    $view = $calendar['view'];
    $baseParams = array_filter([
        'modo' => 'calendario',
        'vista' => $view,
        'codEsp' => $calendarFilters['codEsp'] ?? null,
        'codMed' => $calendarFilters['codMed'] ?? null,
        'estado' => $calendarFilters['estado'] ?? null,
    ], fn ($v) => $v !== null && $v !== '');

    $routeWith = fn (array $overrides): string => route('secretaria.citas.index', array_filter(
        array_merge($baseParams, $overrides),
        fn ($v) => $v !== null && $v !== ''
    ));

    $appointmentsPayload = [];
    foreach ($calendar['appointments'] as $apt) {
        $appointmentsPayload[$apt['codCit']] = [
            'codCit' => $apt['codCit'],
            'codPac' => $apt['codPac'],
            'nombrePaciente' => $apt['nombrePaciente'],
            'codMed' => $apt['codMed'],
            'nombreMedico' => $apt['nombreMedico'],
            'nombreEspecialidad' => $apt['nombreEspecialidad'],
            'fecha' => $apt['fecha'],
            'horaCorta' => $apt['horaCorta'],
            'horaInicioCorta' => $apt['horaInicioCorta'],
            'estado' => $apt['estado'],
            'estadoOperativo' => $apt['estadoOperativo'],
            'colorKey' => $apt['colorKey'],
            'esEmergencia' => ! empty($apt['esEmergencia']),
            'motivoEmergencia' => $apt['motivoEmergencia'] ?? null,
            'canalReserva' => $apt['canalReserva'] ?? '',
            'esHoy' => (bool) $apt['esHoy'],
            'checkinRegistrado' => (bool) $apt['checkinRegistrado'],
            'horaLlegadaCorta' => $apt['horaLlegadaCorta'],
            'puedeConfirmarTurno' => (bool) $apt['puedeConfirmarTurno'],
            'confirmUrl' => route('secretaria.citas.confirmar-turno', $apt['codCit']),
            'detailUrl' => route('secretaria.citas.show', $apt['codCit']),
            'checkinQrUrl' => route('secretaria.checkin.index'),
            'rescheduleUrl' => $apt['puedeReprogramar'] ? route('secretaria.citas.reprogramar', $apt['codCit']) : null,
            'cancelUrl' => $apt['puedeCancelar'] ? route('secretaria.citas.cancelar', $apt['codCit']) : null,
            'absenceUrl' => $apt['puedeInasistencia'] ? route('secretaria.citas.inasistencia', $apt['codCit']) : null,
        ];
    }
@endphp

<section class="r-cal-shell" data-secretary-calendar data-csrf="{{ csrf_token() }}" data-selected-date="{{ $calendar['selectedDate'] }}">
    <div class="r-cal-toast" data-cal-toast role="status" aria-live="polite" hidden></div>

    {{-- Indicadores reales derivados del periodo visible --}}
    <div class="r-cal-kpis" aria-label="Resumen de citas del periodo">
        <div class="r-cal-kpi">
            <span class="r-cal-kpi__label">Citas en vista</span>
            <span class="r-cal-kpi__value" data-cal-kpi="total">{{ $calendar['summary']['total'] }}</span>
        </div>
        <div class="r-cal-kpi r-cal-kpi--confirmed">
            <span class="r-cal-kpi__label">Por confirmar llegada</span>
            <span class="r-cal-kpi__value" data-cal-kpi="porConfirmar">{{ $calendar['summary']['porConfirmar'] }}</span>
        </div>
        <div class="r-cal-kpi r-cal-kpi--waiting">
            <span class="r-cal-kpi__label">En Espera (confirmadas)</span>
            <span class="r-cal-kpi__value" data-cal-kpi="enEspera">{{ $calendar['summary']['enEspera'] }}</span>
        </div>
        <div class="r-cal-kpi r-cal-kpi--inprogress">
            <span class="r-cal-kpi__label">En Atención</span>
            <span class="r-cal-kpi__value" data-cal-kpi="enAtencion">{{ $calendar['summary']['enAtencion'] }}</span>
        </div>
        <div class="r-cal-kpi r-cal-kpi--emergency">
            <span class="r-cal-kpi__label">Emergencias</span>
            <span class="r-cal-kpi__value" data-cal-kpi="emergencias">{{ $calendar['summary']['emergencias'] }}</span>
        </div>
    </div>

    {{-- Barra de navegación del calendario y cambio de vista Mes / Semana / Día --}}
    <div class="r-cal-toolbar">
        <div class="r-cal-toolbar__nav">
            <a class="r-cal-nav-btn" href="{{ $routeWith(['fecha' => $calendar['prevDate'], 'dia' => null]) }}" aria-label="Periodo anterior">
                <x-admin.icon name="chevron-left" />
                <span>Anterior</span>
            </a>
            <a class="r-cal-nav-btn" href="{{ $routeWith(['fecha' => $calendar['todayDate'], 'dia' => $calendar['todayDate']]) }}">
                Hoy
            </a>
            <a class="r-cal-nav-btn" href="{{ $routeWith(['fecha' => $calendar['nextDate'], 'dia' => null]) }}" aria-label="Periodo siguiente">
                <span>Siguiente</span>
                <x-admin.icon name="chevron-right" />
            </a>
            <h2 class="r-cal-period">{{ $calendar['periodLabel'] }}</h2>
        </div>

        <nav class="r-view-switch" aria-label="Escala temporal del calendario">
            @foreach(['mes' => 'Mes', 'semana' => 'Semana', 'dia' => 'Día'] as $key => $label)
                <a class="r-view-switch__item"
                   href="{{ $routeWith(['vista' => $key, 'fecha' => $key === 'dia' ? $calendar['selectedDate'] : $calendar['referenceDate']]) }}"
                   @if($view === $key) aria-current="page" @endif>
                    {{ $label }}
                </a>
            @endforeach
        </nav>
    </div>

    {{-- Filtros rápidos del calendario --}}
    <form method="GET" action="{{ route('secretaria.citas.index') }}" class="r-cal-filters" aria-label="Filtros del calendario">
        <input type="hidden" name="modo" value="calendario">
        <input type="hidden" name="vista" value="{{ $view }}">
        <input type="hidden" name="fecha" value="{{ $calendar['referenceDate'] }}">

        <div class="r-cal-filter-field">
            <label for="cal-especialidad">Especialidad</label>
            <select id="cal-especialidad" name="codEsp">
                <option value="">Todas las especialidades</option>
                @foreach($specialties as $specialty)
                    <option value="{{ $specialty['codEsp'] }}" @selected(($calendarFilters['codEsp'] ?? '') === $specialty['codEsp'])>
                        {{ $specialty['nombreEspecialidad'] }}
                    </option>
                @endforeach
            </select>
        </div>

        <div class="r-cal-filter-field">
            <label for="cal-estado">Estado</label>
            <select id="cal-estado" name="estado">
                <option value="">Todos los estados</option>
                @foreach(\App\Support\AppointmentPresentation::STATES as $state)
                    <option value="{{ $state }}" @selected(($calendarFilters['estado'] ?? '') === $state)>{{ $state }}</option>
                @endforeach
            </select>
        </div>

        <div class="r-cal-filter-field">
            <label for="cal-medico">Código de médico</label>
            <input id="cal-medico" name="codMed" value="{{ $calendarFilters['codMed'] ?? '' }}" maxlength="64" placeholder="Ej. MED000001" list="cal-medicos-list">
            @if(count($calendar['doctorsInRange']))
                <datalist id="cal-medicos-list">
                    @foreach($calendar['doctorsInRange'] as $docCode => $docName)
                        <option value="{{ $docCode }}">{{ $docName }}</option>
                    @endforeach
                </datalist>
            @endif
        </div>

        <div class="r-cal-filter-actions">
            <x-admin.button>Filtrar</x-admin.button>
            @if(count($calendarFilters))
                <x-admin.button variant="text" :href="route('secretaria.citas.index', ['modo' => 'calendario', 'vista' => $view, 'fecha' => $calendar['referenceDate']])">Limpiar</x-admin.button>
            @endif
        </div>
    </form>

    {{-- Leyenda visual de estados --}}
    <div class="r-cal-legend" aria-label="Código de colores de citas">
        @foreach($calendar['legend'] as $item)
            <span class="r-cal-legend__item">
                <span class="r-cal-legend__swatch r-cal-swatch--{{ $item['key'] }}" aria-hidden="true"></span>
                <span>{{ $item['label'] }}</span>
            </span>
        @endforeach
    </div>

    {{-- Aviso claro cuando el periodo visible no tiene citas (el calendario sigue visible) --}}
    @if($calendar['summary']['total'] === 0)
        <div class="r-cal-empty-banner" role="status" data-cal-empty-banner>
            <div class="r-cal-empty-banner__copy">
                <x-admin.icon name="calendar" />
                <div>
                    <strong>Sin citas programadas en {{ $calendar['periodLabel'] }}</strong>
                    <p class="a-small a-muted">
                        @if(count($calendarFilters))
                            No se encontraron citas con los filtros aplicados. Prueba limpiar los filtros o cambia de fecha en el calendario.
                        @else
                            El calendario está disponible y sin pacientes agendados para este periodo.
                        @endif
                    </p>
                </div>
            </div>
            <div class="a-actions">
                @if(count($calendarFilters))
                    <x-admin.button variant="secondary" :href="route('secretaria.citas.index', ['modo' => 'calendario', 'vista' => $view, 'fecha' => $calendar['referenceDate']])">Limpiar filtros</x-admin.button>
                @endif
                <x-admin.button :href="route('secretaria.reservas.create')">Nueva reserva</x-admin.button>
            </div>
        </div>
    @endif

    {{-- Espacio principal: Calendario literal + Agenda lateral del día seleccionado --}}
    <div @class(['r-cal-workspace', 'r-cal-workspace--full' => $view === 'dia'])>
        <div class="r-cal-board">
            @if($view === 'mes')
                <div class="r-cal-weekdays" role="row">
                    @foreach($calendar['weekdayHeaders'] as $weekday)
                        <div class="r-cal-weekday" role="columnheader">{{ $weekday }}</div>
                    @endforeach
                </div>

                <div class="r-cal-month-grid" role="grid" aria-label="Calendario mensual de citas">
                    @foreach($calendar['weeks'] as $week)
                        @foreach($week as $day)
                            @php
                                $visibleEvents = array_slice($day['appointments'], 0, 4);
                                $hiddenCount = max(0, $day['total'] - count($visibleEvents));
                            @endphp
                            <div @class([
                                    'r-cal-cell',
                                    'r-cal-cell--outside' => ! $day['inCurrentMonth'],
                                    'r-cal-cell--weekend' => $day['isWeekend'],
                                    'r-cal-cell--today' => $day['isToday'],
                                    'r-cal-cell--selected' => $day['isSelected'],
                                ])
                                data-cal-cell="{{ $day['date'] }}">
                                <div class="r-cal-cell__head">
                                    <a class="r-cal-day-btn"
                                       href="{{ $routeWith(['fecha' => $calendar['referenceDate'], 'dia' => $day['date']]) }}"
                                       data-cal-select-day="{{ $day['date'] }}"
                                       data-cal-day-label="{{ $day['dayLabel'] }}"
                                       aria-label="{{ $day['dayLabel'] }} ({{ $day['total'] }} citas)">
                                        {{ $day['dayNumber'] }}
                                    </a>
                                    @if($day['total'] > 0)
                                        <span class="r-cal-cell__count" title="{{ $day['total'] }} citas">{{ $day['total'] }}</span>
                                    @endif
                                </div>

                                @if($day['total'] > 0)
                                    <div class="r-cal-cell__events">
                                        @foreach($visibleEvents as $apt)
                                            <button type="button"
                                                    class="r-cal-event r-cal-event--{{ $apt['colorKey'] }}"
                                                    data-cal-open="{{ $apt['codCit'] }}"
                                                    data-cal-event-code="{{ $apt['codCit'] }}"
                                                    aria-label="{{ $apt['horaCorta'] }}, {{ $apt['nombrePaciente'] }}, {{ $apt['nombreMedico'] }}, {{ $apt['estadoOperativo'] }}">
                                                <span class="r-cal-event__time">{{ $apt['horaInicioCorta'] }}</span>
                                                <span class="r-cal-event__patient">{{ $apt['nombrePaciente'] }}</span>
                                                @if(in_array($apt['estadoOperativo'], ['En Espera', 'En Atención', 'Atendida'], true))
                                                    <span class="r-cal-event__mark" title="Turno confirmado"><x-admin.icon name="check" /></span>
                                                @elseif(! empty($apt['esEmergencia']))
                                                    <span class="r-cal-event__mark" title="Emergencia">!</span>
                                                @endif
                                            </button>
                                        @endforeach
                                    </div>

                                    @if($hiddenCount > 0)
                                        <a class="r-cal-more"
                                           href="{{ $routeWith(['vista' => 'dia', 'fecha' => $day['date'], 'dia' => $day['date']]) }}"
                                           data-cal-select-day="{{ $day['date'] }}"
                                           data-cal-day-label="{{ $day['dayLabel'] }}">
                                            +{{ $hiddenCount }} más
                                        </a>
                                    @endif
                                @elseif($day['isToday'] || $day['isSelected'])
                                    <span class="r-cal-cell__empty">Sin citas</span>
                                @endif
                            </div>
                        @endforeach
                    @endforeach
                </div>

            @elseif($view === 'semana')
                <div class="r-cal-week-scroll">
                    <div class="r-cal-week-grid" role="grid" aria-label="Calendario semanal por horas">
                        <div class="r-cal-week-head r-cal-week-head--corner">Hora</div>
                        @foreach($calendar['weekDays'] as $day)
                            <a @class([
                                    'r-cal-week-head',
                                    'r-cal-week-head--today' => $day['isToday'],
                                ])
                               href="{{ $routeWith(['vista' => 'dia', 'fecha' => $day['date'], 'dia' => $day['date']]) }}"
                               data-cal-select-day="{{ $day['date'] }}"
                               data-cal-day-label="{{ $day['dayName'].' '.$day['dayNumber'].' '.$day['monthShort'] }}">
                                <span class="r-cal-week-head__day">{{ $day['dayShort'] }}</span>
                                <span class="r-cal-week-head__num">{{ $day['dayNumber'] }} {{ $day['monthShort'] }}</span>
                            </a>
                        @endforeach

                        @foreach($calendar['hours'] as $slot)
                            <div class="r-cal-hour-label">{{ $slot['label'] }}</div>
                            @foreach($calendar['weekDays'] as $day)
                                @php
                                    $hourAppointments = array_values(array_filter(
                                        $day['appointments'],
                                        fn (array $a): bool => intdiv($a['startMinutes'], 60) === $slot['hour']
                                    ));
                                @endphp
                                <div @class([
                                    'r-cal-hour-cell',
                                    'r-cal-hour-cell--today' => $day['isToday'],
                                    'r-cal-hour-cell--weekend' => $day['isWeekend'],
                                ])>
                                    @foreach($hourAppointments as $apt)
                                        <button type="button"
                                                class="r-cal-event r-cal-event--block r-cal-event--{{ $apt['colorKey'] }}"
                                                data-cal-open="{{ $apt['codCit'] }}"
                                                data-cal-event-code="{{ $apt['codCit'] }}"
                                                aria-label="{{ $apt['horaCorta'] }}, {{ $apt['nombrePaciente'] }}, {{ $apt['estadoOperativo'] }}">
                                            <span class="r-cal-event__top">
                                                <span class="r-cal-event__time">{{ $apt['horaCorta'] }}</span>
                                                @if(in_array($apt['estadoOperativo'], ['En Espera', 'En Atención', 'Atendida'], true))
                                                    <span class="r-cal-event__mark" title="Turno confirmado"><x-admin.icon name="check" /></span>
                                                @endif
                                            </span>
                                            <span class="r-cal-event__patient">{{ $apt['nombrePaciente'] }}</span>
                                            <span class="r-cal-event__meta">{{ $apt['nombreMedico'] }}</span>
                                        </button>
                                    @endforeach
                                </div>
                            @endforeach
                        @endforeach
                    </div>
                </div>

            @else
                {{-- Vista Diaria por horas con confirmación directa por tarjeta --}}
                <div class="r-cal-day-timeline" aria-label="Agenda horaria del día">
                    @foreach($calendar['hours'] as $slot)
                        @php
                            $hourAppointments = array_values(array_filter(
                                $calendar['selectedAppointments'],
                                fn (array $a): bool => intdiv($a['startMinutes'], 60) === $slot['hour']
                            ));
                        @endphp
                        <div class="r-cal-day-row">
                            <div class="r-cal-day-row__hour">{{ $slot['label'] }}</div>
                            <div class="r-cal-day-row__slots">
                                @forelse($hourAppointments as $apt)
                                    <article class="r-cal-card r-cal-card--{{ $apt['colorKey'] }}" data-cal-card="{{ $apt['codCit'] }}">
                                        <div class="r-cal-card__head">
                                            <span class="r-cal-card__time">
                                                <x-admin.icon name="clock" />
                                                {{ $apt['horaCorta'] }}
                                            </span>
                                            <span data-cal-card-status>
                                                <x-appointment-status :value="$apt['estadoOperativo']" />
                                            </span>
                                        </div>
                                        <div class="r-cal-card__patient">
                                            {{ $apt['nombrePaciente'] }}
                                            <small>{{ $apt['codPac'] }} · {{ $apt['codCit'] }}</small>
                                        </div>
                                        <div class="r-cal-card__meta">
                                            {{ $apt['nombreMedico'] }} · {{ $apt['nombreEspecialidad'] }}
                                            @if(! empty($apt['esEmergencia']))
                                                · <strong>Emergencia</strong>
                                            @endif
                                        </div>
                                        @if($apt['checkinRegistrado'])
                                            <p class="r-cal-card__confirmed-note" data-cal-card-note>
                                                <x-admin.icon name="check" />
                                                Turno confirmado{{ $apt['horaLlegadaCorta'] ? ' a las '.$apt['horaLlegadaCorta'] : '' }}
                                            </p>
                                        @endif
                                        <div class="r-cal-card__actions">
                                            @if($apt['puedeConfirmarTurno'])
                                                <form method="POST" action="{{ route('secretaria.citas.confirmar-turno', $apt['codCit']) }}" data-cal-confirm-form data-cod-cit="{{ $apt['codCit'] }}">
                                                    @csrf
                                                    <button type="submit" class="r-cal-confirm-btn">
                                                        <x-admin.icon name="check" />
                                                        <span>Confirmar turno</span>
                                                    </button>
                                                </form>
                                            @endif
                                            <button type="button" class="r-cal-link-btn" data-cal-open="{{ $apt['codCit'] }}">Ficha rápida</button>
                                            <a class="r-cal-link-btn" href="{{ route('secretaria.citas.show', $apt['codCit']) }}">Ver detalle</a>
                                        </div>
                                    </article>
                                @empty
                                    <span class="r-cal-day-row__empty">Sin citas en esta franja</span>
                                @endforelse
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

        {{-- Panel lateral: Pacientes del día seleccionado (en vistas Mes y Semana) --}}
        @if($view !== 'dia')
            <aside class="r-cal-day-panel" aria-labelledby="cal-day-panel-title" data-cal-day-panel>
                <div class="r-cal-day-panel__head">
                    <div class="r-cal-day-panel__eyebrow">
                        <span data-cal-day-eyebrow>{{ $calendar['selectedIsToday'] ? 'Hoy · Turnos del día' : 'Agenda del día seleccionado' }}</span>
                        <span class="r-cal-cell__count" data-cal-day-total>{{ count($calendar['selectedAppointments']) }} {{ count($calendar['selectedAppointments']) === 1 ? 'cita' : 'citas' }}</span>
                    </div>
                    <h3 id="cal-day-panel-title" class="r-cal-day-panel__title" data-cal-day-title>{{ $calendar['selectedDateLabel'] }}</h3>
                </div>

                <div class="r-cal-day-panel__body" data-cal-day-body>
                    @forelse($calendar['selectedAppointments'] as $apt)
                        <article class="r-cal-card r-cal-card--{{ $apt['colorKey'] }}" data-cal-card="{{ $apt['codCit'] }}">
                            <div class="r-cal-card__head">
                                <span class="r-cal-card__time">
                                    <x-admin.icon name="clock" />
                                    {{ $apt['horaCorta'] }}
                                </span>
                                <span data-cal-card-status>
                                    <x-appointment-status :value="$apt['estadoOperativo']" />
                                </span>
                            </div>
                            <div class="r-cal-card__patient">
                                {{ $apt['nombrePaciente'] }}
                                <small>{{ $apt['codPac'] }} · {{ $apt['codCit'] }}</small>
                            </div>
                            <div class="r-cal-card__meta">
                                {{ $apt['nombreMedico'] }} · {{ $apt['nombreEspecialidad'] }}
                                @if(! empty($apt['esEmergencia']))
                                    · <strong>Emergencia</strong>
                                @endif
                            </div>
                            @if($apt['checkinRegistrado'])
                                <p class="r-cal-card__confirmed-note" data-cal-card-note>
                                    <x-admin.icon name="check" />
                                    Turno confirmado{{ $apt['horaLlegadaCorta'] ? ' a las '.$apt['horaLlegadaCorta'] : '' }}
                                </p>
                            @endif
                            <div class="r-cal-card__actions">
                                @if($apt['puedeConfirmarTurno'])
                                    <form method="POST" action="{{ route('secretaria.citas.confirmar-turno', $apt['codCit']) }}" data-cal-confirm-form data-cod-cit="{{ $apt['codCit'] }}">
                                        @csrf
                                        <button type="submit" class="r-cal-confirm-btn">
                                            <x-admin.icon name="check" />
                                            <span>Confirmar turno</span>
                                        </button>
                                    </form>
                                @endif
                                <button type="button" class="r-cal-link-btn" data-cal-open="{{ $apt['codCit'] }}">Verificar</button>
                                <a class="r-cal-link-btn" href="{{ route('secretaria.citas.show', $apt['codCit']) }}">Detalle</a>
                            </div>
                        </article>
                    @empty
                        <div class="r-cal-empty-day">
                            <strong>No hay citas programadas este día</strong>
                            <p class="a-small">Selecciona otra fecha en el calendario o registra una nueva reserva.</p>
                            <div class="r-cal-empty-day__actions">
                                <x-admin.button variant="secondary" :href="route('secretaria.reservas.create')">Nueva reserva</x-admin.button>
                            </div>
                        </div>
                    @endforelse
                </div>
            </aside>
        @endif
    </div>

    {{-- Modal accesible para verificar identidad y confirmar turno desde cualquier celda del calendario --}}
    <dialog class="r-cal-modal" data-cal-modal aria-labelledby="cal-modal-title">
        <div class="r-cal-modal__head">
            <div>
                <h2 id="cal-modal-title" data-cal-modal-patient>Verificación de cita</h2>
                <p class="a-small a-muted" data-cal-modal-code></p>
            </div>
            <button type="button" class="r-cal-modal__close" data-cal-modal-close aria-label="Cerrar verificación">×</button>
        </div>
        <div class="r-cal-modal__body">
            <div data-cal-modal-status></div>
            <dl class="r-cal-modal__grid">
                <div><dt>Fecha</dt><dd data-cal-modal-date></dd></div>
                <div><dt>Horario asignado</dt><dd class="r-time" data-cal-modal-time></dd></div>
                <div><dt>Médico</dt><dd data-cal-modal-doctor></dd></div>
                <div><dt>Especialidad</dt><dd data-cal-modal-specialty></dd></div>
                <div><dt>Código de paciente</dt><dd data-cal-modal-patient-code></dd></div>
                <div><dt>Canal de reserva</dt><dd data-cal-modal-channel></dd></div>
            </dl>

            <div class="r-cal-modal__confirm-box" data-cal-modal-confirm-box hidden>
                <p><strong>Confirmación presencial en ventanilla:</strong> verifica que el paciente se encuentre presente y confirma que le corresponde este turno. La cita pasará a <strong>En Espera</strong> y se registrará en bitácora.</p>
                <form method="POST" action="" data-cal-modal-form>
                    @csrf
                    <button type="submit" class="r-cal-confirm-btn" data-cal-modal-submit>
                        <x-admin.icon name="check" />
                        <span>Confirmar que le toca (Registrar llegada)</span>
                    </button>
                </form>
            </div>

            <div class="r-cal-modal__feedback" data-cal-modal-feedback hidden role="status" aria-live="polite"></div>
        </div>
        <div class="r-cal-modal__footer">
            <div class="a-actions">
                <a class="r-cal-link-btn" href="#" data-cal-modal-detail>Ver detalle completo</a>
                <a class="r-cal-link-btn" href="{{ route('secretaria.checkin.index') }}" data-cal-modal-qr>Validar con QR</a>
                <a class="r-cal-link-btn" href="#" data-cal-modal-reschedule hidden>Reprogramar</a>
            </div>
            <button type="button" class="a-button a-button--secondary" data-cal-modal-close>Cerrar</button>
        </div>
    </dialog>

    <script type="application/json" data-cal-payload>{!! json_encode([
        'todayDate' => $calendar['todayDate'],
        'selectedDate' => $calendar['selectedDate'],
        'reserveUrl' => route('secretaria.reservas.create'),
        'appointments' => $appointmentsPayload,
        'byDate' => array_map(fn (array $list): array => array_column($list, 'codCit'), $calendar['appointmentsByDate']),
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
</section>
