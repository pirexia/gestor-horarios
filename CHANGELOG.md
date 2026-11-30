# Changelog

Formato basado en [Keep a Changelog](https://keepachangelog.com/es-ES/1.1.0/). Una entrada por paso del plan mientras no haya versiones publicadas.

## [Sin publicar]

### Paso 0.4 · Esqueleto de la API (2026-11-30)
- Laravel 13 en `apps/api` con Pest 5, Larastan (nivel 6), Pint y Laravel Boost; sin el modelo `User` ni Vite del esqueleto.
- `ModuleLoader` con `modules:cache` y `modules:clear` (parte de `optimize`); probado con módulos de `tests/Fixtures`.
- `GET /api/health`: 200 `{"status":"ok"}` o 503 sin detalle (D-34).
- OpenAPI a mano (`openapi.yaml` y `openapi/paths/`) y `OpenApiTest` que la mantiene sincronizada con las rutas.
- `infra/containers/api/Containerfile` multietapa (`dev` y `prod`); `api` y `worker` (perfil `worker`) en el compose.
- ADR-001 (estructura de la API). Los ADR de aislamiento y modelo de datos pasan a ADR-002 y ADR-003.
- Base `horarios_test` forzada en `phpunit.xml` para no tocar la de desarrollo.

### Paso 0.3 · Entorno de desarrollo (2026-11-30)
- `compose.yaml` con PostgreSQL 18, Redis 8 y Mailpit; red externa `horarios-net` y prefijo `horarios-`.
- Puertos propios (PE + 10) en 127.0.0.1: 5442, 6389, 8035 y 1035.
- `.env.example` y `SYSADMIN.md` (puesta en marcha, puertos, operación).
- api y worker pasan al 0.4 y web al 0.5; el simulador OIDC nace en un paso por fijar antes del 1.4.
- Volúmenes con nombre fijo `horarios-postgres-data` y `horarios-redis-data` (D-28).

### Paso 0.2 · Configuración de Claude Code (2026-11-30)
- `CLAUDE.md` v0.2.0 completo (12 KB).
- `.claude/settings.json` con permisos y ganchos; `block-protected-branch.sh` con su test y `format-on-edit.sh`.
- 13 agentes (los 12 de plataforma-educativa reescritos más `labor-reviewer`).
- 22 skills: 18 adaptadas y 4 nuevas (`reglas-laborales`, `entra-id`, `planificacion`, `tiempo-y-turnos`).
- Plugins locales `paso-activo` y `linea-estado`; `.mcp.json` con `laravel-boost` y `playwright`.
- Plantilla de módulo, índice de ADR, métricas de agentes y guía `docs/SETUP-CLAUDE-CODE.md`.
- Plan v0.4.0: decisiones D-39 a D-41 y perfil laboral de Portugal [PVJ].

### Paso 0.1 · Repositorio en GitHub (2026-11-30)
- Repositorio público con ramas `main`, `staging` y `develop`.
- Dependabot (alertas y PR de seguridad), secret scanning con push protection y private vulnerability reporting.
- 33 etiquetas en lista cerrada; plantillas de issue y de PR.
