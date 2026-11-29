<?php

namespace Tests\Postgres;

use App\Mail\AppointmentQrMail;
use App\Models\Usuario;
use App\Services\Notifications\AppointmentNotificationService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use PDO;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class CuposPrioritariosTest extends TestCase
{
    private PDO $owner;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CLINICAL_PG_TESTS') !== '1') {
            $this->markTestSkipped('Requiere PostgreSQL de pruebas aislado.');
        }
        $this->owner = $this->clinicalTestOwner();
        $this->assertSame('laravel-phase1-isolated', $this->scalar("SELECT shobj_description(oid,'pg_database') FROM pg_database WHERE datname=current_database()"));
        if (! $this->scalar("SELECT to_regnamespace('cupos') IS NOT NULL")) {
            $this->markTestSkipped('Requiere la actualización V16 en el entorno aislado.');
        }
        $this->owner->exec("INSERT INTO configuracion_seguridad(nombre,secreto) VALUES('QR_HMAC',gen_random_bytes(32)) ON CONFLICT DO NOTHING");
        $this->withoutVite();
        Mail::fake();
        config(['clinic.features.priority_slots' => true]);
    }

    public function test_extraordinary_booking_keeps_the_weekly_schedule_and_reuses_confirmation_qr_and_history(): void
    {
        $f = $this->fixture();
        $payload = $this->requestData($f);
        $this->asActor($f['secretary'])->postJson('/secretaria/cupos', $payload)->assertConflict();
        $this->policy($f);
        $this->asActor($f['secretary'])->postJson('/secretaria/cupos', $payload)->assertConflict();
        $this->fillSchedule($f);
        $regularCount = $this->scalar('SELECT count(*) FROM citas WHERE cod_med=?', [$f['doctor']]);
        $key = $this->openRequest($f);
        $this->assertEquals($regularCount, $this->scalar('SELECT count(*) FROM citas WHERE cod_med=?', [$f['doctor']]));

        $this->asActor($f['patientUser'])->getJson('/secretaria/cupos/avisos')->assertForbidden();
        $other = $this->doctor();
        $this->asActor($other['user'])->getJson('/medico/cupos/'.$key)->assertNotFound();
        $this->postJson('/medico/cupos/'.$key.'/autorizar', $this->authorizationData($f))->assertForbidden();
        $this->asActor($f['doctorUser'])->getJson('/medico/cupos/avisos')
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonFragment(['cod_sol' => $key])
            ->assertJsonMissingPath('data.0.motivo_administrativo');
        $this->asActor($f['secretary'])->postJson('/medico/cupos/'.$key.'/autorizar', $this->authorizationData($f))->assertForbidden();

        $beforeSlots = $this->scalar('SELECT count(*) FROM slots_agenda WHERE cod_med=?', [$f['doctor']]);
        $this->asActor($f['doctorUser'])->postJson('/medico/cupos/'.$key.'/autorizar', $this->authorizationData($f, '08:20', '08:40'))->assertConflict();
        $this->postJson('/medico/cupos/'.$key.'/autorizar', $this->authorizationData($f, '09:00', '09:10'))->assertConflict();
        $this->assertEquals($beforeSlots, $this->scalar('SELECT count(*) FROM slots_agenda WHERE cod_med=?', [$f['doctor']]));

        $slot = $this->postJson('/medico/cupos/'.$key.'/autorizar', $this->authorizationData($f))
            ->assertOk()->assertJsonPath('data.estado', 'Autorizada')->json('data.cod_slot_autorizado');
        $this->assertSame($f['schedule'], $this->scalar('SELECT cod_hor FROM slots_agenda WHERE cod_slot=?', [$slot]));
        $this->assertSame('09:00:00', $this->scalar('SELECT hora_fin::text FROM horarios WHERE cod_hor=?', [$f['schedule']]));
        $this->assertEquals(0, $this->scalar('SELECT count(*) FROM v_agenda_disponibilidad WHERE cod_slot=?', [$slot]));
        $this->scalar('SELECT generar_slots_agenda(fecha_clinica(),fecha_clinica()+14)');
        $this->assertEquals(1, $this->scalar("SELECT count(*) FROM cupos.intervalos_cupo WHERE cod_slot=? AND tipo='Extraordinario'", [$slot]));

        $this->asActor($f['secretary'])->getJson('/secretaria/cupos/avisos')->assertJsonFragment(['cod_sol' => $key]);
        $this->post('/secretaria/reservas', ['codPac' => $f['patient'], 'codSlot' => $slot, 'confirmacion' => 1])
            ->assertSessionHas('api_status', 409);
        $cita = $this->postJson('/secretaria/cupos/'.$key.'/confirmar')
            ->assertCreated()->assertJsonPath('data.creada', true)->json('data.codCit');
        $this->postJson('/secretaria/cupos/'.$key.'/confirmar')
            ->assertOk()->assertJsonPath('data.creada', false)->assertJsonPath('data.codCit', $cita);
        $this->assertSame('Confirmada', $this->scalar('SELECT estado FROM citas WHERE cod_cit=? AND token_qr IS NOT NULL', [$cita]));
        $this->assertEquals(1, $this->scalar('SELECT count(*) FROM citas WHERE cod_slot=?', [$slot]));
        Mail::assertSent(AppointmentQrMail::class, 1);
        $this->asActor($f['patientUser'])->get('/paciente/citas/'.$cita)->assertOk()->assertSee($cita);

        $next = $this->scalar("SELECT cod_slot FROM v_agenda_disponibilidad WHERE cod_med=? AND cod_esp=? AND fecha=?::date+7
            AND estado_disponibilidad='Disponible' ORDER BY hora_inicio LIMIT 1", [$f['doctor'], $f['specialty'], $f['date']]);
        $this->asActor($f['secretary'])->post('/secretaria/citas/'.$cita.'/reprogramar', ['codSlot' => $next, 'confirmacion' => 1, 'motivo' => 'Prueba de reprogramación'])
            ->assertRedirect();
        $this->assertSame('Reprogramada', $this->scalar('SELECT estado FROM citas WHERE cod_cit=?', [$cita]));
        $child = $this->scalar('SELECT cod_cit FROM citas WHERE cod_cit_padre=?', [$cita]);
        $this->post('/secretaria/citas/'.$child.'/cancelar', ['motivo' => 'Prueba de cancelación', 'confirmacion' => 1])->assertRedirect();
        $this->assertSame('Cancelada', $this->scalar('SELECT estado FROM citas WHERE cod_cit=?', [$child]));
        $this->getJson('/secretaria/cupos/'.$key)->assertJsonPath('data.estado', 'Agendada')->assertJsonPath('data.cod_cit', $cita);
        $this->assertEquals(1, $this->scalar("SELECT count(*) FROM bitacora WHERE nombre_tabla='solicitudes_cupo' AND clave_registro=?
            AND datos_nuevos->>'estado'='Agendada' AND NOT jsonb_exists(datos_nuevos,'motivo_administrativo')", [$key]));
    }

    public function test_preventive_protects_all_specialties_and_can_only_be_released_under_policy(): void
    {
        $f = $this->fixture();
        $this->policy($f, release: false);
        $slot = $this->slot($f, $f['specialty']);
        $alternate = $this->slot($f, $f['otherSpecialty']);
        $this->asActor($f['admin'])->putJson('/administracion/cupos/preventivos/'.$slot, ['protegido' => true])->assertOk();
        $this->assertSame('Bloqueado', $this->scalar('SELECT estado_disponibilidad FROM v_agenda_disponibilidad WHERE cod_slot=?', [$alternate]));
        $this->asActor($f['patientUser'])->post('/paciente/citas', ['codSlot' => $alternate, 'confirmacion' => 1])->assertRedirect();
        $this->assertEquals(0, $this->scalar('SELECT count(*) FROM citas WHERE cod_slot=?', [$alternate]));

        $key = $this->openRequest($f, 'Preventivo');
        $this->asActor($f['doctorUser'])->postJson('/medico/cupos/'.$key.'/autorizar', ['codSlot' => $slot, 'motivo' => 'Validez de preventivo'])->assertOk();
        $this->policy($f, release: true);
        $releaseUrl = '/administracion/cupos/preventivos/'.$slot;
        $this->putJson($releaseUrl, ['protegido' => false])->assertConflict();
        $this->asActor($f['secretary'])->postJson('/secretaria/cupos/'.$key.'/cancelar')->assertOk()->assertJsonPath('data.estado', 'Cancelada');
        $this->policy($f, release: false);
        $this->putJson($releaseUrl, ['protegido' => false])->assertConflict();
        $this->policy($f, release: true);
        $this->putJson($releaseUrl, ['protegido' => false])->assertOk()->assertJsonPath('data.protegido', false);
        $this->assertSame('Disponible', $this->scalar('SELECT estado_disponibilidad FROM v_agenda_disponibilidad WHERE cod_slot=?', [$alternate]));
    }

    public function test_limits_blocking_and_inactive_authorizer_prevent_confirmations_without_partial_writes(): void
    {
        $f = $this->fixture();
        $this->policy($f, limit: 1);
        $this->fillSchedule($f);
        $first = $this->openRequest($f);
        $other = $this->openRequest($f, patient: $f['otherPatient'], specialty: $f['otherSpecialty']);
        $this->asActor($f['doctorUser'])->postJson('/medico/cupos/'.$first.'/autorizar', $this->authorizationData($f))->assertOk();
        $this->postJson('/medico/cupos/'.$other.'/autorizar', $this->authorizationData($f, '09:20', '09:40'))->assertConflict();
        $this->assertEquals(0, $this->scalar("SELECT count(*) FROM slots_agenda WHERE cod_med=? AND fecha=? AND hora_inicio='09:20'", [$f['doctor'], $f['date']]));

        $this->asActor($f['admin'])->post('/administracion/bloqueos/medicos/'.$f['doctor'], [
            'fechaBloqueo' => $f['date'], 'horaInicio' => '09:00', 'horaFin' => '09:20', 'motivo' => 'Bloqueo de prueba', 'confirmacion' => 1,
        ])->assertRedirect();
        $this->asActor($f['secretary'])->postJson('/secretaria/cupos/'.$first.'/confirmar')->assertConflict();
        $this->getJson('/secretaria/cupos/'.$first)->assertJsonPath('data.estado', 'Autorizada')->assertJsonPath('data.cod_cit', null);
        $this->postJson('/secretaria/cupos/'.$first.'/cancelar')->assertOk();

        $this->asActor($f['admin'])->post('/administracion/bloqueos/medicos/'.$f['doctor'], [
            'fechaBloqueo' => $f['date'], 'motivo' => 'Bloqueo total de prueba', 'confirmacion' => 1,
        ])->assertRedirect();
        $this->asActor($f['doctorUser'])->postJson('/medico/cupos/'.$other.'/autorizar', $this->authorizationData($f, '09:20', '09:40'))->assertConflict();
        $this->owner->prepare("UPDATE medicos SET estado='Inactivo' WHERE cod_med=?")->execute([$f['doctor']]);
        $this->postJson('/medico/cupos/'.$other.'/autorizar', $this->authorizationData($f, '09:20', '09:40'))->assertRedirect();
    }

    public function test_alternative_rejects_without_reserving_and_expiration_preserves_the_preventive(): void
    {
        $f = $this->fixture();
        $this->policy($f);
        $slot = $this->slot($f, $f['specialty']);
        $this->putJson('/administracion/cupos/preventivos/'.$slot, ['protegido' => true])->assertOk();
        $key = $this->openRequest($f, 'Preventivo');
        $this->asActor($f['doctorUser'])->postJson('/medico/cupos/'.$key.'/rechazar', [
            'motivo' => 'Se sugiere alternativa', 'inicioAlternativa' => $f['date'].' 10:00', 'finAlternativa' => $f['date'].' 10:20',
        ])->assertOk()->assertJsonPath('data.estado', 'Rechazada')->assertJsonPath('data.cod_slot_autorizado', null);
        $this->asActor($f['secretary'])->postJson('/secretaria/cupos/'.$key.'/confirmar')->assertConflict();
        $expired = $this->openRequest($f, 'Preventivo');
        // Semilla histórica aislada que atraviesa el trigger normal de transición.
        $this->owner->prepare("UPDATE cupos.solicitudes_cupo SET estado='Autorizada',decidido_por=?,
            decidido_en=clock_timestamp()-interval '2 minutes',motivo_decision='Prueba de vigencia',
            vence_en=clock_timestamp()-interval '1 minute',cod_slot_autorizado=? WHERE cod_sol=?")
            ->execute([$f['doctorUser'], $slot, $expired]);
        $this->getJson('/secretaria/cupos/'.$expired)->assertOk()->assertJsonPath('data.estado', 'Expirada');
        $this->postJson('/secretaria/cupos/'.$expired.'/confirmar')->assertConflict();
        $this->asActor($f['admin'])->postJson('/administracion/cupos/medicos/'.$f['doctor'].'/vencimientos')->assertOk()->assertJsonPath('data.expiradas', 1);
        $this->assertSame('Expirada', $this->scalar('SELECT estado FROM cupos.solicitudes_cupo WHERE cod_sol=?', [$expired]));
        $this->assertSame('Bloqueado', $this->scalar('SELECT estado_disponibilidad FROM v_agenda_disponibilidad WHERE cod_slot=?', [$slot]));
    }

    public function test_later_weekly_extension_recovers_ordinary_availability_without_losing_the_exception_history(): void
    {
        $f = $this->fixture();
        $this->policy($f);
        $this->fillSchedule($f);
        $key = $this->openRequest($f);
        $slot = $this->asActor($f['doctorUser'])->postJson('/medico/cupos/'.$key.'/autorizar', $this->authorizationData($f))
            ->assertOk()->json('data.cod_slot_autorizado');
        $this->owner->prepare("UPDATE horarios SET hora_fin='09:20' WHERE cod_hor=?")->execute([$f['schedule']]);
        $this->assertSame('Bloqueado', $this->scalar('SELECT estado_disponibilidad FROM v_agenda_disponibilidad WHERE cod_slot=?', [$slot]));
        $this->asActor($f['secretary'])->postJson('/secretaria/cupos/'.$key.'/cancelar')->assertOk();
        $this->assertSame('Disponible', $this->scalar('SELECT estado_disponibilidad FROM v_agenda_disponibilidad WHERE cod_slot=?', [$slot]));
        $this->asActor($f['admin'])->putJson('/administracion/cupos/preventivos/'.$slot, ['protegido' => true])->assertOk();
        $this->assertSame('Bloqueado', $this->scalar('SELECT estado_disponibilidad FROM v_agenda_disponibilidad WHERE cod_slot=?', [$slot]));
        $this->assertSame('Extraordinario', $this->scalar('SELECT tipo FROM cupos.solicitudes_cupo WHERE cod_sol=? AND cod_slot_autorizado=?', [$key, $slot]));
    }

    public function test_races_preserve_the_protected_interval_and_consume_each_authorization_once(): void
    {
        $f = $this->fixture();
        $otherSecretary = $this->user('ROL002');
        $this->scalar('INSERT INTO secretarias(cod_usu) VALUES(?) RETURNING cod_sec', [$otherSecretary]);
        $this->policy($f);
        $slot = $this->slot($f, $f['specialty']);
        $overlap = $this->slot($f, $f['otherSpecialty']);
        $this->putJson('/administracion/cupos/preventivos/'.$slot, ['protegido' => true])->assertOk();
        $key = $this->openRequest($f, 'Preventivo');
        [$auth, $ordinary] = $this->race([
            ['operation' => 'cupo-authorize', 'actor' => $f['doctorUser'], 'code' => $key, 'data' => ['codSlot' => $slot, 'motivo' => 'Prueba concurrente']],
            ['operation' => 'reserve', 'actor' => $otherSecretary, 'data' => ['codPac' => $f['otherPatient'], 'codSlot' => $overlap]],
        ]);
        $this->assertTrue($auth['ok']);
        $this->assertFalse($ordinary['ok']);
        $this->assertSame(409, $ordinary['status']);

        [$a, $b] = $this->race([
            ['operation' => 'cupo-confirm', 'actor' => $f['secretary'], 'code' => $key],
            ['operation' => 'cupo-confirm', 'actor' => $otherSecretary, 'code' => $key],
        ]);
        $this->assertTrue($a['ok']);
        $this->assertTrue($b['ok']);
        $this->assertNotSame($a['result']['creada'], $b['result']['creada']);
        $this->assertSame($a['result']['codCit'], $b['result']['codCit']);
        $this->assertEquals(1, $this->scalar('SELECT count(*) FROM citas WHERE cod_slot IN (?,?)', [$slot, $overlap]));

        $date = $f['date'];
        $this->scalar("SELECT reservar_cita(?,?,?,'Ventanilla',NULL)", [$f['occupiedBy'],
            $this->scalar("SELECT cod_slot FROM slots_agenda WHERE cod_med=? AND cod_esp=? AND fecha=? AND hora_inicio='08:40'", [$f['doctor'], $f['specialty'], $date]),
            $f['secretary'],
        ]);
        $extra = $this->openRequest($f, patient: $f['otherPatient']);
        [$auth, $block] = $this->race([
            ['operation' => 'cupo-authorize', 'actor' => $f['doctorUser'], 'code' => $extra, 'data' => $this->authorizationData($f)],
            ['operation' => 'agenda-block', 'actor' => $f['admin'], 'code' => $f['doctor'], 'data' => [
                'fechaBloqueo' => $date, 'horaInicio' => '09:00', 'horaFin' => '09:20', 'motivo' => 'Bloqueo concurrente',
            ]],
        ]);
        $this->assertTrue($block['ok']);
        if (! $auth['ok']) {
            $this->assertSame(409, $auth['status']);
        }
        $this->postJson('/secretaria/cupos/'.$extra.'/confirmar')->assertConflict();
        $this->assertEquals(0, $this->scalar("SELECT count(*) FROM citas WHERE cod_med=? AND fecha=? AND hora_inicio='09:00'", [$f['doctor'], $date]));
    }

    public function test_protected_reschedule_requires_a_matching_authorization_and_reuses_the_checkin_flow(): void
    {
        if (! $this->scalar("SELECT ahora_clinica()::time < time '23:25'")) {
            $this->markTestSkipped('El día clínico termina antes de que quepa el intervalo futuro de prueba.');
        }
        $f = $this->fixture(today: true);
        $this->policy($f);
        $slot = $this->slot($f, $f['specialty']);
        $this->putJson('/administracion/cupos/preventivos/'.$slot, ['protegido' => true])->assertOk();
        $data = $this->requestData($f, 'Preventivo');
        $data['horaInicio'] = $this->scalar("SELECT to_char(inicio_at,'HH24:MI') FROM slots_agenda WHERE cod_slot=?", [$slot]);
        $data['horaFin'] = $this->scalar("SELECT to_char(fin_at,'HH24:MI') FROM slots_agenda WHERE cod_slot=?", [$slot]);
        $key = $this->asActor($f['secretary'])->postJson('/secretaria/cupos', $data)->assertCreated()->json('data.cod_sol');
        $this->asActor($f['doctorUser'])->postJson('/medico/cupos/'.$key.'/autorizar', ['codSlot' => $slot, 'motivo' => 'Flujo de atención'])->assertOk();
        $originalSlot = $this->scalar('SELECT cod_slot FROM v_agenda_disponibilidad WHERE cod_med=? AND cod_esp=? AND fecha=?::date+7 LIMIT 1', [$f['doctor'], $f['specialty'], $f['date']]);
        $origin = $this->scalar("SELECT reservar_cita(?,?,?,'Ventanilla',NULL)", [$f['patient'], $originalSlot, $f['secretary']]);
        $wrongSlot = $this->scalar('SELECT cod_slot FROM v_agenda_disponibilidad WHERE cod_med=? AND cod_esp=? AND fecha=?::date+14 LIMIT 1', [$f['doctor'], $f['specialty'], $f['date']]);
        $wrongOrigin = $this->scalar("SELECT reservar_cita(?,?,?,'Ventanilla',NULL)", [$f['otherPatient'], $wrongSlot, $f['secretary']]);

        $this->asActor($f['secretary'])->post('/secretaria/citas/'.$origin.'/reprogramar', [
            'codSlot' => $slot, 'confirmacion' => 1, 'motivo' => 'Destino protegido',
        ])->assertSessionHas('api_status', 409);
        $this->postJson('/secretaria/cupos/'.$key.'/confirmar', ['codCitaOrigen' => $wrongOrigin])->assertConflict();
        $this->assertEquals(2, $this->scalar("SELECT count(*) FROM citas WHERE cod_cit IN (?,?) AND estado='Confirmada'", [$origin, $wrongOrigin]));
        $cita = $this->postJson('/secretaria/cupos/'.$key.'/confirmar', ['codCitaOrigen' => $origin])->assertCreated()->json('data.codCit');
        $this->postJson('/secretaria/cupos/'.$key.'/confirmar', ['codCitaOrigen' => $origin])->assertOk()->assertJsonPath('data.codCit', $cita);
        $this->postJson('/secretaria/cupos/'.$key.'/confirmar')->assertConflict();
        $this->assertSame('Reprogramada', $this->scalar('SELECT estado FROM citas WHERE cod_cit=?', [$origin]));
        $token = $this->scalar('SELECT token_qr FROM citas WHERE cod_cit=? AND cod_cit_padre=?', [$cita, $origin]);
        $this->assertIsString($token);
        Mail::assertSent(AppointmentQrMail::class, 1);

        $this->post('/secretaria/checkin', ['tokenQr' => $token])->assertRedirect('/secretaria/citas/'.$cita.'/asistencia')->assertSessionHas('success');
        $this->getJson('/secretaria/cupos/avisos')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertSessionHas('success');
        $this->post('/secretaria/checkin', ['tokenQr' => $token])->assertSessionHasErrors('tokenQr');
        $this->asActor($f['doctorUser'])->post('/medico/citas/'.$cita.'/iniciar')->assertRedirect();
        $this->assertNotFalse($this->scalar('SELECT hora_inicio_atencion FROM citas WHERE cod_cit=? AND hora_inicio_atencion IS NOT NULL', [$cita]));
        $this->post('/medico/citas/'.$cita.'/atender', ['confirmacion' => 1])->assertRedirect();
        $this->assertSame('Atendida', $this->scalar('SELECT estado FROM citas WHERE cod_cit=?', [$cita]));
    }

    public function test_panel_workflow_reuses_reservations_and_role_scopes_in_every_step(): void
    {
        $this->requirePanel();
        $f = $this->fixture();
        $this->policy($f);
        $html = ['Accept' => 'text/html'];
        $search = '/secretaria/reservas/nueva?'.http_build_query([
            'codPac' => $f['patient'], 'codEsp' => $f['specialty'], 'codMed' => $f['doctor'], 'fecha' => $f['date'],
        ]);
        $this->asActor($f['secretary'])->get($search, $html)->assertOk()->assertSee('Seleccionar turno')->assertDontSee('Solicitar cupo extraordinario');
        $this->fillSchedule($f);
        $this->get($search, $html)->assertOk()->assertSee('Agenda ordinaria completamente ocupada')->assertSee('Solicitar cupo extraordinario');
        $form = $this->requestData($f);
        unset($form['tipo'], $form['horaInicio'], $form['horaFin']);
        $redirect = $this->post('/secretaria/cupos', $form + ['turnoCupo' => 'Extraordinario|08:00|09:00'], $html)->assertRedirect();
        $key = basename($redirect->headers->get('Location'));
        $this->get('/secretaria/cupos/'.$key, $html)->assertOk()->assertSee('Pendiente')->assertDontSee('Confirmar cita');

        $this->asActor($f['doctorUser'])->getJson('/medico/cupos/avisos')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.claves.0', $key.':Pendiente')->assertJsonMissingPath('data.0.paciente');
        $this->get('/medico/cupos/'.$key, $html)->assertOk()->assertSee('Turnos ordinarios de la franja')->assertSee('09:00–09:20');
        $this->post('/medico/cupos/'.$key.'/autorizar', ['intervalo' => $f['schedule'].'|'.$f['date'].' 09:00|'.$f['date'].' 09:20', 'motivo' => 'Decisión interna de prueba'], $html)
            ->assertRedirect('/medico/cupos/'.$key);
        $this->assertEquals(1, $this->scalar("SELECT count(*) FROM cupos.intervalos_cupo i JOIN slots_agenda s USING(cod_slot) WHERE s.cod_med=? AND i.tipo='Extraordinario'", [$f['doctor']]));
        $this->scalar('SELECT generar_slots_agenda(fecha_clinica(),fecha_clinica()+14)');
        $this->assertEquals(0, $this->scalar("SELECT count(*) FROM slots_agenda WHERE cod_med=? AND hora_inicio='09:00' AND fecha<>?", [$f['doctor'], $f['date']]));
        $this->assertEquals(1, $this->scalar("SELECT count(*) FROM cupos.intervalos_cupo i JOIN slots_agenda s USING(cod_slot) WHERE s.cod_med=? AND i.tipo='Extraordinario'", [$f['doctor']]));

        $this->asActor($f['secretary'])->getJson('/secretaria/cupos/avisos')->assertOk()->assertJsonFragment(['cod_sol' => $key]);
        $this->get('/secretaria/cupos/'.$key, $html)->assertOk()->assertSee('Vencimiento de la autorización')->assertSee('Confirmar cita');
        $this->get('/secretaria/cupos?estado=Autorizada&codMed='.$f['doctor'].'&fecha='.$f['date'], $html)->assertOk()->assertSee($key);
        $this->get('/secretaria/cupos?estado=Rechazada&codMed='.$f['doctor'], $html)->assertOk()->assertDontSee($key);
        $confirmed = $this->post('/secretaria/cupos/'.$key.'/confirmar', [], $html)->assertRedirect()->assertSessionHas('success');
        $cita = basename($confirmed->headers->get('Location'));
        Mail::assertSent(AppointmentQrMail::class, 1);
        $this->asActor($f['doctorUser'])->get('/medico/agenda?fecha='.$f['date'], $html)->assertOk()->assertSee('Cupo extraordinario');
        $this->asActor($f['patientUser'])->get('/paciente/citas', $html)->assertOk()->assertSee($cita)->assertDontSee('Decisión interna de prueba');
        $this->get('/paciente/citas/'.$cita, $html)->assertOk()->assertSee('QR')->assertDontSee('Decisión interna de prueba');
        $this->get('/medico/cupos/'.$key, $html)->assertForbidden();
        $this->asActor($f['admin'])->get('/administracion/cupos?codMed='.$f['doctor'], $html)->assertOk()->assertSee('Extraordinarios utilizados')->assertSee($key);
    }

    public function test_admin_panel_supports_policy_configuration_preventives_and_exposure_of_real_conflicts(): void
    {
        $this->requirePanel();
        $f = $this->fixture();
        $slot = $this->slot($f, $f['specialty']);
        $config = '/administracion/cupos/medicos/'.$f['doctor'].'/configuracion?fecha='.$f['date'];
        $html = ['Accept' => 'text/html'];
        $this->asActor($f['admin'])->get($config, $html)->assertOk()->assertSee('aún no tiene una política');
        $this->post('/administracion/cupos/medicos/'.$f['doctor'].'/politica', [
            '_method' => 'PUT', 'extraordinarios' => '1', 'preventivos' => '1', 'limiteDia' => '3', 'limiteTurno' => '2',
            'vigenciaMinutos' => '30', 'ampliacionInicio' => '07:00', 'ampliacionFin' => '12:00', 'liberacionManual' => '1',
        ], $html)->assertRedirect();
        $this->get($config, $html)->assertOk()->assertSee('Consultar intervalos')->assertSee('Proteger');
        $this->post('/administracion/cupos/preventivos/'.$slot, [
            '_method' => 'PUT', 'protegido' => '1', 'codMed' => $f['doctor'], 'fecha' => $f['date'],
        ], $html)->assertRedirect($config);
        $this->get($config, $html)->assertOk()->assertSee('Protegido')->assertSee('Liberar');
        $key = $this->openRequest($f, 'Preventivo');
        $this->asActor($f['doctorUser'])->get('/medico/cupos/'.$key, $html)->assertOk()->assertSee($slot);
        $this->post('/medico/cupos/'.$key.'/autorizar', ['intervalo' => $slot, 'motivo' => 'Uso prioritario'], $html)->assertRedirect();
        $this->asActor($f['admin'])->get($config, $html)->assertOk()->assertSee('impide liberar el intervalo');
        $this->post('/administracion/bloqueos/medicos/'.$f['doctor'], [
            'fechaBloqueo' => $f['date'], 'motivo' => 'Bloqueo posterior a autorización', 'confirmacion' => 1,
        ], $html)->assertRedirect();
        $this->asActor($f['secretary'])->get('/secretaria/cupos/'.$key, $html)->assertOk()
            ->assertDontSee('Confirmar cita')->assertSee('dejó de estar disponible');
        $this->postJson('/secretaria/cupos/'.$key.'/confirmar')->assertConflict();
    }

    public function test_notices_keep_the_exact_scoped_count_beyond_the_first_page(): void
    {
        $this->requirePanel();
        $f = $this->fixture();
        $this->owner->prepare("INSERT INTO cupos.solicitudes_cupo(cod_pac,cod_med,cod_esp,fecha,hora_inicio,hora_fin,tipo,motivo_administrativo,solicitado_por)
            SELECT ?,?,?,?::date, time '07:30'+g*interval '1 minute',time '09:00','Extraordinario','Semilla de paginación',?
            FROM generate_series(0,54) g")->execute([$f['patient'], $f['doctor'], $f['specialty'], $f['date'], $f['secretary']]);
        $this->asActor($f['doctorUser'])->getJson('/medico/cupos/avisos')->assertOk()->assertJsonPath('meta.total', 55)
            ->assertJsonCount(55, 'meta.claves')->assertJsonCount(50, 'data')->assertJsonMissingPath('data.0.motivo_administrativo');
        $this->getJson('/medico/cupos/avisos?offset=50')->assertOk()->assertJsonPath('meta.total', 55)->assertJsonCount(5, 'data');
        $other = $this->doctor();
        $this->asActor($other['user'])->getJson('/medico/cupos/avisos')->assertOk()->assertJsonPath('meta.total', 0)->assertJsonCount(0, 'data');
    }

    public function test_switch_pauses_new_work_and_keeps_existing_authorizations_and_preventives_manageable(): void
    {
        $f = $this->fixture();
        $this->policy($f);
        $slot = $this->slot($f, $f['specialty']);
        $this->putJson('/administracion/cupos/preventivos/'.$slot, ['protegido' => true])->assertOk();
        $key = $this->openRequest($f, 'Preventivo');
        $html = ['Accept' => 'text/html'];
        $this->asActor($f['doctorUser'])->postJson('/medico/cupos/'.$key.'/autorizar', ['codSlot' => $slot, 'motivo' => 'Cupo previo a la pausa'])->assertOk();

        config(['clinic.features.priority_slots' => false]);
        $this->asActor($f['secretary'])->get('/secretaria/cupos/'.$key, $html)->assertOk()
            ->assertSee('creación de nuevos cupos está pausada')->assertSee('Confirmar cita')->assertDontSee('data-cupos-notices', false);
        $this->postJson('/secretaria/cupos', $this->requestData($f, 'Preventivo'))->assertServiceUnavailable();
        $cita = $this->postJson('/secretaria/cupos/'.$key.'/confirmar')->assertCreated()->json('data.codCit');
        $this->postJson('/secretaria/cupos/'.$key.'/confirmar')->assertOk()->assertJsonPath('data.codCit', $cita)->assertJsonPath('data.creada', false);
        $this->asActor($f['patientUser'])->get('/paciente/citas/'.$cita)->assertOk();
        $this->asActor($f['doctorUser'])->get('/medico/agenda?fecha='.$f['date'], $html)->assertOk()->assertSee($cita);
        $this->asActor($f['admin'])->get('/administracion/cupos/medicos/'.$f['doctor'].'/configuracion?fecha='.$f['date'], $html)
            ->assertOk()->assertSee('Liberar')->assertDontSee('Guardar política');
        $this->putJson('/administracion/cupos/preventivos/'.$slot, ['protegido' => false])->assertOk();
        $this->putJson('/administracion/cupos/preventivos/'.$slot, ['protegido' => true])->assertServiceUnavailable();
        $this->assertSame('Confirmada', $this->scalar('SELECT estado FROM citas WHERE cod_cit=?', [$cita]));
        Mail::assertSent(AppointmentQrMail::class, 1);
    }

    public function test_competing_requests_and_ordinary_reprogramming_keep_one_protected_interval(): void
    {
        $f = $this->fixture();
        $this->policy($f);
        $slot = $this->slot($f, $f['specialty']);
        $alternate = $this->slot($f, $f['otherSpecialty']);
        $this->putJson('/administracion/cupos/preventivos/'.$slot, ['protegido' => true])->assertOk();
        $first = $this->openRequest($f, 'Preventivo');
        $second = $this->openRequest($f, 'Preventivo', patient: $f['otherPatient']);
        $sourceSlot = $this->scalar('SELECT cod_slot FROM slots_agenda WHERE cod_med=? AND cod_esp=? AND fecha=?::date+7 ORDER BY inicio_at LIMIT 1', [$f['doctor'], $f['specialty'], $f['date']]);
        $origin = $this->scalar("SELECT reservar_cita(?,?,?,'Ventanilla',NULL)", [$f['occupiedBy'], $sourceSlot, $f['secretary']]);
        $data = ['codSlot' => $slot, 'motivo' => 'Concurrencia sobre el mismo preventivo'];
        [$a, $b, $reschedule] = $this->race([
            ['operation' => 'cupo-authorize', 'actor' => $f['doctorUser'], 'code' => $first, 'data' => $data],
            ['operation' => 'cupo-authorize', 'actor' => $f['doctorUser'], 'code' => $second, 'data' => $data],
            ['operation' => 'reschedule', 'actor' => $f['secretary'], 'code' => $origin, 'data' => ['codSlot' => $alternate, 'motivo' => 'Prueba concurrente']],
        ]);
        $this->assertNotSame($a['ok'], $b['ok']);
        $this->assertSame(409, ($a['ok'] ? $b : $a)['status']);
        $this->assertSame(409, $reschedule['status']);
        $this->assertSame('Confirmada', $this->scalar('SELECT estado FROM citas WHERE cod_cit=?', [$origin]));
        $this->assertEquals(1, $this->scalar("SELECT count(*) FROM cupos.solicitudes_cupo WHERE cod_slot_autorizado=? AND estado='Autorizada'", [$slot]));
        $this->assertEquals(0, $this->scalar('SELECT count(*) FROM citas WHERE cod_slot IN (?,?)', [$slot, $alternate]));
    }

    public function test_policy_and_ordinary_reservation_serialize_with_an_extraordinary_decision(): void
    {
        $f = $this->fixture();
        $this->policy($f);
        $this->fillSchedule($f);
        $seed = $this->openRequest($f);
        $slot = $this->asActor($f['doctorUser'])->postJson('/medico/cupos/'.$seed.'/autorizar', $this->authorizationData($f))
            ->assertOk()->json('data.cod_slot_autorizado');
        $this->asActor($f['secretary'])->postJson('/secretaria/cupos/'.$seed.'/cancelar')->assertOk();
        $key = $this->openRequest($f);
        [$auth, $ordinary, $policy] = $this->race([
            ['operation' => 'cupo-authorize', 'actor' => $f['doctorUser'], 'code' => $key, 'data' => $this->authorizationData($f)],
            ['operation' => 'reserve', 'actor' => $f['secretary'], 'data' => ['codPac' => $f['otherPatient'], 'codSlot' => $slot]],
            ['operation' => 'cupo-policy', 'actor' => $f['admin'], 'code' => $f['doctor'], 'data' => [
                'extraordinarios' => false, 'preventivos' => true, 'limiteDia' => 2, 'limiteTurno' => 2,
                'vigenciaMinutos' => 15, 'ampliacionInicio' => '07:00', 'ampliacionFin' => '12:00', 'liberacionManual' => true,
            ]],
        ]);
        $this->assertTrue($policy['ok']);
        $this->assertSame(409, $ordinary['status']);
        if (! $auth['ok']) {
            $this->assertSame(409, $auth['status']);
        }
        $this->asActor($f['secretary'])->postJson('/secretaria/cupos/'.$key.'/confirmar')->assertConflict();
        $this->assertEquals(0, $this->scalar('SELECT count(*) FROM citas WHERE cod_slot=?', [$slot]));
    }

    public function test_confirmation_serializes_with_expiration_cancellation_and_an_agenda_block(): void
    {
        $this->assertTrue($this->scalar("SELECT to_regprocedure('cupos.expirar_vencidas()') IS NOT NULL"));
        $f = $this->fixture();
        $this->policy($f);
        $slot = $this->slot($f, $f['specialty']);
        $this->putJson('/administracion/cupos/preventivos/'.$slot, ['protegido' => true])->assertOk();
        $key = $this->openRequest($f, 'Preventivo');
        $this->owner->prepare("UPDATE cupos.solicitudes_cupo SET estado='Autorizada',decidido_por=?,
            decidido_en=clock_timestamp()-interval '2 minutes',motivo_decision='Vigencia histórica',
            vence_en=clock_timestamp()-interval '1 minute',cod_slot_autorizado=? WHERE cod_sol=?")
            ->execute([$f['doctorUser'], $slot, $key]);
        [$expired, $confirmation] = $this->race([
            ['operation' => 'cupo-expire', 'actor' => $f['admin']],
            ['operation' => 'cupo-confirm', 'actor' => $f['secretary'], 'code' => $key],
        ]);
        $this->assertTrue($expired['ok']);
        $this->assertGreaterThanOrEqual(1, $expired['result']);
        $this->assertSame(409, $confirmation['status']);
        $this->assertSame('Expirada', $this->scalar('SELECT estado FROM cupos.solicitudes_cupo WHERE cod_sol=?', [$key]));
        $this->assertEquals(1, $this->scalar("SELECT count(*) FROM bitacora WHERE clave_registro=? AND datos_nuevos->>'estado'='Expirada'", [$key]));
        $this->assertSame(0, Artisan::call('clinical:maintenance', ['task' => 'cupos']));
        $this->assertStringContainsString('"autorizaciones_expiradas":0', Artisan::output());
        $this->assertTrue($this->scalar('SELECT protegido FROM cupos.intervalos_cupo WHERE cod_slot=?', [$slot]));

        $active = $this->openRequest($f, 'Preventivo');
        $this->asActor($f['doctorUser'])->postJson('/medico/cupos/'.$active.'/autorizar', ['codSlot' => $slot, 'motivo' => 'Concurrencia de cierre'])->assertOk();
        [$cancel, $confirm, $block] = $this->race([
            ['operation' => 'cupo-cancel', 'actor' => $f['secretary'], 'code' => $active],
            ['operation' => 'cupo-confirm', 'actor' => $f['secretary'], 'code' => $active],
            ['operation' => 'agenda-block', 'actor' => $f['admin'], 'code' => $f['doctor'], 'data' => [
                'fechaBloqueo' => $f['date'], 'horaInicio' => '08:00', 'horaFin' => '08:20', 'motivo' => 'Bloqueo concurrente',
            ]],
        ]);
        $this->assertTrue($block['ok']);
        $this->assertNotSame($cancel['ok'], $confirm['ok']);
        $this->assertSame(409, ($cancel['ok'] ? $confirm : $cancel)['status']);
        $this->assertEquals((int) $confirm['ok'], $this->scalar('SELECT count(*) FROM citas WHERE cod_slot=?', [$slot]));
        if ($confirm['ok']) {
            $this->assertSame('Afectada/Pendiente Reprogramación', $this->scalar('SELECT estado FROM citas WHERE cod_slot=?', [$slot]));
            $this->assertEquals(1, $this->scalar("SELECT count(*) FROM notificaciones WHERE cod_cit=? AND canal='Email' AND tipo_alerta='Confirmacion'", [$confirm['result']['codCit']]));
        }
    }

    public function test_extraordinary_appointment_survives_mail_failure_and_only_the_outbox_is_retried(): void
    {
        $f = $this->fixture(daysAhead: 2);
        $this->policy($f);
        $this->fillSchedule($f);
        $this->asActor($f['secretary'])->postJson('/secretaria/cupos', array_replace($this->requestData($f), [
            'fecha' => $this->scalar('SELECT (fecha_clinica()+15)::text'),
        ]))->assertBadRequest();
        $key = $this->openRequest($f);
        $slot = $this->asActor($f['doctorUser'])->postJson('/medico/cupos/'.$key.'/autorizar', $this->authorizationData($f))
            ->assertOk()->json('data.cod_slot_autorizado');

        config(['mail.default' => 'log']);
        $cita = $this->asActor($f['secretary'])->postJson('/secretaria/cupos/'.$key.'/confirmar')->assertCreated()
            ->assertJsonPath('data.estadoCorreo', 'Pendiente')->json('data.codCit');
        Mail::assertNothingSent();
        $this->postJson('/secretaria/cupos/'.$key.'/confirmar')->assertOk()->assertJsonPath('data.creada', false)->assertJsonPath('data.codCit', $cita);
        $this->assertSame('Confirmada', $this->scalar('SELECT estado FROM citas WHERE cod_cit=? AND token_qr IS NOT NULL', [$cita]));
        $this->assertEquals(1, $this->scalar('SELECT count(*) FROM citas WHERE cod_slot=?', [$slot]));
        $this->assertEquals(1, $this->scalar("SELECT count(*) FROM notificaciones WHERE cod_cit=? AND canal='Web' AND tipo_alerta='Confirmacion'", [$cita]));
        $this->assertEquals(2, $this->scalar("SELECT count(*) FROM notificaciones WHERE cod_cit=? AND tipo_alerta='Recordatorio_24h'", [$cita]));

        config(['mail.default' => 'array']);
        $notificaciones = app(AppointmentNotificationService::class);
        $this->assertSame('Enviada', $notificaciones->sendConfirmation($cita));
        $this->assertSame('Enviada', $notificaciones->sendConfirmation($cita));
        Mail::assertSent(AppointmentQrMail::class, 1);
        $this->assertEquals(1, $this->scalar("SELECT count(*) FROM notificaciones WHERE cod_cit=? AND canal='Email' AND tipo_alerta='Confirmacion'", [$cita]));
    }

    public function test_last_day_of_the_window_and_local_midnight_are_independent_of_the_connection_timezone(): void
    {
        $this->owner->beginTransaction();
        try {
            $clinical = $this->scalar('SELECT fecha_clinica()::text');
            $this->owner->exec("SET LOCAL TIME ZONE 'Pacific/Kiritimati'");
            $this->assertSame($clinical, $this->scalar('SELECT fecha_clinica()::text'));
            $this->assertSame('2026-11-26|2026-11-27', $this->scalar("SELECT
                (timestamptz '2026-11-27 03:59:59+00' AT TIME ZONE 'America/La_Paz')::date::text || '|' ||
                (timestamptz '2026-11-27 04:00:00+00' AT TIME ZONE 'America/La_Paz')::date::text"));
        } finally {
            $this->owner->rollBack();
        }

        $f = $this->fixture(daysAhead: 14);
        $this->policy($f);
        $this->fillSchedule($f);
        $key = $this->openRequest($f);
        $this->asActor($f['doctorUser'])->postJson('/medico/cupos/'.$key.'/autorizar', $this->authorizationData($f))
            ->assertOk()->assertJsonPath('data.fecha', $f['date']);
        $this->asActor($f['secretary'])->postJson('/secretaria/cupos/'.$key.'/confirmar')->assertCreated();
        $this->assertEquals(1, $this->scalar("SELECT count(*) FROM cupos.intervalos_cupo i JOIN slots_agenda s USING(cod_slot)
            WHERE s.cod_med=? AND s.fecha=fecha_clinica()+14 AND i.tipo='Extraordinario'", [$f['doctor']]));
    }

    public function test_extraordinary_appointment_completes_the_qr_and_medical_attention_flow(): void
    {
        if (! $this->scalar("SELECT (date_trunc('minute',ahora_clinica()) + interval '42 minutes') <= fecha_clinica()+time '23:59'")) {
            $this->markTestSkipped('El día clínico termina antes de que quepa la ampliación del caso de prueba.');
        }
        $f = $this->fixture(today: true, leadMinutes: 2);
        $this->policy($f, start: '00:00', end: '23:59');
        $ordinary = $this->slot($f, $f['specialty']);
        $this->scalar("SELECT reservar_cita(?,?,?,'Ventanilla',NULL)", [$f['occupiedBy'], $ordinary, $f['secretary']]);
        $inicio = $this->scalar("SELECT to_char(inicio_at,'HH24:MI') FROM slots_agenda WHERE cod_slot=?", [$ordinary]);
        $fin = $this->scalar("SELECT to_char(fin_at,'HH24:MI') FROM slots_agenda WHERE cod_slot=?", [$ordinary]);
        $extraFin = $this->scalar("SELECT to_char(fin_at+interval '20 minutes','HH24:MI') FROM slots_agenda WHERE cod_slot=?", [$ordinary]);
        $key = $this->asActor($f['secretary'])->postJson('/secretaria/cupos', array_replace($this->requestData($f), [
            'horaInicio' => $inicio, 'horaFin' => $fin,
        ]))->assertCreated()->json('data.cod_sol');
        $this->asActor($f['doctorUser'])->postJson('/medico/cupos/'.$key.'/autorizar', $this->authorizationData($f, $fin, $extraFin))->assertOk();
        $cita = $this->asActor($f['secretary'])->postJson('/secretaria/cupos/'.$key.'/confirmar')->assertCreated()->json('data.codCit');
        $token = $this->scalar('SELECT token_qr FROM citas WHERE cod_cit=?', [$cita]);
        $this->assertIsString($token);
        $this->post('/secretaria/checkin', ['tokenQr' => $token])->assertRedirect('/secretaria/citas/'.$cita.'/asistencia');
        $this->post('/secretaria/checkin', ['tokenQr' => $token])->assertSessionHasErrors('tokenQr');
        $this->asActor($f['doctorUser'])->post('/medico/citas/'.$cita.'/iniciar')->assertRedirect();
        $this->assertNotFalse($this->scalar('SELECT hora_inicio_atencion FROM citas WHERE cod_cit=? AND hora_inicio_atencion IS NOT NULL', [$cita]));
        $this->post('/medico/citas/'.$cita.'/atender', ['confirmacion' => 1])->assertRedirect();
        $this->assertSame('Atendida', $this->scalar('SELECT estado FROM citas WHERE cod_cit=?', [$cita]));
        $this->asActor($f['patientUser'])->get('/paciente/citas?tab=pasadas')->assertOk()->assertSee($cita);
    }

    private function requirePanel(): void
    {
        if (! $this->scalar("SELECT to_regprocedure('cupos.agenda_panel(text,text,text,date,text,text)') IS NOT NULL")) {
            $this->markTestSkipped('Requiere las consultas de interfaz V17 en el entorno aislado.');
        }
        config(['clinic.features.priority_slots' => true]);
    }

    private function race(array $operations): array
    {
        $barrier = storage_path('framework/testing/cupos-'.bin2hex(random_bytes(6)));
        $this->assertTrue(mkdir($barrier, 0700, true));
        $processes = [];
        try {
            foreach ($operations as $id => $operation) {
                $process = new Process([PHP_BINARY, base_path('tests/Support/ConcurrentMedicalWorker.php')], base_path(), timeout: 25);
                $process->setInput(json_encode($operation + ['barrierDir' => $barrier, 'workerId' => (string) $id], JSON_THROW_ON_ERROR));
                $processes[] = $process;
                $process->start();
            }
            $deadline = microtime(true) + 15;
            foreach (array_keys($operations) as $id) {
                $ready = $barrier.'/ready-'.$id;
                while (! is_file($ready) && microtime(true) < $deadline) {
                    usleep(10_000);
                }
                $this->assertFileExists($ready);
            }
            file_put_contents($barrier.'/go', 'go', LOCK_EX);

            return array_map(function (Process $process): array {
                $this->assertSame(0, $process->wait());

                return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }, $processes);
        } finally {
            foreach ($processes as $process) {
                $process->stop(0);
            }
            foreach (glob($barrier.'/*') as $file) {
                unlink($file);
            }
            rmdir($barrier);
        }
    }

    private function fixture(bool $today = false, int $daysAhead = 1, int $leadMinutes = 10): array
    {
        $medical = $this->doctor();
        $patientUser = $this->user('ROL001');
        $doctorUser = $medical['user'];
        $doctor = $medical['code'];
        $secretary = $this->user('ROL002');
        $this->scalar('INSERT INTO secretarias(cod_usu) VALUES(?) RETURNING cod_sec', [$secretary]);
        $admin = $this->user('ROL004');
        $patient = $this->patient($patientUser);
        $otherPatient = $this->patient($this->user('ROL001'));
        $occupiedBy = $this->patient($this->user('ROL001'));
        $specialty = $this->specialty($doctor);
        $otherSpecialty = $this->specialty($doctor);
        if ($today) {
            $date = $this->scalar('SELECT fecha_clinica()::text');
            $schedule = $this->scalar("INSERT INTO horarios(cod_med,dia_semana,hora_inicio,hora_fin)
                SELECT ?,extract(isodow FROM inicio),inicio::time,(inicio+interval '20 minutes')::time
                FROM (SELECT date_trunc('minute',ahora_clinica())+make_interval(mins=>?::integer) AS inicio) franja RETURNING cod_hor", [$doctor, $leadMinutes]);
        } else {
            $date = $this->scalar('SELECT (fecha_clinica()+?::integer)::text', [$daysAhead]);
            $schedule = $this->scalar("INSERT INTO horarios(cod_med,dia_semana,hora_inicio,hora_fin,pausa_inicio,pausa_fin)
                VALUES(?,extract(isodow FROM ?::date),'08:00','09:00','08:20','08:40') RETURNING cod_hor", [$doctor, $date]);
        }

        return compact('doctorUser', 'doctor', 'secretary', 'admin', 'patientUser', 'patient', 'otherPatient', 'occupiedBy', 'specialty', 'otherSpecialty', 'date', 'schedule');
    }

    private function doctor(): array
    {
        $user = $this->user('ROL003');
        $code = $this->scalar('INSERT INTO medicos(cod_usu,matricula_profesional) VALUES(?,?) RETURNING cod_med', [$user, uniqid('MAT')]);

        return compact('user', 'code');
    }

    private function specialty(string $doctor): string
    {
        $code = $this->scalar('INSERT INTO especialidades(nombre_especialidad,duracion_consulta_min) VALUES(?,20) RETURNING cod_esp', [uniqid('Cupos')]);
        $this->owner->prepare('INSERT INTO medico_especialidades(cod_med,cod_esp) VALUES(?,?)')->execute([$doctor, $code]);

        return $code;
    }

    private function user(string $role): string
    {
        return $this->scalar("INSERT INTO usuarios(nombre_completo,email,password_hash,cod_rol,estado)
            VALUES('Prueba de cupos',?,?,?,'Activo') RETURNING cod_usu", [
            uniqid('cupos').'@example.invalid', password_hash(bin2hex(random_bytes(12)), PASSWORD_BCRYPT, ['cost' => 4]), $role,
        ]);
    }

    private function patient(string $user): string
    {
        return $this->scalar("INSERT INTO pacientes(cod_usu,ci,fecha_nacimiento,telefono,ciudad_residencia,email_verificado)
            VALUES(?,?,'1990-01-01','70000000','La Paz',true) RETURNING cod_pac", [$user, uniqid('C')]);
    }

    private function policy(array $f, bool $release = true, int $limit = 2, string $start = '07:00', string $end = '12:00'): void
    {
        $this->asActor($f['admin'])->putJson('/administracion/cupos/medicos/'.$f['doctor'].'/politica', [
            'extraordinarios' => true, 'preventivos' => true, 'limiteDia' => $limit, 'limiteTurno' => $limit,
            'vigenciaMinutos' => 15, 'ampliacionInicio' => $start, 'ampliacionFin' => $end, 'liberacionManual' => $release,
        ])->assertOk();
    }

    private function slot(array $f, string $specialty): string
    {
        return $this->scalar('SELECT cod_slot FROM slots_agenda WHERE cod_med=? AND cod_esp=? AND fecha=? ORDER BY inicio_at LIMIT 1', [$f['doctor'], $specialty, $f['date']]);
    }

    private function fillSchedule(array $f): void
    {
        $statement = $this->owner->prepare('SELECT cod_slot FROM slots_agenda WHERE cod_med=? AND cod_esp=? AND fecha=? ORDER BY inicio_at');
        $statement->execute([$f['doctor'], $f['specialty'], $f['date']]);
        $slots = $statement->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(2, $slots);
        foreach ($slots as $slot) {
            $this->scalar("SELECT reservar_cita(?,?,?,'Ventanilla',NULL)", [$f['occupiedBy'], $slot, $f['secretary']]);
        }
    }

    private function requestData(array $f, string $type = 'Extraordinario', ?string $patient = null, ?string $specialty = null): array
    {
        return [
            'codPac' => $patient ?? $f['patient'], 'codMed' => $f['doctor'], 'codEsp' => $specialty ?? $f['specialty'],
            'tipo' => $type, 'fecha' => $f['date'], 'horaInicio' => '08:00', 'horaFin' => '09:00', 'motivo' => 'Solicitud sintética',
        ];
    }

    private function openRequest(array $f, string $type = 'Extraordinario', ?string $patient = null, ?string $specialty = null): string
    {
        return $this->asActor($f['secretary'])->postJson('/secretaria/cupos', $this->requestData($f, $type, $patient, $specialty))
            ->assertCreated()->assertJsonPath('data.estado', 'Pendiente')->assertJsonPath('data.cod_cit', null)->json('data.cod_sol');
    }

    private function authorizationData(array $f, string $start = '09:00', string $end = '09:20'): array
    {
        return ['codHorario' => $f['schedule'], 'inicio' => $f['date'].' '.$start, 'fin' => $f['date'].' '.$end, 'motivo' => 'Cobertura sintética'];
    }

    private function asActor(string $user): static
    {
        $identity = Usuario::query()->findOrFail($user);

        return $this->actingAs($identity, 'web')->withSession([
            'auth_authority' => 'laravel', 'cod_usu' => $user, 'cod_rol' => $identity->cod_rol,
            'auth_expires_at' => now()->addHour()->toIso8601String(),
        ]);
    }

    private function scalar(string $sql, array $bindings = []): mixed
    {
        $statement = $this->owner->prepare($sql);
        $statement->execute($bindings);

        return $statement->fetchColumn();
    }
}
