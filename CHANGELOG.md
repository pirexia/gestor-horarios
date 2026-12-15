# Changelog

Formato basado en [Keep a Changelog](https://keepachangelog.com/es-ES/1.1.0/). Una entrada por paso del plan mientras no haya versiones publicadas.

## [Sin publicar]

- **Corrección: `.claude/settings.json` bloquea más variantes de `.env` (#68)**: la lista cerrada de `Read(...)` incluye ahora `.env.dev`, `.env.development`, `.env.prod`, `.env.test`, `.env.e2e`, `.env.docker`, `.env.ci`, `.env.bak` y `.env.old`, en la raíz y en `apps/*`. `.env.example` sigue legible: el comodín `.env.*` lo bloquearía y obligaría a renombrar la plantilla (`composer.json`, workflows, `SYSADMIN.md`, `check-prod-image.sh`, tests).
- **Corrección: alertas de Dependabot en minimatch y glob (#59)**: `overrides` acotados a `js-beautify` en `apps/web/package.json` (glob 13.0.7 → 14.0.7, minimatch anidado 10.2.6 → 11.0.10), porque `npm update` no basta (el parche de minimatch solo existe en 11.x y el de glob exige salto mayor, y el único camino de `npm audit fix --force` degradaría `@vue/test-utils`). Solo dependencias transitivas de desarrollo (`@vue/test-utils` → `js-beautify`); no llegan a producción. Retirar los `overrides` cuando `js-beautify` publique una versión con glob y minimatch corregidos.

### Paso 0.12 · Imágenes, Quadlet y secretos (en cierre; spec `docs/specs/0.12-imagenes-quadlet-secretos.md`, ADR-005 en PROPUESTA)
- **API lista para desplegar y especificación, entrega 1 (#134)**: spec aprobada con las preguntas de §16 resueltas con la opción A (OPEN-12-01 a 18; DEC-163 a DEC-180) y API preparada para la imagen de producción. [REQ-CORE-931 a 935]
- **Web de producción (#136)**: CSP y cabeceras de la SPA en la imagen `prod`, con mismo origen y sin proxy en producción. [REQ-CORE-936 a 938]
- **Imágenes, SBOM y firma (#137)**: `build-images` para API y web, SBOM, firma y bases fijadas por digest. Verificado en CI real en el push a `develop`: publicación, firma y verificación de las imágenes de API y web. [REQ-CORE-939 a 944]
- **Enlace de paquetes GHCR (#138)**: los paquetes de GHCR quedan enlazados con el repositorio. [REQ-CORE-941]
- **Unidades Quadlet, secretos y `quadlet-lint` (#139)**: inventario de unidades, red externa y `Wants=` + `After=` sin IP escritas a mano, secretos por unidad, migraciones en unidad de un solo uso y `quadlet-lint` en CI. Verificado en CI real: `quadlet-lint`. [REQ-CORE-931, 945 a 951]
- **Humo de despliegue con Podman (#140)**: prueba de despliegue en CI con Podman 5.7.0 que cubre migraciones, RLS, guardas, reinicios de la API y de PostgreSQL, rotación de la contraseña de `horarios_app` y reversión. Verificado en CI real con esa versión. [REQ-CORE-936, 952 a 954, 956]
- **OpenSSF Scorecard (#141)**: workflow de Scorecard añadido. Pendiente de verificar: su publicación. [REQ-CORE-955]
- **ADR-005 y documentación (#142)**: ADR-005 (despliegue, imágenes, Quadlet y secretos), en PROPUESTA hasta que el usuario lo apruebe, y documentación de operación, arquitectura, controles de seguridad y expediente. [REQ-CORE-957 a 959]
- **Hallazgos abiertos** (clasificados, `sev:media`, sin resolver en este paso): #135, la guarda de entorno de despliegue se desactiva con `APP_ENV=local` y con `--env=local` [REQ-CORE-931]; #143, el humo de despliegue prueba imágenes distintas de las que se publican [REQ-CORE-952]; #144, la consola de plataforma no tiene E2E real [REQ-CORE-949].
- **Pendiente de cierre, no verificado**: promoción a `staging` y `main`, escaneo semanal de imágenes publicadas [REQ-CORE-944], publicación de Scorecard [REQ-CORE-955] y las demostraciones en rojo en CI de REQ-CORE-960.

### Paso 0.11 · Expediente de cumplimiento y documentación raíz (completado el 2026-12-14; spec `docs/specs/0.11-expediente-cumplimiento.md`)
- **Spec, D-52 y comprobación automática, entrega 1 (#127)**: spec aprobada con las diez respuestas recomendadas; D-52 (los requisitos puramente documentales quedan exentos del E2E real si tienen comprobación automática con control positivo y rojo demostrado). `lint:docs` (`apps/web/scripts/lint-docs.mjs`, reglas D1 a D12, sin dependencias nuevas) en el job requerido de la web, con lista privada opcional de términos fuera del repositorio (`DOCS_TERMINOS_PRIVADOS`). Plantilla de módulo con `Estado` en los cinco ficheros y `timestampTz()->useCurrent()` (#119, #120). [REQ-CORE-928 a 930]
- **Arquitectura y contribución, entrega 2 (#128)**: `ARCHITECTURE.md` (capas, aislamiento, catálogo de módulos, reglas de frontera e índice de ADR) y `CONTRIBUTING.md` (equipo interno y agentes; ramas, commits, PR, `make:module` y `lint:docs`); README al día (#126). [REQ-CORE-915 a 918, 923]
- **Seguridad y operación, entrega 3 (#129)**: `SECURITY.md` (canal privado, sin plazos numéricos, controles implementados y previstos), `RUNBOOK.md` ampliado (fuga, secreto expuesto, colas) y cabecera de `SYSADMIN.md` (#125). [REQ-CORE-919, 922]
- **Privacidad y expediente, entrega 4 (#130)**: `PRIVACY.md` (RAT con dos escenarios de responsable; #121) y `docs/cumplimiento/` (matriz CMP trazable al §7 del plan, preguntas jurídicas e índice de evidencias, sin evidencias en Git). [REQ-CORE-920, 921, 924 a 926]
- **ISMS, entrega 5 (#131)**: `docs/security/isms/` de nivel producto (política, riesgos, SoA, incidentes, proveedores, EIPD y continuidad); la versión rellenada vive fuera de Git. [REQ-CORE-927]
- **Revisiones de cierre**: `security-reviewer` (sin críticos ni altos; 3 medios y 6 bajos: incidencias de seguridad en *security advisory* privado primero (D-53, `CLAUDE.md` v0.2.3), ESLint amplía la prohibición de almacenamiento persistente, D10e detecta más patrones de secretos, robustez de `lint:docs`), `labor-reviewer` (sin críticos ni altos; [PVJ] en las skills, #122; CMP-OPEN-16 y 17), `doc-precheck` y `doc-reviewer`. Rojo de `lint:docs` demostrado en CI en la rama de cierre (PR #132): el commit de sabotaje `aca1a10` quitó el aviso de borrador de `PRIVACY.md` (regla D8), el job web falló en el paso `lint:docs` (run 49395853381) y `ae433ac` lo revirtió. Todo el expediente es borrador sin valor jurídico hasta el DPO (D-35).

### Paso 0.10 · Generador de módulos y reglas de arquitectura (completado el 2026-12-14; spec `docs/specs/0.10-generador-modulos.md`)
- **Registro de módulos y alias provisionales, entrega 1 (#110)**: descriptor de módulo y registro en memoria con validaciones (código, dependencias, ciclos, esenciales, claves de permiso y ámbitos), sin escribir en `modules` ni `permissions`. Alias `permission` y `module-enabled` que deniegan siempre con 403 hasta el 1.5 y el 1.1. Reglas de arquitectura de rutas con permiso, frontera entre módulos (INV-007), propiedad de tablas y estructura de módulo, cada una con control positivo. [REQ-CORE-902, 907 a 910]
- **Generador `make:module`, entrega 2 (#112)**: crea proveedor, descriptor, rutas, idiomas desde el registro, test de registro y, con `--entity`, tabla con RLS, modelo auditable y test de aislamiento. Solo en `local` y `testing`, valida antes de escribir y nunca sobrescribe; `--dry-run`, `--timestamp` y, para el *fixture*, `--path`, `--namespace`, `--lang-path` y `--tests-path`. *Fixture* dorado `ZFIX` regenerado idéntico byte a byte. [REQ-CORE-900, 901, 903 a 906, 911]
- **Web y E2E, entrega 3 (#114)**: regla de frontera y de registro de módulos en la SPA (`apps/web/scripts/module-rules.mjs`) y E2E real del módulo generado (aislamiento, «no encontrado» y auditoría), en rojo con la función rota. [REQ-CORE-912 a 914]
- **Cambios de comportamiento**: alias de *middleware* `organization`; `serve=false` en el disco local (la API no sirve ficheros); `created_at` y `updated_at` del *stub* con `timestampTz()->useCurrent()`.
- **Revisiones de cierre**: `security-reviewer` (sin críticos ni altos; 4 medios y 2 bajos corregidos), `db-reviewer` (1 medio y 3 bajos corregidos), `traductor` (2 claves). Límites conocidos y desviaciones en la spec §17; abiertos `sev:baja` #113 y, por abrir, B-1 y B-4.

### Paso 0.9 · Auditoría transversal e i18n (completado el 2026-12-10; ADR-004, spec `docs/specs/0.9-auditoria-i18n.md`)
- **Auditoría de escritura transversal, entrega 1 de 4** (ADR-004): contrato `Auditable` y escritura automática de los modelos auditados, con fallo en cerrado (si no se puede registrar, la escritura no se confirma), prohibición de vías silenciosas de escritura, actor y correlación en HTTP, consola y colas, eventos explícitos y mapa de cobertura por tabla (las tablas sin paso responsable quedan `pendiente`). [REQ-CORE-084 a 090, 058]
- **Anexo inmutable de `audit_logs`** (entrega 1, #91 y #79 sin cerrar todavía): `horarios_app` solo puede anexar por columnas, sin fijar `id` ni `created_at`; un disparador fija `created_at`, y `OrganizationSchema::partition()` copia a las particiones los privilegios por columna del padre. [REQ-CORE-057]
- **Cambio de comportamiento: transacción por petición en cerrado**: una petición que lanza una excepción o responde 5xx revierte su transacción, con la respuesta intacta (#96). `runFor()` lanza `TransactionAborted` en vez de confirmar una transacción abortada, que antes respondía bien sin guardar nada (#95).
- **Regla T-17**: la prohibición de `toBase()` fuera de `app/Support` se aplica también a esa llamada (#94). [REQ-CORE-055]
- **Lectura sensible auditada, entrega 2 de 4**: los atributos sensibles quedan fuera de la serialización y solo se leen tras registrar su fila `read`, con finalidad de un registro cerrado y fallo en cerrado; sin usuario se deniega (DEC-121). Cupo por usuario y organización, `AUDIT_READ_QUOTA_PER_MINUTE` (30 por defecto), con `429` al superarlo. [REQ-CORE-091]
- **«No encontrado» indistinguible** (entrega 2): resolutor de `public_id` que responde el mismo 404 para lo ajeno, lo inexistente y lo mal formado, y emite `security.resource_not_found`. E2E real de auditoría (escritura, lectura sensible y «no encontrado»). [REQ-CORE-092]
- **Rastro de plataforma, entrega 3 de 4**: tabla compartida `platform_audit_logs` (solo anexar; `horarios_platform` solo tiene `INSERT` por columna, sin `id` ni `created_at`, que fija un disparador) y filas de inicio y fin de `organizations:purge-queue`, `queue:retry`, `queue:forget`, `queue:flush` y la poda diaria, sin identificadores de trabajos ni *payloads*. Si no se puede escribir el inicio, el comando no se ejecuta; si falla el fin, termina con código distinto de cero. Los recuentos de los `queue:*` son aproximados con *workers* concurrentes. Origen `scheduler` para las podas lanzadas por el planificador. [REQ-CORE-093, 057, 058]
- **Sincronización de plantillas auditada** (entrega 3): `roles:sync-templates` deja una fila `role_permissions.synced` por rol de sistema modificado, en la misma transacción que los cambios; si no se puede escribir, esa organización se revierte y las demás siguen. E2E real de consola (purga y sincronización) con servicio `e2e-console` y variable `E2E_CONSOLE`. [REQ-CORE-094]
- **i18n transversal, entrega 4 de 4**: registro único de idiomas de la API (`config/locales.php`: es-ES→`es`, en→`en`, pt-PT→`pt_PT`) con es-ES por defecto (D-18; `app.locale` y `app.fallback_locale`); paridad de claves, valores y parámetros en la API; claves usadas existentes; literales prohibidos en la API; manejador de clave ausente (excepción en `local`/`testing`/desarrollo, registro `i18n.missing_key` y respaldo es-ES en producción) en API y web. [REQ-CORE-095 a 098]
- **`lint:i18n` ampliado** (entrega 4): compilador de plantillas de `vue/compiler-sfc`, literales visibles en cualquier `<template>` y en `document.title`, `alert`, `confirm` y `prompt`, paridad de parámetros, claves referenciadas y cruce de registros API↔web (solo aviso si no ve `apps/api`; falla con `CI`). E2E real de idioma (`en` y `pt-PT` en el estado del servicio y en la página no encontrada). [REQ-CORE-095 a 099]
- **Correcciones de las revisiones de cierre**: los atributos sensibles exigen política `oculto` y cast `encrypted` (INV-008); `queue:clear` y `queue:retry-batch` quedan vetados (borrado y reencolado masivos entre organizaciones sin rastro) y todo `queue:*` debe estar clasificado por un test; `ModelNotFoundException` produce el mismo 404 indistinguible, se prohíben `*OrFail` y los parámetros de ruta tipados con modelo y la vinculación implícita usa `public_id` (cierra #99); aviso crítico si se revierte una petición que respondía 2xx/3xx (D-51); valores acotados en eventos explícitos y `read` solo por `recordRead`; el cupo de lecturas solo es fiable con `CACHE_STORE=redis`. [REQ-CORE-084, 088, 091, 092, 093]
- **Documentación del paso**: skills `auditoria`, `modulo-nuevo`, `migracion-segura`, `i18n`, `aislamiento-organizacion`, `colas-y-workers` y `permisos-y-roles`; `SYSADMIN.md` y `RUNBOOK.md`; borrador del RAT de auditoría (`docs/specs/0.9-privacidad-rat.md`, sin valor jurídico hasta el DPO). Decisión D-51 (transacción por petición en cerrado).

### Paso 0.8 · Modelo de datos núcleo (completado el 2026-12-08; ADR-003, spec `docs/specs/0.8-modelo-datos-nucleo.md`)
- **Cimientos de esquema** (entrega 1, #76): cuarto rol `horarios_resolver` (D-50), privilegios explícitos sin valores por defecto y ayudante de esquema ampliado (`public_id`, claves foráneas y particiones). [REQ-CORE-061, 062, 063, 065, 066, 073, 079]
- **Organizaciones** (entrega 2): raíz `organizations` con RLS, estados y disparadores de transición y de solo lectura en `archivada` (con bloqueo consultivo frente a escrituras concurrentes); resolutor real de `public_id` y enumerador de organizaciones activas, que sustituyen a los que denegaban (#34, #40). [REQ-CORE-060, 061, 064, 073, 074, 080]
- **Branches y personas** (entrega 2): tablas `branches` y `people` sin `DELETE` y con `UPDATE` por columna, código de branch inmutable y zona IANA validada en servidor y base de datos. [REQ-CORE-067 a 072, 081, 083]
- **Trazas sin argumentos** (entrega 2): la imagen de la API fija `zend.exception_ignore_args=On` para que una excepción de conexión no conserve la contraseña.
- **Usuarios e identidades** (entrega 3): `users` y `user_identities`, correo normalizado único en toda la plataforma (D-49) y normalizador único; vínculos de identidad inmutables (DEC-91). [REQ-AUTH-001 a 006]
- **Permisos y roles** (entrega 3): catálogos `modules`, `permissions`, `role_templates` y `role_template_permissions`; `roles`, `role_permissions` y `role_assignments`, con los roles de sistema protegidos por disparador y el ámbito validado en servidor. [REQ-PERM-001 a 006, REQ-CORE-075]
- **Sincronización de plantillas** (entrega 3): comando `roles:sync-templates`, de ejecución única, con bloqueo por organización (SYSADMIN). El ayudante de esquema deja de conceder `UPDATE` de tabla por defecto (#85). [REQ-PERM-002, REQ-CORE-061]
- **Suscripciones de módulos** (entrega 4): `module_subscriptions`; la plataforma da de alta y la organización solo activa o desactiva. [REQ-CORE-076]
- **Auditoría particionada** (entrega 4): `audit_logs` de solo anexar, particionada por año de `occurred_at` (2026 a 2028, límites en UTC, sin `DEFAULT`), con los mismos privilegios en el padre y en cada partición; ningún rol de la aplicación puede crear tablas ni particiones. [REQ-CORE-077 a 079]
- **E2E real sobre `branches`** (entrega 4): aislamiento entre organizaciones en listado y detalle contra una tabla real. [REQ-CORE-082]
- **Correcciones de revisión** (entrega 4): el `down()` de las migraciones de auditoría se niega a borrar particiones con datos almacenados; procedimiento local del E2E real corregido (la SPA va por Vite, no por la API del puerto 8023); `SYSADMIN.md` al día con los privilegios por defecto; `RUNBOOK.md` nuevo con la partición anual. [REQ-CORE-079]

### Paso 0.7 · Núcleo multi-organización (2026-12-02 a 2026-12-04; ADR-002, spec `docs/specs/0.7-nucleo-multiorganizacion.md`)
- **Roles y RLS** (tramo 1, #32): `horarios_owner`, `horarios_app` y `horarios_platform` (`infra/postgres/init-roles.sh`), RLS con `FORCE` y `WITH CHECK`, `OrganizationSchema` y catálogo de RLS; toda la suite y la API como `horarios_app`. [REQ-CORE-004 a 036]
- **Contexto y ORM** (tramo 2, #44): `OrganizationContext`/`runFor()`, `OrganizationScope`, `BelongsToOrganization`, resolutores, caché con prefijo por organización, comandos de consola con contexto y regla T-17. FK de `organization_id` a la raíz con `ON DELETE RESTRICT` (DEC-25, D-48). [REQ-CORE-001 a 053]
- **Worker y contrato de jobs** (3a, #46): estampado de `organization_id`, `OrganizationCallQueuedHandler`, `PlatformConnectionGuard`, lista cerrada de jobs de plataforma, saneado de excepciones en `failed_jobs`, colas en `pgsql`. [REQ-CORE-011 a 044, 055, 056]
- **Planificador, poda y purga** (3b, #58): `ActiveOrganizations`/`OrganizationDispatcher`, poda diaria de colas con `horarios_platform` y lista cerrada de comandos, `organizations:purge-queue`, servicio `scheduler` en `compose.yaml`. [REQ-CORE-010, 014, 019, 045, 046]
- **Cierre del paso** (revisiones finales de `security-reviewer` y `db-reviewer`): migración `2026_12_04_000001` que recorta `horarios_platform` a `SELECT` y `DELETE` en las tablas de colas; migraciones de privilegios que fallan si falta un rol; `lock_timeout` del owner y topes de sesión de plataforma; contraseñas fuera del log de PostgreSQL; purga exhaustiva sobre lo estampado (#57); guarda de caché ampliada a `session.store` y reglas T-17 para `Cache::store/driver/flush` y `Redis::`; skills `aislamiento-organizacion`, `postgres-rendimiento`, `colas-y-workers` y `migracion-segura` alineadas con ADR-002 (#25).

#### Entrega 3c: E2E real de aislamiento e imagen sin `tests/` (#60, 2026-12-03)
- E2E real de aislamiento entre organizaciones contra APIs reales (`php -S` con el router `tests/Fixtures/E2E/server.php`, `APP_ENV=testing`, organización desde `HORARIOS_E2E_ORGANIZATION_ID`), con semilla y manifiesto; `ci-e2e-real` pasa a `testing`, base `horarios_e2e`, tres procesos de API y cola `database` real (sin la excepción `sync`). Perfil `e2e` de `compose.yaml`. [REQ-CORE-054, REQ-CORE-050, #43]
- Constructor Eloquent de organización (`OrganizationBuilder`): el predicado de organización ya no se escapa con `orWhere()` en la ruta sin scope (`newQueryWithoutScopes()`, `withoutGlobalScopes()`, `update`/`delete` masivos); en la ruta con scope no se duplica; `forceDelete()` también lo lleva. Lo que el Builder no cubre (insert/upsert masivos, pivotes sin modelo, `getQuery()`, `truncate`…) lo frena la RLS y está prohibido fuera de `app/Support` (T-17). [REQ-CORE-002, REQ-CORE-003]
- La imagen de producción no lleva `tests/` ni `phpunit.xml` (`.dockerignore` y comprobación en la etapa `build`); `routes/testing.php` pasa a `tests/Fixtures/Http/routes.php`. [DEC-43]

### Renovate: TypeScript 7 bloqueado (2026-11-30)
- `renovate.json` no propone TypeScript ≥7 hasta que `typescript-eslint` y `vue-tsc` lo soporten (API programática en la 7.1).

### Flujo de arreglo urgente (2026-11-30, D-44)
- `develop` deja de exigir historial lineal para admitir el *merge commit* de la reconciliación `staging` → `develop`; `staging` y `main` lo mantienen. `CLAUDE.md` §3, `pr-check` y `espera-ci` describen el flujo.

### PostgreSQL 19 (2026-11-30, D-43)
- `compose.yaml`, `ci-api` y `ci-e2e-real` pasan de PostgreSQL 18 a 19; la documentación (`CLAUDE.md` §1, plan §9, `README.md` y `SYSADMIN.md`) lo refleja. Producción se decide en el 0.12/0.13.
- Para el entorno local hay que recrear el volumen `horarios-postgres-data`: PostgreSQL 19 no abre los datos de la 18.

### Node 26 (2026-11-30)
- Node 26 (LTS desde el 28 de octubre de 2026) en el Containerfile web (antes 24), en `ci-web` y `ci-e2e-real` (antes 22) y en `engines` (≥26): una sola versión en desarrollo, CI e imagen.

### Corrección: base de datos de los tests (2026-11-30)
- Los tests de la API usaban la base de desarrollo dentro del contenedor, no `horarios_test` (issue #17): `phpunit.xml` fuerza ahora `DB_DATABASE` también en `<server>` y un test lo vigila.

### Paso 0.6 · CI/CD (2026-11-30)
- Workflows `ci-api`, `ci-web`, `ci-e2e-real`, `dependency-scan` (Trivy) y `sast` (Semgrep CE y CodeQL), con acciones fijadas por SHA y permisos mínimos.
- `renovate.json` (lunes antes de las 6:00 Europe/Madrid, sin automerge), `.trivyignore` con caducidad y `CODEOWNERS`.
- Protección de `develop` (PR y 7 checks requeridos) y de `staging` y `main` (7 checks, historial lineal, sin *force push*), también para administradores.
- Cada check demostrado en rojo con un fallo deliberado (PR #10, cerrado sin mezclar).
- Rama por defecto del repositorio: `develop`. App de Renovate instalada (Dependency Dashboard #14; PR de bienvenida #13 cerrado).
- `CLAUDE.md` v0.2.1 (D-42): sesión siempre en Sonnet y Opus solo vía `architect` y `spec-writer`.
- Pendiente conocido: cobertura de Semgrep limitada (no marca `eval` con literal ni `$_GET` directo); `build-images`, `quadlet-lint` y Scorecard aplazados al despliegue.

### Paso 0.5 · Esqueleto del frontend (2026-11-30)
- SPA en `apps/web`: Vue 3.5, TypeScript 6.0.3, Vite 8, Tailwind 4 y shadcn-vue (Reka UI) con un `Button` como patrón; versiones exactas fijadas en `package.json`.
- `apiFetch` (cookie de sesión + `X-XSRF-TOKEN` en escrituras) con errores tipados `ApiError` y `NetworkError`; ESLint prohíbe `fetch` directo y `localStorage`/`sessionStorage`.
- i18n con registro de idiomas ampliable (es-ES, en y pt-PT, carga bajo demanda) y `lint:i18n`, que exige las mismas claves y cero literales en las plantillas.
- Vitest (10 tests) y Playwright con dos proyectos: `simulado` (3) y `real` (1), este último demostrado en rojo con la API parada.
- `infra/containers/web/Containerfile` multietapa (`dev`, `build`, `prod` con nginx sin privilegios) y servicio `web` en el compose (5183).
- Pendiente conocido: `npm audit` marca 5 avisos moderados (`minimatch`, vía `@vue/test-utils` → `js-beautify`), solo en herramientas de test.
- Sin `@tanstack/vue-table`, `lucide-vue-next` ni `@vueuse` hasta que algo los use; sin `pinia` (se añadirá con el primer estado compartido real) ni TypeScript 7 (`typescript-eslint` 8.74 declara `<6.1.0`).

### Paso 0.4 · Esqueleto de la API (2026-11-30)
- Laravel 13 en `apps/api` con Pest 5, Larastan (nivel 6), Pint y Laravel Boost; sin el modelo `User` ni Vite del esqueleto.
- `ModuleLoader` con `modules:cache` y `modules:clear` (parte de `optimize`); probado con módulos de `tests/Fixtures`.
- `GET /api/health`: 200 `{"status":"ok"}` o 503 sin detalle (D-34).
- OpenAPI a mano (`openapi.yaml` y `openapi/paths/`) y `OpenApiTest` que la mantiene sincronizada con las rutas.
- `infra/containers/api/Containerfile` multietapa (`dev` y `prod`); `api` y `worker` (perfil `worker`) en el compose.
- ADR-001 (estructura de la API). Los ADR de aislamiento y modelo de datos pasan a ADR-002 y ADR-003.
- Base `horarios_test` forzada en `phpunit.xml` para no tocar la de desarrollo.

### Paso 0.3 · Entorno de desarrollo (2026-11-30)
- `compose.yaml` con PostgreSQL 18, Redis 8 y Mailpit; red externa `horarios-net` y prefijo `horarios-`.
- Puertos propios (PE + 10) en 127.0.0.1: 5442, 6389, 8035 y 1035.
- `.env.example` y `SYSADMIN.md` (puesta en marcha, puertos, operación).
- api y worker pasan al 0.4 y web al 0.5; el simulador OIDC nace en un paso por fijar antes del 1.4.
- Volúmenes con nombre fijo `horarios-postgres-data` y `horarios-redis-data` (D-28).

### Paso 0.2 · Configuración de Claude Code (2026-11-30)
- `CLAUDE.md` v0.2.0 completo (12 KB).
- `.claude/settings.json` con permisos y ganchos; `block-protected-branch.sh` con su test y `format-on-edit.sh`.
- 13 agentes (los 12 de plataforma-educativa reescritos más `labor-reviewer`).
- 22 skills: 18 adaptadas y 4 nuevas (`reglas-laborales`, `entra-id`, `planificacion`, `tiempo-y-turnos`).
- Plugins locales `paso-activo` y `linea-estado`; `.mcp.json` con `laravel-boost` y `playwright`.
- Plantilla de módulo, índice de ADR, métricas de agentes y guía `docs/SETUP-CLAUDE-CODE.md`.
- Plan v0.4.0: decisiones D-39 a D-41 y perfil laboral de Portugal [PVJ].

### Paso 0.1 · Repositorio en GitHub (2026-11-30)
- Repositorio público con ramas `main`, `staging` y `develop`.
- Dependabot (alertas y PR de seguridad), secret scanning con push protection y private vulnerability reporting.
- 33 etiquetas en lista cerrada; plantillas de issue y de PR.
