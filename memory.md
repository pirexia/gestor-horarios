# memory.md — Estado del proyecto

> Se actualiza tras cada hito y al cerrar cada sesión (`CLAUDE.md §2`).

## Estado actual (2026-11-30)

- **Pasos 0.1 y 0.2 completados y mezclados en `develop`.**
- **Paso 0.3 implementado** en `chore/entorno-desarrollo`, pendiente de PR a `develop`: `compose.yaml` (postgres 18.7, redis 8, mailpit; red externa `horarios-net` 10.89.20.0/24; puertos 5442/6389/8035/1035), `.env.example` y `SYSADMIN.md`. Verificado a mano: contenedores healthy, psql/redis/mailpit responden, PE intacta, ~90 MB de RAM.

## Trabajo en curso

**Paso 0.3** — falta PR a `develop` (squash) y la comprobación en sesión nueva de `docs/SETUP-CLAUDE-CODE.md` §6 (pendiente del 0.2).

## Siguiente paso concreto

1. **Paso 0.4**: esqueleto de la API (Laravel 13 en `apps/api`, módulos con autodescubrimiento, `GET /api/health`, OpenAPI, Pest, Larastan, Pint, Containerfile multietapa); añade `api` y `worker` al compose (puerto 8010). El simulador OIDC (puerto 8090 reservado) nace en un paso por fijar antes del 1.4.

## Decisiones recientes

Ver `PLAN-IMPLEMENTACION.md §0`. En 0.3: puertos PE + 10; el compose solo lleva infra hasta que existan los Containerfile.

## Problemas abiertos

- Hasta el paso 0.6 no hay protección de ramas en GitHub: el gancho `block-protected-branch.sh` es la única barrera, y solo en local.
- Valores del XIX Convenio TIC y del perfil de Portugal pendientes de validación jurídica [PVJ].
- El token *fine-grained* tiene acceso a **todos** los repositorios: conviene restringirlo a los necesarios (mínimo privilegio, ISO 27001 A.8.2).
