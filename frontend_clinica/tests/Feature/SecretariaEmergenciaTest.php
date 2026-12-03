<?php

namespace Tests\Feature;

use App\Exceptions\ClinicalOperationException;
use App\Mail\AppointmentQrMail;
use App\Models\Usuario;
use App\Services\Auth\AccountStatusService;
use App\Services\Notifications\AppointmentNotificationService;
use App\Services\Reception\EmergenciaService;
use App\Services\Reception\ReceptionService;
use Illuminate\Support\Carbon;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ReceptionFixtures as F;
use Tests\TestCase;

final class SecretariaEmergenciaTest extends TestCase
{
    private string $role = 'ROL002';

    /** @var array<int, array<string, mixed>> */
    private array $recordedEmergencies = [];

    /** @var array<int, string> */
    private array $displacedNotified = [];

    private ?\Closure $agendaOverride = null;

    private ?\Closure $simulateOverride = null;

    private ?\Closure $registerOverride = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-12 07:30:00', 'America/La_Paz'));
        $this->withoutVite();

        $notifications = $this->partialMock(AppointmentNotificationService::class);
        $notifications->shouldReceive('sendConfirmation')->byDefault()->andReturn('Enviada');
        $notifications->shouldReceive('sendDisplacementNotification')->byDefault()->andReturnUsing(function (string $code): string {
            $this->displacedNotified[] = $code;

            return 'Enviada';
        });

        $accounts = Mockery::mock(AccountStatusService::class);
        $accounts->shouldReceive('requireActive')->andReturnUsing(fn (string $userId): object => (object) [
            'cod_usu' => $userId,
            'nombre_completo' => 'Ángela Secretaria',
            'email' => 'angela@example.test',
            'cod_rol' => $this->role,
            'nombre_rol' => match ($this->role) {
                'ROL001' => 'Paciente',
                'ROL003' => 'Médico',
                'ROL004' => 'Administrador',
                default => 'Secretaria',
            },
            'usuario_estado' => 'Activo',
            'rol_estado' => 'Activo',
            'perfil_presente' => true,
            'perfil_estado' => 'Activo',
            'email_verificado' => true,
            'bloqueado_hasta' => null,
        ]);
        $this->app->instance(AccountStatusService::class, $accounts);

        $reception = Mockery::mock(ReceptionService::class);
        $reception->shouldReceive('request')->andReturnUsing(function (string $method, string $path): array {
            $key = '/secretaria/'.ltrim($path, '/');
            if ($key === '/secretaria/citas/CIT00000999') {
                return F::appointment([
                    'codCit' => 'CIT00000999',
                    'horaInicio' => '08:00:00',
                    'horaFin' => '08:30:00',
                    'esEmergencia' => true,
                    'motivoEmergencia' => 'Crisis hipertensiva aguda',
                ]);
            }
            if ($key === '/secretaria/citas/CIT00000999/asistencia') {
                return F::attendance(['codCit' => 'CIT00000999']);
            }
            if ($key === '/secretaria/derivaciones/avisos') {
                return ['derivaciones' => [], 'pendingIds' => []];
            }

            return F::get($key);
        });
        $this->app->instance(ReceptionService::class, $reception);

