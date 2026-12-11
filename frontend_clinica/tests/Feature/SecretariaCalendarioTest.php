<?php

namespace Tests\Feature;

use App\Exceptions\ClinicalOperationException;
use App\Models\Usuario;
use App\Services\Auth\AccountStatusService;
use App\Services\Notifications\AppointmentNotificationService;
use App\Services\Reception\ReceptionService;
use App\Support\SecretaryCalendarBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ReceptionFixtures as F;
use Tests\TestCase;

class SecretariaCalendarioTest extends TestCase
{
    private ?\Closure $override = null;

    private string $role = 'ROL002';

    /** @var array<int, array{method: string, path: string, data: array}> */
    private array $recorded = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-12 09:00:00', 'America/La_Paz'));
        $this->withoutVite();

        $notifications = $this->partialMock(AppointmentNotificationService::class);
        $notifications->shouldReceive('sendCheckinNotification')->byDefault()->andReturn('Enviada');

        $accounts = Mockery::mock(AccountStatusService::class);
        $accounts->shouldReceive('requireActive')->andReturnUsing(function (string $userId): object {
            return (object) [
                'cod_usu' => $userId,
                'nombre_completo' => 'Ángela Secretaria',
                'email' => 'angela@example.test',
                'cod_rol' => $this->role,
                'nombre_rol' => 'Secretaria',
                'usuario_estado' => 'Activo',
                'rol_estado' => 'Activo',
                'perfil_presente' => true,
                'perfil_estado' => 'Activo',
                'email_verificado' => true,
                'bloqueado_hasta' => null,
            ];
        });
        $this->app->instance(AccountStatusService::class, $accounts);

