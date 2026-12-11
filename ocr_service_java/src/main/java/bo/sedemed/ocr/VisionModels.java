package bo.sedemed.ocr;

import jakarta.annotation.PostConstruct;
import org.opencv.core.Core;
import org.opencv.core.CvType;
import org.opencv.core.Mat;
import org.opencv.core.MatOfByte;
import org.opencv.core.MatOfDouble;
import org.opencv.core.Size;
import org.opencv.imgcodecs.Imgcodecs;
import org.opencv.imgproc.CLAHE;
import org.opencv.imgproc.Imgproc;
import org.opencv.objdetect.FaceDetectorYN;
import org.opencv.objdetect.FaceRecognizerSF;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.beans.factory.annotation.Value;
import org.springframework.stereotype.Component;

import java.awt.image.BufferedImage;
import java.awt.image.DataBufferByte;
import java.nio.file.Files;
import java.nio.file.Path;

@Component
public class VisionModels {

    private static final Logger log = LoggerFactory.getLogger(VisionModels.class);
    private static final int MAX_FACE_DIM = 960;
    private static final int MAX_OCR_WIDTH = 960;
    private static final int MIN_OCR_WIDTH = 720;

    private final String yunetModelPath;
    private final String sfaceModelPath;
    private final double minSharpness;
    private final double faceCosineThreshold;
    private final Object dnnLock = new Object();

    private FaceDetectorYN faceDetector;
    private FaceRecognizerSF faceRecognizer;
    private volatile boolean yunetLoaded;
    private volatile boolean sfaceLoaded;

    public record FaceAnalysisResult(boolean detected, double confidence, Mat feature) implements AutoCloseable {
        @Override
        public void close() {
            if (feature != null) {
                feature.release();
            }
        }
    }

    public VisionModels(
            @Value("${ocr.models.yunet:/opt/models/face_detection_yunet_2023mar.onnx}") String yunetModelPath,
            @Value("${ocr.models.sface:/opt/models/face_recognition_sface_2021dec.onnx}") String sfaceModelPath,
            @Value("${ocr.quality.min-sharpness:30.0}") double minSharpness,
            @Value("${ocr.face.cosine-threshold:0.363}") double faceCosineThreshold
    ) {
        this.yunetModelPath = yunetModelPath;
        this.sfaceModelPath = sfaceModelPath;
        this.minSharpness = minSharpness;
        this.faceCosineThreshold = faceCosineThreshold;
    }

    @PostConstruct
    public void init() {
        try {
            if (Files.isRegularFile(Path.of(yunetModelPath))) {
                this.faceDetector = FaceDetectorYN.create(
                        yunetModelPath,
                        "",
                        new Size(320, 320),
                        0.60f,
                        0.30f,
                        10
                );
                this.yunetLoaded = this.faceDetector != null;
            } else {
                log.warn("Modelo YuNet no encontrado en {}", yunetModelPath);
            }
        } catch (Throwable ex) {
            log.error("No se pudo inicializar YuNet: {}", ex.getMessage());
            this.yunetLoaded = false;
        }

        try {
            if (Files.isRegularFile(Path.of(sfaceModelPath))) {
                this.faceRecognizer = FaceRecognizerSF.create(sfaceModelPath, "");
                this.sfaceLoaded = this.faceRecognizer != null;
            } else {
                log.warn("Modelo SFace no encontrado en {}", sfaceModelPath);
            }
        } catch (Throwable ex) {
            log.error("No se pudo inicializar SFace: {}", ex.getMessage());
            this.sfaceLoaded = false;
        }
    }

    public boolean isOpenCvLoaded() {
        return Core.VERSION != null && !Core.VERSION.isBlank();
    }

    public boolean isYunetLoaded() {
        return yunetLoaded;
    }

    public boolean isSfaceLoaded() {
        return sfaceLoaded;
    }

    public double getMinSharpness() {
        return minSharpness;
    }

    public double getFaceCosineThreshold() {
        return faceCosineThreshold;
    }

