package bo.sedemed.ocr;

import com.google.zxing.BarcodeFormat;
import com.google.zxing.BinaryBitmap;
import com.google.zxing.DecodeHintType;
import com.google.zxing.LuminanceSource;
import com.google.zxing.MultiFormatReader;
import com.google.zxing.NotFoundException;
import com.google.zxing.Result;
import com.google.zxing.client.j2se.BufferedImageLuminanceSource;
import com.google.zxing.common.GlobalHistogramBinarizer;
import com.google.zxing.common.HybridBinarizer;
import net.sourceforge.tess4j.Tesseract;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.beans.factory.annotation.Value;
import org.springframework.stereotype.Service;

import javax.imageio.ImageIO;
import java.awt.Graphics2D;
import java.awt.image.BufferedImage;
import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.io.OutputStream;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.text.Normalizer;
import java.time.LocalDate;
import java.time.ZoneId;
import java.time.format.DateTimeFormatter;
import java.time.format.DateTimeParseException;
import java.util.ArrayList;
import java.util.EnumMap;
import java.util.LinkedHashSet;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Set;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.locks.ReentrantLock;
import java.util.regex.Matcher;
import java.util.regex.Pattern;

@Service
public class BolivianCiOcrService {

    private static final Logger log = LoggerFactory.getLogger(BolivianCiOcrService.class);
    private static final ZoneId BOLIVIA_ZONE = ZoneId.of("America/La_Paz");

    private static final Pattern DATE_PATTERN = Pattern.compile("\\b\\d{1,2}[/.\\-]\\d{1,2}[/.\\-]\\d{2,4}\\b");
    private static final Pattern LABELED_CI_PATTERN = Pattern.compile(
            "(?:C\\.?\\s*I\\.?|N[°ºO.]|CARNET|CEDULA|SERIE)\\s*[:#\\-]?\\s*([0-9]{6,8})(?:\\s*[-]\\s*([0-9][A-Z]))?",
            Pattern.CASE_INSENSITIVE
    );
    private static final Pattern GENERIC_CI_PATTERN = Pattern.compile("\\b([0-9]{6,8})(?:\\s*[-]\\s*([0-9][A-Z]))?\\b");
    private static final Pattern EXPIRATION_PATTERN = Pattern.compile(
            "(?:EXPIR\\w*|VENC\\w*|CADUC\\w*|VALIDO\\s+HASTA)\\s*[:\\-]?\\s*(\\d{1,2}[/.\\-]\\d{1,2}[/.\\-]\\d{2,4}|\\d{4}[/.\\-]\\d{1,2}[/.\\-]\\d{1,2})",
            Pattern.CASE_INSENSITIVE
    );

    private static final Set<String> ANCHOR_TOKENS = Set.of(
            "BOLIVIA", "PLURINACIONAL", "CEDULA", "IDENTIDAD", "SEGIP",
            "SERIE", "SECCION", "NACIMIENTO", "DOMICILIO", "CIVIL",
            "OCUPACION", "PROFESION", "EMISION", "EXPIRACION", "CARNET"
    );

    private static final Set<String> BOILERPLATE_WORDS = Set.of(
            "ESTADO", "PLURINACIONAL", "BOLIVIA", "CEDULA", "IDENTIDAD",
            "SERVICIO", "GENERAL", "IDENTIFICACION", "PERSONAL",
            "SEGIP", "CARNET", "EMISION", "EXPIRACION", "VENCIMIENTO",
            "NACIMIENTO", "FECHA", "DOMICILIO", "PROFESION", "OCUPACION",
            "CIVIL", "SOLTERO", "SOLTERA", "CASADO", "CASADA", "FIRMA",
            "SERIE", "SECCION", "NUMERO", "REPUBLICA", "LUGAR", "EXPEDIDO",
            "VALIDO", "NOMBRES", "APELLIDOS", "HASTA", "TITULAR", "ESTADO CIVIL"
    );

    private static final Set<String> STOP_PREPOSITIONS = Set.of("DE", "LA", "EL", "DEL", "LOS", "LAS", "Y");

    private final String tessdataPath;
    private final ReentrantLock tessLock = new ReentrantLock(true);

    public record ExtractedCiData(String ci, String complement, String ciWithComplement, String probableName) {}

    public BolivianCiOcrService(@Value("${ocr.tessdata.path:/usr/share/tesseract-ocr/5/tessdata}") String tessdataPath) {
        this.tessdataPath = tessdataPath;
    }

