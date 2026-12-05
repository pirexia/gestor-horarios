# memory.md — Estado del proyecto

> Se actualiza tras cada hito y al cerrar cada sesión (`CLAUDE.md §2`).

## Estado actual (cierre de sesión, 2026-12-05)

- **Pasos 0.1 a 0.7 completados y mezclados en `develop`** (último commit `1c94258`, PR #70). El 0.7 (núcleo multi-organización: ADR-002, RLS, contexto, colas, planificador, E2E real) se entregó en #32, #44, #46, #58, #60 y el cierre #67; después #69 (alertas de Dependabot resueltas con `overrides` de `js-beautify`; alertas abiertas: 0) y #70 (`settings.json` bloquea más variantes de `.env`). Sin PR abiertos. CI con 8 checks (el job `image-prod` no es requerido). Verificado en el entorno real al cierre: Pest 356/356, Pint, Larastan, web, E2E real y imagen `prod` sin material de pruebas.
- **Plataforma**: Node 26, PostgreSQL 19 en desarrollo y CI (D-43). Rama por defecto: `develop`. Tres roles de base de datos (`horarios_owner`, `horarios_app`, `horarios_platform`) con contraseñas solo en `.env` (nunca al repositorio).
- API en `apps/api` (Laravel 13, PHP 8.4); web en `apps/web` (Vue 3, TypeScript 6). `compose.yaml` con postgres, redis, mailpit, api (8010) y web (5183); perfiles `worker` (worker y `scheduler`), `tools` y `e2e` (`e2e-seed` y `e2e-api`).
- Comandos: `podman compose --profile tools run --no-deps --rm tools …` (sin `--no-deps` tumba contenedores); migraciones con `--database=pgsql_owner`; el perfil `e2e` y Pest comparten `horarios_test`.
- Decisiones: `docs/adr/ADR-001` (estructura) y `ADR-002` (aislamiento, inmutable); la spec del 0.7 recoge DEC-23 a DEC-45.

## Trabajo en curso

**Ninguno.** El paso 0.7 está cerrado y la sesión también. El `.env` local de `apps/api` ya no define `DB_OWNER_*` ni `DB_PLATFORM_*` (comentadas, 2026-12-05): solo el servicio `tools` las recibe de compose desde el `.env` de la raíz. Issues abiertos por diseño: lista única en `PLAN-IMPLEMENTACION.md` §12, paso 0.7.

## Siguiente paso concreto

**Paso 0.8 · Modelo de datos núcleo** (`ADR-003`), en sesión nueva (CLAUDE.md §2: arrancar leyendo `memory.md` y el plan, resumir en 5 líneas y esperar confirmación):
1. Rama `docs/spec-0-8-modelo-datos-nucleo` desde `develop` (cada comando de git se pide al usuario con formulario).
2. `spec-writer` (Opus) redacta la especificación: `organizations`, `branches` (código, zona horaria, ubicación), `people`, `users`, `user_identities` (local y Entra), `roles`, `permissions`, `role_assignments` con ámbito, `modules`, `module_subscriptions` y `audit_logs` (solo anexar); convenciones de tipos de `PE ADR-029`.
3. **Decisión ya tomada (2026-12-04)**: un correo pertenece a **una sola organización**; el correo normalizado es único en toda la plataforma (coherente con D-47). Registrar como D-xx en el plan al redactar la spec.
4. El ADR-003 **debe formalizar DEC-25 y DEC-26 (D-48)**, el alcance de la tercera capa del aislamiento (RLS, `OrganizationScope`, `OrganizationBuilder`; lo que solo frena la RLS: `insert`/`upsert`, `DB::table()`, `getQuery()`, pivotes; issue #66) y las FK compuestas `NO ACTION`; también la variante `OrganizationSchema::createPartitioned` antes del primer módulo con una tabla grande (SCHED), la resolución real de `public_id` antes del contexto (#34, #40) y la función `SECURITY DEFINER` del login (#31, 1.2).
5. Plantear al usuario las decisiones abiertas **de una en una**, con la recomendada marcada. Revisiones: `db-reviewer` (migraciones) y `security-reviewer` (paso crítico) al final; `doc-precheck` y `doc-reviewer` al cerrar.

## Decisiones recientes

En 0.6: **D-42** (sesión siempre en Sonnet; Opus solo vía `architect` y `spec-writer`), **D-43** (PostgreSQL 19 en desarrollo y CI) y **D-44** (arreglo urgente: `develop` admite *merge commit*; `staging` y `main` lineales). Ver `PLAN-IMPLEMENTACION.md §0`. En 0.4 (`ADR-001`): OpenAPI a mano, un Containerfile multietapa, autodescubrimiento de módulos con módulos de prueba en `tests/Fixtures`; los ADR de aislamiento y modelo de datos pasan a ADR-002 y ADR-003. En 0.5: TypeScript 6.0.3 (no la 7), sin `pinia`, `@tanstack/vue-table`, `lucide-vue-next` ni `@vueuse` hasta que algo los use; `DataTable` aplazado a la primera tabla real. En 0.3: puertos PE + 10; el compose solo lleva infra hasta que existan los Containerfile. En 0.7 (spec `docs/specs/0.7-nucleo-multiorganizacion.md`, DEC-23 a DEC-45; D-47 y D-48 en el plan): RLS barrera primaria con tres roles; `organization_id` con FK a la raíz `ON DELETE RESTRICT`; prefijo de caché por operación; contrato de jobs con estampado de `organization_id` y lista cerrada de jobs de plataforma; `horarios_platform` recortado a `SELECT`/`DELETE` en las colas (decisión del usuario, 2026-12-04). En 0.8 (arranque): un correo = una sola organización (2026-12-04).

## Problemas abiertos

- **Renovate**: TypeScript 7 bloqueado (`allowedVersions <7` en `renovate.json`); **quitar la regla** cuando la 7.1 sea estable y `typescript-eslint` y `vue-tsc` declaren soporte.
- **Entorno local**: tras recrear el volumen de PostgreSQL hay que crear a mano `horarios_test` (los tests la exigen desde el #17); automatizarlo con un script de inicialización en el compose (sev:baja).
- **Semgrep**: cobertura limitada (plan, paso 0.6). `.env.example` sigue con valores de SQLite. Sin verificar en vivo: avance rápido a `staging`/`main` con checks requeridos.
- `README.md` dice «Todavía no hay código ejecutable» (sev:baja; al cierre de la fase 0).


- **Colas (resuelto en el 0.7)**: contrato de jobs, saneado de `failed_jobs`, poda diaria y purga por organización. Issues abiertos por diseño: la lista única está en `PLAN-IMPLEMENTACION.md` §12, paso 0.7. Los payloads no deben llevar datos de salud ni retributivos (INV-008; skill `colas-y-workers`).

- Protección de ramas activa desde el 0.6; el gancho local sigue como segunda barrera.
- Valores del XIX Convenio TIC y del perfil de Portugal pendientes de validación jurídica [PVJ].
- El token *fine-grained* tiene acceso a **todos** los repositorios: conviene restringirlo a los necesarios (mínimo privilegio, ISO 27001 A.8.2).
