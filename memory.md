# memory.md — Estado del proyecto

> Se actualiza tras cada hito y al cerrar cada sesión (`CLAUDE.md §2`).

## Estado actual (2026-11-30)

- **Pasos 0.1, 0.2 y 0.3 completados y mezclados en `develop`** (PR #1, #2 y #3).
- `compose.yaml` con postgres 18.7, redis 8 y mailpit (red externa `horarios-net` 10.89.20.0/24; puertos 5442/6389/8035/1035). Contenedores `horarios-*` healthy.
- `docs/SETUP-CLAUDE-CODE.md` §6 comprobado en sesión nueva: agentes (13), test del gancho (105/105), bloqueo de commit en `develop` y `settings.local.json` ignorado. Pendientes de comprobar a mano: línea de estado, `/paso-activo` y activación de `tiempo-y-turnos`.

## Trabajo en curso

**Paso 0.4** (rama `feature/API-esqueleto-api`, 2026-11-30): implementado y commiteado; 14/14 tests, Pint y Larastan limpios, imagen `prod` comprobada y `laravel-boost` responde por `podman exec`. `db-reviewer` hecho (corregido `failed_at` a `timestamptz`; el aislamiento de las colas queda para el 0.7). `doc-precheck` salió incompleto (Bash denegado a ese agente) y falta `doc-reviewer`. Falta: push y PR a `develop` (pendiente de confirmación del usuario) y que reconecte el MCP (`/mcp`). `ARCHITECTURE.md` lo exige el README pero no figura en el 0.11 del plan: asignarlo.

## Siguiente paso concreto

1. Cerrar el 0.4 (ver arriba). Después, **paso 0.5**: esqueleto del frontend (Vue 3 + TS + Vite en `apps/web`, con su Containerfile y el servicio `web` en el compose, puerto 5183).

## Decisiones recientes

Ver `PLAN-IMPLEMENTACION.md §0`. En 0.4 (`ADR-001`): OpenAPI a mano, un Containerfile multietapa, autodescubrimiento de módulos con módulos de prueba en `tests/Fixtures`; los ADR de aislamiento y modelo de datos pasan a ADR-002 y ADR-003. En 0.3: puertos PE + 10; el compose solo lleva infra hasta que existan los Containerfile.

## Problemas abiertos

- **Para el 0.7 (sev:media)**: aislamiento de las tablas de colas (`jobs`, `failed_jobs`), sin RLS y con `payload`/`exception` que pueden llevar datos de una organización. Detalle en el plan, paso 0.7. Pendiente también: autovacuum de `jobs` y poda programada.
- `apps/api/.env.example` es el del esqueleto de Laravel (valores de SQLite): hay que alinearlo con el compose. Los permisos de la sesión impiden leerlo y editarlo; lo hace el usuario o se amplía el permiso.

- Hasta el paso 0.6 no hay protección de ramas en GitHub: el gancho `block-protected-branch.sh` es la única barrera, y solo en local.
- Valores del XIX Convenio TIC y del perfil de Portugal pendientes de validación jurídica [PVJ].
- El token *fine-grained* tiene acceso a **todos** los repositorios: conviene restringirlo a los necesarios (mínimo privilegio, ISO 27001 A.8.2).