    public boolean isTesseractReady() {
        return Files.isRegularFile(Path.of(tessdataPath, "spa.traineddata"));
    }

    /**
     * Extracción OCR optimizada: ejecuta primero PSM 11 (texto disperso, ideal para carnets y rápido
     * incluso en fondos con ruido) y solo corre una segunda pasada con PSM 6 si hace falta y hubo margen de tiempo.
     */
    public String extractText(BufferedImage rawImage, BufferedImage enhancedImage) {
        return extractText(rawImage, enhancedImage, true);
    }

    public String extractTextFast(BufferedImage rawImage, BufferedImage enhancedImage) {
        return extractText(rawImage, enhancedImage, false);
    }

    private String extractText(BufferedImage rawImage, BufferedImage enhancedImage, boolean allowSecondPass) {
        long t0 = System.nanoTime();
        StringBuilder combined = new StringBuilder();

        String enhancedText = runOcrSingle(enhancedImage, 11);
        if (!enhancedText.isBlank()) {
            combined.append(enhancedText);
        }

        long firstPassMs = (System.nanoTime() - t0) / 1_000_000L;
        ExtractedCiData probe = extractBolivianCiData(enhancedText, "");
        boolean hasEnoughSignal = !probe.ci().isEmpty() && !probe.probableName().isEmpty();

        if (rawImage != null && !hasEnoughSignal && firstPassMs < (allowSecondPass ? 3500L : 1800L)) {
            String rawText = runOcrSingle(rawImage, 6);
            if (!rawText.isBlank()) {
                if (combined.length() > 0) {
                    combined.append('\n');
                }
                combined.append(rawText);
            }
        }

        return combined.toString().trim();
    }

    private String runOcrSingle(BufferedImage image, int psm) {
        if (image == null) {
            return "";
        }
        boolean acquired = false;
        try {
            acquired = tessLock.tryLock(6, TimeUnit.SECONDS);
            if (!acquired) {
                log.warn("Timeout esperando lock de Tess4J; omitiendo pasada OCR secundaria.");
                return "";
            }
            try {
                Tesseract tesseract = new Tesseract();
                tesseract.setDatapath(tessdataPath);
                tesseract.setLanguage("spa");
                tesseract.setOcrEngineMode(1);
                tesseract.setPageSegMode(psm);
                tesseract.setVariable("user_defined_dpi", "300");
                tesseract.setVariable("tessedit_do_invert", "0");
                tesseract.setVariable("tessedit_parallelize", "0");
                String text = tesseract.doOCR(image);
                return text == null ? "" : text.trim();
            } catch (Throwable ex) {
                log.warn("Tess4J falló en memoria ({}); intentando fallback stdin.", ex.getMessage());
                return runTesseractStdinFallback(image, psm);
            }
        } catch (InterruptedException ie) {
            Thread.currentThread().interrupt();
            return "";
        } finally {
            if (acquired) {
                tessLock.unlock();
            }
        }
    }

    private String runTesseractStdinFallback(BufferedImage image, int psm) {
        Process process = null;
        try {
            ByteArrayOutputStream pngOut = new ByteArrayOutputStream();
            ImageIO.write(image, "png", pngOut);
            byte[] pngBytes = pngOut.toByteArray();

            ProcessBuilder pb = new ProcessBuilder(
                    "tesseract", "stdin", "stdout",
                    "-l", "spa",
                    "--psm", String.valueOf(psm),
                    "--dpi", "300",
                    "-c", "tessedit_do_invert=0"
            );
            pb.environment().put("OMP_THREAD_LIMIT", "1");
            pb.redirectErrorStream(false);
            process = pb.start();

            try (OutputStream os = process.getOutputStream()) {
                os.write(pngBytes);
                os.flush();
            }

            String stdout;
            try (InputStream is = process.getInputStream()) {
                stdout = new String(is.readAllBytes(), StandardCharsets.UTF_8);
            }
            boolean finished = process.waitFor(6, TimeUnit.SECONDS);
            if (!finished) {
                process.destroyForcibly();
                return "";
            }
            return process.exitValue() == 0 ? stdout.trim() : "";
        } catch (Exception ex) {
            if (process != null) {
                process.destroyForcibly();
            }
            log.debug("Fallback tesseract stdin no disponible: {}", ex.getMessage());
            return "";
        }
    }

