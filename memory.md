# memory.md — Estado del proyecto

> Se actualiza tras cada hito y al cerrar cada sesión (`CLAUDE.md §2`).

## Estado actual (cierre de sesión, 2026-12-04)

- **Pasos 0.1 a 0.7 completados.** El 0.7 (núcleo multi-organización: ADR-002, RLS, contexto, colas, planificador, E2E real) está en `develop` hasta `a062d25` (PR #32, #44, #46, #58, #60); su cierre (revisiones finales, skills alineadas, documentación) va en el PR de cierre `chore/cierre-paso-0-7`. CI con 8 checks sobre `develop` (el job `image-prod` es nuevo y no es requerido). Verificado por el `verificador` en el entorno real: Pest 356/356 (suite completa, dos pasadas), Pint, Larastan, web, E2E real 8/8, imagen `prod` sin material de pruebas.
- **Plataforma**: Node 26, PostgreSQL 19 en desarrollo y CI (D-43). Rama por defecto: `develop`. Tres roles de base de datos (`horarios_owner`, `horarios_app`, `horarios_platform`) con contraseñas solo en `.env` (nunca al repositorio).
- API en `apps/api` (Laravel 13, PHP 8.4); web en `apps/web` (Vue 3, TypeScript 6). `compose.yaml` con postgres, redis, mailpit, api (8010) y web (5183); perfiles `worker` (worker y `scheduler`), `tools` y `e2e` (`e2e-seed` y `e2e-api`).
- Comandos: `podman compose --profile tools run --no-deps --rm tools …` (sin `--no-deps` tumba contenedores); migraciones con `--database=pgsql_owner`; el perfil `e2e` y Pest comparten `horarios_test`.
- Decisiones: `docs/adr/ADR-001` (estructura) y `ADR-002` (aislamiento, inmutable); la spec del 0.7 recoge DEC-23 a DEC-45.

## Trabajo en curso

**Cierre del paso 0.7** (2026-12-04, rama `chore/cierre-paso-0-7`): revisiones finales hechas (`security-reviewer` y `db-reviewer`, sin críticos ni altos; medios corregidos: recorte de `horarios_platform` a `SELECT`/`DELETE`, migraciones que fallan sin rol, `lock_timeout` del owner, guarda de caché y T-17 ampliadas, purga exhaustiva). Pendiente en esta rama: corrección de la revisión de `doc-reviewer`, commit, PR, mezcla y reajuste de issues. Issues abiertos por diseño: la lista única está en `PLAN-IMPLEMENTACION.md` §12, paso 0.7. Decisión abierta del usuario: B3, `.claude/settings.json` sustituyó `Read(./.env.*)` por una lista cerrada (quedan sin bloquear `.env.dev`, `.env.prod`…); recomendado volver al comodín y renombrar la plantilla a `env.example`. Entorno local: el `apps/api/.env` del usuario aún define `DB_OWNER_*` y `DB_PLATFORM_*` (contra ADR-002 D1 en local; los quita el usuario, solo el servicio `tools` las necesita).

## Siguiente paso concreto

1. Cerrar el PR de cierre del 0.7 (`doc-reviewer`, commit, PR, CI, mezcla) y limpiar la rama.
2. Rama `chore/` desde `develop` para el #59 (alertas de Dependabot en `minimatch` y `glob`, transitivas de desarrollo).
3. Paso **0.8 · Modelo de datos núcleo**: `spec-writer`/`architect` para el ADR-003, que **debe formalizar DEC-25 y DEC-26 (D-48)**, el alcance de la tercera capa y las FK compuestas `NO ACTION` (issues #29, #34/#40, #66); también `OrganizationSchema::createPartitioned` antes del primer módulo grande.

## Decisiones recientes

En 0.6: **D-42** (sesión siempre en Sonnet; Opus solo vía `architect` y `spec-writer`), **D-43** (PostgreSQL 19 en desarrollo y CI) y **D-44** (arreglo urgente: `develop` admite *merge commit*; `staging` y `main` lineales). Ver `PLAN-IMPLEMENTACION.md §0`. En 0.4 (`ADR-001`): OpenAPI a mano, un Containerfile multietapa, autodescubrimiento de módulos con módulos de prueba en `tests/Fixtures`; los ADR de aislamiento y modelo de datos pasan a ADR-002 y ADR-003. En 0.5: TypeScript 6.0.3 (no la 7), sin `pinia`, `@tanstack/vue-table`, `lucide-vue-next` ni `@vueuse` hasta que algo los use; `DataTable` aplazado a la primera tabla real. En 0.3: puertos PE + 10; el compose solo lleva infra hasta que existan los Containerfile.

## Problemas abiertos

- **Renovate**: TypeScript 7 bloqueado (`allowedVersions <7` en `renovate.json`); **quitar la regla** cuando la 7.1 sea estable y `typescript-eslint` y `vue-tsc` declaren soporte.
- **Entorno local**: tras recrear el volumen de PostgreSQL hay que crear a mano `horarios_test` (los tests la exigen desde el #17); automatizarlo con un script de inicialización en el compose (sev:baja).
- **Semgrep**: cobertura limitada (plan, paso 0.6). `.env.example` sigue con valores de SQLite. Sin verificar en vivo: avance rápido a `staging`/`main` con checks requeridos.
- `README.md` dice «Todavía no hay código ejecutable» (sev:baja; al cierre de la fase 0).

- **Frontend**: avisos moderados de `minimatch` y `glob` (transitivas de desarrollo, Dependabot): issue #59. Revisar cuando Renovate suba `@vue/test-utils`. TypeScript 7 queda fuera hasta que `typescript-eslint` lo soporte.

- **Colas (resuelto en el 0.7)**: contrato de jobs, saneado de `failed_jobs`, poda diaria y purga por organización. Issues abiertos por diseño: la lista única está en `PLAN-IMPLEMENTACION.md` §12, paso 0.7. Los payloads no deben llevar datos de salud ni retributivos (INV-008; skill `colas-y-workers`).

- Protección de ramas activa desde el 0.6; el gancho local sigue como segunda barrera.
- Valores del XIX Convenio TIC y del perfil de Portugal pendientes de validación jurídica [PVJ].
- El token *fine-grained* tiene acceso a **todos** los repositorios: conviene restringirlo a los necesarios (mínimo privilegio, ISO 27001 A.8.2).
