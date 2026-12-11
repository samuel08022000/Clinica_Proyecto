# Guía Docker Portable — SEDEMED

Con esta configuración el proyecto corre completo (**Laravel 13 + PHP 8.5 + Apache + Vite compilado + PostgreSQL 16**) dentro de Docker.  
Tu amigo **no necesita instalar PHP, Composer, Node.js ni PostgreSQL** en su computadora.

---

## 1. Requisitos en la compu de tu amigo

- Tener instalado y abierto **Docker Desktop** (Windows/Mac) o Docker Engine + Compose (Linux).
- Conexión a internet la primera vez que construye la imagen (`docker compose up -d --build`).

---

## 2. Cómo pasarle el proyecto

### Opción A: Por GitHub + archivo de datos aparte (Recomendada)

1. Sube el proyecto normalmente a GitHub.  
   *(El archivo de respaldo `docker/postgres/seed/clinica_dump.sql` está en `.gitignore` para no subir datos ni usuarios reales al repositorio.)*
2. Si quieres que tu amigo tenga exactamente **tus médicos, especialidades, horarios y usuarios actuales**, pásale aparte (por WhatsApp, Drive o Telegram) únicamente el archivo:
   ```text
   docker/postgres/seed/clinica_dump.sql
   ```
3. Tu amigo clona el repositorio y coloca ese archivo en la misma carpeta:
   ```text
   docker/postgres/seed/clinica_dump.sql
   ```

> **¿Y si no le pasas `clinica_dump.sql`?**  
> Igual funciona sin errores: al arrancar por primera vez, PostgreSQL instala automáticamente el esquema clínico completo y limpio (`B9 → V21`). Luego él solo crea su primer administrador con:
> ```bash
> docker compose exec app php artisan clinical:bootstrap-admin
> ```

### Opción B: Refrescar el respaldo antes de pasárselo

Si agregaste nuevos médicos, horarios o citas en tu entorno local (`compose.clinical.yml`) y quieres actualizar `clinica_dump.sql`, ejecuta en PowerShell desde la raíz del proyecto:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File scripts\clinical\Export-DockerSeed.ps1
```

---

## 3. Cómo levantarlo (en la compu de tu amigo)

Abrir una terminal dentro de la carpeta del proyecto y ejecutar:

```bash
docker compose up -d --build
```

Esperar a que termine de construir y abrir en el navegador:

- **Aplicación web:** `http://localhost:8000`
- **Healthcheck:** `http://localhost:8000/up`
- **PostgreSQL 16 (opcional para DBeaver):** `127.0.0.1:5434`  
  - Base de datos: `clinica_laravel`  
  - Usuario app: `clinica_app` / Contraseña por defecto: `clinica_app_local_2026`

> **Si el puerto `8000` ya está ocupado en su PC:**  
> Copiar `.env.docker.example` a `.env` en la raíz del proyecto y cambiar `APP_PORT=8080` y `APP_URL=http://localhost:8080`. Luego ejecutar `docker compose up -d`.

---

## 4. Comandos útiles

```bash
# Ver estado de los contenedores
docker compose ps

# Ver logs de la aplicación o base de datos
docker compose logs -f app
docker compose logs -f db

# Verificar conexión y salud del esquema PostgreSQL clínico
docker compose exec app php artisan clinical:check

# Detener los contenedores (conservando todos los datos)
docker compose down

# Reiniciar la base de datos desde cero (borra el volumen Docker y recarga clinica_dump.sql o esquema limpio)
docker compose down -v
docker compose up -d --build
```

---

## 5. Notas importantes de seguridad y convivencia

- **No toca tu base local actual:** este `docker-compose.yml` usa su propio proyecto (`sedemed-docker`), su propio puerto PostgreSQL (`5434`) y volúmenes independientes (`sedemed_pg16_data`, `sedemed_sqlite_data`, `sedemed_storage_data`). Tu entorno habitual en `compose.clinical.yml` (`127.0.0.1:35443`) permanece intacto.
- **Correos en modo seguro:** por defecto `MAIL_MAILER=log` para evitar envíos reales de correo durante pruebas o demos. El scheduler tampoco arranca automáticamente (se puede iniciar opcionalmente con `docker compose --profile scheduler up -d`).
