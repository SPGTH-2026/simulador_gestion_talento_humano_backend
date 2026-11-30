# Simulador de Gestión de Talento Humano — Backend

API REST en Laravel 13 del simulador de procesos de gestión de talento humano del SENA. La consume el
frontend (repositorio `simulador-gestion-talento-humano-frontend`, aparte).

## Qué hace

Gestiona el ciclo completo de una convocatoria:

| Módulo | Qué cubre |
|---|---|
| Acceso | Registro, verificación por código (OTP), recuperación de contraseña, login con Google, sesión por cookie (Sanctum) |
| Convocatorias | Creación, publicación, ventana de postulación, cierre automático de las vencidas |
| Postulaciones | Datos personales, documentos y habilidades, envío, retiro y reapertura |
| Evaluación | Evaluación documental por checklist, rondas de corrección y revisión |
| Selección | Preselección, configuración de actividades, citaciones, notas, ranking, finalistas, decisiones y publicación de resultados |
| Transversal | Notificaciones, fichas, usuarios y permisos por rol, almacenamiento de archivos, textos legales |

Roles: `super_admin`, `instructor`, `aprendiz` (con subroles: general, evaluador, seleccionador, gestor de
convocatorias, revisor documental) y `aspirante`. Los permisos están en `config/` y se aplican en las rutas.

## Puesta en marcha local

Requisitos: **PHP 8.3+**, **Composer** y **MySQL** (no se usa SQLite).

```bash
composer install
cp .env.example .env
php artisan key:generate
# crea antes la base bd_spgth en MySQL
php artisan migrate --seed
php artisan serve        # http://localhost:8000
```

Usa siempre `localhost`, nunca `127.0.0.1`: las cookies distinguen el host. Las variables que hay que
ajustar están comentadas en `.env.example` (base de datos, correo, `FRONTEND_URL`, Google, `CRON_TOKEN`).

### Cuentas de prueba

`migrate --seed` crea una cuenta por rol (`admin@test.com`, `instructor@test.com`, `general@test.com`,
`evaluador@test.com`, `seleccionador@test.com`, `gestor@test.com`, `aspirante@test.com`), con el correo ya
verificado. La contraseña sale de `SEED_PASSWORD`; si no la defines, se genera y se muestra **una sola
vez** en la consola. No hay contraseñas fijas en el código.

## Pruebas

```bash
php artisan test
```

Usan una base aparte, `bd_spgth_testing` (la fija `phpunit.xml`), que **debe existir** antes de correrlas:

```sql
CREATE DATABASE bd_spgth_testing CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

No ejecutes dos tandas a la vez contra la misma base de pruebas.

## Estructura

```
app/Http/Controllers/Api/   controladores por módulo
app/Services/               reglas de negocio: Seleccion, Evaluacion, Citaciones, Notificaciones, Correcciones…
app/Models/  app/Enums/     modelos y catálogos
routes/api.php              rutas de la API (todas bajo /api)
database/migrations/        esquema; seeders/ datos de arranque y de demostración
tests/Feature/              pruebas de comportamiento
docker/  Dockerfile         imagen para el despliegue
.github/workflows/          cierre diario de convocatorias vencidas
```

## Despliegue

- **Producción:** imagen Docker en Render (plan gratuito, sin consola), base de datos en Supabase
  (PostgreSQL) y frontend en Vercel. Al arrancar, `docker/entrypoint.sh` aplica las migraciones.
- **Tareas programadas:** el plan gratuito no tiene cron, así que el workflow
  `cerrar-convocatorias.yml` llama cada día a `POST /api/tareas/cerrar-vencidas` con el secreto
  `CRON_TOKEN`. En local basta con `php artisan schedule:work`.
- **Ramas:** se trabaja en ramas propias y se integra en `develop`; subir a `develop` solo genera una
  vista previa, y producción se promueve a mano.

## Pila

PHP ^8.3 · Laravel ^13.17 · Sanctum ^4 · Socialite ^5.31 · PHPUnit ^12.5 · MySQL en local, PostgreSQL en
producción.
