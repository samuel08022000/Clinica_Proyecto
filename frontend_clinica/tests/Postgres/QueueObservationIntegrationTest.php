<?php

namespace Tests\Postgres;

use App\Exceptions\ClinicalOperationException;
use App\Models\Usuario;
use App\Services\Administration\AgendaPlanningService;
use App\Services\Administration\ColaMetricaService;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Tests\Support\ClinicalVisualSnapshots;
use Tests\Support\QueueSyntheticFixture;
use Tests\TestCase;

final class QueueObservationIntegrationTest extends TestCase
{
    private ?Connection $db = null;

    private ?\PDO $runtime = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CLINICAL_PG_TESTS') !== '1') {
            $this->markTestSkipped('Requiere PostgreSQL aislado equivalente V16–V18.');
        }
        $this->db = DB::connection('clinical');
        $this->runtime = $this->db->getPdo();
        $owner = $this->clinicalTestOwner();
        $this->db->setPdo($owner);
        $this->db->beginTransaction();
        $this->assertSame(27, (int) $this->db->scalar("SELECT count(*) FROM pg_tables WHERE schemaname IN ('public','cupos')"));
        $this->assertNotNull($this->db->scalar("SELECT to_regprocedure('cupos.expirar_vencidas()')::text"));
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        if ($this->db && $this->runtime) {
            if ($this->db->transactionLevel() > 0) {
                $this->db->rollBack();
            }
            $this->db->setPdo($this->runtime);
        }
        parent::tearDown();
    }

    private function identity(string $role): Usuario
    {
        $tag = bin2hex(random_bytes(5));
        $code = $this->db->scalar('INSERT INTO usuarios(nombre_completo,email,password_hash,cod_rol) VALUES(?,?,NULL,?) RETURNING cod_usu', ['Escenario sintético '.$role, $tag.'@example.test', $role]);
        $u = new Usuario;
        $u->forceFill(['cod_usu' => $code, 'cod_rol' => $role, 'estado' => 'Activo', 'nombre_completo' => 'Escenario sintético '.$role, 'email' => $tag.'@example.test']);

        return $u;
    }

    private function fixture(): array
    {
        $admin = $this->identity('ROL004');
        $doctorUser = $this->identity('ROL003');
        $secretaryUser = $this->identity('ROL002');
        $patientUser = $this->identity('ROL001');
        $tag = bin2hex(random_bytes(5));
        $doctor = $this->db->scalar('INSERT INTO medicos(cod_usu,matricula_profesional,duracion_consulta_min) VALUES (?,?,30) RETURNING cod_med', [$doctorUser->cod_usu, 'SYN-'.$tag]);
        $secretary = $this->db->scalar('INSERT INTO secretarias(cod_usu) VALUES (?) RETURNING cod_sec', [$secretaryUser->cod_usu]);
        $patient = $this->db->scalar("INSERT INTO pacientes(cod_usu,ci,fecha_nacimiento,telefono,ciudad_residencia,email_verificado) VALUES (?,?,'2000-01-01','70000000','Sintético',true) RETURNING cod_pac", [$patientUser->cod_usu, 'SYN-'.$tag]);
        $specialty = $this->db->scalar('INSERT INTO especialidades(nombre_especialidad,duracion_consulta_min) VALUES (?,30) RETURNING cod_esp', ['Planificación sintética '.$tag]);
        $this->db->insert('INSERT INTO medico_especialidades(cod_med,cod_esp) VALUES (?,?)', [$doctor, $specialty]);
        $date = $this->db->scalar('SELECT (fecha_clinica()+1)::text');
        $past = $this->db->scalar('SELECT (fecha_clinica()-1)::text');
        foreach ([$date, $past] as $day) {
            $this->db->insert("INSERT INTO horarios(cod_med,dia_semana,hora_inicio,hora_fin,pausa_inicio,pausa_fin) VALUES (?,extract(isodow FROM ?::date)::int,'08:00','12:00','10:00','10:15')", [$doctor, $day]);
        }
        $slots = $this->db->select('SELECT cod_slot FROM slots_agenda WHERE cod_med=? AND cod_esp=? AND fecha=?::date ORDER BY inicio_at LIMIT 2', [$doctor, $specialty, $date]);
        $this->actingAs($admin, 'web')->withSession(['auth_authority' => 'laravel', 'auth_expires_at' => now()->addMinutes(120)->toIso8601String(),
            'cod_usu' => $admin->cod_usu, 'cod_rol' => 'ROL004', 'nombre_usuario' => 'Administración sintética', 'email_usuario' => 'sintetico@example.test', 'nombre_rol' => 'Administrador', 'rol_slug' => 'administracion']);

        return compact('admin', 'doctorUser', 'doctor', 'secretaryUser', 'secretary', 'patient', 'specialty', 'date', 'past', 'slots');
    }

    public function test_real_legacy_data_has_no_invented_start_and_independent_denominators(): void
    {
        $f = $this->fixture();
        foreach ($f['slots'] as $index => $slot) {
            $offset = $index * 30;
            $code = $this->db->scalar("INSERT INTO citas(cod_pac,cod_slot,estado,hora_llegada_checkin,checkin_por_usu,hora_inicio_atencion,fecha_atencion,atendida_por_usu)
                VALUES (?,?,'Atendida',?::date+time '07:55' + make_interval(mins=>?),?,CASE WHEN ?=0 THEN ?::date+time '08:05' ELSE NULL END,?::date+time '08:35'+make_interval(mins=>?),?) RETURNING cod_cit",
                [$f['patient'], $slot->cod_slot, $f['past'], $offset, $f['secretaryUser']->cod_usu, $index, $f['past'], $f['past'], $offset, $f['doctorUser']->cod_usu]);
            // Retrodate synthetic fixture only; no function/trigger/schema is changed.
            $this->db->update("UPDATE slots_agenda SET inicio_at=?::date+time '08:00'+make_interval(mins=>?),fin_at=?::date+time '08:30'+make_interval(mins=>?) WHERE cod_slot=?", [$f['past'], $offset, $f['past'], $offset, $slot->cod_slot]);
            $this->db->update('UPDATE citas SET actualizado_en=actualizado_en WHERE cod_cit=?', [$code]);
        }
        $this->db->commit(); // Synthetic observations must be visible to an independent read snapshot.
        $data = app(ColaMetricaService::class)->obtenerDatosPanel(['fecha_inicio' => $f['past'], 'fecha_fin' => $f['past'], 'medico' => $f['doctor'], 'especialidad' => $f['specialty']]);
        $q = $data['diagnostico']['metricas'];
        $this->assertSame(1, $q['espera']['n']);
        $this->assertSame(1, $q['consulta']['n']);
        $this->assertSame(2, $q['total']['n']);
        $this->assertEqualsWithDelta(10, $q['espera']['media'], 1e-9);
        $this->assertEqualsWithDelta(30, $q['consulta']['media'], 1e-9);
        $this->assertEqualsWithDelta(40, $q['total']['media'], 1e-9);
        $this->assertSame('Datos históricos insuficientes', $data['diagnostico']['mensaje']);
        $this->assertNull($data['por_medico'][0]['kingman']['wq_minutos']);
        $this->assertNull($data['por_medico'][0]['indicadores']['utilizacion_asistencial_observada']);
    }

    public function test_v19_rejects_a_second_open_consultation_and_preserves_the_first(): void
    {
        $f = $this->fixture();
        // This isolated reproduction follows existing committed PostgreSQL fixtures so the runtime role sees them.
        $this->db->commit();
        foreach ($f['slots'] as $index => $slot) {
            $code = $this->db->scalar("INSERT INTO citas(cod_pac,cod_slot,estado,hora_llegada_checkin,checkin_por_usu) VALUES (?,?,'En Espera',clock_timestamp()-interval '1 minute',?) RETURNING cod_cit", [$f['patient'], $slot->cod_slot, $f['secretaryUser']->cod_usu]);
            $start = $this->runtime->prepare('SELECT iniciar_atencion_cita(?,?)');
            $start->execute([$code, $f['doctorUser']->cod_usu]);
            $this->assertSame($index === 0, (bool) $start->fetchColumn());
        }
        $this->assertSame(1, (int) $this->db->scalar("SELECT count(*) FROM citas WHERE cod_med=? AND estado='En Espera' AND hora_inicio_atencion IS NOT NULL", [$f['doctor']]));
        $data = app(ColaMetricaService::class)->obtenerDatosPanel(['medico' => $f['doctor'], 'especialidad' => $f['specialty'], 'plan' => 1, 'plan_fecha' => $f['date'], 'plan_replicas' => 2]);
        $this->assertFalse($data['diagnostico']['inconsistencia_servidor']);
        $this->assertNull($data['por_medico'][0]['metricas']['wq_minutos']);
        $this->assertNull($data['resumen_global']['metricas']['wq_minutos']);
        $this->assertSame('simulado', $data['planificacion']['estado']);
        $this->assertNotEmpty($data['planificacion']['alternativas']);
    }

    public function test_administrator_sees_integrated_agendas_and_queries_do_not_write(): void
    {
        $f = $this->fixture();
        $this->db->commit();
        $this->db->beginTransaction();
        $this->db->statement('SET TRANSACTION READ ONLY');
        $this->assertSame('on', $this->db->scalar("SELECT current_setting('transaction_read_only')"));
        $counts = $this->db->selectOne('SELECT (SELECT count(*) FROM citas) AS citas,(SELECT count(*) FROM notificaciones) AS notificaciones,(SELECT count(*) FROM bitacora) AS bitacora');
        $this->db->commit();
        $sql = [];
        DB::listen(function ($query) use (&$sql) {
            $sql[] = $query->sql;
        });
        $url = '/administracion/agendas?'.http_build_query(['medico' => $f['doctor'], 'especialidad' => $f['specialty'], 'fecha' => $f['date']]);
        $response = $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Continuar registrando atenciones')->assertSee('Atención registrada')
            ->assertSee('Configuración actual de la semana')->assertSee('Duración general de consulta')
            ->assertDontSee('Simulación')->assertDontSee('Aplicar agenda');
        $this->assertNotEmpty($sql);
        foreach ($sql as $statement) {
            if ($statement !== 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY') {
                $this->assertMatchesRegularExpression('/^\s*(SELECT|WITH)\b/i', $statement);
            }
        }
        $this->assertContains('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY', $sql);
        $after = $this->db->selectOne('SELECT (SELECT count(*) FROM citas) AS citas,(SELECT count(*) FROM notificaciones) AS notificaciones,(SELECT count(*) FROM bitacora) AS bitacora');
        $this->assertEquals($counts, $after);
        ClinicalVisualSnapshots::save('colas-planning-postgres', $response->getContent());
        $this->get('/administracion/colas')->assertRedirect(route('administracion.agendas.index'));
    }

    public function test_agenda_filters_scope_specialties_and_reject_foreign_links_and_invalid_dates(): void
    {
        $f = $this->fixture();
        $other = $this->db->scalar("INSERT INTO especialidades(nombre_especialidad,duracion_consulta_min) VALUES('Otra consulta sintética',45) RETURNING cod_esp");
        $this->db->insert('INSERT INTO medico_especialidades(cod_med,cod_esp,duracion_consulta_min) VALUES(?,?,45)', [$f['doctor'], $other]);
        $this->db->commit();
        foreach ([7, 30, 90] as $period) {
            $data = app(AgendaPlanningService::class)->page(['medico' => $f['doctor'], 'especialidad' => $other, 'periodo' => $period, 'fecha' => $f['date']]);
            $this->assertSame($period, $data['period']['days']);
            $this->assertSame($other, $data['selectedSpecialty']['code']);
            $this->assertSame(45, $data['selectedSpecialty']['duration']);
            $this->assertSame(0, $data['statistics']['appointment_count']);
            $this->assertNull($data['recommendation']['suggested']);
        }
        $this->getJson('/administracion/agendas?'.http_build_query(['medico' => $f['doctor'], 'especialidad' => 'ESP999999']))->assertNotFound();
        $this->getJson('/administracion/agendas?'.http_build_query(['medico' => $f['doctor'], 'fecha' => $f['past']]))->assertStatus(422);
        $this->getJson('/administracion/agendas?medico=MED999999')->assertNotFound();
        $this->get('/administracion/agendas')->assertOk()->assertSee('Selecciona un médico');
    }

    public function test_agenda_rechecks_admin_account_within_the_read_snapshot_and_rejects_nested_transactions(): void
    {
        $f = $this->fixture();
        try {
            app(AgendaPlanningService::class)->page(['medico' => $f['doctor']]);
            $this->fail('A nested transaction must not be accepted.');
        } catch (ClinicalOperationException $error) {
            $this->assertSame('CAPTURA_NO_DISPONIBLE', $error->errorCode);
        }
        $this->db->update("UPDATE usuarios SET estado='Inactivo' WHERE cod_usu=?", [$f['admin']->cod_usu]);
        $this->db->commit();
        $this->expectException(ClinicalOperationException::class);
        $this->expectExceptionMessage('La cuenta ya no está habilitada.');
        app(AgendaPlanningService::class)->page(['medico' => $f['doctor']]);
    }

    public function test_commercial_statistics_and_proposals_use_real_history_without_mixing_specialties(): void
    {
        $f = $this->fixture();
        $this->db->commit();
        $synthetic = new QueueSyntheticFixture($this->db->getPdo(), 1);
        $synthetic->seedHistory();
        $other = $synthetic->appointment(specialty: 1, from: '18:00', to: '23:59');
        $doctor = $synthetic->doctors[0]['doctor'];
        $sql = [];
        DB::listen(function ($query) use (&$sql) {
            $sql[] = $query->sql;
        });
        $data = app(AgendaPlanningService::class)->page(['medico' => $doctor, 'especialidad' => $synthetic->specialties[0]]);
        $this->assertSame(30, $data['statistics']['completed']);
        $this->assertSame(1, $data['statistics']['unique_patients']);
        $this->assertSame(30, $data['statistics']['service']['n']);
        $this->assertEqualsWithDelta(32.5, $data['statistics']['service']['media'], 1e-9);
        $this->assertEqualsWithDelta(7, $data['statistics']['wait']['media'], 1e-9);
        $this->assertSame(10, $data['statistics']['punctuality']['within']);
        $this->assertSame('ready', $data['recommendation']['state']);
        $this->assertFalse($data['recommendation']['applied']);
        $this->assertSame(8, $data['recommendation']['budget']['replications']);
        foreach ($sql as $statement) {
            $this->assertTrue($statement === 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY' || preg_match('/^\s*(SELECT|WITH)\b/i', $statement) === 1);
        }
        $second = app(AgendaPlanningService::class)->page(['medico' => $doctor, 'especialidad' => $synthetic->specialties[1]]);
        $this->assertSame(0, $second['statistics']['service']['n']);
        $this->assertNull($second['recommendation']['suggested']);
        $this->assertSame('Confirmada', $this->db->scalar('SELECT estado FROM citas WHERE cod_cit=?', [$other]));
        $this->assertNotSame($f['doctor'], $doctor);
    }
}
