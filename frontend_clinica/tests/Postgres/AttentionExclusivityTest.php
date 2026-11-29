<?php

namespace Tests\Postgres;

use Symfony\Component\Process\Process;
use Tests\Support\QueueSyntheticFixture;
use Tests\TestCase;

final class AttentionExclusivityTest extends TestCase
{
    private static ?QueueSyntheticFixture $shared = null;

    private QueueSyntheticFixture $f;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CLINICAL_PG_TESTS') !== '1') {
            $this->markTestSkipped('Requiere PostgreSQL aislado.');
        }
        self::$shared ??= new QueueSyntheticFixture($this->clinicalTestOwner());
        $this->f = self::$shared;
        $this->assertSame('uq_citas_medico_atencion_abierta', $this->f->scalar("SELECT relname FROM pg_class WHERE oid=to_regclass('public.uq_citas_medico_atencion_abierta')"));
    }

    protected function tearDown(): void
    {
        if (isset($this->f)) {
            $this->f->closeOpen();
        }
        parent::tearDown();
    }

    private function start(string $code, int $doctor = 0): bool
    {
        return (bool) $this->f->call('SELECT iniciar_atencion_cita(?,?)', [$code, $this->f->doctors[$doctor]['code']]);
    }

    private function concurrent(array $pairs): array
    {
        $base = storage_path('framework/testing');
        if (! is_dir($base)) {
            mkdir($base, 0777, true);
        }
        $base = realpath($base);
        $dir = $base.'/queue3-'.bin2hex(random_bytes(6));
        mkdir($dir);
        $processes = [];
        try {
            foreach ($pairs as $i => [$code,$doctor]) {
                $payload = ['operation' => 'start', 'actor' => $this->f->doctors[$doctor]['code'], 'code' => $code, 'barrierDir' => $dir, 'workerId' => (string) $i];
                $p = new Process([PHP_BINARY, base_path('tests/Support/ConcurrentMedicalWorker.php')], base_path(), null, json_encode($payload, JSON_THROW_ON_ERROR), 25);
                $p->start();
                $processes[] = $p;
            }
            $deadline = microtime(true) + 15;
            foreach (array_keys($pairs) as $i) {
                while (! is_file($dir.'/ready-'.$i) && microtime(true) < $deadline) {
                    usleep(10000);
                }
                $this->assertFileExists($dir.'/ready-'.$i);
            }
            file_put_contents($dir.'/go', 'go');
            $out = [];
            foreach ($processes as $p) {
                $p->wait();
                $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
                $out[] = json_decode($p->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }

            return $out;
        } finally {
            foreach ($processes as $p) {
                if ($p->isRunning()) {
                    $p->stop();
                }
            }
            if (! str_starts_with(str_replace('\\', '/', realpath($dir)), str_replace('\\', '/', $base).'/')) {
                throw new \RuntimeException('Directorio de barrera inesperado.');
            }
            foreach (array_merge(['go'], array_map(fn ($i) => 'ready-'.$i, array_keys($pairs))) as $name) {
                if (is_file($dir.'/'.$name)) {
                    unlink($dir.'/'.$name);
                }
            }
            rmdir($dir);
        }
    }

    private function race(int $specialty): void
    {
        $a = $this->f->appointment(admitted: true);
        $b = $this->f->appointment(specialty: $specialty, admitted: true);
        $r = $this->concurrent([[$a, 0], [$b, 0]]);
        $this->assertCount(1, array_filter($r, fn ($v) => $v['ok']));
        $this->assertSame([409], array_values(array_column(array_filter($r, fn ($v) => ! $v['ok']), 'status')));
        $this->assertSame(1, (int) $this->f->scalar('SELECT count(*) FROM citas WHERE cod_cit IN (?,?) AND hora_inicio_atencion IS NOT NULL', [$a, $b]));
        $this->assertSame(1, (int) $this->f->scalar("SELECT count(*) FROM bitacora WHERE nombre_tabla='citas' AND clave_registro IN (?,?) AND datos_anteriores->>'hora_inicio_atencion' IS NULL AND datos_nuevos->>'hora_inicio_atencion' IS NOT NULL", [$a, $b]));
        $winner = $this->f->scalar('SELECT cod_cit FROM citas WHERE cod_cit IN (?,?) AND hora_inicio_atencion IS NOT NULL', [$a, $b]);
        $this->assertFalse($this->start($winner));
    }

    public function test_two_independent_connections_same_specialty_have_one_winner(): void
    {
        $this->race(0);
    }

    public function test_two_specialties_of_same_physician_still_have_one_winner(): void
    {
        $this->race(1);
    }

    public function test_different_physicians_can_start_concurrently(): void
    {
        $a = $this->f->appointment(admitted: true);
        $b = $this->f->appointment(doctor: 1, admitted: true);
        $r = $this->concurrent([[$a, 0], [$b, 1]]);
        $this->assertCount(2, array_filter($r, fn ($v) => $v['ok']));
    }

    public function test_valid_start_retry_and_start_after_finish_keep_audit_and_markers(): void
    {
        $a = $this->f->appointment(admitted: true);
        $b = $this->f->appointment(specialty: 1, admitted: true);
        $this->assertTrue($this->start($a));
        $stamp = $this->f->scalar('SELECT hora_inicio_atencion::text FROM citas WHERE cod_cit=?', [$a]);
        $this->assertFalse($this->start($a));
        $this->assertFalse($this->start($b));
        $this->assertSame($stamp, $this->f->scalar('SELECT hora_inicio_atencion::text FROM citas WHERE cod_cit=?', [$a]));
        $this->assertTrue((bool) $this->f->call('SELECT marcar_cita_atendida(?,?)', [$a, $this->f->doctors[0]['code']]));
        $this->assertTrue($this->start($b));
    }

    public function test_no_checkin_and_cancelled_appointments_cannot_start(): void
    {
        $a = $this->f->appointment();
        $this->assertFalse($this->start($a));
        $this->f->call('SELECT cancelar_cita(?,?,?)', [$a, $this->f->actors['ROL002']['code'], 'Cancelación sintética de prueba']);
        $this->assertFalse($this->start($a));
        $this->assertNull($this->f->scalar('SELECT hora_inicio_atencion FROM citas WHERE cod_cit=?', [$a]));
    }

    public function test_another_physician_cannot_start_a_foreign_appointment(): void
    {
        $a = $this->f->appointment(admitted: true);
        $this->assertFalse($this->start($a, 1));
        $this->assertNull($this->f->scalar('SELECT hora_inicio_atencion FROM citas WHERE cod_cit=?', [$a]));
    }

    public function test_rollback_leaves_no_start_or_partial_audit(): void
    {
        $a = $this->f->appointment(admitted: true);
        $p = $this->f->runtime();
        $p->beginTransaction();
        $s = $p->prepare('SELECT iniciar_atencion_cita(?,?)');
        $s->execute([$a, $this->f->doctors[0]['code']]);
        $this->assertTrue((bool) $s->fetchColumn());
        $p->rollBack();
        $this->assertNull($this->f->scalar('SELECT hora_inicio_atencion FROM citas WHERE cod_cit=?', [$a]));
        $this->assertSame(0, (int) $this->f->scalar("SELECT count(*) FROM bitacora WHERE nombre_tabla='citas' AND clave_registro=? AND datos_nuevos->>'hora_inicio_atencion' IS NOT NULL", [$a]));
    }

    public function test_repeatable_read_old_snapshot_is_also_protected_by_unique_index(): void
    {
        $a = $this->f->appointment(admitted: true);
        $b = $this->f->appointment(specialty: 1, admitted: true);
        $older = $this->f->runtime();
        $older->beginTransaction();
        $older->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $older->query('SELECT count(*) FROM citas')->fetchColumn();
        $this->assertTrue($this->start($a));
        try {
            $s = $older->prepare('SELECT iniciar_atencion_cita(?,?)');
            $s->execute([$b, $this->f->doctors[0]['code']]);
            $this->assertFalse((bool) $s->fetchColumn());
        } catch (\PDOException $e) {
            $this->assertContains($e->getCode(), ['40001', '23505']);
        } finally {
            $older->rollBack();
        }
        $this->assertNull($this->f->scalar('SELECT hora_inicio_atencion FROM citas WHERE cod_cit=?', [$b]));
    }

    public function test_index_also_rejects_other_write_paths(): void
    {
        $a = $this->f->appointment(admitted: true);
        $b = $this->f->appointment(admitted: true);
        $this->assertTrue($this->start($a));
        $p = $this->f->owner;
        $p->beginTransaction();
        try {
            $s = $p->prepare('UPDATE citas SET hora_inicio_atencion=clock_timestamp() WHERE cod_cit=?');
            $s->execute([$b]);
            $this->fail('El índice debe impedir otra escritura de inicio.');
        } catch (\PDOException $e) {
            $this->assertSame('23505', $e->getCode());
        } finally {
            $p->rollBack();
        }
        $this->assertNull($this->f->scalar('SELECT hora_inicio_atencion FROM citas WHERE cod_cit=?', [$b]));
    }

    public function test_upgrade_refuses_inconsistent_rows_without_repairing_them(): void
    {
        $a = $this->f->appointment(admitted: true);
        $b = $this->f->appointment(admitted: true);
        $p = $this->f->owner;
        $p->beginTransaction();
        try {
            $p->exec('DROP INDEX public.uq_citas_medico_atencion_abierta');
            $s = $p->prepare('UPDATE citas SET hora_inicio_atencion=clock_timestamp() WHERE cod_cit IN(?,?)');
            $s->execute([$a, $b]);
            $this->assertSame(2, (int) $this->f->scalar('SELECT count(*) FROM citas WHERE cod_cit IN(?,?) AND hora_inicio_atencion IS NOT NULL', [$a, $b]));
            $source = file_get_contents(base_path('../database_clinica/upgrade/V19__exclusividad_atencion_medica.sql'));
            preg_match('/DO \$\$(.*?)\$\$;/s', $source, $match);
            $p->exec('DO $$'.$match[1].'$$;');
            $this->fail('V19 debe abstenerse ante duplicados.');
        } catch (\PDOException $e) {
            $this->assertSame('P4090', $e->getCode());
        } finally {
            $p->rollBack();
        }
        $this->assertNotNull($this->f->scalar("SELECT to_regclass('public.uq_citas_medico_atencion_abierta')"));
        $this->assertSame(0, (int) $this->f->scalar('SELECT count(*) FROM citas WHERE cod_cit IN(?,?) AND hora_inicio_atencion IS NOT NULL', [$a, $b]));
    }
}
