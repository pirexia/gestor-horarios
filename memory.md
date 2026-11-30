# memory.md — Estado del proyecto

> Se actualiza tras cada hito y al cerrar cada sesión (`CLAUDE.md §2`).

## Estado actual (2026-11-30)

- **Pasos 0.1, 0.2 y 0.3 completados y mezclados en `develop`** (PR #1, #2 y #3).
- `compose.yaml` con postgres 18.7, redis 8 y mailpit (red externa `horarios-net` 10.89.20.0/24; puertos 5442/6389/8035/1035). Contenedores `horarios-*` healthy.
- `docs/SETUP-CLAUDE-CODE.md` §6 comprobado en sesión nueva: agentes (13), test del gancho (105/105), bloqueo de commit en `develop` y `settings.local.json` ignorado. Pendientes de comprobar a mano: línea de estado, `/paso-activo` y activación de `tiempo-y-turnos`.

## Trabajo en curso

Ninguno. Siguiente: paso 0.4.

## Siguiente paso concreto

1. **Paso 0.4**: esqueleto de la API (Laravel 13 en `apps/api`, módulos con autodescubrimiento, `GET /api/health`, OpenAPI, Pest, Larastan, Pint, Containerfile multietapa); añade `api` y `worker` al compose (puerto 8010) y `infra/lib/container-runtime.sh`. Al final: instalar `laravel/boost` y comprobar que `.mcp.json` conecta (hoy `laravel-boost` falla porque `horarios-api` no existe). El simulador OIDC (puerto 8090 reservado) nace en un paso por fijar antes del 1.4.

## Decisiones recientes

Ver `PLAN-IMPLEMENTACION.md §0`. En 0.3: puertos PE + 10; el compose solo lleva infra hasta que existan los Containerfile.

## Problemas abiertos

- Hasta el paso 0.6 no hay protección de ramas en GitHub: el gancho `block-protected-branch.sh` es la única barrera, y solo en local.
- Valores del XIX Convenio TIC y del perfil de Portugal pendientes de validación jurídica [PVJ].
- El token *fine-grained* tiene acceso a **todos** los repositorios: conviene restringirlo a los necesarios (mínimo privilegio, ISO 27001 A.8.2).
