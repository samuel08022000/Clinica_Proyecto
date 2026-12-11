package bo.sedemed.ocr;

import org.opencv.core.Mat;
import org.springframework.http.HttpStatus;
import org.springframework.http.ResponseEntity;
import org.springframework.web.bind.annotation.GetMapping;
import org.springframework.web.bind.annotation.PostMapping;
import org.springframework.web.bind.annotation.RequestBody;
import org.springframework.web.bind.annotation.RestController;

import java.awt.image.BufferedImage;
import java.util.ArrayList;
import java.util.Base64;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Set;

@RestController
public class CiVerificationController {

    private static final int MAX_DECODED_BYTES = 4 * 1024 * 1024;
    private static final Set<String> VALID_SIDES = Set.of("anverso", "reverso", "selfie");

    private final VisionModels vision;
    private final BolivianCiOcrService ocrService;

    public CiVerificationController(VisionModels vision, BolivianCiOcrService ocrService) {
        this.vision = vision;
        this.ocrService = ocrService;
    }

    public record AnalyzeRequest(String lado, String imagen) {}

    public record VerifyRequest(
            String anverso,
            String reverso,
            String selfie,
            String ci_esperado,
            String nombre_esperado,
            String fecha_nacimiento_esperada
    ) {}

    @GetMapping("/health")
    public ResponseEntity<Map<String, Object>> health() {
        boolean ready = vision.isOpenCvLoaded()
                && ocrService.isTesseractReady()
                && vision.isYunetLoaded()
                && vision.isSfaceLoaded();

        Map<String, Object> body = new LinkedHashMap<>();
        body.put("status", ready ? "UP" : "DEGRADED");
        body.put("opencv_loaded", vision.isOpenCvLoaded());
        body.put("tesseract_spa_ready", ocrService.isTesseractReady());
        body.put("yunet_loaded", vision.isYunetLoaded());
        body.put("sface_loaded", vision.isSfaceLoaded());
        return ResponseEntity.status(ready ? HttpStatus.OK : HttpStatus.SERVICE_UNAVAILABLE).body(body);
    }

    @PostMapping("/api/v1/ci/analizar")
    public ResponseEntity<Map<String, Object>> analyze(@RequestBody(required = false) AnalyzeRequest request) {
        if (request == null || request.imagen() == null || request.imagen().isBlank()) {
            return errorResponse(HttpStatus.UNPROCESSABLE_ENTITY, "Falta la imagen en base64 para analizar.");
        }

        String lado = request.lado() == null ? "anverso" : request.lado().trim().toLowerCase(Locale.ROOT);
        if (!VALID_SIDES.contains(lado)) {
            return errorResponse(HttpStatus.UNPROCESSABLE_ENTITY, "El parámetro lado debe ser anverso, reverso o selfie.");
        }

        byte[] bytes = decodeBase64Image(request.imagen());
        if (bytes == null) {
            return errorResponse(HttpStatus.UNPROCESSABLE_ENTITY, "La imagen enviada no es un JPEG/PNG válido o supera 4 MB.");
        }

        Mat bgr = vision.decodeImage(bytes);
        if (bgr == null) {
            return errorResponse(HttpStatus.UNPROCESSABLE_ENTITY, "No se pudo decodificar la imagen capturada.");
        }

        try {
            double sharpness = vision.computeSharpness(bgr);
            boolean sharpnessOk = sharpness >= vision.getMinSharpness();

            boolean faceDetected = false;
            boolean qrDetected = false;
            String qrText = "";
            String ci = "";
            String ciWithComp = "";
            String complement = "";
            String nombre = "";

            if ("anverso".equals(lado)) {
                try (VisionModels.FaceAnalysisResult face = vision.detectLargestFaceAndExtractFeature(bgr, false)) {
                    faceDetected = face.detected();
                }
                // Evitar OCR costoso si la foto ya falló nitidez o no tiene rostro (ej. foto accidental de fondo/mesa).
                if (sharpnessOk && faceDetected) {
                    BufferedImage raw = vision.matToBufferedImageForOcr(bgr);
                    BufferedImage enhanced = vision.preprocessForOcr(bgr);
                    String text = ocrService.extractTextFast(raw, enhanced);
                    BolivianCiOcrService.ExtractedCiData data = ocrService.extractBolivianCiData(text, "");
                    ci = data.ci();
                    complement = data.complement();
                    ciWithComp = data.ciWithComplement();
                    nombre = data.probableName();
                }
            } else if ("reverso".equals(lado)) {
                if (sharpnessOk) {
                    BufferedImage raw = vision.matToBufferedImageForOcr(bgr);
                    BufferedImage enhanced = vision.preprocessForOcr(bgr);
                    qrText = ocrService.decodeQrOrBarcode(raw);
                    if (qrText.isEmpty()) {
                        qrText = ocrService.decodeQrOrBarcode(enhanced);
                    }
                    qrDetected = !qrText.isEmpty();
                    String text = ocrService.extractTextFast(raw, enhanced);
                    BolivianCiOcrService.ExtractedCiData data = ocrService.extractBolivianCiData(text, qrText);
                    ci = data.ci();
                    complement = data.complement();
                    ciWithComp = data.ciWithComplement();
                    nombre = data.probableName();
                }
            } else {
                try (VisionModels.FaceAnalysisResult face = vision.detectLargestFaceAndExtractFeature(bgr, false)) {
                    faceDetected = face.detected();
                }
            }

            String message = buildAnalyzeMessage(lado, sharpnessOk, faceDetected, qrDetected, ci);

            Map<String, Object> body = new LinkedHashMap<>();
            body.put("ok", true);
            body.put("lado", lado);
            body.put("nitidez", sharpness);
            body.put("nitidez_ok", sharpnessOk);
            body.put("rostro_detectado", faceDetected);
            body.put("qr_detectado", qrDetected);
            body.put("qr_contenido_resumen", qrDetected ? summarizeQr(qrText) : "");
            body.put("ci", ci);
            body.put("ci_con_complemento", ciWithComp);
            body.put("complemento", complement);
            body.put("nombre", nombre);
            body.put("ocr_source", "java_opencv_tess4j");
            body.put("message", message);
            return ResponseEntity.ok(body);
        } finally {
            bgr.release();
        }
    }

