package bo.sedemed.ocr;

import jakarta.servlet.FilterChain;
import jakarta.servlet.ServletException;
import jakarta.servlet.http.HttpServletRequest;
import jakarta.servlet.http.HttpServletResponse;
import org.springframework.beans.factory.annotation.Value;
import org.springframework.http.MediaType;
import org.springframework.stereotype.Component;
import org.springframework.web.filter.OncePerRequestFilter;

import java.io.IOException;
import java.nio.charset.StandardCharsets;
import java.security.MessageDigest;

@Component
public class ApiKeyFilter extends OncePerRequestFilter {

    private final byte[] expectedKeyBytes;

    public ApiKeyFilter(@Value("${ci.ocr.service-key:}") String configuredKey) {
        String trimmed = configuredKey == null ? "" : configuredKey.trim();
        this.expectedKeyBytes = trimmed.getBytes(StandardCharsets.UTF_8);
    }

    @Override
    protected boolean shouldNotFilter(HttpServletRequest request) {
        String path = request.getRequestURI();
        return "/health".equals(path) || !path.startsWith("/api/");
    }

    @Override
    protected void doFilterInternal(
            HttpServletRequest request,
            HttpServletResponse response,
            FilterChain filterChain
    ) throws ServletException, IOException {
        if (expectedKeyBytes.length == 0) {
            filterChain.doFilter(request, response);
            return;
        }

        String header = request.getHeader("X-OCR-Service-Key");
        byte[] provided = header == null ? new byte[0] : header.trim().getBytes(StandardCharsets.UTF_8);

        if (!MessageDigest.isEqual(expectedKeyBytes, provided)) {
            response.setStatus(HttpServletResponse.SC_UNAUTHORIZED);
            response.setContentType(MediaType.APPLICATION_JSON_VALUE);
            response.setCharacterEncoding(StandardCharsets.UTF_8.name());
            response.getWriter().write("{\"ok\":false,\"error\":\"UNAUTHORIZED\",\"message\":\"Clave interna de microservicio no válida.\"}");
            return;
        }

        filterChain.doFilter(request, response);
    }
}
