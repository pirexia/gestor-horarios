# memory.md — Estado del proyecto

> Se actualiza tras cada hito y al cerrar cada sesión (`CLAUDE.md §2`).

## Estado actual (cierre de sesión, 2026-12-01)

- **Pasos 0.1 a 0.6 completados y mezclados en `develop`** (último: `1075067`, PR #22 de Renovate). Sin PR abiertos; el único issue abierto es el Dependency Dashboard #14. CI con 7 checks requeridos en `develop`, `staging` y `main`, todos probados en rojo (PR #10). Verificado al cierre: Pest 15/15 contra PostgreSQL 19.0 en el contenedor, CI en verde en cada PR.
- **Plataforma**: Node 26 (LTS) en imagen, CI y `engines`; PostgreSQL 19 en desarrollo y CI (D-43; producción se decide en el 0.12/0.13 con 19.1+). Rama por defecto del repositorio: `develop`.
- API en `apps/api` (Laravel 13.44, PHP 8.4): `GET /api/health`, autodescubrimiento de módulos, OpenAPI a mano. `compose.yaml` con postgres, redis, mailpit, api (8010) y web (5183); el worker, en el perfil `worker`. `laravel-boost` conectado.
- Web en `apps/web` (Vue 3.5, TypeScript 6.0.3, Vite 8, Tailwind 4, shadcn-vue): `apiFetch`, i18n es-ES/en/pt-PT, `lint:i18n`, Vitest y Playwright. Servicio `web` en 5183.
- Decisiones del 0.4 en `docs/adr/ADR-001-estructura-de-la-api.md`.

## Trabajo en curso

**Paso 0.7 · Núcleo multi-organización** (2026-12-01): `ADR-002` ACEPTADA y especificación en `docs/specs/0.7-nucleo-multiorganizacion.md` (REQ-CORE-001 a 054, DEC-01 a 22). Decisiones D-45 a D-47 en el plan. Rama `feature/CORE-nucleo-multiorganizacion`, commit `f0b1bd5` (PR de documentación a `develop`). **Queda**: implementación (`implementer`, `test-writer`, `traductor` si hay textos), roles y script de inicialización en `compose.yaml` y `ci-api.yml`, `phpunit.xml`, `SYSADMIN.md`, E2E real y revisiones (`security-reviewer`, `db-reviewer`, `doc-precheck` + `doc-reviewer`). Issues: #24 (`sev:alta`, superusuario; se cierra con el paso) y #25 (`sev:media`, alinear skills con ADR-002).

## Siguiente paso concreto

1. Mezclar el PR de documentación; después, implementar el 0.7 en una rama aparte. Ojo: el volumen de PostgreSQL de desarrollo hay que recrearlo o aplicar los roles a mano.

## Decisiones recientes

En 0.6: **D-42** (sesión siempre en Sonnet; Opus solo vía `architect` y `spec-writer`), **D-43** (PostgreSQL 19 en desarrollo y CI) y **D-44** (arreglo urgente: `develop` admite *merge commit*; `staging` y `main` lineales). Ver `PLAN-IMPLEMENTACION.md §0`. En 0.4 (`ADR-001`): OpenAPI a mano, un Containerfile multietapa, autodescubrimiento de módulos con módulos de prueba en `tests/Fixtures`; los ADR de aislamiento y modelo de datos pasan a ADR-002 y ADR-003. En 0.5: TypeScript 6.0.3 (no la 7), sin `pinia`, `@tanstack/vue-table`, `lucide-vue-next` ni `@vueuse` hasta que algo los use; `DataTable` aplazado a la primera tabla real. En 0.3: puertos PE + 10; el compose solo lleva infra hasta que existan los Containerfile.

## Problemas abiertos

- **Renovate**: TypeScript 7 bloqueado (`allowedVersions <7` en `renovate.json`); **quitar la regla** cuando la 7.1 sea estable y `typescript-eslint` y `vue-tsc` declaren soporte.
- **Entorno local**: tras recrear el volumen de PostgreSQL hay que crear a mano `horarios_test` (los tests la exigen desde el #17); automatizarlo con un script de inicialización en el compose (sev:baja).
- **Semgrep**: cobertura limitada (plan, paso 0.6). `.env.example` sigue con valores de SQLite. Sin verificar en vivo: avance rápido a `staging`/`main` con checks requeridos.
- `README.md` dice «Todavía no hay código ejecutable» (sev:baja; al cierre de la fase 0).

- **Frontend**: `npm audit` marca 5 avisos moderados (`minimatch` vía `@vue/test-utils` → `js-beautify`), solo en herramientas de test. Revisar cuando Renovate suba `@vue/test-utils`. TypeScript 7 queda fuera hasta que `typescript-eslint` lo soporte.

- **Para el 0.7 (decidido en D-46, pendiente de implementar)**: aislamiento de las tablas de colas (`jobs`, `failed_jobs`), sin RLS y con `payload`/`exception` que pueden llevar datos de una organización. Detalle en el plan, paso 0.7. Pendiente también: autovacuum de `jobs` y poda programada.

- Protección de ramas activa desde el 0.6; el gancho local sigue como segunda barrera.
- Valores del XIX Convenio TIC y del perfil de Portugal pendientes de validación jurídica [PVJ].
- El token *fine-grained* tiene acceso a **todos** los repositorios: conviene restringirlo a los necesarios (mínimo privilegio, ISO 27001 A.8.2).