    @PostMapping("/api/v1/ci/verificar")
    public ResponseEntity<Map<String, Object>> verify(@RequestBody(required = false) VerifyRequest request) {
        long startNanos = System.nanoTime();

        if (request == null
                || request.anverso() == null || request.anverso().isBlank()
                || request.reverso() == null || request.reverso().isBlank()
                || request.selfie() == null || request.selfie().isBlank()) {
            return errorResponse(HttpStatus.UNPROCESSABLE_ENTITY, "Debes enviar las 3 capturas (anverso, reverso y selfie).");
        }

        if (request.ci_esperado() == null || request.ci_esperado().isBlank()
                || request.nombre_esperado() == null || request.nombre_esperado().isBlank()) {
            return errorResponse(HttpStatus.UNPROCESSABLE_ENTITY, "Faltan los datos esperados de CI y nombre completo para contrastar.");
        }

        byte[] frontBytes = decodeBase64Image(request.anverso());
        byte[] backBytes = decodeBase64Image(request.reverso());
        byte[] selfieBytes = decodeBase64Image(request.selfie());
        if (frontBytes == null || backBytes == null || selfieBytes == null) {
            return errorResponse(HttpStatus.UNPROCESSABLE_ENTITY, "Una o más capturas no son imágenes JPEG/PNG válidas o superan 4 MB.");
        }

        Mat frontMat = null;
        Mat backMat = null;
        Mat selfieMat = null;

        try {
            frontMat = vision.decodeImage(frontBytes);
            backMat = vision.decodeImage(backBytes);
            selfieMat = vision.decodeImage(selfieBytes);

            if (frontMat == null || backMat == null || selfieMat == null) {
                return errorResponse(HttpStatus.UNPROCESSABLE_ENTITY, "No se pudieron decodificar todas las imágenes capturadas.");
            }

            double frontSharpness = vision.computeSharpness(frontMat);
            double backSharpness = vision.computeSharpness(backMat);
            double selfieSharpness = vision.computeSharpness(selfieMat);
            double minThreshold = vision.getMinSharpness();

            boolean nitidezOk = frontSharpness >= minThreshold
                    && backSharpness >= minThreshold
                    && selfieSharpness >= minThreshold;

            BufferedImage frontRaw = vision.matToBufferedImageForOcr(frontMat);
            BufferedImage frontEnhanced = vision.preprocessForOcr(frontMat);
            String frontText = ocrService.extractText(frontRaw, frontEnhanced);

            BufferedImage backRaw = vision.matToBufferedImageForOcr(backMat);
            BufferedImage backEnhanced = vision.preprocessForOcr(backMat);
            String backText = ocrService.extractText(backRaw, backEnhanced);

            String qrText = ocrService.decodeQrOrBarcode(backRaw);
            if (qrText.isEmpty()) {
                qrText = ocrService.decodeQrOrBarcode(backEnhanced);
            }
            boolean qrLeido = !qrText.isEmpty();

            String combinedText = (frontText + "\n" + backText).trim();
            BolivianCiOcrService.ExtractedCiData extracted = ocrService.extractBolivianCiData(combinedText, qrText);

            boolean formatoBoliviano = ocrService.hasBolivianAnchors(combinedText, qrText);
            boolean vigenciaOk = ocrService.isNotExpired(combinedText);
            boolean coincidenciaCi = ocrService.matchesExpectedCi(request.ci_esperado(), combinedText, qrText);
            boolean coincidenciaNombre = ocrService.matchesExpectedName(request.nombre_esperado(), combinedText, qrText);

            boolean rostroEnCi;
            boolean rostroEnSelfie;
            double cosineSimilarity = 0.0;
            boolean coincidenciaFacial = false;

            try (VisionModels.FaceAnalysisResult ciFace = vision.detectLargestFaceAndExtractFeature(frontMat, true);
                 VisionModels.FaceAnalysisResult selfieFace = vision.detectLargestFaceAndExtractFeature(selfieMat, true)) {
                rostroEnCi = ciFace.detected();
                rostroEnSelfie = selfieFace.detected();
                if (rostroEnCi && rostroEnSelfie && ciFace.feature() != null && selfieFace.feature() != null) {
                    cosineSimilarity = Math.round(vision.compareFaces(ciFace.feature(), selfieFace.feature()) * 10000.0) / 10000.0;
                    coincidenciaFacial = cosineSimilarity >= vision.getFaceCosineThreshold();
                }
            }

            int similarityPct = vision.cosineToPercentage(cosineSimilarity);

            boolean aprobado = nitidezOk
                    && rostroEnCi
                    && rostroEnSelfie
                    && formatoBoliviano
                    && vigenciaOk
                    && coincidenciaCi
                    && coincidenciaNombre
                    && coincidenciaFacial;

            List<String> motivosRechazo = new ArrayList<>();
            if (!nitidezOk) {
                motivosRechazo.add("Una o más capturas están borrosas o con poca nitidez. Repite la foto con mejor luz.");
            }
            if (!rostroEnCi) {
                motivosRechazo.add("No se detectó un rostro válido en el anverso del Carnet de Identidad.");
            }
            if (!rostroEnSelfie) {
                motivosRechazo.add("No se detectó tu rostro en la selfie. Mira de frente con buena iluminación.");
            }
            if (!formatoBoliviano) {
                motivosRechazo.add("No se reconocieron elementos de una Cédula de Identidad boliviana (SEGIP/Bolivia).");
            }
            if (!vigenciaOk) {
                motivosRechazo.add("El Carnet de Identidad figura vencido.");
            }
            if (!coincidenciaCi) {
                motivosRechazo.add("El número de CI leído en el documento no coincide con el ingresado en el registro.");
            }
            if (!coincidenciaNombre) {
                motivosRechazo.add("El nombre del documento no coincide con el nombre completo ingresado.");
            }
            if (rostroEnCi && rostroEnSelfie && !coincidenciaFacial) {
                motivosRechazo.add("El rostro de la selfie no coincide suficientemente con la fotografía del Carnet de Identidad (" + similarityPct + "%).");
            }

            int puntaje = 0;
            if (nitidezOk) puntaje += 10;
            if (rostroEnCi) puntaje += 15;
            if (rostroEnSelfie) puntaje += 10;
            if (formatoBoliviano) puntaje += 15;
            if (vigenciaOk) puntaje += 5;
            if (coincidenciaCi) puntaje += 15;
            if (coincidenciaNombre) puntaje += 10;
            if (coincidenciaFacial) puntaje += 20;

            Map<String, Object> checks = new LinkedHashMap<>();
            checks.put("nitidez_ok", nitidezOk);
            checks.put("rostro_en_ci", rostroEnCi);
            checks.put("rostro_en_selfie", rostroEnSelfie);
            checks.put("formato_boliviano", formatoBoliviano);
            checks.put("vigencia_ok", vigenciaOk);
            checks.put("coincidencia_ci", coincidenciaCi);
            checks.put("coincidencia_nombre", coincidenciaNombre);
            checks.put("coincidencia_facial", coincidenciaFacial);
            checks.put("qr_reverso_leido", qrLeido);

            long elapsedMs = (System.nanoTime() - startNanos) / 1_000_000L;

            Map<String, Object> body = new LinkedHashMap<>();
            body.put("ok", true);
            body.put("aprobado", aprobado);
            body.put("puntaje", puntaje);
            body.put("similitud_facial", cosineSimilarity);
            body.put("similitud_porcentaje", similarityPct);
            body.put("ci_detectado", extracted.ciWithComplement().isEmpty() ? extracted.ci() : extracted.ciWithComplement());
            body.put("nombre_detectado", extracted.probableName());
            body.put("nitidez", Map.of(
                    "anverso", frontSharpness,
                    "reverso", backSharpness,
                    "selfie", selfieSharpness
            ));
            body.put("checks", checks);
            body.put("motivos_rechazo", motivosRechazo);
            body.put("ocr_source", "java_opencv_tess4j_zxing");
            body.put("tiempo_ms", elapsedMs);
            body.put("message", aprobado
                    ? "Verificación documental y biométrica aprobada (" + similarityPct + "% de coincidencia facial)."
                    : "La verificación no aprobó todas las pruebas. Revisa los motivos o pulsa «Reiniciar escaneo».");

            return ResponseEntity.ok(body);
        } finally {
            if (frontMat != null) frontMat.release();
            if (backMat != null) backMat.release();
            if (selfieMat != null) selfieMat.release();
        }
    }

