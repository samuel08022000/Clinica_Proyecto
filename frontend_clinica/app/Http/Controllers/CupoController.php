<?php

namespace App\Http\Controllers;

use App\Exceptions\ClinicalOperationException;
use App\Http\Middleware\ReceptionResponses;
use App\Http\Requests\CupoRequest;
use App\Services\Clinical\CupoService;
use App\Services\Notifications\AppointmentNotificationService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class CupoController extends Controller
{
    public function __construct(private CupoService $cupos) {}

    public function index(CupoRequest $request): JsonResponse|Response
    {
        $rol = $request->route('cupoRol');
        $area = explode('.', $request->route()->getName())[0];
        $solicitud = $request->route('solicitud');
        $avisos = $request->routeIs('*.cupos.notices');
        $filtros = $request->validated();
        if ($avisos && $this->cupos->disponible($request)) {
            $resultado = $this->cupos->bandeja($rol, $filtros, true);

            return $this->respuesta($resultado['filas'], meta: ['total' => $resultado['total'], 'claves' => $resultado['claves']]);
        }
        if (! $avisos && $this->vista($request)) {
            if (! $this->cupos->disponible($request, gestion: true)) {
                return $this->noDisponible($area);
            }
            $altasDisponibles = $this->cupos->disponible($request);
            if ($solicitud === null) {
                $bandeja = $this->cupos->bandeja($rol, $filtros);

                return response()->view('cupos.index', compact('area', 'bandeja', 'filtros', 'altasDisponibles'));
            }
            $detalle = $this->cupos->consultar($rol, $solicitud, false, 0);
            $agenda = $rol === 'ROL004' ? [] : $this->cupos->agendaPanel($rol, ['solicitud' => $solicitud]);

            return response()->view('cupos.show', compact('area', 'detalle', 'agenda', 'altasDisponibles'));
        }
        $this->exigirEsquema($request);

        return $this->respuesta($this->cupos->consultar(
            $rol, $solicitud, $avisos, $solicitud === null ? (int) ($filtros['offset'] ?? 0) : 0,
        ));
    }

    public function store(CupoRequest $request): JsonResponse|RedirectResponse
    {
        $datos = $request->validated();

        return $this->operar($request, fn () => $this->cupos->solicitar($datos),
            fn (array $r) => route('secretaria.cupos.show', $r['cod_sol']),
            route('secretaria.reservas.create', array_intersect_key($datos, array_flip(['codPac', 'codMed', 'codEsp', 'fecha']))),
            'Solicitud registrada. La cita se crea al confirmar una autorización.', 201, requiereActivacion: true);
    }

    public function authorizeRequest(CupoRequest $request, string $solicitud): JsonResponse|RedirectResponse
    {
        $detalle = route('medico.cupos.show', $solicitud);

        return $this->operar($request, fn () => $this->cupos->autorizar($solicitud, $request->validated()),
            $detalle, $detalle, 'Intervalo autorizado. Secretaría puede confirmar la cita mientras esté vigente.', requiereActivacion: true);
    }

    public function reject(CupoRequest $request, string $solicitud): JsonResponse|RedirectResponse
    {
        $detalle = route('medico.cupos.show', $solicitud);

        return $this->operar($request, fn () => $this->cupos->rechazar($solicitud, $request->validated()),
            $detalle, $detalle, 'Decisión de rechazo registrada.');
    }

    public function cancel(Request $request, string $solicitud): JsonResponse|RedirectResponse
    {
        $detalle = route('secretaria.cupos.show', $solicitud);

        return $this->operar($request, fn () => $this->cupos->cancelar($solicitud), $detalle, $detalle, 'Solicitud cancelada.');
    }

    public function confirm(CupoRequest $request, string $solicitud, AppointmentNotificationService $notifications): JsonResponse|RedirectResponse
    {
        return $this->operar($request, function () use ($request, $solicitud, $notifications) {
            $resultado = $this->cupos->confirmar($solicitud, $request->validated('codCitaOrigen'));
            if ($resultado['creada']) {
                $resultado['estadoCorreo'] = $notifications->sendConfirmation($resultado['codCit']);
            }

            return $resultado;
        }, fn (array $r) => route('secretaria.citas.show', $r['codCit']), route('secretaria.cupos.show', $solicitud),
            fn (array $r) => 'Cita '.$r['codCit'].($r['creada']
                ? ' confirmada. '.($r['estadoCorreo'] === 'Enviada' ? 'El correo QR fue aceptado por el transporte.' : 'El correo QR está pendiente.')
                : ' ya confirmada.'), fn (array $r) => $r['creada'] ? 201 : 200);
    }

    public function configuration(CupoRequest $request, string $medico): JsonResponse|Response
    {
        if ($this->vista($request)) {
            if (! $this->cupos->disponible($request, gestion: true)) {
                return $this->noDisponible('administracion');
            }
            $hoy = now('America/La_Paz')->toDateString();
            $hasta = now('America/La_Paz')->addDays(14)->toDateString();
            $fecha = $request->validated('fecha') ?? $hoy;
            $bandeja = $this->cupos->bandeja('ROL004', []);
            $profesional = collect($bandeja['medicos'])->firstWhere('codigo', $medico);
            abort_if($profesional === null, 404);
            $configuracion = $this->cupos->configuracion($medico);
            $agenda = $this->cupos->agendaPanel('ROL004', ['codMed' => $medico, 'fecha' => $fecha]);
            $altasDisponibles = $this->cupos->disponible($request);

            return response()->view('cupos.configuration', compact('medico', 'profesional', 'fecha', 'hoy', 'hasta', 'configuracion', 'agenda', 'altasDisponibles'));
        }
        $this->exigirEsquema($request);

        return $this->respuesta($this->cupos->configuracion($medico));
    }

    public function policy(CupoRequest $request, string $medico): JsonResponse|RedirectResponse
    {
        $config = route('administracion.cupos.configuration', $medico);

        return $this->operar($request, fn () => $this->cupos->politica($medico, $request->validated()), $config, $config, 'Política guardada.', requiereActivacion: true);
    }

    public function preventive(CupoRequest $request, string $slot): JsonResponse|RedirectResponse
    {
        $config = $request->validated('codMed') ? route('administracion.cupos.configuration', [
            'medico' => $request->validated('codMed'), 'fecha' => $request->validated('fecha'),
        ]) : route('administracion.cupos.index');

        return $this->operar($request, fn () => $this->cupos->preventivo($slot, $request->boolean('protegido')),
            $config, $config, $request->boolean('protegido') ? 'Intervalo preventivo protegido.' : 'Protección del intervalo liberada.',
            requiereActivacion: $request->boolean('protegido'));
    }

    public function expire(Request $request, string $medico): JsonResponse|RedirectResponse
    {
        $config = route('administracion.cupos.configuration', $medico);

        return $this->operar($request, fn () => ['expiradas' => $this->cupos->expirar($medico)],
            $config, $config, fn (array $r) => 'Vencimientos registrados: '.$r['expiradas'].'.');
    }

    private function vista(Request $request): bool
    {
        return $request->prefers(['application/json', 'text/html']) === 'text/html';
    }

    private function noDisponible(string $area): Response
    {
        return response()->view('cupos.unavailable', ['area' => $area, 'esquemaIncompleto' => true], 503);
    }

    private function exigirEsquema(Request $request): void
    {
        if (! $this->cupos->disponible($request, panel: false)) {
            throw new ClinicalOperationException(503, 'El módulo de cupos requiere la actualización de la base clínica.', 'CUPOS_NO_DISPONIBLES');
        }
    }

    private function operar(Request $request, Closure $operacion, Closure|string $destino, string $volver,
        Closure|string $mensaje, Closure|int $estado = 200, bool $requiereActivacion = false): JsonResponse|RedirectResponse
    {
        try {
            $this->exigirEsquema($request);
            if ($requiereActivacion && ! $this->cupos->disponible($request)) {
                throw new ClinicalOperationException(503, 'Los nuevos cupos requieren la habilitación del módulo y el esquema actualizado.', 'CUPOS_NO_DISPONIBLES');
            }
            if ($this->vista($request) && ! $this->cupos->disponible($request, gestion: true)) {
                throw new ClinicalOperationException(503, 'El panel de cupos requiere la actualización de la base clínica.', 'CUPOS_NO_DISPONIBLES');
            }
            $resultado = $operacion();
        } catch (ClinicalOperationException $error) {
            if (! $this->vista($request) || in_array($error->status, [403, 404], true)) {
                throw $error;
            }

            $input = $request instanceof CupoRequest ? $request->validated() + $request->only(['turnoCupo', 'intervalo']) : [];

            return redirect()->to($volver)->withErrors(['api' => $error->getMessage()])->withInput($input);
        }
        if ($this->vista($request)) {
            return redirect()->to(is_string($destino) ? $destino : $destino($resultado))
                ->with('success', is_string($mensaje) ? $mensaje : $mensaje($resultado));
        }

        return $this->respuesta($resultado, is_int($estado) ? $estado : $estado($resultado));
    }

    private function respuesta(array $resultado, int $estado = 200, array $meta = []): JsonResponse
    {
        $response = response()->json($meta === [] ? ['data' => $resultado] : ['data' => $resultado, 'meta' => $meta], $estado);
        ReceptionResponses::privateResponse($response);

        return $response;
    }
}
