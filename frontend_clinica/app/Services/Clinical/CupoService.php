<?php

namespace App\Services\Clinical;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use PDOException;

final class CupoService
{
    public function __construct(
        private DatabaseManager $database,
        private ClinicalRoleGuard $roles,
        private ClinicalTransaction $transactions,
    ) {}

    public function disponible(Request $request, bool $panel = true, bool $gestion = false): bool
    {
        if ($panel && ! $gestion && ! config('clinic.features.priority_slots')) {
            return false;
        }
        $signatures = $panel ? [
            'cupos.agenda_panel(text,text,text,date,text,text)',
            'cupos.bandeja_panel(text,date,text,text,integer,boolean)',
            'cupos.etiquetas_panel(text,text[])',
            'cupos.confirmar(text,text)',
        ] : ['cupos.confirmar(text,text)'];
        if ($panel && ! $gestion) {
            $signatures[] = 'cupos.expirar_vencidas()';
        }
        $key = $panel ? ($gestion ? 'clinical.schema.cupos_gestion' : 'clinical.schema.cupos_panel') : 'clinical.schema.cupos_reserva';
        if (! $request->attributes->has($key)) {
            try {
                $ready = $this->database->connection('clinical')->scalar(
                    "SELECT bool_and(COALESCE(has_function_privilege(to_regprocedure(firma),'EXECUTE'),false)) FROM jsonb_array_elements_text(?::jsonb) firma",
                    [json_encode($signatures, JSON_THROW_ON_ERROR)],
                );
            } catch (PDOException) {
                $ready = false;
            }
            $request->attributes->set($key, (bool) $ready);
        }

        return $request->attributes->get($key);
    }

    public function bandeja(string $rol, array $filtros, bool $avisos = false): array
    {
        $actor = $this->roles->require($rol)->cod_usu;

        return $this->leer('SELECT cupos.bandeja_panel(?,?::date,?,?,?,?::boolean)', [
            $actor, $filtros['fecha'] ?? null, $filtros['estado'] ?? null, $filtros['codMed'] ?? null,
            $filtros['offset'] ?? 0, $avisos ? 'true' : 'false',
        ]);
    }

    public function agendaPanel(string $rol, array $filtros): array
    {
        $actor = $this->roles->require($rol)->cod_usu;

        return $this->leer('SELECT cupos.agenda_panel(?,?,?,?::date,?,?)', [
            $actor, $filtros['codMed'] ?? null, $filtros['codEsp'] ?? null, $filtros['fecha'] ?? null,
            $filtros['codPac'] ?? null, $filtros['solicitud'] ?? null,
        ]);
    }

    public function etiquetasMedico(array $citas): array
    {
        if ($citas === [] || ! $this->disponible(request())) {
            return [];
        }
        $actor = $this->roles->require('ROL003')->cod_usu;

        return $this->leer('SELECT cupos.etiquetas_panel(?,ARRAY(SELECT jsonb_array_elements_text(?::jsonb)))', [
            $actor, json_encode(array_column($citas, 'codCit'), JSON_THROW_ON_ERROR),
        ]);
    }

    public function consultar(string $rol, ?string $solicitud, bool $avisos, int $offset): array
    {
        $actor = $this->roles->require($rol)->cod_usu;

        return $this->leer('SELECT cupos.consultar(?,?,?::boolean,?)', [$actor, $solicitud, $avisos ? 'true' : 'false', $offset]);
    }

    public function configuracion(string $medico): array
    {
        $actor = $this->roles->require('ROL004')->cod_usu;

        return $this->leer('SELECT cupos.consultar_configuracion(?,?)', [$actor, $medico]);
    }

    public function solicitar(array $datos): array
    {
        return $this->cambiar('ROL002', 'SELECT cupos.crear_solicitud(?,?,?,?::date,?::time,?::time,?,?)', [
            $datos['codPac'], $datos['codMed'], $datos['codEsp'], $datos['fecha'],
            $datos['horaInicio'], $datos['horaFin'], $datos['tipo'], $datos['motivo'],
        ], 'clinical.cupos.solicitud.creada');
    }

    public function autorizar(string $solicitud, array $datos): array
    {
        return $this->cambiar('ROL003', 'SELECT cupos.autorizar(?,?,?::timestamp,?::timestamp,?,?)', [
            $solicitud, $datos['codHorario'] ?? null, $datos['inicio'] ?? null, $datos['fin'] ?? null,
            $datos['codSlot'] ?? null, $datos['motivo'],
        ], 'clinical.cupos.solicitud.autorizada');
    }

    public function rechazar(string $solicitud, array $datos): array
    {
        return $this->cambiar('ROL003', 'SELECT cupos.rechazar(?,?,?::timestamp,?::timestamp)', [
            $solicitud, $datos['motivo'], $datos['inicioAlternativa'] ?? null, $datos['finAlternativa'] ?? null,
        ], 'clinical.cupos.solicitud.rechazada');
    }

    public function cancelar(string $solicitud): array
    {
        return $this->cambiar('ROL002', 'SELECT cupos.cancelar(?)', [$solicitud], 'clinical.cupos.solicitud.cancelada');
    }

    public function confirmar(string $solicitud, ?string $origen = null): array
    {
        return $this->cambiar('ROL002', 'SELECT cupos.confirmar(?,?)', [$solicitud, $origen], 'clinical.cupos.confirmacion.procesada');
    }

    public function politica(string $medico, array $datos): array
    {
        return $this->cambiar('ROL004', 'SELECT cupos.configurar_politica(?,?::boolean,?::boolean,?,?,?,?::time,?::time,?::boolean)', [
            $medico,
            $datos['extraordinarios'] ? 'true' : 'false',
            $datos['preventivos'] ? 'true' : 'false',
            $datos['limiteDia'], $datos['limiteTurno'], $datos['vigenciaMinutos'],
            $datos['ampliacionInicio'], $datos['ampliacionFin'],
            $datos['liberacionManual'] ? 'true' : 'false',
        ], 'clinical.cupos.politica.guardada');
    }

    public function preventivo(string $slot, bool $proteger): array
    {
        return $this->cambiar('ROL004', 'SELECT cupos.gestionar_preventivo(?,?::boolean)', [
            $slot, $proteger ? 'true' : 'false',
        ], 'clinical.cupos.preventivo.actualizado');
    }

    public function expirar(string $medico): int
    {
        $this->roles->require('ROL004');

        return $this->transactions->run(
            fn (Connection $db): int => (int) $db->scalar('SELECT cupos.expirar(?)', [$medico]),
            'clinical.cupos.vencimientos.procesados',
        );
    }

    private function leer(string $consulta, array $parametros): array
    {
        try {
            $resultado = $this->database->connection('clinical')->scalar($consulta, $parametros);
        } catch (QueryException $error) {
            throw ClinicalSqlException::fromQuery($error);
        }

        return json_decode($resultado, true, flags: JSON_THROW_ON_ERROR);
    }

    private function cambiar(string $rol, string $consulta, array $parametros, string $evento): array
    {
        $this->roles->require($rol);

        return $this->transactions->run(
            fn (Connection $db): array => json_decode($db->scalar($consulta, $parametros), true, flags: JSON_THROW_ON_ERROR),
            $evento,
        );
    }
}
