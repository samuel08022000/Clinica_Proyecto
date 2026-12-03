@extends('layouts.secretaria')
@section('reception_title', 'Registrar emergencia')
@section('breadcrumb', 'Registrar emergencia')
@section('reception_content')
    <x-admin.heading title="Registrar cita de emergencia" description="Inserta un paciente de emergencia directamente en la agenda del médico. Si la franja está ocupada, solo se recorren las citas contiguas hasta el primer hueco libre o con extensión al final del turno (máx. 2).">
        <x-admin.button variant="secondary" :href="route('secretaria.reservas.create', array_filter(['codPac' => $patient['codPac'] ?? null]))">Reserva ordinaria</x-admin.button>
    </x-admin.heading>

    @if(!$patient)
        <form method="GET" class="a-filter" action="{{ route('secretaria.emergencias.create') }}">
            <x-admin.field name="q" label="Buscar paciente por CI, nombre o correo" :value="$filters['q'] ?? ''" minlength="3" maxlength="100" help="Al menos tres letras o números. Hasta 20 coincidencias." />
            <x-admin.button>Buscar paciente</x-admin.button>
        </form>
        <x-patient-results :patients="$patients" destination="emergency" />
    @else
        <section class="r-patient-strip r-emg-patient-strip" aria-labelledby="emergency-patient">
            <div>
                <h2 id="emergency-patient">{{ $patient['nombreCompleto'] }}</h2>
                <p class="a-help">{{ $patient['codPac'] }} · CI {{ $patient['ci'] ?? 'No informado' }} · Paciente de emergencia</p>
            </div>
            <x-admin.button variant="text" :href="route('secretaria.emergencias.create')">Cambiar paciente</x-admin.button>
        </section>

        @if(!$patient['habilitadoParaReservar'])
            <x-admin.notice type="warning">El paciente no está habilitado para nuevas citas: {{ $patient['motivoInhabilitacion'] ?? 'consulta con Administración.' }}</x-admin.notice>
            <x-admin.button variant="secondary" :href="route('secretaria.pacientes.show', $patient['codPac'])">Ver perfil administrativo</x-admin.button>
        @elseif(!count($specialties))
            <x-admin.empty title="No hay especialidades disponibles" description="Consulta con Administración antes de registrar una emergencia." />
        @else
            <section class="a-panel a-stack" aria-labelledby="emg-filter-title">
                <h2 id="emg-filter-title">1. Selecciona especialidad, médico y fecha</h2>
                <form method="GET" action="{{ route('secretaria.emergencias.create') }}" class="a-form r-availability-form">
                    <input type="hidden" name="codPac" value="{{ $patient['codPac'] }}">
                    <div class="a-form-grid">
                        <x-admin.field name="codEsp" label="Especialidad" type="select" :value="$filters['codEsp'] ?? ''" :options="['' => 'Selecciona una especialidad'] + collect($specialties)->mapWithKeys(fn($item) => [$item['codEsp'] => $item['nombreEspecialidad'].' · '.$item['duracionConsultaMin'].' min'])->all()" required data-reservation-specialty />
                        <x-admin.field name="fecha" label="Fecha de atención" type="date" :value="$date" :min="$today" :max="$lastDay" required :help="'Ventana clínica: '.$today.' a '.$lastDay.'.'" />
                        @if($specialty && count($doctors))
                            <x-admin.field name="codMed" label="Médico" type="select" :value="$filters['codMed'] ?? ''" :options="['' => 'Selecciona un médico'] + collect($doctors)->pluck('nombreCompleto', 'codMed')->all()" required data-reservation-doctor />
                        @endif
                    </div>
                    <div class="a-actions">
                        <x-admin.button>Ver agenda del médico</x-admin.button>
                        <x-admin.button variant="text" :href="route('secretaria.pacientes.show', $patient['codPac'])">Ver paciente</x-admin.button>
                    </div>
                </form>
            </section>

            @if($specialty && !count($doctors))
                <x-admin.empty title="No hay médicos habilitados" description="Elige otra especialidad o consulta con Administración." />
            @elseif($agenda !== null)
                @if(!$agenda['v21Disponible'])
                    <x-admin.notice type="warning">Las funciones de emergencia (V20 y V21) aún no están aplicadas en PostgreSQL. Aplica las migraciones para habilitar la simulación y el registro.</x-admin.notice>
                @endif

                <section class="a-stack" aria-labelledby="emg-grid-title">
                    <div class="r-emg-section-head">
                        <div>
                            <h2 id="emg-grid-title">2. Elige la hora para la emergencia</h2>
                            <p class="a-help">{{ $doctor['nombreCompleto'] }} · {{ $specialty['nombreEspecialidad'] }} ({{ $agenda['duracionMin'] }} min) · {{ $date }}</p>
                        </div>
                        <div class="r-emg-legend" aria-label="Leyenda de estados">
                            <span class="r-emg-legend__item r-emg-legend__item--free">Libre</span>
                            <span class="r-emg-legend__item r-emg-legend__item--movable">Ocupado (desplazable)</span>
                            <span class="r-emg-legend__item r-emg-legend__item--locked">En atención / Atendida</span>
                        </div>
                    </div>

                    @if($agenda['bloqueoDia'])
                        <x-admin.notice type="warning">La agenda tiene un bloqueo de jornada completa para esta fecha: {{ $agenda['bloqueoDia'] }}.</x-admin.notice>
                    @elseif(!count($agenda['turnos']))
                        <x-admin.empty title="El médico no tiene turnos activos ese día" description="Prueba con otra fecha o selecciona otro médico de la especialidad." />
                    @else
                        @foreach($agenda['turnos'] as $turno)
                            <section class="a-panel a-stack r-emg-shift" aria-label="Turno {{ $turno['horaInicio'] }} a {{ $turno['horaFin'] }}">
                                <div class="r-emg-shift__head">
                                    <div>
                                        <h3>Turno {{ $turno['horaInicio'] }} – {{ $turno['horaFin'] }}</h3>
                                        <p class="a-small a-muted">
                                            {{ $turno['pausa'] ? 'Descanso '.$turno['pausa'] : 'Sin descanso programado' }} · Duración {{ $agenda['duracionMin'] }} min
                                        </p>
                                    </div>
                                    <span @class(['a-badge', 'a-badge--danger' => $turno['extensionesUsadas'] >= $turno['extensionesMaximo'], 'a-badge--warning' => $turno['extensionesUsadas'] > 0 && $turno['extensionesUsadas'] < $turno['extensionesMaximo']])>
                                        Extensiones: {{ $turno['extensionesUsadas'] }}/{{ $turno['extensionesMaximo'] }}
                                    </span>
                                </div>

                                @if(count($turno['slots']))
                                    <div class="r-emg-grid">
                                        @foreach($turno['slots'] as $slot)
                                            @php($isSelected = ($filters['horaInicio'] ?? null) === $slot['horaInicio'] || ($filters['horaInicio'] ?? null) === $slot['horaInicio'].':00')
                                            @if($slot['selectable'])
                                                <a href="{{ route('secretaria.emergencias.create', ['codPac' => $patient['codPac'], 'codEsp' => $specialty['codEsp'], 'codMed' => $doctor['codMed'], 'fecha' => $date, 'horaInicio' => $slot['horaInicio']]) }}#vista-previa-emergencia"
                                                   @class(['r-emg-slot', 'r-emg-slot--'.$slot['kind'], 'r-emg-slot--selected' => $isSelected])
                                                   @if($isSelected) aria-current="true" @endif>
                                                    <span class="r-emg-slot__time a-number">{{ $slot['horaInicio'] }}–{{ $slot['horaFin'] }}</span>
                                                    <span class="r-emg-slot__status">{{ $slot['label'] }}</span>
                                                    @if($slot['cita'])
                                                        <small class="r-emg-slot__occupant">
                                                            {{ $slot['cita']['nombrePaciente'] }}
                                                            @if($slot['cita']['esEmergencia']) · <strong>Emergencia</strong>@endif
                                                        </small>
                                                    @endif
                                                </a>
                                            @else
                                                <div @class(['r-emg-slot', 'r-emg-slot--'.$slot['kind']]) aria-disabled="true">
                                                    <span class="r-emg-slot__time a-number">{{ $slot['horaInicio'] }}–{{ $slot['horaFin'] }}</span>
                                                    <span class="r-emg-slot__status">{{ $slot['label'] }}</span>
                                                    @if($slot['cita'])
                                                        <small class="r-emg-slot__occupant">{{ $slot['cita']['nombrePaciente'] }}</small>
                                                    @endif
                                                </div>
                                            @endif
                                        @endforeach
                                    </div>
                                @else
                                    <p class="a-help">No hay bloques generables dentro de este turno.</p>
                                @endif

                                @if(count($turno['extensiones']))
                                    <div class="r-emg-ext-existing">
                                        <strong>Extensiones de emergencia activas en este turno:</strong>
                                        <ul>
                                            @foreach($turno['extensiones'] as $ext)
                                                <li>
                                                    <span class="a-number">{{ $ext['horaInicio'] }}–{{ $ext['horaFin'] }}</span> ·
                                                    {{ $ext['nombrePaciente'] }} ({{ $ext['codCit'] }}) ·
                                                    <x-admin.badge :value="$ext['estado']" />
                                                </li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif
                            </section>
                        @endforeach
                    @endif
                </section>
            @endif

            @if($simulationError)
                <section id="vista-previa-emergencia">
                    <x-admin.notice type="warning">{{ $simulationError }}</x-admin.notice>
                </section>
            @endif

            @if($simulation)
                <section id="vista-previa-emergencia" class="a-panel a-stack r-emg-preview" aria-labelledby="emg-preview-title">
                    <div class="r-emg-preview__head">
                        <div>
                            <h2 id="emg-preview-title">3. Vista previa de impacto y confirmación</h2>
                            <p class="a-help">
                                Turno para <strong>{{ $patient['nombreCompleto'] }}</strong>:
                                <span class="a-number">{{ $simulation['hora_inicio'] }}–{{ $simulation['hora_fin'] }}</span>
                                ({{ $simulation['duracion_min'] }} min) · {{ $simulation['fecha'] }}.
                            </p>
                        </div>
                        <x-admin.badge value="Emergencia" />
                    </div>

                    @if(($simulation['cantidad_desplazados'] ?? 0) === 0)
                        <x-admin.notice type="success">
                            <strong>Ingreso directo en horario libre:</strong> no se moverá ninguna cita ni se extenderá la jornada del médico.
                        </x-admin.notice>
                    @else
                        <div class="r-emg-impact-summary">
                            <p>
                                Se recorrerán <strong>{{ $simulation['cantidad_desplazados'] }} {{ $simulation['cantidad_desplazados'] === 1 ? 'cita' : 'citas' }}</strong>
                                @if($simulation['requiere_extension'])
                                    y el turno se extenderá <strong>+{{ $simulation['duracion_min'] }} min</strong> al final
                                    (<span class="a-number">{{ $simulation['extension_intervalo']['hora_inicio'] ?? '' }}–{{ $simulation['extension_intervalo']['hora_fin'] ?? '' }}</span> ·
                                    extensiones: <strong>{{ $simulation['extensiones_usadas_despues'] }}/{{ $simulation['extensiones_maximo'] }}</strong>).
                                @else
                                    hasta el primer espacio libre. <strong>No se necesita extender el turno</strong> y las citas posteriores al hueco libre no cambian.
                                @endif
                            </p>
                            <p class="a-small a-muted">Todos los pacientes desplazados conservan su mismo código de cita y pase QR, y recibirán notificación automática del nuevo horario.</p>
                        </div>

                        <x-admin.table :headings="['Cita', 'Paciente', 'Horario actual', 'Nuevo horario', 'Detalle']" caption="Citas que se recorrerán con esta emergencia">
                            @foreach($simulation['desplazados'] as $moved)
                                <tr>
                                    <td>{{ $moved['cod_cit'] }}</td>
                                    <td>{{ $moved['nombre_paciente'] }}<small>{{ $moved['cod_pac'] }}</small></td>
                                    <td class="r-time">{{ $moved['hora_inicio_actual'] }}–{{ $moved['hora_fin_actual'] }}</td>
                                    <td class="r-time"><strong>{{ $moved['hora_inicio_nueva'] }}–{{ $moved['hora_fin_nueva'] }}</strong></td>
                                    <td>
                                        @if($moved['es_extension'])
                                            <x-admin.badge value="Extensión" />
                                        @else
                                            <span class="a-small a-muted">Desplazamiento normal</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </x-admin.table>
                    @endif

                    <x-admin.form :action="route('secretaria.emergencias.store')" class="a-stack" confirm="Se registrará la cita de emergencia y se aplicarán los movimientos mostrados en la vista previa. ¿Deseas continuar?">
                        <input type="hidden" name="codPac" value="{{ $patient['codPac'] }}">
                        <input type="hidden" name="codEsp" value="{{ $specialty['codEsp'] }}">
                        <input type="hidden" name="codMed" value="{{ $doctor['codMed'] }}">
                        <input type="hidden" name="fecha" value="{{ $date }}">
                        <input type="hidden" name="horaInicio" value="{{ $simulation['hora_inicio'] }}">

                        <x-admin.field name="motivo" label="Motivo clínico / administrativo de la emergencia" type="textarea" :value="old('motivo')" required minlength="3" maxlength="500" help="Visible en la agenda del médico y registrado en bitácora (3 a 500 caracteres)." />
                        <x-admin.confirmation message="Confirmo el registro de esta emergencia y el reacomodo de horarios mostrado arriba." />

                        <div class="a-actions">
                            <x-admin.button variant="danger"><x-admin.icon name="emergency" />Confirmar cita de emergencia</x-admin.button>
                            <x-admin.button variant="secondary" :href="route('secretaria.emergencias.create', ['codPac' => $patient['codPac'], 'codEsp' => $specialty['codEsp'], 'codMed' => $doctor['codMed'], 'fecha' => $date])">Elegir otra hora</x-admin.button>
                        </div>
                    </x-admin.form>
                </section>
            @endif
        @endif
    @endif
@endsection
