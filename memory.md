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

**Paso 0.9** (2026-12-08): rama `feature/CORE-auditoria-i18n` desde `develop` (`971970e`). Especificación `docs/specs/0.9-auditoria-i18n.md` **APROBADA** y enmendada por **ADR-004 ACEPTADA** (REQ-CORE-057, 058 y 084 a 099; DEC-92 a DEC-120; 4 entregas; paso crítico). #90 seguirá abierto hasta los pasos 1.1 a 1.5 (spec §5.9); #91 entra en la entrega 1, junto con #94 (`sev:media`: T-17 no prohíbe `toBase()`). **Entrega 1 implementada** (2026-12-08; commits locales `76004b6` a `158a84e`, sin push ni PR; Pest 1050 pasados y 7 omitidos, Pint y Larastan en verde según `implementer`). **H-03 confirmado y corregido** (#95, `sev:alta`, commit `39c717a`; Pest 1058 y 7 omitidos). **Segundo fallo** (escritura parcial confirmada al lanzar excepción por HTTP): decisión del usuario (2026-12-08), la transacción de la petición revierte si hubo excepción o 5xx; un 4xx devuelto con `return` confirma. Corregido (#96, commit `f821588`; Pest 1083 y 7 omitidos; E2E real 14/14); **registrar la decisión en un ADR o D-xx al cerrar**. Para el 1.2: lo escrito en base de datos en una petición que lanza se revierte (sesión `database`, contadores de intentos, cupo de DEC-114). Faltan además: validar las decisiones de `implementer` (entrega 1), aplicar y revertir la migración `2026_12_09_000001` en desarrollo, y las revisiones del final del paso. En la entrega 3, `role_permissions` pasa de `pendiente` a `explicita` (contradicción de la spec §5.9).

Pendientes para pasos posteriores: `roles:sync-templates` termina con error si una organización no tiene sus 8 roles de sistema (los crea el 1.6) y un fallo de conexión no deja registro estructurado. P-01 a P-07 del ADR-003. Issues `sev:baja`: #77 a #82, #84 (1.6), #91 (0.9) y #92 (1.1). `sev:media`: #88 (AUTH, 1.1, 1.2 y 1.4), #89 (PERM, 1.5 y 1.6) y #90 (auditoría, 0.9). Para el 1.1: la base admite `code`, `name` y `given_name` vacíos y un municipio de solo espacios.

Renovate (2026-12-08): #74 mezclado (`ab84cf1`) y #75 (`glob` v15) cerrado sin mezclar; los `overrides` de `js-beautify` siguen hasta que publique una versión con `glob` corregido. Al cerrar la sesión no hay PR abiertos; sigue la rama remota `renovate/minor-patch` sin PR (sin borrar).

Entorno local: `composer install` en `tools`, `npm ci` en `apps/web`, reconstruir la imagen de la API y recrear Mailpit. Las migraciones del 0.8 no están aplicadas en la base `horarios`. Quien tenga el volumen de PostgreSQL ya creado añade `HORARIOS_RESOLVER_PASSWORD` a `.env` y repite `init-roles.sh` (SYSADMIN §5).

## Siguiente paso concreto

**Paso 0.9, entrega 1** (núcleo de auditoría de escritura; spec §15 y ADR-004): `implementer`, en sesión limpia. Incluir un test que verifique H-03 del ADR-004 (excepción SQL capturada dentro de `runFor()`: ¿responde bien sin guardar?). PA-01 a PA-05 quedan en el ADR-004. `apps/api/.env.example` (`APP_LOCALE=es`, etc.) lo edita el usuario en la entrega 4.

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