    public Mat decodeImage(byte[] bytes) {
        if (bytes == null || bytes.length == 0) {
            return null;
        }
        MatOfByte mob = new MatOfByte(bytes);
        try {
            Mat decoded = Imgcodecs.imdecode(mob, Imgcodecs.IMREAD_COLOR);
            if (decoded == null || decoded.empty()) {
                if (decoded != null) {
                    decoded.release();
                }
                return null;
            }
            return decoded;
        } finally {
            mob.release();
        }
    }

    public double computeSharpness(Mat bgr) {
        Mat gray = new Mat();
        Mat lap = new Mat();
        MatOfDouble mean = new MatOfDouble();
        MatOfDouble std = new MatOfDouble();
        try {
            Imgproc.cvtColor(bgr, gray, Imgproc.COLOR_BGR2GRAY);
            Imgproc.Laplacian(gray, lap, CvType.CV_64F);
            Core.meanStdDev(lap, mean, std);
            double[] stdVal = std.get(0, 0);
            if (stdVal == null || stdVal.length == 0) {
                return 0.0;
            }
            return Math.round(Math.pow(stdVal[0], 2) * 100.0) / 100.0;
        } finally {
            gray.release();
            lap.release();
            mean.release();
            std.release();
        }
    }

    public BufferedImage preprocessForOcr(Mat bgr) {
        Mat gray = new Mat();
        Mat scaled = new Mat();
        Mat denoised = new Mat();
        Mat enhanced = new Mat();
        try {
            Imgproc.cvtColor(bgr, gray, Imgproc.COLOR_BGR2GRAY);

            Mat working = gray;
            if (gray.cols() > MAX_OCR_WIDTH) {
                double factor = (double) MAX_OCR_WIDTH / Math.max(1, gray.cols());
                Imgproc.resize(
                        gray,
                        scaled,
                        new Size(Math.max(1, Math.round(gray.cols() * factor)), Math.max(1, Math.round(gray.rows() * factor))),
                        0,
                        0,
                        Imgproc.INTER_AREA
                );
                working = scaled;
            } else if (gray.cols() < MIN_OCR_WIDTH) {
                double factor = 900.0 / Math.max(1, gray.cols());
                Imgproc.resize(
                        gray,
                        scaled,
                        new Size(Math.max(1, Math.round(gray.cols() * factor)), Math.max(1, Math.round(gray.rows() * factor))),
                        0,
                        0,
                        Imgproc.INTER_CUBIC
                );
                working = scaled;
            }

            // Suavizar ruido de sensor antes de CLAHE para evitar artefactos que ralentizan Tesseract.
            Imgproc.GaussianBlur(working, denoised, new Size(3, 3), 0);
            CLAHE clahe = Imgproc.createCLAHE(1.6, new Size(8, 8));
            clahe.apply(denoised, enhanced);

            return matToBufferedImage(enhanced);
        } finally {
            gray.release();
            scaled.release();
            denoised.release();
            enhanced.release();
        }
    }

    public BufferedImage matToBufferedImageForOcr(Mat bgr) {
        if (bgr.cols() <= MAX_OCR_WIDTH) {
            return matToBufferedImage(bgr);
        }
        double factor = (double) MAX_OCR_WIDTH / Math.max(1, bgr.cols());
        Mat scaled = new Mat();
        try {
            Imgproc.resize(
                    bgr,
                    scaled,
                    new Size(Math.max(1, Math.round(bgr.cols() * factor)), Math.max(1, Math.round(bgr.rows() * factor))),
                    0,
                    0,
                    Imgproc.INTER_AREA
            );
            return matToBufferedImage(scaled);
        } finally {
            scaled.release();
        }
    }

    public BufferedImage matToBufferedImage(Mat mat) {
        int channels = mat.channels();
        int imageType = channels == 1 ? BufferedImage.TYPE_BYTE_GRAY : BufferedImage.TYPE_3BYTE_BGR;

        Mat contiguous = mat.isContinuous() ? mat : mat.clone();
        try {
            int bufferSize = contiguous.channels() * contiguous.cols() * contiguous.rows();
            byte[] data = new byte[bufferSize];
            contiguous.get(0, 0, data);

            BufferedImage image = new BufferedImage(contiguous.cols(), contiguous.rows(), imageType);
            byte[] targetPixels = ((DataBufferByte) image.getRaster().getDataBuffer()).getData();
            System.arraycopy(data, 0, targetPixels, 0, data.length);
            return image;
        } finally {
            if (contiguous != mat) {
                contiguous.release();
            }
        }
    }

