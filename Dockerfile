# syntax=docker/dockerfile:1

# ==============================================================================
# Stage 1: Compilación de activos frontend (Vite + Tailwind CSS v4)
# ==============================================================================
FROM node:22-alpine AS assets

WORKDIR /build

COPY frontend_clinica/package.json frontend_clinica/package-lock.json ./
RUN npm ci --no-audit --no-fund

COPY frontend_clinica/vite.config.js ./
COPY frontend_clinica/resources ./resources
COPY frontend_clinica/public ./public

RUN npm run build && rm -f public/hot

# ==============================================================================
# Stage 2: Runtime PHP 8.5 + Apache para Laravel 13 (SEDEMED)
# ==============================================================================
FROM php:8.5-apache AS runtime

ENV TZ=America/La_Paz \
    APACHE_DOCUMENT_ROOT=/var/www/html/public \
    COMPOSER_ALLOW_SUPERUSER=1

RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        git \
        unzip \
        tzdata \
        libpq-dev \
        libzip-dev \
        libpng-dev \
        libjpeg62-turbo-dev \
        libfreetype6-dev \
        libicu-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        pdo_pgsql \
        gd \
        zip \
        intl \
        bcmath \
    && php -r "foreach (['pdo_pgsql','pdo_sqlite','gd','mbstring','xml','dom','openssl','fileinfo','zip','intl','bcmath'] as \$e) { if (!extension_loaded(\$e)) { fwrite(STDERR, \"Missing ext: \$e\n\"); exit(1); } }" \
    && ln -snf "/usr/share/zoneinfo/${TZ}" /etc/localtime \
    && echo "${TZ}" > /etc/timezone \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY docker/apache/000-default.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php/php.ini /usr/local/etc/php/conf.d/99-sedemed.ini

WORKDIR /var/www/html

# Instalar dependencias PHP primero para aprovechar cache de capas
COPY frontend_clinica/composer.json frontend_clinica/composer.lock ./
RUN composer install \
        --no-dev \
        --prefer-dist \
        --no-interaction \
        --no-progress \
        --no-scripts

# Copiar código fuente de la aplicación y activos compilados por Vite
COPY frontend_clinica/ ./
COPY --from=assets /build/public/build ./public/build

RUN rm -f public/hot bootstrap/cache/config.php \
    && mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache /var/www/data \
    && composer dump-autoload --optimize --no-dev \
    && php artisan package:discover --ansi \
    && chown -R www-data:www-data storage bootstrap/cache /var/www/data

COPY docker/php/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/entrypoint.sh && chmod +x /usr/local/bin/entrypoint.sh

EXPOSE 80

HEALTHCHECK --interval=15s --timeout=5s --start-period=20s --retries=5 \
    CMD curl -fsS http://127.0.0.1/up >/dev/null || exit 1

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["apache2-foreground"]
