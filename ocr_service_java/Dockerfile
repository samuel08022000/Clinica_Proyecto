# syntax=docker/dockerfile:1

# ==============================================================================
# Stage 1: Compilación Maven (Java 21 + OpenCV + Tess4J + ZXing)
# ==============================================================================
FROM maven:3.9-eclipse-temurin-21 AS build

WORKDIR /workspace
COPY pom.xml ./
RUN mvn dependency:go-offline -B

COPY src ./src
RUN mvn clean package -DskipTests -B

# ==============================================================================
# Stage 2: Runtime ligero con Tesseract 5 (spa) + modelos ONNX YuNet / SFace
# ==============================================================================
FROM eclipse-temurin:21-jre-noble AS runtime

ENV TZ=America/La_Paz \
    JNA_LIBRARY_PATH=/usr/lib/x86_64-linux-gnu \
    TESSDATA_PREFIX=/usr/share/tesseract-ocr/5/tessdata

RUN apt-get update && apt-get install -y --no-install-recommends \
        curl \
        ca-certificates \
        tesseract-ocr \
        tesseract-ocr-spa \
        libtesseract-dev \
        libleptonica-dev \
        libgomp1 \
        libglib2.0-0 \
        libsm6 \
        libxext6 \
        libxrender1 \
        libgl1 \
    && rm -rf /var/lib/apt/lists/*

# Descargar modelos oficiales OpenCV Zoo (YuNet + SFace) verificando que no sean punteros LFS vacíos
RUN mkdir -p /opt/models \
    && curl -fL --retry 3 -o /opt/models/face_detection_yunet_2023mar.onnx \
       https://huggingface.co/opencv/face_detection_yunet/resolve/main/face_detection_yunet_2023mar.onnx \
    && test $(stat -c%s /opt/models/face_detection_yunet_2023mar.onnx) -gt 100000 \
    && curl -fL --retry 3 -o /opt/models/face_recognition_sface_2021dec.onnx \
       https://huggingface.co/opencv/face_recognition_sface/resolve/main/face_recognition_sface_2021dec.onnx \
    && test $(stat -c%s /opt/models/face_recognition_sface_2021dec.onnx) -gt 10000000

RUN groupadd -r appgroup && useradd -r -g appgroup -d /app -s /sbin/nologin appuser

WORKDIR /app
COPY --from=build /workspace/target/ocr-service-1.0.0.jar /app/app.jar
RUN chown -R appuser:appgroup /app /opt/models

USER appuser

ENV OMP_THREAD_LIMIT=1

EXPOSE 8081

HEALTHCHECK --interval=15s --timeout=5s --start-period=25s --retries=5 \
    CMD curl -fsS http://127.0.0.1:8081/health || exit 1

ENTRYPOINT ["java", "-Xmx512m", "-jar", "/app/app.jar"]
