<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class CiVerificationClient
{
    public function isConfigured(): bool
    {
        return trim((string) config('services.ci_ocr.url', '')) !== '';
    }

    /**
     * Analiza una captura individual (anverso, reverso o selfie) en memoria.
     *
     * @return array<string, mixed>
     */
    public function analyzeSide(string $lado, string $imagenBase64): array
    {
        return $this->post('/api/v1/ci/analizar', [
            'lado' => $lado,
            'imagen' => $imagenBase64,
        ]);
    }

    /**
     * Ejecuta la verificación integral Nivel 1 + Nivel 2 (anverso, reverso, selfie y cruce de datos).
     *
     * @param  array{anverso: string, reverso: string, selfie: string, ci_esperado: string, nombre_esperado: string, fecha_nacimiento_esperada?: string}  $payload
     * @return array<string, mixed>
     */
    public function verifyIdentity(array $payload): array
    {
        return $this->post('/api/v1/ci/verificar', $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function post(string $path, array $payload): array
    {
        if (! $this->isConfigured()) {
            return [
                'ok' => false,
                'aprobado' => false,
                'status' => 503,
                'message' => 'El servicio de verificación biométrica no está configurado.',
            ];
        }

        try {
            $response = $this->client()->post($path, $payload);
        } catch (ConnectionException) {
            return [
                'ok' => false,
                'aprobado' => false,
                'status' => 503,
                'message' => 'El servicio de verificación biométrica no responde en este momento. Intenta nuevamente.',
            ];
        }

        $json = $response->json();
        if (! is_array($json)) {
            $json = [];
        }

        if (! $response->successful()) {
            return [
                'ok' => false,
                'aprobado' => false,
                'status' => $response->status(),
                'message' => (string) ($json['message'] ?? 'No fue posible procesar la verificación de identidad.'),
            ];
        }

        return ['status' => $response->status()] + $json;
    }

    private function client(): PendingRequest
    {
        $baseUrl = rtrim((string) config('services.ci_ocr.url', ''), '/');
        $key = (string) config('services.ci_ocr.key', '');
        $timeout = max(5, (int) config('services.ci_ocr.timeout', 35));

        $headers = ['Accept' => 'application/json'];
        if ($key !== '') {
            $headers['X-OCR-Service-Key'] = $key;
        }

        return Http::baseUrl($baseUrl)
            ->withHeaders($headers)
            ->connectTimeout(4)
            ->timeout($timeout);
    }
}
