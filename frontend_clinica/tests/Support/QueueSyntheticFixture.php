<?php

namespace Tests\Support;

use PDO;

/** Synthetic-only shared fixture. Never targets the habitual database. */
final class QueueSyntheticFixture
{
    public array $actors = [];

    public array $doctors = [];

    public array $specialties = [];

    public array $patients = [];

    public string $password = 'Ficticio-Cola-2026!';

    public function __construct(public PDO $owner, int $doctorCount = 2)
    {
        if ($this->scalar('SELECT current_database()') !== 'clinica_laravel_phase1_tests' ||
            $this->scalar("SELECT shobj_description(oid,'pg_database') FROM pg_database WHERE datname=current_database()") !== 'laravel-phase1-isolated') {
            throw new \RuntimeException('Los fixtures requieren la base marcada de pruebas.');
        }
        foreach (['ROL004', 'ROL002', 'ROL001'] as $role) {
            $this->actors[$role] = $this->user($role);
        }
        $this->owner->prepare('INSERT INTO secretarias(cod_usu) VALUES(?)')->execute([$this->actors['ROL002']['code']]);
        $this->actors['ROL002']['profile'] = $this->scalar('SELECT cod_sec FROM secretarias WHERE cod_usu=?', [$this->actors['ROL002']['code']]);
        $this->patients[] = $this->patient($this->actors['ROL001']);
        for ($i = 0; $i < 2; $i++) {
            $this->specialties[] = $this->scalar('INSERT INTO especialidades(nombre_especialidad,duracion_consulta_min) VALUES(?,20) RETURNING cod_esp', ['Especialidad sintética Q3 '.bin2hex(random_bytes(4))]);
        }
        if ($doctorCount < 1 || $doctorCount > 20) {
            throw new \InvalidArgumentException('El fixture admite entre uno y 20 médicos.');
        }
        for ($i = 0; $i < $doctorCount; $i++) {
            $u = $this->user('ROL003');
            $doctor = $this->scalar('INSERT INTO medicos(cod_usu,matricula_profesional,duracion_consulta_min) VALUES(?,?,20) RETURNING cod_med', [$u['code'], 'Q3-'.bin2hex(random_bytes(5))]);
            foreach ($this->specialties as $specialty) {
                $this->owner->prepare('INSERT INTO medico_especialidades(cod_med,cod_esp) VALUES(?,?)')->execute([$doctor, $specialty]);
            }
            for ($day = 1; $day <= 7; $day++) {
                $this->owner->prepare("INSERT INTO horarios(cod_med,dia_semana,hora_inicio,hora_fin,pausa_inicio,pausa_fin) VALUES(?,?,'00:00','23:59','12:00','12:15')")->execute([$doctor, $day]);
            }
            $this->doctors[] = $u + ['doctor' => $doctor];
        }
    }

    public function scalar(string $sql, array $params = []): mixed
    {
        $s = $this->owner->prepare($sql);
        $s->execute($params);

        return $s->fetchColumn();
    }

    public function user(string $role): array
    {
        $tag = bin2hex(random_bytes(6));
        $email = 'cola3-'.$tag.'@example.test';
        $code = $this->scalar('INSERT INTO usuarios(nombre_completo,email,password_hash,cod_rol) VALUES(?,?,?,?) RETURNING cod_usu',
            ['Persona ficticia '.$tag, $email, password_hash($this->password, PASSWORD_BCRYPT, ['cost' => 4]), $role]);

        return ['code' => $code, 'email' => $email, 'role' => $role];
    }

    public function patient(?array $user = null): string
    {
        $user ??= $this->user('ROL001');

        return $this->scalar("INSERT INTO pacientes(cod_usu,ci,fecha_nacimiento,telefono,ciudad_residencia,email_verificado) VALUES(?,?,'2000-01-01','70000000','Escenario sintético',true) RETURNING cod_pac", [$user['code'], 'Q3-'.bin2hex(random_bytes(6))]);
    }