    private String buildAnalyzeMessage(String lado, boolean sharpnessOk, boolean faceDetected, boolean qrDetected, String ci) {
        if (!sharpnessOk) {
            return "La foto del " + lado + " se ve borrosa. Repítela con mejor luz y pulso firme.";
        }
        if ("anverso".equals(lado) && !faceDetected) {
            return "No se detectó la fotografía del rostro en el anverso. Encuadra el frente del CI completo.";
        }
        if ("selfie".equals(lado) && !faceDetected) {
            return "No se detectó tu rostro en la selfie. Mira de frente con buena iluminación y repite la foto.";
        }
        if ("anverso".equals(lado)) {
            return ci.isEmpty()
                    ? "Anverso capturado con rostro detectado. Ahora captura el reverso."
                    : "Anverso y CI detectados (" + ci + "). Ahora captura el reverso.";
        }
        if ("reverso".equals(lado)) {
            return qrDetected
                    ? "Reverso y código QR leídos correctamente. Ahora tómate la selfie."
                    : "Reverso capturado correctamente. Ahora tómate una selfie en vivo.";
        }
        return "Selfie válida con rostro detectado. Ya puedes verificar tu identidad.";
    }

    private String summarizeQr(String qrText) {
        if (qrText == null || qrText.isBlank()) {
            return "";
        }
        String singleLine = qrText.replaceAll("\\s+", " ").trim();
        return singleLine.length() > 60 ? singleLine.substring(0, 60) + "…" : singleLine;
    }

    private byte[] decodeBase64Image(String payload) {
        String raw = payload.trim();
        if (raw.startsWith("data:image/")) {
            int comma = raw.indexOf(',');
            if (comma < 0) {
                return null;
            }
            raw = raw.substring(comma + 1);
        }
        try {
            byte[] decoded = Base64.getDecoder().decode(raw.replaceAll("\\s+", ""));
            if (decoded.length == 0 || decoded.length > MAX_DECODED_BYTES) {
                return null;
            }
            return decoded;
        } catch (IllegalArgumentException ex) {
            return null;
        }
    }

    private ResponseEntity<Map<String, Object>> errorResponse(HttpStatus status, String message) {
        Map<String, Object> body = new LinkedHashMap<>();
        body.put("ok", false);
        body.put("aprobado", false);
        body.put("message", message);
        return ResponseEntity.status(status).body(body);
    }
}
