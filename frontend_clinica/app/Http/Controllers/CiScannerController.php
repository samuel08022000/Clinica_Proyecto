<?php

namespace App\Http\Controllers;

use App\Services\CiVerificationClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CiScannerController extends Controller
{
    private const MAX_DECODED_BYTES = 4 * 1024 * 1024;

    private const BOILERPLATE_WORDS = [
        'ESTADO', 'PLURINACIONAL', 'BOLIVIA', 'CEDULA', 'CÉDULA', 'IDENTIDAD',
        'SERVICIO', 'GENERAL', 'IDENTIFICACION', 'IDENTIFICACIÓN', 'PERSONAL',
        'SEGIP', 'CARNET', 'EMISION', 'EMISIÓN', 'EXPIRACION', 'EXPIRACIÓN',
        'NACIMIENTO', 'FECHA', 'DOMICILIO', 'PROFESION', 'PROFESIÓN', 'OCUPACION',
        'OCUPACIÓN', 'CIVIL', 'SOLTERO', 'SOLTERA', 'CASADO', 'CASADA', 'FIRMA',
        'SERIE', 'SECCION', 'SECCIÓN', 'NUMERO', 'NÚMERO', 'REPUBLICA', 'REPÚBLICA',
        'LUGAR', 'EXPEDIDO', 'VENCIMIENTO', 'VALIDO', 'VÁLIDO',
    ];

    public function process(Request $request, CiVerificationClient $client): JsonResponse
    {
        $validated = $request->validate([
            'imagen' => ['required', 'string', 'max:5600000'],
            'ocr_texto' => ['nullable', 'string', 'max:20000'],
            'lado' => ['nullable', 'string', 'in:anverso,reverso,selfie'],
        ], [
            'imagen.required' => 'No se recibió la captura.',
            'imagen.max' => 'La imagen capturada supera el tamaño máximo permitido.',
            'lado.in' => 'El lado indicado debe ser anverso, reverso o selfie.',
        ]);

        $lado = $validated['lado'] ?? 'anverso';

        $binary = $this->decodeImagePayload($validated['imagen']);
        if ($binary === null) {
            return response()->json([
                'ok' => false,
                'message' => 'La imagen enviada no es un JPEG/PNG válido o supera el límite de 4 MB.',
            ], 422);
        }

        $ocrText = trim((string) ($validated['ocr_texto'] ?? ''));

        // Cuando no llega texto OCR del cliente y el microservicio Java está configurado,
        // delegamos el análisis en RAM a OpenCV + Tess4J + ZXing.
        if ($ocrText === '' && $client->isConfigured()) {
            $binary = null;
            $javaResult = $client->analyzeSide($lado, $validated['imagen']);
            if (! ($javaResult['ok'] ?? false)) {
                return response()->json([
                    'ok' => false,
                    'lado' => $lado,
                    'message' => (string) ($javaResult['message'] ?? 'No fue posible analizar la captura.'),
                ], (int) ($javaResult['status'] ?? 503));
            }

            $sides = (array) $request->session()->get('ci_scanner_sides', [
                'anverso' => false,
                'reverso' => false,
                'selfie' => false,
            ]);
            $qualityPassed = ($javaResult['nitidez_ok'] ?? true)
                && (($lado === 'reverso') || ($javaResult['rostro_detectado'] ?? false));
            $sides[$lado] = $qualityPassed;
            $request->session()->put('ci_scanner_sides', $sides);

            return response()->json([
                'ok' => true,
                'lado' => $lado,
                'anverso_capturado' => (bool) ($sides['anverso'] ?? false),
                'reverso_capturado' => (bool) ($sides['reverso'] ?? false),
                'selfie_capturada' => (bool) ($sides['selfie'] ?? false),
                'nitidez' => $javaResult['nitidez'] ?? 0.0,
                'nitidez_ok' => (bool) ($javaResult['nitidez_ok'] ?? false),
                'rostro_detectado' => (bool) ($javaResult['rostro_detectado'] ?? false),
                'qr_detectado' => (bool) ($javaResult['qr_detectado'] ?? false),
                'qr_contenido_resumen' => (string) ($javaResult['qr_contenido_resumen'] ?? ''),
                'ci' => (string) ($javaResult['ci'] ?? ''),
                'ci_con_complemento' => (string) ($javaResult['ci_con_complemento'] ?? ''),
                'complemento' => (string) ($javaResult['complemento'] ?? ''),
                'nombre' => (string) ($javaResult['nombre'] ?? ''),
                'message' => (string) ($javaResult['message'] ?? ''),
            ]);
        }

        $ocrSource = $ocrText !== '' ? 'tesseract_js' : 'none';

        // Si el servidor cuenta con el binario tesseract y no llegó texto OCR, procesa en archivo temporal y lo borra de inmediato.
        if ($ocrText === '') {
            $serverText = $this->runServerTesseract($binary);
            if ($serverText !== null && $serverText !== '') {
                $ocrText = $serverText;
                $ocrSource = 'tesseract_server';
            }
        }

        // Liberar el binario en memoria cuanto antes (nunca se guarda en disco).
        $binary = null;

        $extracted = $this->extractBolivianCiData($ocrText);

        $sides = (array) $request->session()->get('ci_scanner_sides', ['anverso' => false, 'reverso' => false, 'selfie' => false]);
        $sides[$lado] = true;
        $request->session()->put('ci_scanner_sides', $sides);

        $sideLabel = match ($lado) {
            'reverso' => 'Reverso',
            'selfie' => 'Selfie',
            default => 'Anverso',
        };
        if ($extracted['ci'] !== '') {
            $message = $lado === 'anverso'
                ? 'Anverso capturado correctamente. Ahora gira tu CI y captura el reverso.'
                : 'Reverso capturado correctamente. Verifica o corrige los datos y confirma.';
        } else {
            $message = $lado === 'anverso'
                ? 'Anverso recibido. Ahora gira tu CI para capturar el reverso (también podrás editar los campos manualmente).'
                : $sideLabel.' procesado. Verifica o completa tu número de CI y nombre antes de confirmar.';
        }

        return response()->json([
            'ok' => true,
            'lado' => $lado,
            'anverso_capturado' => (bool) ($sides['anverso'] ?? false),
            'reverso_capturado' => (bool) ($sides['reverso'] ?? false),
            'selfie_capturada' => (bool) ($sides['selfie'] ?? false),
            'nitidez_ok' => true,
            'rostro_detectado' => true,
            'ci' => $extracted['ci'],
            'ci_con_complemento' => $extracted['ci_con_complemento'],
            'complemento' => $extracted['complemento'],
            'nombre' => $extracted['nombre'],
            'message' => $message,
        ]);
    }

    public function verify(Request $request, CiVerificationClient $client): JsonResponse
    {
        $validated = $request->validate([
            'anverso' => ['required', 'string', 'max:5600000'],
            'reverso' => ['required', 'string', 'max:5600000'],
            'selfie' => ['required', 'string', 'max:5600000'],
            'ci' => ['required', 'string', 'regex:/^[0-9]{7,8}(?:-[0-9][A-Za-z])?$/'],
            'nombre' => [
                'required',
                'string',
                'min:3',
                'max:150',
                "regex:/^[\pL][\pL .'\-]{1,148}[\pL.]$/u",
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! is_string($value)) {
                        return;
                    }
                    $normalized = trim((string) preg_replace('/\s+/u', ' ', $value));
                    if (preg_match('/(\pL)\1{2,}/iu', $normalized)) {
                        $fail('El nombre no puede contener letras repetidas de forma inválida.');
                    }
                },
            ],
            'fecha_nacimiento' => ['nullable', 'date'],
        ], [
            'anverso.required' => 'Captura el anverso (frente) del CI antes de verificar.',
            'reverso.required' => 'Captura el reverso (dorso) del CI antes de verificar.',
            'selfie.required' => 'Tómate la selfie en vivo antes de verificar.',
            'ci.required' => 'Ingresa o escanea el número de CI.',
            'ci.regex' => 'El CI boliviano debe tener entre 7 y 8 dígitos (complemento opcional, ej. 12345678 o 12345678-1A).',
            'nombre.required' => 'Ingresa el nombre completo del titular.',
            'nombre.min' => 'Ingresa el nombre completo del titular.',
            'nombre.regex' => 'El nombre solo puede contener letras y espacios.',
        ]);

        foreach (['anverso', 'reverso', 'selfie'] as $captureKey) {
            if ($this->decodeImagePayload($validated[$captureKey]) === null) {
                return response()->json([
                    'ok' => false,
                    'aprobado' => false,
                    'message' => 'La captura de '.$captureKey.' no es un JPEG/PNG válido o supera el límite de 4 MB.',
                ], 422);
            }
        }

        if (! $client->isConfigured()) {
            return response()->json([
                'ok' => false,
                'aprobado' => false,
                'message' => 'El servicio de verificación biométrica no está configurado en este entorno.',
            ], 503);
        }

        $ciFormatted = strtoupper(trim($validated['ci']));
        $ciNumeric = explode('-', $ciFormatted, 2)[0];
        $nombre = trim((string) preg_replace('/\s+/u', ' ', $validated['nombre']));

        $result = $client->verifyIdentity([
            'anverso' => $validated['anverso'],
            'reverso' => $validated['reverso'],
            'selfie' => $validated['selfie'],
            'ci_esperado' => $ciNumeric,
            'nombre_esperado' => $nombre,
            'fecha_nacimiento_esperada' => (string) ($validated['fecha_nacimiento'] ?? ''),
        ]);

        if (! ($result['ok'] ?? false)) {
            $request->session()->forget('ci_scanner_confirmed');

            return response()->json([
                'ok' => false,
                'aprobado' => false,
                'message' => (string) ($result['message'] ?? 'No fue posible completar la verificación de identidad.'),
            ], (int) ($result['status'] ?? 503));
        }

        $aprobado = ($result['aprobado'] ?? false) === true;

        if ($aprobado) {
            $request->session()->put('ci_scanner_confirmed', [
                'aprobado' => true,
                'ci' => $ciFormatted,
                'ci_numerico' => $ciNumeric,
                'nombre' => $nombre,
                'puntaje' => (int) ($result['puntaje'] ?? 0),
                'similitud_porcentaje' => (int) ($result['similitud_porcentaje'] ?? 0),
                'anverso_verificado' => true,
                'reverso_verificado' => true,
                'selfie_verificada' => true,
                'confirmed_at' => now('America/La_Paz')->toIso8601String(),
            ]);
        } else {
            $request->session()->forget('ci_scanner_confirmed');
        }

        return response()->json([
            'ok' => true,
            'aprobado' => $aprobado,
            'puntaje' => (int) ($result['puntaje'] ?? 0),
            'similitud_facial' => $result['similitud_facial'] ?? 0.0,
            'similitud_porcentaje' => (int) ($result['similitud_porcentaje'] ?? 0),
            'ci' => $ciFormatted,
            'ci_numerico' => $ciNumeric,
            'nombre' => $nombre,
            'ci_detectado' => (string) ($result['ci_detectado'] ?? ''),
            'nombre_detectado' => (string) ($result['nombre_detectado'] ?? ''),
            'nitidez' => $result['nitidez'] ?? [],
            'checks' => $result['checks'] ?? [],
            'motivos_rechazo' => $result['motivos_rechazo'] ?? [],
            'tiempo_ms' => (int) ($result['tiempo_ms'] ?? 0),
            'message' => (string) ($result['message'] ?? ($aprobado
                ? 'Verificación documental y biométrica aprobada.'
                : 'La verificación del CI y selfie no superó todas las pruebas. Revisa el detalle o pulsa «Reiniciar escaneo».')),
        ]);
    }

    public function reset(Request $request): JsonResponse
    {
        $request->session()->forget(['ci_scanner_sides', 'ci_scanner_confirmed']);

        return response()->json([
            'ok' => true,
            'message' => 'Escaneo reiniciado. Puedes volver a capturar el anverso, reverso y selfie.',
        ]);
    }

    public function confirm(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ci' => ['required', 'string', 'regex:/^[0-9]{6,8}(?:-[0-9][A-Za-z])?$/'],
            'nombre' => [
                'required',
                'string',
                'min:3',
                'max:150',
                "regex:/^[\pL][\pL .'\-]{1,148}[\pL.]$/u",
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! is_string($value)) {
                        return;
                    }
                    $normalized = trim((string) preg_replace('/\s+/u', ' ', $value));
                    if (preg_match('/(\pL)\1{2,}/iu', $normalized)) {
                        $fail('El nombre no puede contener letras repetidas de forma inválida.');
                    }
                },
            ],
            'anverso_capturado' => ['required', 'accepted'],
            'reverso_capturado' => ['required', 'accepted'],
        ], [
            'ci.required' => 'Ingresa o escanea el número de CI.',
            'ci.regex' => 'El CI boliviano debe tener entre 6 y 8 dígitos (complemento opcional, ej. 12345678 o 12345678-1A).',
            'nombre.required' => 'Ingresa el nombre tal como figura en el CI.',
            'nombre.min' => 'Ingresa el nombre completo del titular.',
            'nombre.regex' => 'El nombre solo puede contener letras y espacios.',
            'anverso_capturado.required' => 'Debes capturar el anverso (frente) del CI antes de confirmar.',
            'anverso_capturado.accepted' => 'Debes capturar el anverso (frente) del CI antes de confirmar.',
            'reverso_capturado.required' => 'Debes capturar el reverso (dorso) del CI antes de confirmar.',
            'reverso_capturado.accepted' => 'Debes capturar el reverso (dorso) del CI antes de confirmar.',
        ]);

        $ciFormatted = strtoupper(trim($validated['ci']));
        $ciNumeric = explode('-', $ciFormatted, 2)[0];
        $nombre = trim((string) preg_replace('/\s+/u', ' ', $validated['nombre']));

        $request->session()->put('ci_scanner_confirmed', [
            'ci' => $ciFormatted,
            'ci_numerico' => $ciNumeric,
            'nombre' => $nombre,
            'anverso_verificado' => true,
            'reverso_verificado' => true,
            'confirmed_at' => now('America/La_Paz')->toIso8601String(),
        ]);

        return response()->json([
            'ok' => true,
            'ci' => $ciFormatted,
            'ci_numerico' => $ciNumeric,
            'nombre' => $nombre,
            'anverso_capturado' => true,
            'reverso_capturado' => true,
            'message' => 'Anverso, reverso y datos del CI confirmados correctamente.',
        ]);
    }

    /**
     * Valida y decodifica en memoria la imagen base64 (JPEG/PNG).
     */
    private function decodeImagePayload(string $payload): ?string
    {
        $raw = trim($payload);
        if (preg_match('/^data:image\/(jpeg|jpg|png);base64,(.+)$/is', $raw, $matches)) {
            $raw = $matches[2];
        }

        $decoded = base64_decode($raw, true);
        if (! is_string($decoded) || $decoded === '' || strlen($decoded) > self::MAX_DECODED_BYTES) {
            return null;
        }

        $info = @getimagesizefromstring($decoded);
        if (! is_array($info) || ! in_array($info[2] ?? 0, [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            return null;
        }

        return $decoded;
    }

    /**
     * Ejecuta Tesseract en servidor solo si está instalado; borra el temporal siempre en finally.
     */
    private function runServerTesseract(string $binary): ?string
    {
        if (! function_exists('proc_open')) {
            return null;
        }

        $checkCmd = DIRECTORY_SEPARATOR === '\\' ? 'where tesseract' : 'command -v tesseract';
        $binaryPath = trim((string) @shell_exec($checkCmd));
        if ($binaryPath === '') {
            return null;
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'ci_ocr_');
        if ($tmpFile === false) {
            return null;
        }

        try {
            file_put_contents($tmpFile, $binary);
            $descriptors = [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $process = @proc_open(['tesseract', $tmpFile, 'stdout', '-l', 'spa', '--psm', '6'], $descriptors, $pipes);
            if (! is_resource($process)) {
                return null;
            }
            $stdout = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);

            return $exitCode === 0 && is_string($stdout) ? trim($stdout) : null;
        } finally {
            @unlink($tmpFile);
        }
    }

    /**
     * Extrae número de CI boliviano (6 a 8 dígitos + complemento opcional) y nombre probable.
     *
     * @return array{ci: string, ci_con_complemento: string, complemento: string, nombre: string}
     */
    private function extractBolivianCiData(string $ocrText): array
    {
        $ci = '';
        $complemento = '';

        if ($ocrText !== '') {
            // Eliminar fechas comunes DD/MM/YYYY o DD-MM-YYYY para no confundirlas con el CI
            $withoutDates = (string) preg_replace('/\b\d{1,2}[\/.\-]\d{1,2}[\/.\-]\d{2,4}\b/', ' ', $ocrText);

            // 1. Priorizar coincidencias junto a etiquetas típicas del CI boliviano
            if (preg_match('/(?:C\.?\s*I\.?|N[°ºo.]|CARNET|CEDULA|CÉDULA|SERIE)\s*[:#\-]?\s*([0-9]{6,8})(?:\s*[-]\s*([0-9][A-Za-z]))?/iu', $withoutDates, $m)) {
                $ci = $m[1];
                $complemento = isset($m[2]) ? strtoupper($m[2]) : '';
            } elseif (preg_match('/\b([0-9]{6,8})(?:\s*[-]\s*([0-9][A-Za-z]))?\b/', $withoutDates, $m)) {
                // 2. Coincidencia general de 6 a 8 dígitos (con complemento opcional tipo -1A)
                $ci = $m[1];
                $complemento = isset($m[2]) ? strtoupper($m[2]) : '';
            }
        }

        $nombre = $this->extractProbableName($ocrText);
        $ciConComplemento = $ci !== '' && $complemento !== '' ? $ci.'-'.$complemento : $ci;

        return [
            'ci' => $ci,
            'ci_con_complemento' => $ciConComplemento,
            'complemento' => $complemento,
            'nombre' => $nombre,
        ];
    }

    private function extractProbableName(string $ocrText): string
    {
        if ($ocrText === '') {
            return '';
        }

        $lines = preg_split('/\r\n|\r|\n/', $ocrText) ?: [];
        $candidates = [];

        foreach ($lines as $rawLine) {
            $line = trim((string) preg_replace('/\s+/u', ' ', $rawLine));
            if ($line === '') {
                continue;
            }

            // Si viene etiquetado "NOMBRES: ..." o "APELLIDOS: ...", tomar el valor
            if (preg_match('/^(?:NOMBRES?|APELLIDOS?)\s*[:\-]\s*(.+)$/iu', $line, $m)) {
                $line = trim($m[1]);
            }

            // Filtrar líneas que contienen dígitos o caracteres extraños
            if (preg_match('/[0-9@#\$%\*\/\\\\]/', $line)) {
                continue;
            }

            $clean = trim((string) preg_replace('/[^\pL\s\'-]/u', '', $line));
            $words = preg_split('/\s+/u', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($words) < 2 || count($words) > 6) {
                continue;
            }

            $isBoilerplate = false;
            foreach ($words as $w) {
                if (in_array(mb_strtoupper($w), self::BOILERPLATE_WORDS, true)) {
                    $isBoilerplate = true;
                    break;
                }
            }
            if ($isBoilerplate) {
                continue;
            }

            $candidates[] = mb_convert_case(mb_strtolower($clean), MB_CASE_TITLE, 'UTF-8');
        }

        return $candidates[0] ?? '';
    }
}
