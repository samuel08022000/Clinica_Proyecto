<?php

namespace App\Http\Controllers;

use App\Exceptions\ClinicalOperationException;
use App\Services\Queues\DynamicQueueService;
use App\Services\Queues\QueueEstimatePresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class QueueTrackingController extends Controller
{
    public function __construct(private DynamicQueueService $queues, private QueueEstimatePresenter $presenter) {}

    public function __invoke(Request $request): JsonResponse
    {
        $role = $request->route('queueRole');
        $rules = $role === 'ROL001' ? [
            'citas' => ['required', 'array', 'min:1', 'max:50'], 'citas.*' => ['required', 'string', 'regex:/^[A-Za-z0-9]{1,64}$/D'],
            'medico' => ['prohibited'], 'especialidad' => ['prohibited'], 'fecha' => ['prohibited'], 'codPac' => ['prohibited'],
        ] : [
            'medico' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{1,64}$/D'],
            'especialidad' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{1,64}$/D'],
            'fecha' => ['nullable', 'date_format:Y-m-d'],
        ];
        try {
            $filters = $request->validate($rules);
            $capture = $this->queues->capture($role, array_filter($filters, fn ($v) => $v !== null && $v !== ''));
            $fragments = [];
            $data = [];
            if ($role === 'ROL001') {
                foreach ($capture['own'] as $code => $r) {
                    $item = $this->presenter->patient($r);
                    $data[$code] = $item;
                    $fragments[$code] = view('queues.patient', ['item' => $item])->render();
                }
            } else {
                $data = $this->presenter->staff($capture);
                $fragments['staff'] = view('queues.staff', ['tracking' => $data])->render();
            }

            return $this->privateJson(['data' => $data, 'fragments' => $fragments, 'meta' => [
                'captured_at' => $capture['captured_at']->format('Y-m-d\TH:i:s.uP'), 'model_version' => $capture['model_version'],
                'server_time' => (new \DateTimeImmutable($capture['responded_at']))->format('Y-m-d\TH:i:s.uP'), 'session_expires_at' => $request->session()->get('auth_expires_at'), 'poll_seconds' => 8, 'stale_after_seconds' => 20]]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (ClinicalOperationException $e) {
            return $this->privateJson(['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]], $e->status);
        } catch (\Throwable) {
            return $this->privateJson(['error' => ['code' => 'SEGUIMIENTO_NO_DISPONIBLE', 'message' => 'No pudimos actualizar el seguimiento. Conserva la última captura y reintenta.']], 503);
        }
    }

    private function privateJson(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status)->header('Cache-Control', 'no-store, private')->header('Pragma', 'no-cache')->header('Vary', 'Cookie, Accept');
    }
}