    public String decodeQrOrBarcode(BufferedImage image) {
        if (image == null) {
            return "";
        }
        long startNanos = System.nanoTime();
        // 1. Orientación natural 0° (rápida + tryHarder)
        String decoded = tryDecodeZxing(image, false);
        if (!decoded.isEmpty()) {
            return decoded;
        }
        decoded = tryDecodeZxing(image, true);
        if (!decoded.isEmpty()) {
            return decoded;
        }

        // 2. Rotación 180° (CI girado al revés)
        if ((System.nanoTime() - startNanos) / 1_000_000L < 500L) {
            BufferedImage rot90 = rotate90(image);
            BufferedImage rot180 = rotate90(rot90);
            decoded = tryDecodeZxing(rot180, false);
            if (!decoded.isEmpty()) {
                return decoded;
            }
            // 3. Orientaciones verticales 90° y 270° solo si hay margen rápido
            if ((System.nanoTime() - startNanos) / 1_000_000L < 700L) {
                decoded = tryDecodeZxing(rot90, false);
                if (!decoded.isEmpty()) {
                    return decoded;
                }
                BufferedImage rot270 = rotate90(rot180);
                decoded = tryDecodeZxing(rot270, false);
                if (!decoded.isEmpty()) {
                    return decoded;
                }
            }
        }
        return "";
    }

    private String tryDecodeZxing(BufferedImage image, boolean tryHarder) {
        Map<DecodeHintType, Object> hints = new EnumMap<>(DecodeHintType.class);
        if (tryHarder) {
            hints.put(DecodeHintType.TRY_HARDER, Boolean.TRUE);
        }
        hints.put(DecodeHintType.POSSIBLE_FORMATS, List.of(
                BarcodeFormat.QR_CODE,
                BarcodeFormat.PDF_417,
                BarcodeFormat.CODE_128
        ));

        MultiFormatReader reader = new MultiFormatReader();
        reader.setHints(hints);
        LuminanceSource source = new BufferedImageLuminanceSource(image);

        try {
            Result result = reader.decodeWithState(new BinaryBitmap(new HybridBinarizer(source)));
            return result != null && result.getText() != null ? result.getText().trim() : "";
        } catch (NotFoundException ignored) {
            if (!tryHarder) {
                return "";
            }
            reader.reset();
            try {
                Result result = reader.decodeWithState(new BinaryBitmap(new GlobalHistogramBinarizer(source)));
                return result != null && result.getText() != null ? result.getText().trim() : "";
            } catch (NotFoundException ignoredAgain) {
                return "";
            }
        } catch (Throwable ex) {
            return "";
        }
    }

    private BufferedImage rotate90(BufferedImage src) {
        int w = src.getWidth();
        int h = src.getHeight();
        int type = src.getType() == 0 ? BufferedImage.TYPE_3BYTE_BGR : src.getType();
        BufferedImage dest = new BufferedImage(h, w, type);
        Graphics2D g = dest.createGraphics();
        try {
            g.translate((h - w) / 2.0, (w - h) / 2.0);
            g.rotate(Math.PI / 2, w / 2.0, h / 2.0);
            g.drawRenderedImage(src, null);
        } finally {
            g.dispose();
        }
        return dest;
    }

    public ExtractedCiData extractBolivianCiData(String ocrText, String qrText) {
        String combined = ((ocrText == null ? "" : ocrText) + "\n" + (qrText == null ? "" : qrText)).trim();
        String ci = "";
        String complement = "";

        if (!combined.isEmpty()) {
            String normalizedUpper = stripAccents(combined).toUpperCase(Locale.ROOT);
            String withoutDates = DATE_PATTERN.matcher(normalizedUpper).replaceAll(" ");

            Matcher labeled = LABELED_CI_PATTERN.matcher(withoutDates);
            if (labeled.find()) {
                ci = labeled.group(1);
                complement = labeled.group(2) != null ? labeled.group(2).toUpperCase(Locale.ROOT) : "";
            } else {
                Matcher generic = GENERIC_CI_PATTERN.matcher(withoutDates);
                if (generic.find()) {
                    ci = generic.group(1);
                    complement = generic.group(2) != null ? generic.group(2).toUpperCase(Locale.ROOT) : "";
                }
            }
        }

        String probableName = extractProbableName(ocrText == null ? "" : ocrText);
        String ciWithComp = !ci.isEmpty() && !complement.isEmpty() ? ci + "-" + complement : ci;
        return new ExtractedCiData(ci, complement, ciWithComp, probableName);
    }