        $emergencias = Mockery::mock(EmergenciaService::class);
        $emergencias->shouldReceive('agendaDia')->andReturnUsing(function (string $codMed, string $codEsp, string $fecha): array {
            if ($this->agendaOverride) {
                return ($this->agendaOverride)($codMed, $codEsp, $fecha);
            }

            return self::sampleAgenda();
        });
        $emergencias->shouldReceive('simular')->andReturnUsing(function (string $codPac, string $codMed, string $codEsp, string $fecha, string $horaInicio): array {
            if ($this->simulateOverride) {
                return ($this->simulateOverride)($codPac, $codMed, $codEsp, $fecha, $horaInicio);
            }

            return self::sampleSimulation($horaInicio);
        });
        $emergencias->shouldReceive('registrar')->andReturnUsing(function (string $codPac, string $codMed, string $codEsp, string $fecha, string $horaInicio, string $motivo): array {
            $this->recordedEmergencies[] = compact('codPac', 'codMed', 'codEsp', 'fecha', 'horaInicio', 'motivo');
            if ($this->registerOverride) {
                return ($this->registerOverride)($codPac, $codMed, $codEsp, $fecha, $horaInicio, $motivo);
            }

            return self::sampleSimulation($horaInicio) + [
                'cod_cit' => 'CIT00000999',
                'cod_slot' => 'SLT00000999',
                'motivo_emergencia' => $motivo,
            ];
        });
        $this->app->instance(EmergenciaService::class, $emergencias);
    }

    private function actingAsRole(string $role = 'ROL002'): self
    {
        $this->role = $role;
        $user = new Usuario;
        $user->forceFill([
            'cod_usu' => 'USU000002',
            'nombre_completo' => 'Ángela Secretaria',
            'email' => 'angela@example.test',
            'cod_rol' => $role,
            'estado' => 'Activo',
        ]);

        return $this->actingAs($user, 'web')->withSession([
            'auth_authority' => 'laravel',
            'auth_expires_at' => now()->addMinutes(120)->toIso8601String(),
            'cod_usu' => 'USU000002',
            'cod_rol' => $role,
            'nombre_usuario' => 'Ángela Secretaria',
            'email_usuario' => 'angela@example.test',
            'nombre_rol' => match ($role) {
                'ROL001' => 'Paciente',
                'ROL003' => 'Médico',
                'ROL004' => 'Administrador',
                default => 'Secretaria',
            },
            'rol_slug' => match ($role) {
                'ROL001' => 'paciente',
                'ROL003' => 'medico',
                'ROL004' => 'administracion',
                default => 'secretaria',
            },
            'estado_cuenta' => 'Activo',
        ]);
    }

    public static function nonSecretaryRoles(): array
    {
        return [
            'paciente' => ['ROL001'],
            'medico' => ['ROL003'],
            'administracion' => ['ROL004'],
        ];
    }

    #[DataProvider('nonSecretaryRoles')]
    public function test_solo_secretaria_puede_acceder_a_emergencias(string $role): void
    {
        $this->actingAsRole($role)
            ->get('/secretaria/emergencias/nueva')
            ->assertForbidden();

        $this->actingAsRole($role)
            ->post('/secretaria/emergencias', [
                'codPac' => 'PAC000001',
                'codEsp' => 'ESP001',
                'codMed' => 'MED000001',
                'fecha' => '2026-11-12',
                'horaInicio' => '08:00',
                'motivo' => 'Dolor torácico agudo',
                'confirmacion' => '1',
            ])
            ->assertForbidden();

        $this->assertSame([], $this->recordedEmergencies);
    }

    public function test_usuario_sin_sesion_es_redirigido_al_login(): void
    {
        $this->get('/secretaria/emergencias/nueva')->assertRedirect('/login');
    }

    public function test_vista_previa_en_espacio_libre_y_registro_sin_desplazar_citas(): void
    {
        $this->simulateOverride = fn (): array => self::sampleSimulation('09:00', displaced: [], requiresExtension: false);
        $this->registerOverride = fn (string $p, string $m, string $e, string $f, string $h, string $motivo): array => self::sampleSimulation('09:00', displaced: [], requiresExtension: false) + [
            'cod_cit' => 'CIT00000999',
            'cod_slot' => 'SLT00000999',
            'motivo_emergencia' => $motivo,
        ];

        $this->actingAsRole()
            ->get('/secretaria/emergencias/nueva?codPac=PAC000001&codEsp=ESP001&codMed=MED000001&fecha=2026-11-12&horaInicio=09:00')
            ->assertOk()
            ->assertSee('Ingreso directo en horario libre')
            ->assertSee('Extensiones: 0/2')
            ->assertSee('Confirmar cita de emergencia');

        $response = $this->actingAsRole()
            ->post('/secretaria/emergencias', [
                'codPac' => 'PAC000001',
                'codEsp' => 'ESP001',
                'codMed' => 'MED000001',
                'fecha' => '2026-11-12',
                'horaInicio' => '09:00',
                'motivo' => 'Fiebre alta persistente',
                'confirmacion' => '1',
            ]);

        $response->assertRedirect('/secretaria/citas/CIT00000999');
        $this->assertCount(1, $this->recordedEmergencies);
        $this->assertSame([], $this->displacedNotified);
    }

    public function test_desplazamiento_en_cadena_hasta_hueco_libre_notifica_a_los_desplazados(): void
    {
        $this->actingAsRole()
            ->get('/secretaria/emergencias/nueva?codPac=PAC000001&codEsp=ESP001&codMed=MED000001&fecha=2026-11-12&horaInicio=08:00')
            ->assertOk()
            ->assertSee('Se recorrerán')
            ->assertSee('2 citas')
            ->assertSee('No se necesita extender el turno')
            ->assertSee('CIT00000010')
            ->assertSee('CIT00000011');

        $response = $this->actingAsRole()
            ->post('/secretaria/emergencias', [
                'codPac' => 'PAC000001',
                'codEsp' => 'ESP001',
                'codMed' => 'MED000001',
                'fecha' => '2026-11-12',
                'horaInicio' => '08:00',
                'motivo' => 'Crisis hipertensiva aguda',
                'confirmacion' => '1',
            ]);

        $response->assertRedirect('/secretaria/citas/CIT00000999');
        $this->assertSame(['CIT00000010', 'CIT00000011'], $this->displacedNotified);

        $this->actingAsRole()
            ->followingRedirects()
            ->get('/secretaria/citas/CIT00000999')
            ->assertOk()
            ->assertSee('Emergencia')
            ->assertSee('Crisis hipertensiva aguda');
    }

    public function test_vista_previa_con_extension_y_bloqueo_al_superar_maximo_de_dos_extensiones(): void
    {
        $this->simulateOverride = fn (): array => self::sampleSimulation(
            '08:00',
            displaced: [[
                'cod_cit' => 'CIT00000010',
                'cod_pac' => 'PAC000002',
                'nombre_paciente' => 'Carlos Ramos',
                'hora_inicio_actual' => '08:00',
                'hora_fin_actual' => '08:30',
                'hora_inicio_nueva' => '08:30',
                'hora_fin_nueva' => '09:00',
                'es_extension' => true,
            ]],
            requiresExtension: true,
            usedAfter: 1,
        );

        $this->actingAsRole()
            ->get('/secretaria/emergencias/nueva?codPac=PAC000001&codEsp=ESP001&codMed=MED000001&fecha=2026-11-12&horaInicio=08:00')
            ->assertOk()
            ->assertSee('+30 min')
            ->assertSee('1/2')
            ->assertSee('Extensión');

        // Ahora simulamos que ya se alcanzó el tope de 2 extensiones
        $this->simulateOverride = function (): never {
            throw new ClinicalOperationException(
                409,
                'El turno ya alcanzó el máximo permitido de 2 extensiones de emergencia para esta fecha.',
                'CONFLICTO_EMERGENCIA'
            );
        };

        $this->actingAsRole()
            ->get('/secretaria/emergencias/nueva?codPac=PAC000001&codEsp=ESP001&codMed=MED000001&fecha=2026-11-12&horaInicio=08:00')
            ->assertOk()
            ->assertSee('máximo permitido de 2 extensiones')
            ->assertDontSee('Confirmar cita de emergencia');
    }

    public function test_validacion_rechaza_motivo_corto_o_sin_confirmacion(): void
    {
        $this->actingAsRole()
            ->from('/secretaria/emergencias/nueva')
            ->post('/secretaria/emergencias', [
                'codPac' => 'PAC000001',
                'codEsp' => 'ESP001',
                'codMed' => 'MED000001',
                'fecha' => '2026-11-12',
                'horaInicio' => '08:00',
                'motivo' => 'OK',
            ])
            ->assertRedirect('/secretaria/emergencias/nueva')
            ->assertSessionHasErrors(['motivo', 'confirmacion']);

        $this->assertSame([], $this->recordedEmergencies);
    }

    public function test_correo_cita_desplazada_usa_asunto_claro_de_emergencia(): void
    {
        $mail = new AppointmentQrMail([
            'codCit' => 'CIT00000010',
            'tipo' => 'Cita_Desplazada',
            'mensaje' => 'Tu cita se recorrió de 08:00 a 08:30 por una atención de emergencia.',
        ], '');

        $this->assertSame('Cambio de horario por emergencia', $mail->noticeTitle());
        $this->assertSame('Cambio de horario por emergencia - CIT00000010', $mail->envelope()->subject);
    }

    private static function sampleAgenda(): array
    {
        return [
            'v21Disponible' => true,
            'duracionMin' => 30,
            'bloqueoDia' => null,
            'turnos' => [[
                'codHor' => 'HOR000001',
                'horaInicio' => '08:00',
                'horaFin' => '11:00',
                'pausa' => null,
                'extensionesUsadas' => 0,
                'extensionesMaximo' => 2,
                'extensiones' => [],
                'slots' => [
                    [
                        'horaInicio' => '08:00',
                        'horaFin' => '08:30',
                        'kind' => 'movable',
                        'selectable' => true,
                        'label' => 'Ocupado · desplazable',
                        'cita' => [
                            'codCit' => 'CIT00000010',
                            'codPac' => 'PAC000002',
                            'nombrePaciente' => 'Carlos Ramos',
                            'nombreEspecialidad' => 'Medicina interna',
                            'estado' => 'Confirmada',
                            'esEmergencia' => false,
                        ],
                    ],
                    [
                        'horaInicio' => '08:30',
                        'horaFin' => '09:00',
                        'kind' => 'movable',
                        'selectable' => true,
                        'label' => 'Ocupado · desplazable',
                        'cita' => [
                            'codCit' => 'CIT00000011',
                            'codPac' => 'PAC000003',
                            'nombrePaciente' => 'Sofía Méndez',
                            'nombreEspecialidad' => 'Medicina interna',
                            'estado' => 'Confirmada',
                            'esEmergencia' => false,
                        ],
                    ],
                    [
                        'horaInicio' => '09:00',
                        'horaFin' => '09:30',
                        'kind' => 'free',
                        'selectable' => true,
                        'label' => 'Libre · ingreso directo',
                        'cita' => null,
                    ],
                ],
            ]],
        ];
    }

    private static function sampleSimulation(
        string $horaInicio,
        ?array $displaced = null,
        bool $requiresExtension = false,
        int $usedAfter = 0,
    ): array {
        $displaced ??= [
            [
                'cod_cit' => 'CIT00000010',
                'cod_pac' => 'PAC000002',
                'nombre_paciente' => 'Carlos Ramos',
                'hora_inicio_actual' => '08:00',
                'hora_fin_actual' => '08:30',
                'hora_inicio_nueva' => '08:30',
                'hora_fin_nueva' => '09:00',
                'es_extension' => false,
            ],
            [
                'cod_cit' => 'CIT00000011',
                'cod_pac' => 'PAC000003',
                'nombre_paciente' => 'Sofía Méndez',
                'hora_inicio_actual' => '08:30',
                'hora_fin_actual' => '09:00',
                'hora_inicio_nueva' => '09:00',
                'hora_fin_nueva' => '09:30',
                'es_extension' => false,
            ],
        ];

        $endHm = date('H:i', strtotime('2026-11-12 '.$horaInicio.' +30 minutes'));

        return [
            'cod_hor' => 'HOR000001',
            'cod_med' => 'MED000001',
            'cod_esp' => 'ESP001',
            'cod_pac' => 'PAC000001',
            'fecha' => '2026-11-12',
            'duracion_min' => 30,
            'hora_inicio' => $horaInicio,
            'hora_fin' => $endHm,
            'cantidad_desplazados' => count($displaced),
            'requiere_extension' => $requiresExtension,
            'extensiones_usadas_antes' => max(0, $usedAfter - ($requiresExtension ? 1 : 0)),
            'extensiones_usadas_despues' => $usedAfter,
            'extensiones_maximo' => 2,
            'extension_intervalo' => $requiresExtension ? ['hora_inicio' => '08:30', 'hora_fin' => '09:00'] : null,
            'desplazados' => $displaced,
        ];
    }
}
