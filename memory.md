# memory.md — Estado del proyecto

> Se actualiza tras cada hito y al cerrar cada sesión (`CLAUDE.md §2`).

## Estado actual (cierre de sesión, 2026-12-08)

- **Pasos 0.1 a 0.8 completados** y mezclados en `develop` (el 0.8: PR #72, #76, #86, #87 y #93, squash `971970e`; CI en verde en `develop`).
- `staging` y `main` siguen en el commit inicial (`776234d`). Decisión del usuario (2026-12-08): `staging` se promociona cuando toque según el plan; quiere montar un servidor Red Hat 10 y clonar desde `staging` (el despliegue exige antes el 0.12 y el 0.13).
- **Plataforma**: Node 26, PostgreSQL 19 en desarrollo y CI (D-43). Rama por defecto: `develop`. Tres roles de base de datos (`horarios_owner`, `horarios_app`, `horarios_platform`) y, desde el 0.8, un cuarto, `horarios_resolver` (D-50), con contraseñas solo en `.env`.
- API en `apps/api` (Laravel 13, PHP 8.4); web en `apps/web` (Vue 3, TypeScript 6). `compose.yaml` con postgres, redis, mailpit, api (8010) y web (5183); perfiles `worker` (worker y `scheduler`), `tools` y `e2e` (`e2e-seed` y `e2e-api`).
- Comandos: `podman compose --profile tools run --no-deps --rm tools …` (sin `--no-deps` tumba contenedores); migraciones con `--database=pgsql_owner`; el perfil `e2e` y Pest comparten `horarios_test`.
- Decisiones: `ADR-001`, `ADR-002` y `ADR-003` (aceptada; modifica ADR-002 D1 y §9). Specs: `docs/specs/0.7-…` (DEC-23 a 45) y `docs/specs/0.8-modelo-datos-nucleo.md` (APROBADA; DEC-46 a DEC-91; REQ-CORE-060 a 083, REQ-AUTH-001 a 006 y REQ-PERM-001 a 006). **D-49**: un correo = una organización. **D-50**: cuarto rol `horarios_resolver`.

## Trabajo en curso

**Paso 0.9** (2026-12-08): spec `docs/specs/0.9-auditoria-i18n.md` **APROBADA** y `ADR-004` **ACEPTADA** (4 entregas; paso crítico). **Entrega 1 de 4 mezclada** en `develop` (PR #97, squash `676299a`; 8 checks en verde en el PR; Pest 1083 y 7 omitidos, E2E real 14/14; reversión de `2026_12_09_000001` probada en desarrollo; CI de `develop` en verde tras la mezcla). Cerrados #94, #95 y #96; abiertos #90 (hasta 1.1 a 1.5, spec §5.9), #91 (se cierra al cierre del paso) y #79 (falta comprobar la paridad de cambios posteriores del padre).

- **Entrega 2 de 4 implementada** (2026-12-09) en `feature/CORE-auditoria-lectura`, hasta `8c90d3a`: Pest 1116 y 7 omitidos, E2E real 18/18, linters limpios. **PR #98 mezclado** en `develop` (squash `448adf2`, 8/8 checks en verde). DEC-121 (sin usuario no hay lectura sensible). Variable `AUDIT_READ_QUOTA_PER_MINUTE=30`: falta en `apps/api/.env.example` (la edita el usuario).
  - Para el cierre: validar las 9 decisiones de interpretación (403 sin usuario; 500 si una lectura registrada se revierte con 2xx/3xx; cada `recordRead` consume cupo; sin vinculación implícita de modelos, queda para el 1.1); documentar la variable en SYSADMIN.
  - Para `security-reviewer`: la protección de lectura no cubre `getAttributes()`, `getRawOriginal()`, `pluck()` ni el *query builder* base.
  - Issue #99 (`sev:media`, antes del 1.1): `firstOrFail()` filtra la clase del modelo en el 404 y no emite el evento.
- **Decisión del usuario (#96)**: la transacción de la petición revierte si hubo excepción o 5xx; un 4xx devuelto con `return` confirma. **Registrarla en un ADR o D-xx al cerrar el paso.** Para el 1.2: lo escrito en base de datos en una petición que lanza se revierte (sesión `database`, contadores de intentos, cupo de DEC-114).
- Para el cierre: validar las decisiones de interpretación de `implementer` en la entrega 1, `security-reviewer` (incluidos #95 y #96), `db-reviewer` y documentación del §16.
- Entrega 3: `role_permissions` pasa de `pendiente` a `explicita` (la spec §5.9 se contradice con REQ-CORE-094).

Pendientes para pasos posteriores: `roles:sync-templates` termina con error si una organización no tiene sus 8 roles de sistema (los crea el 1.6) y un fallo de conexión no deja registro estructurado. P-01 a P-07 del ADR-003. Issues `sev:baja`: #77 a #82, #84 (1.6), #91 (0.9) y #92 (1.1). `sev:media`: #88 (AUTH, 1.1, 1.2 y 1.4), #89 (PERM, 1.5 y 1.6) y #90 (auditoría, 0.9). Para el 1.1: la base admite `code`, `name` y `given_name` vacíos y un municipio de solo espacios.

Renovate (2026-12-08): #74 mezclado (`ab84cf1`) y #75 (`glob` v15) cerrado sin mezclar; los `overrides` de `js-beautify` siguen hasta que publique una versión con `glob` corregido. Al cerrar la sesión no hay PR abiertos; sigue la rama remota `renovate/minor-patch` sin PR (sin borrar).

Entorno local: `composer install` en `tools`, `npm ci` en `apps/web`, reconstruir la imagen de la API y recrear Mailpit. La base `horarios` está al día (migraciones hasta `2026_12_09_000001`). Quien tenga el volumen de PostgreSQL ya creado añade `HORARIOS_RESOLVER_PASSWORD` a `.env` y repite `init-roles.sh` (SYSADMIN §5).

## Siguiente paso concreto

**Entrega 4 implementada** en `feature/CORE-i18n` (hasta `419d190`; Pest 1205 y 8 omitidos, Vitest 33/33, E2E real 24/24). PR pendiente de aprobación. Entregas 1 a 3 mezcladas (#97, #98 y #100). **Después, el cierre del paso**: `security-reviewer`, `db-reviewer`, `doc-precheck` + `doc-reviewer`, documentación del §16 de la spec, #90 con la tabla de §5.9, cerrar #91, registrar en ADR o D-xx la decisión del #96, demostrar una vez en CI los sabotajes de `lint:i18n` (norma del 0.6), renombrar el paso «API real (siembra; único paso con owner y plataforma)» de `ci-e2e-real.yml` y marcar el 0.9 en el plan. Hallazgo: sin `lang/*/validation.php` los 422 de reglas estándar salen en inglés con es-ES por defecto. **El usuario edita `apps/api/.env.example`**: `APP_LOCALE=es`, `APP_FALLBACK_LOCALE=es` y `AUDIT_READ_QUOTA_PER_MINUTE=30`.

Notas de procedimiento: `janitor` no acepta órdenes de mezcla reenviadas por la sesión; la mezcla la ejecuta la sesión. El `git push --delete` de `espera-ci` lo bloquea el gancho si el checkout está en `develop` (sin issue abierto).

## Decisiones recientes

En 0.6: **D-42** (sesión siempre en Sonnet; Opus solo vía `architect` y `spec-writer`), **D-43** (PostgreSQL 19 en desarrollo y CI) y **D-44** (arreglo urgente: `develop` admite *merge commit*; `staging` y `main` lineales). Ver `PLAN-IMPLEMENTACION.md §0`. En 0.4 (`ADR-001`): OpenAPI a mano, un Containerfile multietapa, autodescubrimiento de módulos con módulos de prueba en `tests/Fixtures`; los ADR de aislamiento y modelo de datos pasan a ADR-002 y ADR-003. En 0.5: TypeScript 6.0.3 (no la 7), sin `pinia`, `@tanstack/vue-table`, `lucide-vue-next` ni `@vueuse` hasta que algo los use; `DataTable` aplazado a la primera tabla real. En 0.3: puertos PE + 10; el compose solo lleva infra hasta que existan los Containerfile. En 0.7 (spec `docs/specs/0.7-nucleo-multiorganizacion.md`, DEC-23 a DEC-45; D-47 y D-48 en el plan): RLS barrera primaria con tres roles; `organization_id` con FK a la raíz `ON DELETE RESTRICT`; prefijo de caché por operación; contrato de jobs con estampado de `organization_id` y lista cerrada de jobs de plataforma; `horarios_platform` recortado a `SELECT`/`DELETE` en las colas (decisión del usuario, 2026-12-04). En 0.8: un correo = una sola organización (D-49, 2026-12-04) y cuarto rol `horarios_resolver` (D-50, 2026-12-05); el resto de decisiones del paso están en la spec y en `ADR-003`.

## Problemas abiertos

- **Renovate**: TypeScript 7 bloqueado (`allowedVersions <7` en `renovate.json`); **quitar la regla** cuando la 7.1 sea estable y `typescript-eslint` y `vue-tsc` declaren soporte.
- **Entorno local**: tras recrear el volumen de PostgreSQL hay que crear a mano `horarios_test` (los tests la exigen desde el #17); automatizarlo con un script de inicialización en el compose (sev:baja).
- **Semgrep**: cobertura limitada (plan, paso 0.6). `.env.example` sigue con valores de SQLite. Sin verificar en vivo: avance rápido a `staging`/`main` con checks requeridos.


- **Colas (resuelto en el 0.7)**: contrato de jobs, saneado de `failed_jobs`, poda diaria y purga por organización. Issues abiertos por diseño: la lista única está en `PLAN-IMPLEMENTACION.md` §12, paso 0.7. Los payloads no deben llevar datos de salud ni retributivos (INV-008; skill `colas-y-workers`).

- Protección de ramas activa desde el 0.6; el gancho local sigue como segunda barrera.
- Valores del XIX Convenio TIC y del perfil de Portugal pendientes de validación jurídica [PVJ].
- El token *fine-grained* tiene acceso a **todos** los repositorios: conviene restringirlo a los necesarios (mínimo privilegio, ISO 27001 A.8.2).