        $reception = Mockery::mock(ReceptionService::class);
        $reception->shouldReceive('request')->andReturnUsing(function (string $method, string $path, array $data = []): array {
            $normalizedPath = '/'.ltrim($path, '/');
            $fixtureKey = str_starts_with($normalizedPath, '/derivaciones')
                ? $normalizedPath
                : '/secretaria'.$normalizedPath;
            $this->recorded[] = ['method' => $method, 'path' => $fixtureKey, 'data' => $data];

            if ($this->override && ($result = ($this->override)($method, $fixtureKey, $data)) !== null) {
                return $result;
            }
            if ($method === 'GET') {
                return match ($fixtureKey) {
                    '/derivaciones/avisos' => ['derivaciones' => [], 'pendingIds' => []],
                    default => F::get($fixtureKey),
                };
            }

            return match ($fixtureKey) {
                '/secretaria/citas/CIT00000001/confirmar-turno' => F::attendance([
                    'estado' => 'En Espera',
                    'checkinRegistrado' => true,
                    'horaLlegadaCheckin' => '2026-11-12T09:05:00-04:00',
                    'checkinPorUsu' => 'USU000002',
                ]),
                default => throw new \LogicException('Unexpected write '.$fixtureKey),
            };
        });
        $this->app->instance(ReceptionService::class, $reception);
    }

    private function secretary(): static
    {
        $user = new Usuario;
        $user->forceFill([
            'cod_usu' => 'USU000002',
            'cod_rol' => $this->role,
            'nombre_completo' => 'Ángela Secretaria',
            'email' => 'angela@example.test',
            'estado' => 'Activo',
        ]);

        return $this->actingAs($user, 'web')->withSession([
            'auth_authority' => 'laravel',
            'auth_expires_at' => now()->addMinutes(120)->toIso8601String(),
            'cod_usu' => 'USU000002',
            'cod_rol' => $this->role,
            'nombre_usuario' => 'Ángela Secretaria',
            'email_usuario' => 'angela@example.test',
            'nombre_rol' => 'Secretaria',
            'rol_slug' => 'secretaria',
            'estado_cuenta' => 'Activo',
        ]);
    }

    public function test_citas_index_defaults_to_monthly_calendar_with_colors_and_day_agenda(): void
    {
        $response = $this->secretary()->get('/secretaria/citas')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('data-secretary-calendar', false)
            ->assertSee('Noviembre 2026')
            ->assertSee('Elena Vargas')
            ->assertSee('09:00')
            ->assertSee('Confirmar turno')
            ->assertSee('r-cal-event--confirmed', false)
            ->assertSee('r-cal-event--waiting', false)
            ->assertSee('r-cal-event--inprogress', false);

        $citasCall = collect($this->recorded)->firstWhere('path', '/secretaria/citas');
        $this->assertSame('2026-10-26', $citasCall['data']['desde'] ?? null);
        $this->assertSame('2026-12-06', $citasCall['data']['hasta'] ?? null);
        $this->assertSame(1, $citasCall['data']['calendario'] ?? null);
        $response->assertSee('Calendario');
        $response->assertSee('Tabla');
    }

    public function test_calendar_switches_cleanly_between_week_day_and_table_modes(): void
    {
        $this->secretary()->get('/secretaria/citas?modo=calendario&vista=semana&fecha=2026-11-12')
            ->assertOk()
            ->assertSee('r-cal-week-grid', false)
            ->assertSee('9 – 15 de noviembre 2026')
            ->assertSee('09:00–09:30');

        $this->secretary()->get('/secretaria/citas?modo=calendario&vista=dia&fecha=2026-11-12')
            ->assertOk()
            ->assertSee('r-cal-day-timeline', false)
            ->assertSee('Jueves 12 de noviembre de 2026')
            ->assertSee('Confirmar turno');

        $this->secretary()->get('/secretaria/citas?modo=tabla')
            ->assertOk()
            ->assertDontSee('data-secretary-calendar', false)
            ->assertSee('Citas administrativas');
    }

    public function test_calendar_forwards_specialty_doctor_and_state_filters(): void
    {
        $this->secretary()->get('/secretaria/citas?modo=calendario&vista=mes&fecha=2026-11-12&codEsp=ESP001&codMed=MED000001&estado=Confirmada')
            ->assertOk();

        $citasCall = collect($this->recorded)->firstWhere('path', '/secretaria/citas');
        $this->assertSame('ESP001', $citasCall['data']['codEsp'] ?? null);
        $this->assertSame('MED000001', $citasCall['data']['codMed'] ?? null);
        $this->assertSame('Confirmada', $citasCall['data']['estado'] ?? null);
    }

    public function test_calendar_escapes_html_in_patient_names_and_never_exposes_qr_tokens(): void
    {
        $row = F::page()['citas'][0];
        $row['nombrePaciente'] = '<script>alert(1)</script> Ana';
        $row['tokenQr'] = 'secret-qr-token-do-not-expose';
        $this->override = fn (string $m, string $path) => $path === '/secretaria/citas'
            ? F::page(['citas' => [$row]])
            : null;

        $this->secretary()->get('/secretaria/citas')
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('secret-qr-token-do-not-expose');
    }

    public function test_confirm_turn_via_json_transitions_to_en_espera_and_notifies_patient(): void
    {
        $notifications = app(AppointmentNotificationService::class);
        $notifications->shouldReceive('sendCheckinNotification')->once()->with('CIT00000001')->andReturn('Enviada');

        $this->secretary()->postJson('/secretaria/citas/CIT00000001/confirmar-turno')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('codCit', 'CIT00000001')
            ->assertJsonPath('estado', 'En Espera')
            ->assertJsonPath('estadoOperativo', 'En Espera')
            ->assertJsonPath('checkinRegistrado', true)
            ->assertJsonMissingPath('tokenQr');
    }

    public function test_confirm_turn_via_form_redirects_with_success_flash(): void
    {
        $this->secretary()->from('/secretaria/citas')->post('/secretaria/citas/CIT00000001/confirmar-turno')
            ->assertRedirect('/secretaria/citas')
            ->assertSessionHas('success', 'Turno confirmado. El paciente pasó a En Espera.');
    }

    public function test_confirm_turn_returns_409_conflict_without_notifying_on_duplicate_or_wrong_day(): void
    {
        $notifications = app(AppointmentNotificationService::class);
        $notifications->shouldNotReceive('sendCheckinNotification');

        $this->override = fn (string $m) => $m === 'POST'
            ? throw new ClinicalOperationException(409, 'La llegada de este paciente ya está registrada.', 'CHECKIN_DUPLICADO')
            : null;

        $this->secretary()->postJson('/secretaria/citas/CIT00000001/confirmar-turno')
            ->assertStatus(409)
            ->assertJsonPath('error', 'CHECKIN_DUPLICADO')
            ->assertJsonPath('message', 'La llegada de este paciente ya está registrada.');
    }

    public static function unauthorizedRoles(): array
    {
        return [['ROL001'], ['ROL003'], ['ROL004']];
    }

    #[DataProvider('unauthorizedRoles')]
    public function test_non_secretary_roles_cannot_confirm_turns(string $role): void
    {
        $this->role = $role;
        $this->secretary()->postJson('/secretaria/citas/CIT00000001/confirmar-turno')
            ->assertForbidden();
        $this->assertEmpty($this->recorded);
    }

    public function test_confirm_turn_requires_session_and_csrf(): void
    {
        $this->post('/secretaria/citas/CIT00000001/confirmar-turno')->assertRedirect(route('login'));

        $this->app['env'] = 'production';
        $this->secretary()->post('/secretaria/citas/CIT00000001/confirmar-turno')->assertStatus(419);
        $this->assertEmpty($this->recorded);
    }

    public function test_calendar_builder_reconciles_totals_and_turn_eligibility(): void
    {
        $today = CarbonImmutable::parse('2026-11-12', 'America/La_Paz');
        $appointments = [
            F::page()['citas'][0],
            array_replace(F::page()['citas'][1], ['fecha' => '2026-11-12', 'estado' => 'En Espera', 'horaLlegadaCheckin' => '2026-11-12T09:55:00-04:00']),
            array_replace(F::page()['citas'][0], ['codCit' => 'CIT00000009', 'fecha' => '2026-11-13', 'estado' => 'Confirmada', 'esEmergencia' => true]),
        ];

        $cal = SecretaryCalendarBuilder::build($appointments, $today, $today, 'mes');

        $this->assertSame(3, $cal['summary']['total']);
        $this->assertSame(2, $cal['summary']['porConfirmar']);
        $this->assertSame(1, $cal['summary']['enEspera']);
        $this->assertSame(1, $cal['summary']['emergencias']);

        $byCode = collect($cal['appointments'])->keyBy('codCit');
        $this->assertTrue($byCode['CIT00000001']['puedeConfirmarTurno']);
        $this->assertFalse($byCode['CIT00000002']['puedeConfirmarTurno']);
        $this->assertFalse($byCode['CIT00000009']['puedeConfirmarTurno']);
        $this->assertSame('emergency', $byCode['CIT00000009']['colorKey']);
    }

    public function test_calendar_stays_visible_with_clear_empty_state_when_there_are_no_appointments(): void
    {
        $this->override = fn (string $m, string $path) => $path === '/secretaria/citas'
            ? F::page(['citas' => []])
            : null;

        $this->secretary()->get('/secretaria/citas')
            ->assertOk()
            ->assertSee('data-secretary-calendar', false)
            ->assertSee('r-cal-month-grid', false)
            ->assertSee('Sin citas programadas en Noviembre 2026')
            ->assertSee('No hay citas programadas este día')
            ->assertSee('Sin citas');

        $this->secretary()->get('/secretaria/citas?modo=calendario&vista=semana&fecha=2026-11-12')
            ->assertOk()
            ->assertSee('r-cal-week-grid', false)
            ->assertSee('Sin citas programadas en 9 – 15 de noviembre 2026');

        $this->secretary()->get('/secretaria/citas?modo=calendario&vista=dia&fecha=2026-11-12')
            ->assertOk()
            ->assertSee('r-cal-day-timeline', false)
            ->assertSee('Sin citas en esta franja');
    }
}
