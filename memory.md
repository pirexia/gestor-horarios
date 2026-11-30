# memory.md — Estado del proyecto

> Se actualiza tras cada hito y al cerrar cada sesión (`CLAUDE.md §2`).

## Estado actual (2026-11-30)

- **Pasos 0.1 a 0.4 completados y mezclados en `develop`** (PR #1 a #5). **0.5 implementado en `feature/FRONT-esqueleto-frontend`, commiteado (`8a2fad6`), pendiente de `doc-reviewer` y PR.** El 0.4 se mezcló **sin CI** (no existe hasta el 0.6): verificado en local con Pest 14/14, Pint, Larastan nivel 6 y hook 105/105.
- API en `apps/api` (Laravel 13.44, PHP 8.4): `GET /api/health`, autodescubrimiento de módulos, OpenAPI a mano. `compose.yaml` con postgres, redis, mailpit, api (8010) y web (5183); el worker, en el perfil `worker`. `laravel-boost` conectado.
- Decisiones del 0.4 en `docs/adr/ADR-001-estructura-de-la-api.md`.

## Trabajo en curso

**Paso 0.5** (rama `feature/FRONT-esqueleto-frontend`, 2026-11-30): código y documentación hechos, verificados en local (vue-tsc, ESLint, lint:i18n, Vitest 10/10, E2E simulado 3/3, E2E real 1/1 y en rojo con la API parada, imagen `prod` construida). `doc-precheck` hecho (solo señaló `ARCHITECTURE.md`, que es del 0.11). Queda: `doc-reviewer`, `pr-check`, PR (confirmar con el usuario) y cierre. Pendiente menor: alinear `apps/api/.env.example` (es el del esqueleto, con valores de SQLite) con el compose. La regla de lectura se acotó en `.claude/settings.json`, pero la sesión del 2026-11-30 no la recargó: reintentar en sesión nueva.

## Siguiente paso concreto

1. Cerrar el 0.5 (revisiones y PR). Después, **paso 0.6**: CI/CD, Renovate, Trivy y protección de ramas.

## Decisiones recientes

Ver `PLAN-IMPLEMENTACION.md §0`. En 0.4 (`ADR-001`): OpenAPI a mano, un Containerfile multietapa, autodescubrimiento de módulos con módulos de prueba en `tests/Fixtures`; los ADR de aislamiento y modelo de datos pasan a ADR-002 y ADR-003. En 0.3: puertos PE + 10; el compose solo lleva infra hasta que existan los Containerfile.

## Problemas abiertos

- **Para el 0.7 (sev:media)**: aislamiento de las tablas de colas (`jobs`, `failed_jobs`), sin RLS y con `payload`/`exception` que pueden llevar datos de una organización. Detalle en el plan, paso 0.7. Pendiente también: autovacuum de `jobs` y poda programada.

- Hasta el paso 0.6 no hay protección de ramas en GitHub: el gancho `block-protected-branch.sh` es la única barrera, y solo en local.
- Valores del XIX Convenio TIC y del perfil de Portugal pendientes de validación jurídica [PVJ].
- El token *fine-grained* tiene acceso a **todos** los repositorios: conviene restringirlo a los necesarios (mínimo privilegio, ISO 27001 A.8.2).
