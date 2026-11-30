# memory.md — Estado del proyecto

> Se actualiza tras cada hito y al cerrar cada sesión (`CLAUDE.md §2`).

## Estado actual (2026-11-30)

- **Pasos 0.1 a 0.5 completados y mezclados en `develop`; el 0.6 está casi cerrado (PR #9, `a7d82b7`; falta instalar Renovate)** (PR #1 a #5 y #7; el 0.5 es `8fef9b3`). Ambos 0.4 y 0.5 se mezclaron **sin CI** (no existe hasta el 0.6). Verificados en local: el 0.4 con Pest 14/14, Pint, Larastan nivel 6 y hook 105/105; el 0.5 con Vitest 10/10, E2E simulado 3/3 y real 1/1 (en rojo con la API parada).
- API en `apps/api` (Laravel 13.44, PHP 8.4): `GET /api/health`, autodescubrimiento de módulos, OpenAPI a mano. `compose.yaml` con postgres, redis, mailpit, api (8010) y web (5183); el worker, en el perfil `worker`. `laravel-boost` conectado.
- Web en `apps/web` (Vue 3.5, TypeScript 6.0.3, Vite 8, Tailwind 4, shadcn-vue): `apiFetch`, i18n es-ES/en/pt-PT, `lint:i18n`, Vitest y Playwright. Servicio `web` en 5183.
- Decisiones del 0.4 en `docs/adr/ADR-001-estructura-de-la-api.md`.

## Trabajo en curso

**Paso 0.6 (CI/CD), 2026-11-30**: workflows mezclados (`a7d82b7`, 7 checks en verde), `develop`, `staging` y `main` protegidas y cada check probado en rojo (PR #10 cerrado). **Queda**: que el usuario instale la app de Renovate (https://github.com/apps/renovate, solo este repositorio) y comprobar que no abre el PR de bienvenida; entonces marcar el 0.6 como completado en el plan. Sin verificar en vivo: rechazo del push directo a `develop` y avance rápido a `staging`/`main` con checks requeridos. Pendiente menor: alinear `apps/api/.env.example` (SQLite) con el compose; el CI lo copia y lo pisa con variables de entorno. Cobertura de Semgrep limitada (ver plan, 0.6): decidir si se amplía.

## Siguiente paso concreto

1. Cerrar el 0.6 (Renovate) y después **paso 0.7**: núcleo multi-organización (`ADR-002`, Opus + Sonnet), con la decisión sobre las tablas de colas.

## Decisiones recientes

Ver `PLAN-IMPLEMENTACION.md §0`. En 0.4 (`ADR-001`): OpenAPI a mano, un Containerfile multietapa, autodescubrimiento de módulos con módulos de prueba en `tests/Fixtures`; los ADR de aislamiento y modelo de datos pasan a ADR-002 y ADR-003. En 0.5: TypeScript 6.0.3 (no la 7), sin `pinia`, `@tanstack/vue-table`, `lucide-vue-next` ni `@vueuse` hasta que algo los use; `DataTable` aplazado a la primera tabla real. En 0.3: puertos PE + 10; el compose solo lleva infra hasta que existan los Containerfile.

## Problemas abiertos

- **Frontend**: `npm audit` marca 5 avisos moderados (`minimatch` vía `@vue/test-utils` → `js-beautify`), solo en herramientas de test. Revisar cuando Renovate suba `@vue/test-utils`. TypeScript 7 queda fuera hasta que `typescript-eslint` lo soporte.

- **Para el 0.7 (sev:media)**: aislamiento de las tablas de colas (`jobs`, `failed_jobs`), sin RLS y con `payload`/`exception` que pueden llevar datos de una organización. Detalle en el plan, paso 0.7. Pendiente también: autovacuum de `jobs` y poda programada.

- Protección de ramas activa desde el 0.6; el gancho local sigue como segunda barrera.
- Valores del XIX Convenio TIC y del perfil de Portugal pendientes de validación jurídica [PVJ].
- El token *fine-grained* tiene acceso a **todos** los repositorios: conviene restringirlo a los necesarios (mínimo privilegio, ISO 27001 A.8.2).
