# memory.md — Estado del proyecto

> Se actualiza tras cada hito y al cerrar cada sesión (`CLAUDE.md §2`).

## Estado actual (2026-12-08)

- **Pasos 0.1 a 0.7 completados.** **0.8 en curso**: especificación, ADR-003, D-49 y D-50 (PR #72), **entrega 1 de 4** (PR #76) mezcladas en `develop`; **entrega 2 de 4** (organización, branches y personas) terminada en `feature/CORE-organizaciones-branches-personas`, pendiente de PR.
- **Plataforma**: Node 26, PostgreSQL 19 en desarrollo y CI (D-43). Rama por defecto: `develop`. Tres roles de base de datos (`horarios_owner`, `horarios_app`, `horarios_platform`) y, desde el 0.8, un cuarto, `horarios_resolver` (D-50), con contraseñas solo en `.env`.
- API en `apps/api` (Laravel 13, PHP 8.4); web en `apps/web` (Vue 3, TypeScript 6). `compose.yaml` con postgres, redis, mailpit, api (8010) y web (5183); perfiles `worker` (worker y `scheduler`), `tools` y `e2e` (`e2e-seed` y `e2e-api`).
- Comandos: `podman compose --profile tools run --no-deps --rm tools …` (sin `--no-deps` tumba contenedores); migraciones con `--database=pgsql_owner`; el perfil `e2e` y Pest comparten `horarios_test`.
- Decisiones: `ADR-001`, `ADR-002` y `ADR-003` (aceptada; modifica ADR-002 D1 y §9). Specs: `docs/specs/0.7-…` (DEC-23 a 45) y `docs/specs/0.8-modelo-datos-nucleo.md` (APROBADA; DEC-46 a DEC-90; REQ-CORE-060 a 083, REQ-AUTH-001 a 006 y REQ-PERM-001 a 006). **D-49**: un correo = una organización. **D-50**: cuarto rol `horarios_resolver`.

## Trabajo en curso

**Paso 0.8, entrega 2** (2026-12-08): commits `67c5500`, `02f7534` y `24122e6` más el de cierre. `db-reviewer` y `security-reviewer` (dos rondas, sin hallazgos medios o superiores abiertos) y reversión de las tres migraciones probada por el usuario sobre `horarios_test`. Queda: push, PR a `develop` (cierra #34 y #40), CI y mezcla cuando el usuario lo ordene. Las migraciones del 0.8 no están aplicadas en la base de desarrollo `horarios`.

Decisiones del usuario (2026-12-08): DEC-62 precisada (zona con forma `Área/Lugar` o `UTC`) y `UPDATE` por columna en `branches` y `people` (DEC-73), criterio para las entregas 3 y 4.

Pendientes registrados que NO se resuelven en el 0.8: P-01 a P-07 del ADR-003. Issues `sev:baja`: #77 a #82 (entrega 1), #84 (concurrencia del cambio de estado, 1.6) y #85 (entregas 3 y 4). Para el 1.1: la base admite `code`, `name` y `given_name` vacíos y un municipio de solo espacios. PR de Renovate #74 (menores y parches) y #75 (`glob` v15, salto mayor; `glob` tiene `overrides`): CI 8/8 en verde el 2026-12-08, sin mezclar. Quien tenga el volumen de PostgreSQL ya creado añade `HORARIOS_RESOLVER_PASSWORD` a `.env` y repite `init-roles.sh` (SYSADMIN §5); quien tenga la imagen de la API construida, la reconstruye.

## Siguiente paso concreto

Mezclado el PR de la entrega 2: **paso 0.8, entrega 3 de 4: usuarios, identidades, roles y permisos** (plantillas de rol y comando de sincronización), en sesión nueva y rama `feature/CORE-…` desde `develop`. Antes, briefing con `explorer`; el rango de requisitos se toma de la spec. Leer #85. Después, la entrega 4 (módulos, `audit_logs` particionada, E2E del 0.8 y cierre con `doc-precheck` y `doc-reviewer`).

Nota de procedimiento: `janitor` no acepta órdenes de mezcla reenviadas por la sesión; la mezcla ordenada por el usuario la ejecuta la sesión.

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
