# memory.md — Estado del proyecto

> Se actualiza tras cada hito y al cerrar cada sesión (`CLAUDE.md §2`).

## Estado actual (2026-12-05)

- **Pasos 0.1 a 0.7 completados y mezclados en `develop`.** El **0.8 está en curso: la especificación, el ADR-003 y las decisiones D-49 y D-50 están mezcladas** (PR #72, squash `5a9bc44`). Falta la implementación, en cuatro entregas (ver «Siguiente paso concreto»). Sin PR abiertos al cerrar #72.
- **Plataforma**: Node 26, PostgreSQL 19 en desarrollo y CI (D-43). Rama por defecto: `develop`. Tres roles de base de datos (`horarios_owner`, `horarios_app`, `horarios_platform`) y, desde el 0.8, un cuarto, `horarios_resolver` (D-50), con contraseñas solo en `.env`.
- API en `apps/api` (Laravel 13, PHP 8.4); web en `apps/web` (Vue 3, TypeScript 6). `compose.yaml` con postgres, redis, mailpit, api (8010) y web (5183); perfiles `worker` (worker y `scheduler`), `tools` y `e2e` (`e2e-seed` y `e2e-api`).
- Comandos: `podman compose --profile tools run --no-deps --rm tools …` (sin `--no-deps` tumba contenedores); migraciones con `--database=pgsql_owner`; el perfil `e2e` y Pest comparten `horarios_test`.
- Decisiones: `ADR-001`, `ADR-002` y `ADR-003` (aceptada; modifica ADR-002 D1 y §9). Specs: `docs/specs/0.7-…` (DEC-23 a 45) y `docs/specs/0.8-modelo-datos-nucleo.md` (APROBADA; DEC-46 a DEC-90; REQ-CORE-060 a 083, REQ-AUTH-001 a 006 y REQ-PERM-001 a 006). **D-49**: un correo = una organización. **D-50**: cuarto rol `horarios_resolver`.

## Trabajo en curso

**Paso 0.8, entrega 1 de 4 (cimientos de esquema) implementada** en `feature/CORE-cimientos-esquema` (2026-12-07; commits `8de44a4` y `762b0bc`; 472/472 Pest; `db-reviewer` y `security-reviewer` pasados sin críticos ni altos, medios corregidos). Queda el PR a `develop` y las entregas 2 a 4. Quien tenga el volumen de PostgreSQL ya creado añade `HORARIOS_RESOLVER_PASSWORD` a `.env` y repite `init-roles.sh` (SYSADMIN §5). Pendientes registrados que NO se resuelven en el 0.8: P-01 a P-07 del ADR-003 (entre ellos, el vehículo con el que una migración recorre organizaciones para rellenos de datos, P-07). `modulo-nuevo` (skill) dice que el ayudante añade `public_id`: será cierto al implementar DEC-54; actualizarla entonces.

## Siguiente paso concreto

**Paso 0.8, implementación en cuatro entregas** (cada una con su rama `feature/CORE-…` desde `develop`, tests con ID, E2E real y migración con reversión probada; `implementer`, `test-writer`, `traductor`, `verificador`; `db-reviewer` y `security-reviewer` al final del paso, `doc-precheck` + `doc-reviewer` al cerrar):
1. **Cimientos de esquema**: cuarto rol `horarios_resolver` y sus variables; privilegios explícitos sin valores por defecto (`infra/postgres/init-roles.sh`, REQ-CORE-061); `OrganizationSchema` con `public_id` (minúsculas, `HasUlids`), `createPartitioned()`/`partition()` y mejora de `foreign()` (#29); test de catálogo ampliado con `pg_default_acl` (REQ-CORE-060 a 066).
2. **Organización, branches y personas**: `organizations` con estados y disparadores, `branches`, `people` y resolutor real de `public_id` con comando de consola (#34, #40).
3. **Usuarios y permisos**: `users` con correo único, `user_identities`, `roles`, `permissions`, `role_permissions`, `role_assignments`, plantillas de rol y comando de sincronización (dos conexiones).
4. **Módulos y auditoría**: `modules`, `module_subscriptions`, `audit_logs` particionada; E2E del 0.8; revisiones y cierre.

## Decisiones recientes

En 0.6: **D-42** (sesión siempre en Sonnet; Opus solo vía `architect` y `spec-writer`), **D-43** (PostgreSQL 19 en desarrollo y CI) y **D-44** (arreglo urgente: `develop` admite *merge commit*; `staging` y `main` lineales). Ver `PLAN-IMPLEMENTACION.md §0`. En 0.4 (`ADR-001`): OpenAPI a mano, un Containerfile multietapa, autodescubrimiento de módulos con módulos de prueba en `tests/Fixtures`; los ADR de aislamiento y modelo de datos pasan a ADR-002 y ADR-003. En 0.5: TypeScript 6.0.3 (no la 7), sin `pinia`, `@tanstack/vue-table`, `lucide-vue-next` ni `@vueuse` hasta que algo los use; `DataTable` aplazado a la primera tabla real. En 0.3: puertos PE + 10; el compose solo lleva infra hasta que existan los Containerfile. En 0.7 (spec `docs/specs/0.7-nucleo-multiorganizacion.md`, DEC-23 a DEC-45; D-47 y D-48 en el plan): RLS barrera primaria con tres roles; `organization_id` con FK a la raíz `ON DELETE RESTRICT`; prefijo de caché por operación; contrato de jobs con estampado de `organization_id` y lista cerrada de jobs de plataforma; `horarios_platform` recortado a `SELECT`/`DELETE` en las colas (decisión del usuario, 2026-12-04). En 0.8: un correo = una sola organización (D-49, 2026-12-04) y cuarto rol `horarios_resolver` (D-50, 2026-12-05); el resto de decisiones del paso están en la spec y en `ADR-003`.

## Problemas abiertos

- **Renovate**: TypeScript 7 bloqueado (`allowedVersions <7` en `renovate.json`); **quitar la regla** cuando la 7.1 sea estable y `typescript-eslint` y `vue-tsc` declaren soporte.
- **Entorno local**: tras recrear el volumen de PostgreSQL hay que crear a mano `horarios_test` (los tests la exigen desde el #17); automatizarlo con un script de inicialización en el compose (sev:baja).
- **Semgrep**: cobertura limitada (plan, paso 0.6). `.env.example` sigue con valores de SQLite. Sin verificar en vivo: avance rápido a `staging`/`main` con checks requeridos.
- `README.md` dice «Todavía no hay código ejecutable» (sev:baja; al cierre de la fase 0).


- **Colas (resuelto en el 0.7)**: contrato de jobs, saneado de `failed_jobs`, poda diaria y purga por organización. Issues abiertos por diseño: la lista única está en `PLAN-IMPLEMENTACION.md` §12, paso 0.7. Los payloads no deben llevar datos de salud ni retributivos (INV-008; skill `colas-y-workers`).

- Protección de ramas activa desde el 0.6; el gancho local sigue como segunda barrera.
- Valores del XIX Convenio TIC y del perfil de Portugal pendientes de validación jurídica [PVJ].
- El token *fine-grained* tiene acceso a **todos** los repositorios: conviene restringirlo a los necesarios (mínimo privilegio, ISO 27001 A.8.2).