    public FaceAnalysisResult detectLargestFaceAndExtractFeature(Mat bgr, boolean extractFeature) {
        if (!yunetLoaded || bgr == null || bgr.empty()) {
            return new FaceAnalysisResult(false, 0.0, null);
        }

        Mat working = resizeForFaceDetection(bgr);
        Mat faces = new Mat();
        Mat bestRow = null;
        Mat aligned = new Mat();
        Mat rawFeature = new Mat();

        try {
            synchronized (dnnLock) {
                faceDetector.setInputSize(working.size());
                faceDetector.detect(working, faces);

                if (faces.rows() <= 0) {
                    return new FaceAnalysisResult(false, 0.0, null);
                }

                int bestIdx = 0;
                double bestArea = -1.0;
                double bestScore = 0.0;

                for (int i = 0; i < faces.rows(); i++) {
                    double[] rowData = new double[faces.cols()];
                    for (int c = 0; c < faces.cols(); c++) {
                        double[] val = faces.get(i, c);
                        rowData[c] = (val != null && val.length > 0) ? val[0] : 0.0;
                    }
                    double area = Math.max(0.0, rowData[2]) * Math.max(0.0, rowData[3]);
                    double score = faces.cols() > 14 ? rowData[14] : 0.0;
                    if (area > bestArea) {
                        bestArea = area;
                        bestIdx = i;
                        bestScore = score;
                    }
                }

                if (!extractFeature || !sfaceLoaded) {
                    return new FaceAnalysisResult(true, Math.round(bestScore * 1000.0) / 1000.0, null);
                }

                bestRow = faces.row(bestIdx);
                faceRecognizer.alignCrop(working, bestRow, aligned);
                faceRecognizer.feature(aligned, rawFeature);

                // Clonar obligatoriamente porque el buffer interno de OpenCV DNN se sobrescribe en la siguiente invocación.
                Mat clonedFeature = rawFeature.clone();
                return new FaceAnalysisResult(true, Math.round(bestScore * 1000.0) / 1000.0, clonedFeature);
            }
        } finally {
            if (bestRow != null) {
                bestRow.release();
            }
            if (working != bgr) {
                working.release();
            }
            faces.release();
            aligned.release();
            rawFeature.release();
        }
    }

    public double compareFaces(Mat featCi, Mat featSelfie) {
        if (!sfaceLoaded || featCi == null || featSelfie == null || featCi.empty() || featSelfie.empty()) {
            return 0.0;
        }
        synchronized (dnnLock) {
            return faceRecognizer.match(featCi, featSelfie, FaceRecognizerSF.FR_COSINE);
        }
    }

    public int cosineToPercentage(double cosine) {
        if (cosine <= 0.0) {
            return 0;
        }
        if (cosine < faceCosineThreshold) {
            return (int) Math.max(0, Math.min(69, Math.round((cosine / Math.max(0.01, faceCosineThreshold)) * 69.0)));
        }
        double span = Math.max(0.05, 0.75 - faceCosineThreshold);
        int pct = 70 + (int) Math.round(((cosine - faceCosineThreshold) / span) * 29.0);
        return Math.max(70, Math.min(99, pct));
    }

    private Mat resizeForFaceDetection(Mat bgr) {
        int maxSide = Math.max(bgr.cols(), bgr.rows());
        if (maxSide <= MAX_FACE_DIM) {
            return bgr;
        }
        double scale = (double) MAX_FACE_DIM / maxSide;
        Mat resized = new Mat();
        Imgproc.resize(
                bgr,
                resized,
                new Size(Math.max(1, Math.round(bgr.cols() * scale)), Math.max(1, Math.round(bgr.rows() * scale))),
                0,
                0,
                Imgproc.INTER_AREA
        );
        return resized;
    }
}
