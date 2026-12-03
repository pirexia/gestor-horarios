# memory.md — Estado del proyecto

> Se actualiza tras cada hito y al cerrar cada sesión (`CLAUDE.md §2`).

## Estado actual (cierre de sesión, 2026-12-01)

- **Pasos 0.1 a 0.6 completados y mezclados en `develop`** (último: `1075067`, PR #22 de Renovate). Sin PR abiertos; el único issue abierto es el Dependency Dashboard #14. CI con 7 checks requeridos en `develop`, `staging` y `main`, todos probados en rojo (PR #10). Verificado al cierre: Pest 15/15 contra PostgreSQL 19.0 en el contenedor, CI en verde en cada PR.
- **Plataforma**: Node 26 (LTS) en imagen, CI y `engines`; PostgreSQL 19 en desarrollo y CI (D-43; producción se decide en el 0.12/0.13 con 19.1+). Rama por defecto del repositorio: `develop`.
- API en `apps/api` (Laravel 13.44, PHP 8.4): `GET /api/health`, autodescubrimiento de módulos, OpenAPI a mano. `compose.yaml` con postgres, redis, mailpit, api (8010) y web (5183); el worker, en el perfil `worker`. `laravel-boost` conectado.
- Web en `apps/web` (Vue 3.5, TypeScript 6.0.3, Vite 8, Tailwind 4, shadcn-vue): `apiFetch`, i18n es-ES/en/pt-PT, `lint:i18n`, Vitest y Playwright. Servicio `web` en 5183.
- Decisiones del 0.4 en `docs/adr/ADR-001-estructura-de-la-api.md`.

## Trabajo en curso

**Paso 0.7 · Núcleo multi-organización** (2026-12-02): `ADR-002` ACEPTADA y especificación en `docs/specs/0.7-nucleo-multiorganizacion.md` (PR #26 mezclado). **Tramo 1 (roles y RLS) hecho** en `feature/CORE-aislamiento-organizacion`, verificado en el entorno real: roles aplicados, `migrate:fresh` como owner, Pest 51/51, Pint y Larastan limpios (el CI y el Playwright real aún no han corrido). Issues: #24 (se cierra con el paso), #25 (alinear skills con ADR-002), #28 (entornos y `sslmode`, 0.12), #29 (particiones y `foreign()`, 0.8), #30 (guarda del worker y privilegios de `jobs`, tramo 3), #31 (función del login, 1.2). **Tramo 2 (contexto de organización y ORM) hecho** en `feature/CORE-contexto-organizacion` (2026-12-02; código verificado hasta `168a657`: Pest 86/86 en el contenedor, Pint y Larastan limpios, sabotajes de REQ-CORE-001, 002, 003, 009, 016, 017, 018, 022, 023, 024, 037, 047, 048, 049, 050, 051, 052 y 053 vistos en rojo; DEC-23 y DEC-24 en la spec; sin push ni PR). **Correcciones de la revisión del tramo 2** (`security-reviewer` y `db-reviewer`, 2026-12-02, mismas rama y fecha): DEC-25 (FK de `organization_id` a la raíz con `ON DELETE RESTRICT`; ADR-002 intacto; D-48 en el plan y ADR-003 (0.8) la formalizará) y DEC-26 (prefijo de caché por operación con *property hook*, guarda de drivers `redis`/`database`); índice hijo de `foreign()`; operaciones sobre instancia ajena (`ForeignOrganizationRecord` y predicado en `newModelQuery()`); T-17 sobre todo `app/` salvo `app/Support`; piezas de prueba HTTP fuera de `app/` (`Tests\Fixtures\Http\TestingServiceProvider`); `$hidden`; `public_id` de sonda `text` con CHECK ULID; `CACHE_STORE=redis` en `ci-e2e-real.yml`. Verificado hasta `93cc2a9` (Pest 146/146, Pint y Larastan limpios); sabotajes vistos en rojo. Diferidos a issue: db#6, db#7, db#12, sec#9. **Pendiente para el tramo 3**: el E2E real arranca la API como proceso aparte y necesita cargar el proveedor de pruebas HTTP (DEC-24) sin que `app/` lo conozca (propuesta: variable de entorno del arranque del servidor de pruebas, fuera de `app/`). **Queda**: subir la rama y abrir PR; tramo 3 (colas, planificador, gancho del worker, REQ-CORE-010 a 015, 019, 038 a 046, 054 y E2E real, más ShouldBeUnique de REQ-CORE-017); revisiones finales (`security-reviewer`, `db-reviewer`, `doc-precheck` + `doc-reviewer`). No mezclar a `staging` sin cerrar REQ-CORE-044. **Tramo 3a (worker y contrato de jobs) hecho** en `feature/CORE-colas-y-e2e` (2026-12-03, sin push ni PR): REQ-CORE-011, 012, 013, 017 (liberación), 038, 039, 040, 041, 042, 043, 044 (privilegios de colas), 055 y 056, más #42 y DEC-44; DEC-39 A (subclase de `CallQueuedHandler`), DEC-41 A, DEC-45 A. Código verificado hasta el último commit de la rama: Pest 216/216 en el contenedor (tras la tanda de correcciones de security-reviewer y db-reviewer), Pint y Larastan limpios; sabotajes vistos en rojo (informe de la sesión). Migración `2026_12_03_000001` aplicada en la base de desarrollo. **Queda**: 3b (planificador, poda, purga: REQ-CORE-010, 014, 019, 045, 046) y 3c (E2E real e imagen: 054, 050 ampliado); revisiones finales de `security-reviewer`, `db-reviewer`, `doc-precheck` y `doc-reviewer`.

## Siguiente paso concreto

1. Subir el tramo 1 con su PR a `develop` y esperar el CI (primera ejecución del script de roles en Actions); después, tramo 2.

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
