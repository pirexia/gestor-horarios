# memory.md — Estado del proyecto

> Se actualiza tras cada hito y al cerrar cada sesión (`CLAUDE.md §2`).

## Estado actual (cierre de sesión, 2026-12-10)

- **Pasos 0.1 a 0.9 completados** (el 0.9: #97 `676299a`, #98 `448adf2`, #100 `a656377`, #102 `be9c473` y cierre #104 `c26bf0b`).
- `staging` y `main` siguen en el commit inicial (`776234d`). Decisión del usuario (2026-12-08): `staging` se promociona cuando toque según el plan; quiere montar un servidor Red Hat 10 y clonar desde `staging` (el despliegue exige antes el 0.12 y el 0.13).
- **Plataforma**: Node 26, PostgreSQL 19 en desarrollo y CI (D-43). Rama por defecto: `develop`. Cuatro roles de base de datos (`horarios_owner`, `horarios_app`, `horarios_platform`, `horarios_resolver`; D-50), con contraseñas solo en `.env`.
- API en `apps/api` (Laravel 13, PHP 8.4); web en `apps/web` (Vue 3, TypeScript 6). `compose.yaml` con postgres, redis, mailpit, api (8010) y web (5183); perfiles `worker`, `tools` y `e2e` (`e2e-seed`, `e2e-api` y `e2e-console`).
- Comandos: `podman compose --profile tools run --no-deps --rm tools …` (sin `--no-deps` tumba contenedores); migraciones con `--database=pgsql_owner`; el perfil `e2e` y Pest comparten `horarios_test`. Los tests REQ-CORE-054, 050, 029 y 011 se saltan en `tools` (no ve `compose.yaml` ni `.github`): para ejecutarlos, montarlos en `/var/compose.yaml` y `/var/.github` en lectura.
- Decisiones: `ADR-001` a `ADR-004`; specs `0.7`, `0.8` y `0.9-auditoria-i18n.md` (DEC-92 a 121). **D-49** un correo = una organización; **D-50** cuarto rol; **D-51** transacción por petición en cerrado (revierte con excepción o 5xx; un 4xx devuelto con `return` confirma).

## Trabajo en curso

**Paso 0.9 COMPLETADO y mezclado** (2026-12-10): entregas #97, #98, #100 y #102 y PR de cierre #104 (squash `c26bf0b`, 8/8 checks; cierra #91 y #99). Revisiones hechas: `security-reviewer` (sin críticos ni altos; 3 medios corregidos), `db-reviewer` (3 bajos), `doc-precheck` y `doc-reviewer` (3 medios y 6 bajos corregidos). Pest 1228 y 8 omitidos en local (7 de ficheros fuera de `apps/api` que el CI sí ejecuta y 1 cruce API↔web que `lint:i18n` hace); CI en verde. Spec con DEC-92 a 125; D-51 en el plan.

Issues abiertos de este paso: **#90** (`sev:media`, auditoría de las tablas pendientes en 1.1 a 1.5; comentario con la tabla de §5.9), **#79** (comprobar la paridad de cambios posteriores del padre) y **#103** (`sev:media`, `lang/*/validation.php`; resolver antes del 1.1). Issues `sev:baja` del cierre: #105 (`recordRead` en un punto de guardado), #106 (actor nulo en HTTP autenticado, para el 1.2), #107 (bajos de `db-reviewer`: guarda de tabla vacía e índices de `platform_audit_logs`) y #108 (renombrar el paso de siembra de `ci-e2e-real.yml`). Falta demostrar una vez en CI los sabotajes de `lint:i18n` (norma del 0.6).

**Tarea del usuario**: editar `apps/api/.env.example` (`APP_LOCALE=es`, `APP_FALLBACK_LOCALE=es`, `AUDIT_READ_QUOTA_PER_MINUTE=30` y `CACHE_STORE=redis`, porque con el driver `database` el cupo de lecturas no limita).

Pendientes para pasos posteriores: `roles:sync-templates` termina con error si una organización no tiene sus 8 roles de sistema (los crea el 1.6). P-01 a P-07 del ADR-003. Issues abiertos: `sev:baja` #77 a #82, #84 (1.6) y #92 (1.1); `sev:media` #88 (AUTH, 1.1, 1.2 y 1.4), #89 (PERM, 1.5 y 1.6), #90 (auditoria, 1.1 a 1.5) y #103. Para el 1.1: la base admite `code`, `name` y `given_name` vacíos y un municipio de solo espacios. Para el 1.14: un trabajo con actor estampado que lea datos sensibles debe revalidar permiso y ámbito.

Renovate (2026-12-08): #74 mezclado y #75 (`glob` v15) cerrado sin mezclar; los `overrides` de `js-beautify` siguen hasta que publique una versión con `glob` corregido. Sigue la rama remota `renovate/minor-patch` sin PR (sin borrar). Revisar `gh pr list --author "app/renovate"` al empezar.

Entorno local: `composer install` en `tools`, `npm ci` en `apps/web`, reconstruir la imagen de la API. La base `horarios` está al día (migraciones hasta `2026_12_09_000002`). Quien tenga el volumen de PostgreSQL ya creado añade `HORARIOS_RESOLVER_PASSWORD` a `.env` y repite `init-roles.sh` (SYSADMIN §5).

## Siguiente paso concreto

**Paso 0.10 · Generador de módulos y tests de arquitectura** (plan §12), en sesión limpia: leer `memory.md` y el plan, revisar `gh pr list --author "app/renovate"`, y empezar por `spec-writer` si el paso lo pide. Antes del 1.1: #103 y #99 (cerrado) ya resueltos o planificados; #88 y #89 siguen abiertos.

Notas de procedimiento: `janitor` no acepta órdenes de mezcla reenviadas por la sesión; la mezcla la ejecuta la sesión. Cada comando de git o `gh` que cambie estado se pide con formulario, también los commits que hace `implementer`.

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
