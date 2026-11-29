<?php

namespace Tests\Postgres;

use App\Exceptions\ClinicalOperationException;
use App\Models\Usuario;
use App\Services\Administration\ColaMetricaService;
use App\Services\Medico\MedicoAtencionService;
use App\Services\Queues\DynamicQueueService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\QueueSyntheticFixture;
use Tests\TestCase;

final class DynamicQueueIntegrationTest extends TestCase
{
    private static ?QueueSyntheticFixture $fixture = null;

    private QueueSyntheticFixture $f;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CLINICAL_PG_TESTS') !== '1') {
            $this->markTestSkipped('Requiere PostgreSQL aislado.');
        }
        $owner = $this->clinicalTestOwner();
        $this->assertNotNull($owner->query("SELECT to_regclass('public.uq_citas_medico_atencion_abierta')")->fetchColumn());
        self::$fixture ??= new QueueSyntheticFixture($owner);
        $this->f = self::$fixture;
        $this->withoutVite();
        Mail::fake();
        config(['queues.dynamic_enabled' => true, 'queues.projections_enabled' => true]);
    }

    protected function tearDown(): void
    {
        if (isset($this->f)) {
            $this->f->closeOpen();
        }
        parent::tearDown();
    }

    private function asCode(string $code): self
    {
        $u = Usuario::query()->findOrFail($code);
        $this->actingAs($u, 'web')->withSession(['auth_authority' => 'laravel', 'cod_usu' => $code, 'cod_rol' => $u->cod_rol,
            'auth_expires_at' => now()->addMinutes(60)->toIso8601String(), 'nombre_usuario' => 'Persona sintética', 'email_usuario' => $u->email,
            'nombre_rol' => 'Prueba', 'rol_slug' => match ($u->cod_rol) {
                'ROL001' => 'paciente','ROL002' => 'secretaria','ROL003' => 'medico',default => 'administracion'
            }]);

        return $this;
    }

    public function test_checkin_start_and_finish_feed_own_projection_and_preserve_marks(): void
    {
        $code = $this->f->appointment(patient: $this->f->patients[0], today: true, from: '00:00', to: '08:00');
        $url = '/paciente/seguimiento?'.http_build_query(['citas' => [$code]]);
        $this->asCode($this->f->actors['ROL001']['code'])->getJson($url)->assertOk()->assertJsonPath("data.$code.state", 'Confirmada')
            ->assertJsonPath("data.$code.observed.waitingCurrent", null);
        $token = $this->f->scalar('SELECT token_qr FROM citas WHERE cod_cit=?', [$code]);
        $this->asCode($this->f->actors['ROL002']['code'])->post('/secretaria/checkin', ['tokenQr' => $token])->assertRedirect();
        $a = $this->f->scalar('SELECT hora_llegada_checkin::text FROM citas WHERE cod_cit=?', [$code]);
        $response = $this->asCode($this->f->actors['ROL001']['code'])->getJson($url)->assertOk()->assertJsonPath("data.$code.state", 'En Espera')
            ->assertJsonPath("data.$code.estimate.lower", null);
        $this->assertStringContainsString('Tu llegada está registrada.', $response->json("fragments.$code"));
        $this->assertGreaterThanOrEqual(0, $response->json("data.$code.observed.waitingCurrent"));
        $this->asCode($this->f->doctors[0]['code']);
        $started = app(MedicoAtencionService::class)->start($code);
        $this->asCode($this->f->actors['ROL001']['code'])->getJson($url)->assertOk()->assertJsonPath("data.$code.state", 'En Atención')
            ->assertJsonPath("data.$code.observed.waitingCurrent", null)->assertJsonPath("data.$code.position", null);
        $this->asCode($this->f->doctors[0]['code']);
        $finished = app(MedicoAtencionService::class)->finish($code);
        $this->assertSame($started['horaInicioAtencion'], $finished['horaInicioAtencion']);
        $this->assertSame($a, $this->f->scalar('SELECT hora_llegada_checkin::text FROM citas WHERE cod_cit=?', [$code]));
        $response = $this->asCode($this->f->actors['ROL001']['code'])->getJson($url)->assertOk()->assertJsonPath("data.$code.state", 'Atendida')
            ->assertJsonPath("data.$code.position", null)->assertJsonPath("data.$code.estimate.remaining", null);
        $this->assertNotNull($response->json("data.$code.observed.serviceCompleted"));
        $this->assertNotNull($response->json("data.$code.observed.totalCompleted"));
    }

    public function test_patient_cannot_fetch_another_appointment_or_scope_and_json_contains_only_own_data(): void
    {
        $mine = $this->f->appointment(patient: $this->f->patients[0], today: true, admitted: true);
        $other = $this->f->appointment(today: true, admitted: true);
        $this->asCode($this->f->actors['ROL001']['code']);
        $this->getJson('/paciente/seguimiento?'.http_build_query(['citas' => [$other]]))->assertNotFound();
        $this->getJson('/paciente/seguimiento?'.http_build_query(['citas' => [$mine, $other]]))->assertNotFound();
        $this->getJson('/paciente/seguimiento?'.http_build_query(['citas' => [$mine], 'medico' => $this->f->doctors[1]['doctor']]))->assertUnprocessable();
        $r = $this->getJson('/paciente/seguimiento?'.http_build_query(['citas' => [$mine]]))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $body = $r->getContent();
        $this->assertStringNotContainsString($other, $body);
        $this->assertStringNotContainsString('cod_pac', $body);
        $this->assertStringNotContainsString('Persona ficticia', $body);
        $this->assertStringNotContainsString('snapshots', $body);
        $this->assertStringNotContainsString('nombrePaciente', $body);
        $this->assertStringNotContainsString('token_qr', $body);
        $this->get('/paciente/citas/'.$other)->assertNotFound();
    }

    public function test_doctor_scope_and_admin_aggregate_do_not_reveal_a_foreign_queue(): void
    {
        $code = $this->f->appointment(today: true, admitted: true);
        $this->asCode($this->f->doctors[0]['code']);
        $this->getJson('/medico/seguimiento?medico='.$this->f->doctors[1]['doctor'])->assertNotFound();
        $r = $this->getJson('/medico/seguimiento')->assertOk();
        $this->assertStringContainsString($code, $r->getContent());
        $this->assertStringNotContainsString($this->f->doctors[1]['doctor'], $r->getContent());
        $this->getJson('/administracion/seguimiento')->assertForbidden();
        $r = $this->asCode($this->f->actors['ROL004']['code'])->getJson('/administracion/seguimiento?medico='.$this->f->doctors[0]['doctor'])->assertOk();
        $this->assertStringNotContainsString($code, $r->getContent());
        $this->assertSame([], $r->json('data.doctors.0.appointments'));
        $this->asCode($this->f->actors['ROL002']['code'])->getJson('/secretaria/seguimiento?medico='.$this->f->doctors[0]['doctor'])->assertOk();
    }

    public function test_capture_is_read_only_bounded_and_never_persists_predictions(): void
    {
        $this->f->appointment(today: true, admitted: true);
        $this->asCode($this->f->actors['ROL002']['code']);
        $before = $this->f->scalar("SELECT md5(string_agg(row_to_json(c)::text,'' ORDER BY cod_cit)) FROM citas c");
        $notifications = $this->f->scalar('SELECT count(*) FROM notificaciones');
        $audit = $this->f->scalar('SELECT count(*) FROM bitacora');
        $sql = [];
        DB::listen(function ($q) use (&$sql) {
            $sql[] = $q->sql;
        });
        $capture = app(DynamicQueueService::class)->capture('ROL002', ['medico' => $this->f->doctors[0]['doctor']]);
        $this->assertTrue($capture['read_only']);
        $this->assertLessThanOrEqual(20, count($sql));
        foreach ($sql as $s) {
            $this->assertMatchesRegularExpression('/^\s*(SELECT|SET)\b/i', $s);
        }
        $this->assertSame($before, $this->f->scalar("SELECT md5(string_agg(row_to_json(c)::text,'' ORDER BY cod_cit)) FROM citas c"));
        $this->assertSame($notifications, $this->f->scalar('SELECT count(*) FROM notificaciones'));
        $this->assertSame($audit, $this->f->scalar('SELECT count(*) FROM bitacora'));
        $this->assertSame(27, (int) $this->f->scalar("SELECT count(*) FROM pg_tables WHERE schemaname IN('public','cupos')"));
    }

    public function test_inactive_profiles_expired_sessions_and_unauthenticated_requests_are_denied(): void
    {
        $code = $this->f->appointment(patient: $this->f->patients[0], today: true);
        $url = '/paciente/seguimiento?'.http_build_query(['citas' => [$code]]);
        $this->getJson($url)->assertRedirect('/login');
        $this->asCode($this->f->actors['ROL001']['code'])->withSession(['auth_expires_at' => now()->subMinute()->toIso8601String()])->getJson($url)->assertRedirect('/login');
        $this->asCode($this->f->actors['ROL001']['code']);
        $user = $this->f->actors['ROL001']['code'];
        $this->f->owner->prepare("UPDATE usuarios SET estado='Inactivo' WHERE cod_usu=?")->execute([$user]);
        try {
            $this->getJson($url)->assertRedirect('/login');
        } finally {
            $this->f->owner->prepare("UPDATE usuarios SET estado='Activo' WHERE cod_usu=?")->execute([$user]);
        }
        $this->asCode($this->f->doctors[0]['code']);
        $this->f->owner->prepare("UPDATE medicos SET estado='Inactivo' WHERE cod_med=?")->execute([$this->f->doctors[0]['doctor']]);
        try {
            $this->getJson('/medico/seguimiento')->assertRedirect('/login');
        } finally {
            $this->f->owner->prepare("UPDATE medicos SET estado='Activo' WHERE cod_med=?")->execute([$this->f->doctors[0]['doctor']]);
        }
    }

    public function test_second_consultation_returns_understandable_conflict_without_changes(): void
    {
        $a = $this->f->appointment(today: true, admitted: true);
        $b = $this->f->appointment(specialty: 1, today: true, admitted: true);
        $this->asCode($this->f->doctors[0]['code']);
        app(MedicoAtencionService::class)->start($a);
        $before = $this->f->scalar('SELECT hora_llegada_checkin::text FROM citas WHERE cod_cit=?', [$b]);
        try {
            app(MedicoAtencionService::class)->start($b);
            $this->fail('Debió rechazar la segunda consulta.');
        } catch (ClinicalOperationException $e) {
            $this->assertSame(409, $e->status);
            $this->assertStringContainsString('otra consulta', $e->getMessage());
        }
        $this->assertNull($this->f->scalar('SELECT hora_inicio_atencion FROM citas WHERE cod_cit=?', [$b]));
        $this->assertSame($before, $this->f->scalar('SELECT hora_llegada_checkin::text FROM citas WHERE cod_cit=?', [$b]));
        app(MedicoAtencionService::class)->finish($a);
        $this->assertNotNull(app(MedicoAtencionService::class)->start($b)['horaInicioAtencion']);
    }

    public function test_valid_synthetic_history_supports_conditional_ranges_without_claiming_calibration(): void
    {
        $codes = $this->f->seedHistory();
        $a = $this->f->appointment(today: true, admitted: true, from: '00:00', to: '08:00');
        $b = $this->f->appointment(patient: $this->f->patients[0], today: true, admitted: true, from: '00:00', to: '08:00');
        $this->asCode($this->f->doctors[0]['code']);
        app(MedicoAtencionService::class)->start($a);
        $r = $this->asCode($this->f->actors['ROL001']['code'])->getJson('/paciente/seguimiento?'.http_build_query(['citas' => [$b]]))->assertOk();
        $estimate = $r->json("data.$b.estimate");
        $this->assertSame('no_calibrado', $estimate['calibration']);
        $this->assertGreaterThanOrEqual(30, $estimate['observations']);
        $this->assertNotNull($estimate['lower']);
        $this->assertNotNull($estimate['upper']);
        $this->assertGreaterThanOrEqual($estimate['lower'], $estimate['upper']);
        $this->assertStringContainsString('El tiempo real puede quedar fuera de este rango.', $r->json("fragments.$b"));
        $this->asCode($this->f->doctors[0]['code']);
        app(MedicoAtencionService::class)->finish($a);
        $this->asCode($this->f->actors['ROL004']['code']);
        $panel = app(ColaMetricaService::class)->obtenerDatosPanel(['medico' => $this->f->doctors[0]['doctor'], 'especialidad' => $this->f->specialties[0]]);
        $this->assertGreaterThanOrEqual(31, $panel['diagnostico']['metricas']['consulta']['n']);
        $this->assertSame('no_calibrado', $panel['diagnostico']['metricas']['consulta']['calibracion']);
    }

    public function test_configuration_flags_gate_projection_without_removing_observed_times(): void
    {
        $code = $this->f->appointment(patient: $this->f->patients[0], today: true, admitted: true, from: '00:00', to: '08:00');
        $url = '/paciente/seguimiento?'.http_build_query(['citas' => [$code]]);
        $this->asCode($this->f->actors['ROL001']['code']);
        foreach ([false, true] as $projections) {
            config(['queues.dynamic_enabled' => false, 'queues.projections_enabled' => $projections]);
            $this->getJson($url)->assertStatus(503);
        }
        config(['queues.dynamic_enabled' => true, 'queues.projections_enabled' => false]);
        $response = $this->getJson($url)->assertOk();
        $this->assertNotNull($response->json("data.$code.observed.waitingCurrent"));
        $this->assertNull($response->json("data.$code.estimate.remaining"));
        config(['queues.projections_enabled' => true]);
        $capture = app(DynamicQueueService::class)->capture('ROL001', ['citas' => [$code]]);
        $this->assertTrue($capture['exclusive_attention']);
        $this->assertTrue($capture['read_only']);
    }
}