    public boolean hasBolivianAnchors(String combinedOcrText, String qrText) {
        if (qrText != null && !qrText.isBlank()) {
            return true;
        }
        if (combinedOcrText == null || combinedOcrText.isBlank()) {
            return false;
        }
        String normalized = stripAccents(combinedOcrText).toUpperCase(Locale.ROOT);
        String[] words = normalized.split("[^A-Z0-9]+");
        for (String rawWord : words) {
            if (rawWord.length() < 5) {
                continue;
            }
            String word = normalizeAlphaLookalikes(rawWord);
            if (ANCHOR_TOKENS.contains(word)) {
                return true;
            }
            for (String anchor : ANCHOR_TOKENS) {
                if (Math.abs(word.length() - anchor.length()) <= 1 && levenshtein(word, anchor) <= 1) {
                    return true;
                }
            }
        }
        return false;
    }

    public boolean matchesExpectedCi(String ciExpected, String combinedOcrText, String qrText) {
        String expectedDigits = extractNumericPrefix(ciExpected);
        if (expectedDigits.length() < 6) {
            return false;
        }

        if (qrText != null && !qrText.isBlank()) {
            Set<String> qrCis = extractAllCandidateCis(qrText);
            if (!qrCis.isEmpty()) {
                return qrCis.contains(expectedDigits);
            }
        }

        if (combinedOcrText == null || combinedOcrText.isBlank()) {
            return false;
        }

        Set<String> ocrCis = extractAllCandidateCis(combinedOcrText);
        if (ocrCis.contains(expectedDigits)) {
            return true;
        }

        // Búsqueda con normalización de confusiones comunes de OCR (O->0, I/L->1, S->5, B->8)
        String normalized = stripAccents(combinedOcrText).toUpperCase(Locale.ROOT);
        String withoutDates = DATE_PATTERN.matcher(normalized).replaceAll(" ");
        for (String token : withoutDates.split("[^A-Z0-9]+")) {
            if (token.length() < 6 || token.length() > 11) {
                continue;
            }
            long digitCount = token.chars().filter(Character::isDigit).count();
            if (digitCount < 4) {
                continue;
            }
            String mapped = token
                    .replace('O', '0')
                    .replace('Q', '0')
                    .replace('I', '1')
                    .replace('L', '1')
                    .replace('S', '5')
                    .replace('B', '8')
                    .replace('Z', '2');
            if (mapped.contains(expectedDigits)) {
                return true;
            }
        }

        return false;
    }

    public boolean matchesExpectedName(String expectedName, String combinedOcrText, String qrText) {
        if (expectedName == null || expectedName.isBlank()) {
            return false;
        }
        String combinedSource = stripAccents((combinedOcrText == null ? "" : combinedOcrText) + " " + (qrText == null ? "" : qrText))
                .toUpperCase(Locale.ROOT);
        if (combinedSource.isBlank()) {
            return false;
        }

        List<String> ocrWords = new ArrayList<>();
        for (String token : combinedSource.split("[^A-Z]+")) {
            if (token.length() >= 2) {
                ocrWords.add(token);
            }
        }
        if (ocrWords.isEmpty()) {
            return false;
        }

        String[] rawExpected = stripAccents(expectedName).toUpperCase(Locale.ROOT).split("[^A-Z]+");
        List<String> coreExpected = new ArrayList<>();
        for (String w : rawExpected) {
            if (w.length() >= 2 && !STOP_PREPOSITIONS.contains(w)) {
                coreExpected.add(w);
            }
        }
        if (coreExpected.isEmpty()) {
            for (String w : rawExpected) {
                if (w.length() >= 2) {
                    coreExpected.add(w);
                }
            }
        }
        if (coreExpected.isEmpty()) {
            return false;
        }

        int matchedCount = 0;
        for (String target : coreExpected) {
            double bestSim = 0.0;
            for (String candidate : ocrWords) {
                if (candidate.equals(target)) {
                    bestSim = 1.0;
                    break;
                }
                int maxLen = Math.max(target.length(), candidate.length());
                if (maxLen > 0) {
                    double sim = 1.0 - ((double) levenshtein(target, candidate) / maxLen);
                    if (sim > bestSim) {
                        bestSim = sim;
                    }
                }
            }
            if (bestSim >= 0.70) {
                matchedCount++;
            }
        }

        int requiredMatches = coreExpected.size() == 1
                ? 1
                : Math.max(2, (int) Math.ceil(coreExpected.size() * 0.5));
        return matchedCount >= Math.min(coreExpected.size(), requiredMatches);
    }

