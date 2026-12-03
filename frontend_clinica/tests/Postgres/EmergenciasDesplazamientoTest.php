<?php

namespace Tests\Postgres;

use App\Exceptions\ClinicalOperationException;
use App\Models\Usuario;
use App\Services\Reception\EmergenciaService;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Auth;
use PDO;
use PDOException;
use Tests\TestCase;

/**
 * Pruebas de integración reales en PostgreSQL 16 para V20 (retiro de cupos)
 * y V21 (emergencias con desplazamiento en cascada y máximo 2 extensiones).
 */
final class EmergenciasDesplazamientoTest extends TestCase
{
    private PDO $owner;

    private Connection $clinical;

    /** @var array<int, string> */
    private array $createdUsers = [];

    /** @var array<int, string> */
    private array $createdSpecialties = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CLINICAL_PG_TESTS') !== '1') {
            $this->markTestSkipped('Requiere PostgreSQL 16 aislado con V20 y V21 aplicadas.');
        }

        $this->owner = $this->clinicalTestOwner();
        $this->clinical = app(DatabaseManager::class)->connection('clinical');

        if (! EmergenciaService::schemaReady($this->clinical)) {
            $this->markTestSkipped('Requiere aplicar V20 y V21 en el PostgreSQL aislado.');
        }
    }

    protected function tearDown(): void
    {
        Auth::guard('web')->logout();
        if (isset($this->owner)) {
            foreach (array_reverse($this->createdUsers) as $codUsu) {
                $this->owner->prepare("UPDATE usuarios SET estado='Inactivo' WHERE cod_usu=?")->execute([$codUsu]);
            }
            foreach (array_reverse($this->createdSpecialties) as $codEsp) {
                $this->owner->prepare("UPDATE especialidades SET estado='Inactivo' WHERE cod_esp=?")->execute([$codEsp]);
            }
        }
        parent::tearDown();
    }

    public function test_v20_retiro_esquema_cupos_y_v21_restringe_emergencias_solo_a_secretaria(): void
    {
        $this->assertFalse((bool) $this->owner->query("SELECT to_regnamespace('cupos') IS NOT NULL")->fetchColumn());

        $fx = $this->bootstrapScenario('08:00', '11:00', 30);

        // Paciente, Médico y Admin deben ser rechazados en PostgreSQL (P4030)
        foreach ([$fx['pacEmg']['codUsu'], $fx['medico']['codUsu'], $fx['adminUsu']] as $forbiddenActor) {
            try {
                $stmt = $this->owner->prepare('SELECT public.simular_cita_emergencia(?, ?, ?, ?::date, ?::time, ?)');
                $stmt->execute([$fx['pacEmg']['codPac'], $fx['medico']['codMed'], $fx['codEsp'], $fx['fecha'], '08:00:00', $forbiddenActor]);
                $this->fail("El actor {$forbiddenActor} no debería poder simular emergencias.");
            } catch (PDOException $e) {
                $this->assertSame('P4030', $e->getCode());
            }
        }
    }

    public function test_caso_1_hueco_libre_ingresa_sin_mover_otras_citas(): void
    {
        $fx = $this->bootstrapScenario('08:00', '11:00', 30);
        $cit0800 = $this->book($fx['pacA']['codPac'], $fx['medico']['codMed'], $fx['codEsp'], $fx['fecha'], '08:00', $fx['sec']['codUsu']);
        $cit1000 = $this->book($fx['pacB']['codPac'], $fx['medico']['codMed'], $fx['codEsp'], $fx['fecha'], '10:00', $fx['sec']['codUsu']);

        $this->loginAs($fx['sec']['codUsu'], 'ROL002');
        $service = app(EmergenciaService::class);

        $sim = $service->simular($fx['pacEmg']['codPac'], $fx['medico']['codMed'], $fx['codEsp'], $fx['fecha'], '09:00');
        $this->assertSame(0, $sim['cantidad_desplazados']);
        $this->assertFalse($sim['requiere_extension']);

        $res = $service->registrar($fx['pacEmg']['codPac'], $fx['medico']['codMed'], $fx['codEsp'], $fx['fecha'], '09:00', 'Urgencia respiratoria');
        $this->assertSame(0, $res['cantidad_desplazados']);
        $this->assertSame('09:00', $res['hora_inicio']);

        $this->assertSame('08:00:00', $this->appointmentField($cit0800, 'hora_inicio'));
        $this->assertSame('10:00:00', $this->appointmentField($cit1000, 'hora_inicio'));
        $this->assertTrue((bool) $this->appointmentField($res['cod_cit'], 'es_emergencia'));
    }

    public function test_caso_2_desplaza_solo_bloque_contiguo_sin_tocar_las_10_00_y_conserva_qr(): void
    {
        $fx = $this->bootstrapScenario('08:00', '11:00', 30);
        $cit0800 = $this->book($fx['pacA']['codPac'], $fx['medico']['codMed'], $fx['codEsp'], $fx['fecha'], '08:00', $fx['sec']['codUsu']);
        $cit0830 = $this->book($fx['pacB']['codPac'], $fx['medico']['codMed'], $fx['codEsp'], $fx['fecha'], '08:30', $fx['sec']['codUsu']);
        $cit1000 = $this->book($fx['pacC']['codPac'], $fx['medico']['codMed'], $fx['codEsp'], $fx['fecha'], '10:00', $fx['sec']['codUsu']);

        $qrAntesA = $this->appointmentField($cit0800, 'token_qr');
        $qrAntesB = $this->appointmentField($cit0830, 'token_qr');

        $this->loginAs($fx['sec']['codUsu'], 'ROL002');
        $service = app(EmergenciaService::class);

        $sim = $service->simular($fx['pacEmg']['codPac'], $fx['medico']['codMed'], $fx['codEsp'], $fx['fecha'], '08:00');
        $this->assertSame(2, $sim['cantidad_desplazados']);
        $this->assertFalse($sim['requiere_extension']);
        $this->assertSame('08:30', $sim['desplazados'][0]['hora_inicio_nueva']);
        $this->assertSame('09:00', $sim['desplazados'][1]['hora_inicio_nueva']);

        $res = $service->registrar($fx['pacEmg']['codPac'], $fx['medico']['codMed'], $fx['codEsp'], $fx['fecha'], '08:00', 'Paciente con dolor agudo');
        $this->assertSame('08:00:00', $this->appointmentField($res['cod_cit'], 'hora_inicio'));
        $this->assertSame('08:30:00', $this->appointmentField($cit0800, 'hora_inicio'));
        $this->assertSame('09:00:00', $this->appointmentField($cit0830, 'hora_inicio'));
        // La cita de las 10:00 NO debe moverse
        $this->assertSame('10:00:00', $this->appointmentField($cit1000, 'hora_inicio'));

        // Los pases QR de las citas desplazadas permanecen idénticos
        $this->assertSame($qrAntesA, $this->appointmentField($cit0800, 'token_qr'));
        $this->assertSame($qrAntesB, $this->appointmentField($cit0830, 'token_qr'));

        // Notificaciones Cita_Desplazada emitidas solo para A y B, no para C
        $this->assertGreaterThanOrEqual(2, $this->countDisplacementNotices($cit0800));
        $this->assertGreaterThanOrEqual(2, $this->countDisplacementNotices($cit0830));
        $this->assertSame(0, $this->countDisplacementNotices($cit1000));
    }

    public function test_caso_3_turno_lleno_extiende_hasta_maximo_dos_veces_y_rechaza_la_tercera(): void
    {
        // Turno de solo 2 bloques: 08:00-08:30 y 08:30-09:00
        $fx = $this->bootstrapScenario('08:00', '09:00', 30);
        $cit1 = $this->book($fx['pacA']['codPac'], $fx['medico']['codMed'], $fx['codEsp'], $fx['fecha'], '08:00', $fx['sec']['codUsu']);
        $cit2 = $this->book($fx['pacB']['codPac'], $fx['medico']['codMed'], $fx['codEsp'], $fx['fecha'], '08:30', $fx['sec']['codUsu']);

        $this->loginAs($fx['sec']['codUsu'], 'ROL002');
        $service = app(EmergenciaService::class);

        // 1ra emergencia -> crea extensión #1 (09:00-09:30)
        $res1 = $service->registrar($fx['pacEmg']['codPac'], $fx['medico']['codMed'], $fx['codEsp'], $fx['fecha'], '08:00', 'Emergencia 1');
        $this->assertTrue($res1['requiere_extension']);
        $this->assertSame(1, $res1['extensiones_usadas_despues']);
        $this->assertSame('09:00', $res1['extension_intervalo']['hora_inicio']);
        $this->assertSame('09:30', $res1['extension_intervalo']['hora_fin']);
        $this->assertSame('08:30:00', $this->appointmentField($cit1, 'hora_inicio'));
        $this->assertSame('09:00:00', $this->appointmentField($cit2, 'hora_inicio'));

        // 2da emergencia -> crea extensión #2 (09:30-10:00)
        $res2 = $service->registrar($fx['pacC']['codPac'], $fx['medico']['codMed'], $fx['codEsp'], $fx['fecha'], '08:00', 'Emergencia 2');
        $this->assertTrue($res2['requiere_extension']);
        $this->assertSame(2, $res2['extensiones_usadas_despues']);
        $this->assertSame('09:30', $res2['extension_intervalo']['hora_inicio']);
        $this->assertSame('10:00', $res2['extension_intervalo']['hora_fin']);
        $this->assertSame('09:30:00', $this->appointmentField($cit2, 'hora_inicio'));

        // 3ra emergencia -> rechazada por superar el tope de 2 extensiones
        $pacExtra = $this->createPatient('Paciente Extra 3ra');
        try {
            $service->registrar($pacExtra['codPac'], $fx['medico']['codMed'], $fx['codEsp'], $fx['fecha'], '08:00', 'Emergencia 3 bloqueada');
            $this->fail('Se permitió una tercera extensión superando el tope de 2.');
        } catch (ClinicalOperationException $error) {
            $this->assertSame(409, $error->status);
            $this->assertStringContainsString('2 extensiones', $error->getMessage());
        }
    }

    public function test_no_desplaza_cita_en_atencion_activa(): void
    {
        $fx = $this->bootstrapScenario('08:00', '10:00', 30);
        $cit = $this->book($fx['pacA']['codPac'], $fx['medico']['codMed'], $fx['codEsp'], $fx['fecha'], '08:00', $fx['sec']['codUsu']);

        // Marcar cita en atención activa (En Espera + hora_inicio_atencion)
        $stmt = $this->owner->prepare("UPDATE public.citas SET estado='En Espera', hora_llegada_checkin=now(), checkin_por_usu=?, hora_inicio_atencion=now() WHERE cod_cit=?");
        $stmt->execute([$fx['sec']['codUsu'], $cit]);

        $this->loginAs($fx['sec']['codUsu'], 'ROL002');
        $service = app(EmergenciaService::class);

        try {
            $service->registrar($fx['pacEmg']['codPac'], $fx['medico']['codMed'], $fx['codEsp'], $fx['fecha'], '08:00', 'Intento sobre consulta activa');
            $this->fail('No se debe desplazar una cita que ya está en atención.');
        } catch (ClinicalOperationException $error) {
            $this->assertSame(409, $error->status);
            $this->assertStringContainsString('en atención o finalizada', $error->getMessage());
        }
        $this->assertSame('08:00:00', $this->appointmentField($cit, 'hora_inicio'));
    }

    private function loginAs(string $codUsu, string $role): void
    {
        $user = Usuario::query()->findOrFail($codUsu);
        Auth::guard('web')->login($user);
        session(['auth_role' => $role, 'auth_expires_at' => now()->addHour()->toIso8601String()]);
    }

    private function bootstrapScenario(string $inicio, string $fin, int $duracion): array
    {
        $tag = bin2hex(random_bytes(4));
        $fecha = $this->owner->query("SELECT (public.fecha_clinica() + 2)::text")->fetchColumn();
        $isodow = (int) $this->owner->query("SELECT extract(isodow FROM '{$fecha}'::date)::integer")->fetchColumn();

        $codEsp = $this->insertScalar(
            'INSERT INTO public.especialidades(nombre_especialidad, descripcion, duracion_consulta_min) VALUES (?, ?, ?) RETURNING cod_esp',
            ["Emergencias Test {$tag}", 'Prueba aislada V21', $duracion],
        );
        $this->createdSpecialties[] = $codEsp;

        $secUsu = $this->createUser("Secretaria {$tag}", "sec-{$tag}@example.invalid", 'ROL002');
        $codSec = $this->insertScalar('INSERT INTO public.secretarias(cod_usu) VALUES (?) RETURNING cod_sec', [$secUsu]);

        $adminUsu = $this->createUser("Admin {$tag}", "adm-{$tag}@example.invalid", 'ROL004');

        $medUsu = $this->createUser("Medico {$tag}", "med-{$tag}@example.invalid", 'ROL003');
        $codMed = $this->insertScalar(
            'INSERT INTO public.medicos(cod_usu, matricula_profesional, duracion_consulta_min) VALUES (?, ?, ?) RETURNING cod_med',
            [$medUsu, "MAT-{$tag}", $duracion],
        );
        $this->owner->prepare('INSERT INTO public.medico_especialidades(cod_med, cod_esp, duracion_consulta_min) VALUES (?, ?, ?)')
            ->execute([$codMed, $codEsp, $duracion]);

        $this->owner->prepare('INSERT INTO public.horarios(cod_med, dia_semana, hora_inicio, hora_fin) VALUES (?, ?, ?::time, ?::time)')
            ->execute([$codMed, $isodow, $inicio, $fin]);

        $this->owner->prepare('SELECT public.generar_slots_agenda(?::date, ?::date)')->execute([$fecha, $fecha]);

        return [
            'fecha' => $fecha,
            'codEsp' => $codEsp,
            'sec' => ['codUsu' => $secUsu, 'codSec' => $codSec],
            'adminUsu' => $adminUsu,
            'medico' => ['codUsu' => $medUsu, 'codMed' => $codMed],
            'pacA' => $this->createPatient("Paciente A {$tag}"),
            'pacB' => $this->createPatient("Paciente B {$tag}"),
            'pacC' => $this->createPatient("Paciente C {$tag}"),
            'pacEmg' => $this->createPatient("Paciente Emergencia {$tag}"),
        ];
    }

    private function createUser(string $name, string $email, string $role): string
    {
        $codUsu = $this->insertScalar(
            'INSERT INTO public.usuarios(nombre_completo, email, cod_rol) VALUES (?, ?, ?) RETURNING cod_usu',
            [$name, $email, $role],
        );
        $this->createdUsers[] = $codUsu;

        return $codUsu;
    }

    private function createPatient(string $name): array
    {
        $tag = bin2hex(random_bytes(4));
        $codUsu = $this->createUser($name, "pac-{$tag}@example.invalid", 'ROL001');
        $codPac = $this->insertScalar(
            "INSERT INTO public.pacientes(cod_usu, ci, telefono, email_verificado) VALUES (?, ?, '70000000', true) RETURNING cod_pac",
            [$codUsu, 'CI'.$tag],
        );

        return ['codUsu' => $codUsu, 'codPac' => $codPac];
    }

    private function book(string $codPac, string $codMed, string $codEsp, string $fecha, string $horaInicio, string $actor): string
    {
        $stmt = $this->owner->prepare('SELECT cod_slot FROM public.slots_agenda WHERE cod_med=? AND cod_esp=? AND fecha=?::date AND hora_inicio=?::time LIMIT 1');
        $stmt->execute([$codMed, $codEsp, $fecha, $horaInicio.':00']);
        $codSlot = $stmt->fetchColumn();
        $this->assertNotFalse($codSlot, "No se encontró el slot {$horaInicio} para reservar.");

        $this->owner->beginTransaction();
        try {
            $this->owner->prepare("SELECT set_config('app.cod_usu', ?, true)")->execute([$actor]);
            $res = $this->owner->prepare("SELECT public.reservar_cita(?, ?, ?, 'Ventanilla', NULL)");
            $res->execute([$codPac, $codSlot, $actor]);
            $codCit = (string) $res->fetchColumn();
            $this->owner->commit();

            return $codCit;
        } catch (\Throwable $e) {
            $this->owner->rollBack();
            throw $e;
        }
    }

    private function appointmentField(string $codCit, string $column): mixed
    {
        $stmt = $this->owner->prepare("SELECT {$column} FROM public.citas WHERE cod_cit=?");
        $stmt->execute([$codCit]);

        return $stmt->fetchColumn();
    }

    private function countDisplacementNotices(string $codCit): int
    {
        $stmt = $this->owner->prepare("SELECT count(*) FROM public.notificaciones WHERE cod_cit=? AND tipo_alerta='Cita_Desplazada'");
        $stmt->execute([$codCit]);

        return (int) $stmt->fetchColumn();
    }

    private function insertScalar(string $sql, array $params): string
    {
        $stmt = $this->owner->prepare($sql);
        $stmt->execute($params);

        return (string) $stmt->fetchColumn();
    }
}