    public function runtime(): PDO
    {
        $port = getenv('CLINICAL_PG_TEST_PORT') ?: '35444';
        if ($port !== '35444') {
            throw new \RuntimeException('El fixture dinámico solo admite el puerto aislado 35444.');
        }

        return new PDO('pgsql:host=127.0.0.1;port='.$port.';dbname=clinica_laravel_phase1_tests', 'clinica_app', getenv('CLINICAL_DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    public function call(string $sql, array $params = []): mixed
    {
        $s = $this->runtime()->prepare($sql);
        $s->execute($params);

        return $s->fetchColumn();
    }

    public function appointment(int $doctor = 0, int $specialty = 0, ?string $patient = null, bool $today = false, bool $admitted = false, string $from = '08:00', string $to = '18:00'): string
    {
        $doc = $this->doctors[$doctor]['doctor'];
        $esp = $this->specialties[$specialty];
        $patient ??= $this->patient();
        $slot = $this->scalar("SELECT cod_slot FROM slots_agenda s WHERE s.cod_med=? AND s.cod_esp=? AND s.fecha=fecha_clinica()+1
            AND s.hora_inicio>=?::time AND s.hora_fin<=?::time AND NOT EXISTS(SELECT 1 FROM citas existing WHERE ?::boolean AND existing.cod_med=s.cod_med AND existing.fecha=fecha_clinica() AND existing.estado NOT IN ('Cancelada','Reprogramada') AND tsrange(existing.fecha+existing.hora_inicio,existing.fecha+existing.hora_fin,'[)') && tsrange(fecha_clinica()+s.hora_inicio,fecha_clinica()+s.hora_fin,'[)')) AND NOT EXISTS(SELECT 1 FROM citas c WHERE c.cod_slot=s.cod_slot)
            AND NOT EXISTS(SELECT 1 FROM citas c WHERE c.cod_med=s.cod_med AND c.fecha=s.fecha AND c.estado NOT IN ('Cancelada','Reprogramada')
                AND tsrange(c.fecha+c.hora_inicio,c.fecha+c.hora_fin,'[)') && tsrange(s.inicio_at,s.fin_at,'[)'))
            ORDER BY hora_inicio,cod_slot LIMIT 1", [$doc, $esp, $from, $to, $today ? 'true' : 'false']);
        if (! $slot) {
            throw new \RuntimeException('No hay slots sintéticos suficientes.');
        }
        $code = $this->scalar('INSERT INTO citas(cod_pac,cod_slot,estado) VALUES(?,?,?) RETURNING cod_cit', [$patient, $slot, 'Confirmada']);
        if ($today) {
            $todaySchedule = $this->scalar("SELECT cod_hor FROM horarios WHERE cod_med=? AND estado='Activo' AND dia_semana=extract(isodow FROM fecha_clinica())::int LIMIT 1", [$doc]);
            $this->owner->prepare('DELETE FROM slots_agenda s USING slots_agenda target WHERE target.cod_slot=? AND s.cod_hor=? AND s.cod_esp=target.cod_esp
                AND s.fecha=fecha_clinica() AND s.hora_inicio=target.hora_inicio AND s.cod_slot<>target.cod_slot AND NOT EXISTS(SELECT 1 FROM citas c WHERE c.cod_slot=s.cod_slot)')->execute([$slot, $todaySchedule]);
            $this->owner->prepare('UPDATE slots_agenda SET cod_hor=?,inicio_at=fecha_clinica()+hora_inicio,fin_at=fecha_clinica()+hora_fin WHERE cod_slot=?')->execute([$todaySchedule, $slot]);
            $this->owner->prepare('UPDATE citas SET fecha=fecha_clinica(),token_qr=crear_token_qr(cod_cit,fecha_clinica()) WHERE cod_cit=?')->execute([$code]);
            if ($admitted) {
                $this->call('SELECT registrar_checkin(?,?)', [$this->scalar('SELECT token_qr FROM citas WHERE cod_cit=?', [$code]), $this->actors['ROL002']['profile']]);
            }
        } elseif ($admitted) {
            $this->owner->prepare("UPDATE citas SET estado='En Espera',hora_llegada_checkin=clock_timestamp()-interval '5 minutes',checkin_por_usu=? WHERE cod_cit=?")->execute([$this->actors['ROL002']['code'], $code]);
        }

        return $code;
    }

    public function closeOpen(): void
    {
        foreach ($this->doctors as $d) {
            $s = $this->owner->prepare("SELECT cod_cit FROM citas WHERE cod_med=? AND estado='En Espera' AND hora_inicio_atencion IS NOT NULL AND fecha_atencion IS NULL");
            $s->execute([$d['doctor']]);
            foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $code) {
                $this->call('SELECT marcar_cita_atendida(?,?)', [$code, $d['code']]);
            }
        }
    }

    /** Complete synthetic B/F samples on five distinct past dates; never touches habitual data. */
    public function seedHistory(int $doctor = 0): array
    {
        $codes = [];
        $patient = $this->patient();
        $d = $this->doctors[$doctor];
        $esp = $this->specialties[0];
        $hours = ['08:00', '09:00', '10:00', '11:00', '13:00', '14:00'];
        for ($i = 0; $i < 30; $i++) {
            $slot = $this->scalar("SELECT s.cod_slot FROM slots_agenda s WHERE s.cod_med=? AND s.cod_esp=? AND s.fecha=fecha_clinica()+1
                AND s.hora_inicio>=time '08:00' AND NOT EXISTS(SELECT 1 FROM citas c WHERE c.cod_slot=s.cod_slot) ORDER BY s.hora_inicio LIMIT 1", [$d['doctor'], $esp]);
            $past = $this->scalar('SELECT (fecha_clinica()-?::integer)::text', [1 + $i % 5]);
            $h = $hours[intdiv($i, 5)];
            $delay = ($i % 3) * 2;
            $duration = 20 + ($i % 6) * 5;
            $code = $this->scalar("INSERT INTO citas(cod_pac,cod_slot,estado,hora_llegada_checkin,checkin_por_usu,hora_inicio_atencion,fecha_atencion,atendida_por_usu)
                VALUES(?,?,'Atendida',(?::date+?::time) AT TIME ZONE 'America/La_Paz'-interval '5 minutes',?,
                    ((?::date+?::time) AT TIME ZONE 'America/La_Paz')+make_interval(mins=>?),
                    ((?::date+?::time) AT TIME ZONE 'America/La_Paz')+make_interval(mins=>?),?) RETURNING cod_cit",
                [$patient, $slot, $past, $h, $this->actors['ROL002']['code'], $past, $h, $delay, $past, $h, $delay + $duration, $d['code']]);
            $hor = $this->scalar('SELECT cod_hor FROM horarios WHERE cod_med=? AND dia_semana=extract(isodow FROM ?::date)::int AND estado=? LIMIT 1', [$d['doctor'], $past, 'Activo']);
            $this->owner->prepare("UPDATE slots_agenda SET cod_hor=?,inicio_at=?::date+?::time,fin_at=?::date+?::time+interval '20 minutes' WHERE cod_slot=?")->execute([$hor, $past, $h, $past, $h, $slot]);
            $this->owner->prepare('UPDATE citas SET actualizado_en=actualizado_en WHERE cod_cit=?')->execute([$code]);
            $codes[] = $code;
        }

        return $codes;
    }

    public function export(): array
    {
        return ['actors' => $this->actors, 'doctors' => $this->doctors, 'specialties' => $this->specialties, 'patients' => $this->patients, 'password' => $this->password];
    }
}