    public boolean isNotExpired(String combinedOcrText) {
        if (combinedOcrText == null || combinedOcrText.isBlank()) {
            return true;
        }
        String normalized = stripAccents(combinedOcrText).toUpperCase(Locale.ROOT);
        Matcher matcher = EXPIRATION_PATTERN.matcher(normalized);
        LocalDate today = LocalDate.now(BOLIVIA_ZONE);

        while (matcher.find()) {
            LocalDate parsed = tryParseDate(matcher.group(1));
            if (parsed != null && parsed.isBefore(today)) {
                return false;
            }
        }
        return true;
    }

    private Set<String> extractAllCandidateCis(String text) {
        Set<String> cis = new LinkedHashSet<>();
        String normalized = stripAccents(text).toUpperCase(Locale.ROOT);
        String withoutDates = DATE_PATTERN.matcher(normalized).replaceAll(" ");
        Matcher m = GENERIC_CI_PATTERN.matcher(withoutDates);
        while (m.find()) {
            cis.add(m.group(1));
        }
        return cis;
    }

    private String extractNumericPrefix(String ci) {
        if (ci == null) {
            return "";
        }
        String clean = ci.trim().toUpperCase(Locale.ROOT);
        int dash = clean.indexOf('-');
        String left = dash > 0 ? clean.substring(0, dash) : clean;
        return left.replaceAll("[^0-9]", "");
    }

    private String extractProbableName(String ocrText) {
        if (ocrText == null || ocrText.isBlank()) {
            return "";
        }
        String[] lines = ocrText.split("\\r\\n|\\r|\\n");
        for (String rawLine : lines) {
            String line = rawLine.trim().replaceAll("\\s+", " ");
            if (line.isEmpty()) {
                continue;
            }
            String upper = stripAccents(line).toUpperCase(Locale.ROOT);
            if (upper.matches("^(?:NOMBRES?|APELLIDOS?)\\s*[:\\-]\\s*(.+)$")) {
                line = line.replaceFirst("^(?i)(?:NOMBRES?|APELLIDOS?)\\s*[:\\-]\\s*", "").trim();
            }
            if (line.matches(".*[0-9@#$%*/\\\\].*")) {
                continue;
            }
            String clean = line.replaceAll("[^\\p{L}\\s'\\-]", "").trim();
            String[] words = clean.split("\\s+");
            if (words.length < 2 || words.length > 6) {
                continue;
            }
            boolean boilerplate = false;
            for (String w : words) {
                if (BOILERPLATE_WORDS.contains(stripAccents(w).toUpperCase(Locale.ROOT))) {
                    boilerplate = true;
                    break;
                }
            }
            if (boilerplate) {
                continue;
            }
            return toTitleCase(clean);
        }
        return "";
    }

    private LocalDate tryParseDate(String raw) {
        String normalized = raw.replace('.', '/').replace('-', '/');
        List<DateTimeFormatter> formatters = List.of(
                DateTimeFormatter.ofPattern("d/M/yyyy"),
                DateTimeFormatter.ofPattern("yyyy/M/d")
        );
        for (DateTimeFormatter fmt : formatters) {
            try {
                return LocalDate.parse(normalized, fmt);
            } catch (DateTimeParseException ignored) {
            }
        }
        return null;
    }

    private String stripAccents(String input) {
        String decomposed = Normalizer.normalize(input, Normalizer.Form.NFD);
        return decomposed.replaceAll("\\p{M}+", "");
    }

    private String normalizeAlphaLookalikes(String token) {
        return token.replace('0', 'O').replace('1', 'I').replace('5', 'S');
    }

    private int levenshtein(String a, String b) {
        int[] prev = new int[b.length() + 1];
        int[] curr = new int[b.length() + 1];
        for (int j = 0; j <= b.length(); j++) {
            prev[j] = j;
        }
        for (int i = 1; i <= a.length(); i++) {
            curr[0] = i;
            for (int j = 1; j <= b.length(); j++) {
                int cost = a.charAt(i - 1) == b.charAt(j - 1) ? 0 : 1;
                curr[j] = Math.min(Math.min(curr[j - 1] + 1, prev[j] + 1), prev[j - 1] + cost);
            }
            int[] tmp = prev;
            prev = curr;
            curr = tmp;
        }
        return prev[b.length()];
    }

    private String toTitleCase(String input) {
        String[] parts = input.toLowerCase(Locale.ROOT).split("\\s+");
        StringBuilder sb = new StringBuilder();
        for (int i = 0; i < parts.length; i++) {
            String p = parts[i];
            if (p.isEmpty()) continue;
            if (sb.length() > 0) sb.append(' ');
            sb.append(Character.toUpperCase(p.charAt(0))).append(p.substring(1));
        }
        return sb.toString();
    }
}
