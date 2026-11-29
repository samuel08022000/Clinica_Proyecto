<?php

use App\Exceptions\ClinicalOperationException;
use App\Models\Usuario;
use App\Services\Administration\AdministrationService;
use App\Services\Clinical\ClinicalMaintenanceService;
use App\Services\Clinical\CupoService;
use App\Services\Medico\MedicoAnalisisService;
use App\Services\Medico\MedicoAtencionService;
use App\Services\Medico\MedicoDerivacionService;
use App\Services\Reception\ReceptionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$payload = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);

try {
    Auth::guard('web')->login(Usuario::query()->findOrFail($payload['actor']));
    if (isset($payload['barrierDir'], $payload['workerId'])) {
        $directory = (string) $payload['barrierDir'];
        file_put_contents($directory.'/ready-'.$payload['workerId'], 'ready', LOCK_EX);
        $deadline = microtime(true) + 15;
        while (! is_file($directory.'/go')) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('La barrera de concurrencia no fue liberada.');
            }
            usleep(10_000);
        }
    }

    $result = match ($payload['operation']) {
        'start' => $app->make(MedicoAtencionService::class)->start($payload['code']),
        'finish' => $app->make(MedicoAtencionService::class)->finish($payload['code']),
        'referral' => $app->make(MedicoDerivacionService::class)->create($payload['appointment'], $payload['data']),
        'analysis-request' => $app->make(MedicoAnalisisService::class)->request($payload['appointment'], $payload['data']),
        'analysis-update' => $app->make(MedicoAnalisisService::class)->update($payload['code'], $payload['data']),
        'reserve' => $app->make(ReceptionService::class)->request('POST', 'citas', $payload['data']),
        'cupo-authorize' => $app->make(CupoService::class)->autorizar($payload['code'], $payload['data']),
        'cupo-confirm' => $app->make(CupoService::class)->confirmar($payload['code']),
        'cupo-cancel' => $app->make(CupoService::class)->cancelar($payload['code']),
        'cupo-expire' => $app->make(ClinicalMaintenanceService::class)->expirePrioritySlots(),
        'cupo-policy' => $app->make(CupoService::class)->politica($payload['code'], $payload['data']),
        'reschedule' => $app->make(ReceptionService::class)->request('POST', 'citas/'.$payload['code'].'/reprogramar', $payload['data']),
        'agenda-block' => $app->make(AdministrationService::class)->request('POST', 'administracion/medicos/'.$payload['code'].'/bloqueos', $payload['data']),
        default => throw new InvalidArgumentException('Operación concurrente no soportada.'),
    };

    fwrite(STDOUT, json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR));
} catch (ClinicalOperationException $error) {
    fwrite(STDOUT, json_encode([
        'ok' => false,
        'status' => $error->status,
        'code' => $error->errorCode,
    ], JSON_THROW_ON_ERROR));
} catch (Throwable $error) {
    fwrite(STDOUT, json_encode([
        'ok' => false,
        'status' => 500,
        'code' => $error instanceof PDOException ? $error->getCode() : $error::class,
    ], JSON_THROW_ON_ERROR));
}
