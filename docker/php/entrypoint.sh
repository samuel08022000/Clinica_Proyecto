#!/usr/bin/env bash
set -euo pipefail

cd /var/www/html

# Asegurar que nunca quede un archivo hot obsoleto rompiendo los estilos compilados
rm -f /var/www/html/public/hot

# Asegurar estructura escribible de storage, cache y datos persistentes SQLite
mkdir -p \
    /var/www/data \
    /var/www/html/storage/app/public \
    /var/www/html/storage/framework/cache/data \
    /var/www/html/storage/framework/sessions \
    /var/www/html/storage/framework/testing \
    /var/www/html/storage/framework/views \
    /var/www/html/storage/logs \
    /var/www/html/bootstrap/cache

SQLITE_FILE="${DB_DATABASE:-/var/www/data/database.sqlite}"
if [ ! -f "$SQLITE_FILE" ]; then
    touch "$SQLITE_FILE"
fi

# Generar y persistir APP_KEY automáticamente si no fue definida por entorno
KEY_FILE="/var/www/data/.app_key"
if [ -z "${APP_KEY:-}" ]; then
    if [ ! -s "$KEY_FILE" ]; then
        php -r "echo 'base64:' . base64_encode(random_bytes(32));" > "$KEY_FILE"
        chmod 600 "$KEY_FILE"
    fi
    APP_KEY="$(cat "$KEY_FILE")"
    export APP_KEY
    # Persistir también en .env mínimo para que `docker compose exec app php artisan ...` herede la misma APP_KEY
    printf 'APP_KEY=%s\n' "$APP_KEY" > /var/www/html/.env
    chown www-data:www-data /var/www/html/.env
    chmod 640 /var/www/html/.env
fi

# Asegurar permisos para el usuario de Apache
chown -R www-data:www-data /var/www/data /var/www/html/storage /var/www/html/bootstrap/cache

# Crear enlace simbólico de storage público si no existe
if [ ! -L /var/www/html/public/storage ]; then
    php artisan storage:link --no-interaction >/dev/null 2>&1 || true
fi

# Limpiar caches de configuración y vistas compiladas heredadas antes de arrancar
rm -f /var/www/html/bootstrap/cache/config.php
php artisan view:clear --no-interaction >/dev/null 2>&1 || true

# Ejecutar migraciones locales de Laravel (solo contra SQLite, nunca contra PostgreSQL clínico)
php artisan migrate --force --no-interaction

# Verificar conexión y salud del esquema PostgreSQL clínico (informativo)
echo "[SEDEMED] Verificando conexión con PostgreSQL clínico..."
if php artisan clinical:check; then
    echo "[SEDEMED] Verificación clínica completada correctamente."
else
    echo "[SEDEMED] Advertencia: clinical:check reportó observaciones (revisar salida arriba)."
fi

exec "$@"
