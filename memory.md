# memory.md — Estado del proyecto

> Se actualiza tras cada hito y al cerrar cada sesión (`CLAUDE.md §2`).

## Estado actual (2026-12-15, paso 0.12 en cierre)

- **Pasos 0.1 a 0.11 completados; 0.12 en cierre (entregas 1 a 7 mezcladas: #134, #136 a #142)** (el 0.11: #127 a #131 y el PR de cierre; el 0.10: #110, #112, #114 y #118).
- `staging` y `main` siguen en el commit inicial (`776234d`). Decisión del usuario (2026-12-08): `staging` se promociona cuando toque según el plan; quiere montar un servidor Red Hat 10 y clonar desde `staging` (el despliegue exige antes el 0.12 y el 0.13).
- **Plataforma**: Node 26, PostgreSQL 19 en desarrollo y CI (D-43). Rama por defecto: `develop`. Cuatro roles de base de datos (`horarios_owner`, `horarios_app`, `horarios_platform`, `horarios_resolver`; D-50), con contraseñas solo en `.env`.
- API en `apps/api` (Laravel 13, PHP 8.4); web en `apps/web` (Vue 3, TypeScript 6). `compose.yaml` con postgres, redis, mailpit, api (8010) y web (5183); perfiles `worker`, `tools` y `e2e` (`e2e-seed`, `e2e-api` y `e2e-console`).
- Comandos: `podman compose --profile tools run --no-deps --rm tools …` (sin `--no-deps` tumba contenedores); migraciones con `--database=pgsql_owner`; el perfil `e2e` y Pest comparten `horarios_test`. Los tests REQ-CORE-054, 050, 029 y 011 se saltan en `tools` (no ve `compose.yaml` ni `.github`): para ejecutarlos, montarlos en `/var/compose.yaml` y `/var/.github` en lectura.
- **Generador**: `php artisan make:module` (solo `local` y `testing`; ver skill `modulo-nuevo`). Los alias `permission` y `module-enabled` deniegan siempre (403) hasta el 1.5 y el 1.1. Dorado `ZFIX` en `tests/Fixtures/Modules/Zfix`: si cambia un *stub*, hay que regenerarlo.
- Decisiones: `ADR-001` a `ADR-004`; specs `0.7`, `0.8`, `0.9-auditoria-i18n.md` (DEC-92 a 125) y `0.10-generador-modulos.md` (DEC-126 a 148) y `0.11-expediente-cumplimiento.md` (DEC-149 a 162). **D-52** requisitos documentales sin E2E real; **D-53** incidencias de seguridad en *security advisory* privado primero (usuario, 2026-12-15). **D-49** un correo = una organización; **D-50** cuarto rol; **D-51** transacción por petición en cerrado.

## Trabajo en curso

**Paso 0.12 EN CIERRE** (2026-12-15): spec aprobada (OPEN-12-01 a 18 en A; DEC-163 a 180; REQ-CORE-931 a 960). Mezclados #134 a #142. Verificado en CI real: humo de despliegue con Podman 5.7.0 (migraciones, RLS, guardas, reinicios, rotación de `horarios_app`, reversión), publicación, firma y verificación de API y web, quadlet-lint. Sin verificar: promoción a staging/main, escaneo semanal, Scorecard publicando, demostraciones en rojo (REQ-CORE-960). **Falta el cierre**: demostraciones en rojo en un PR desechable, checks requeridos (confirmar con el usuario: cambia la protección de ramas), `doc-precheck` + `doc-reviewer`, marcar el paso en el plan. **Pendiente del usuario**: aprobar ADR-005 (PROPUESTA); M-3 / #135 (marca en la imagen `prod` para que `APP_ENV=local` no apague la guarda; recomendada A); confirmar la excepción de Q2 para `127.0.0.1` en `HealthCmd` (nginx solo IPv4). Decidido por el usuario: las órdenes `queue:*` entran en la lista de consola (`roles:sync-templates` solo en su unidad). Abiertos nuevos: #135, #143 (el humo y `publish` construyen imágenes distintas), #144 (consola sin E2E). Aprendido: en esta sesión no hay Podman ni PHP 8.4, la verificación es el CI del PR; `podman --tmpfs` no admite `uid`/`gid`; las imágenes necesitan `apt-get upgrade`/`apk upgrade` en `prod` para pasar Trivy; GHCR exige la etiqueta `org.opencontainers.image.source`; un re-run de `publish` falla a propósito si `sha-<commit>` ya existe. Cuota: el límite de 5 horas cortó una vez a `architect` (Opus); se reintentó al reiniciarse.

**Issues abiertos**: `sev:media` **#90** (auditoría de las tablas pendientes en 1.1 a 1.5), **#79** (paridad de cambios posteriores del padre), **#103** (`lang/*/validation.php`; resolver antes del 1.1), #88 (AUTH) y #89 (PERM); `sev:baja` **#105** (`recordRead` en un punto de guardado), **#106** (actor nulo en HTTP autenticado, 1.2), **#107** (bajos de `db-reviewer` del 0.9), **#108** (renombrar el paso de siembra de `ci-e2e-real.yml`), **#113** (`APP_KEY` distinta entre `e2e-seed` y `e2e-api` en el E2E local) y #77 a #82, #84 y #92. **#116** y **#117** (`sev:baja`, B-1 y B-4 del 0.10), **#123** y **#124** (`sev:baja`, documentación). Falta demostrar una vez en CI los sabotajes de `lint:i18n` (norma del 0.6).

**Tarea del usuario (recordar al arrancar)**: editar `apps/api/.env.example` (`APP_LOCALE=es`, `APP_FALLBACK_LOCALE=es`, `AUDIT_READ_QUOTA_PER_MINUTE=30` y `CACHE_STORE=redis`, porque con el driver `database` el cupo de lecturas no limita).

Pendientes para pasos posteriores: `roles:sync-templates` termina con error si una organización no tiene sus 8 roles de sistema (los crea el 1.6). P-01 a P-07 del ADR-003. R-10 del 0.10: el 1.1 necesita autorización mínima propia o esperar al 1.5 (los alias deniegan). Para el 1.1: la base admite `code`, `name` y `given_name` vacíos y un municipio de solo espacios; sincronizar `modules` y `permissions` desde los descriptores. Para el 1.7: esqueleto web de módulo y carga de los `locales` de módulo en `src/i18n`. Para el 1.14: un trabajo con actor estampado que lea datos sensibles debe revalidar permiso y ámbito.

Renovate y Dependabot (2026-12-15): mezclados #101 (Carbon 3.15.2, 2 CVE DoS) y #115 (menores y parches: Laravel 13.46, Vite, vue-router, Playwright…); sin PR abiertos ni alertas de Dependabot abiertas. Queda la rama remota `dependabot/composer/apps/api/nesbot/carbon-3.15.2` (el proxy de la sesión no permite borrarla; bórrala a mano o deja que Dependabot la limpie). Antes, #74 mezclado y #75 (`glob` v15) cerrado; los `overrides` de `js-beautify` siguen hasta que publique una versión con `glob` corregido. Revisar `gh pr list --author "app/renovate"` al empezar.

Entorno local: `composer install` en `tools`, `npm ci` en `apps/web`, reconstruir la imagen de la API. Quien tenga el volumen de PostgreSQL ya creado añade `HORARIOS_RESOLVER_PASSWORD` a `.env` y repite `init-roles.sh` (SYSADMIN §5).

## Siguiente paso concreto

**Terminar el cierre del 0.12** (ver «Trabajo en curso») y después el **0.13 · Infraestructura de la empresa** (bloqueante antes de cualquier dato real; necesita al equipo de sistemas). La tabla de `SECURITY.md` §5 (L-5) ya está revisada. Antes del 1.1: #103 resuelto; #88 y #89 siguen abiertos.

Notas de procedimiento: `janitor` no acepta órdenes de mezcla reenviadas por la sesión; la mezcla la ejecuta la sesión. Cada comando de git o `gh` que cambie estado se pide con formulario, también los commits que hace `implementer`. **Desde el 2026-12-14 el usuario autoriza las operaciones rutinarias de GitHub sin preguntar** (ramas, PR, issues y mezcla a `develop` con el CI en verde); se sigue preguntando antes de promocionar a `staging` o `main`, de un force-push o borrado y en decisiones de diseño o alcance.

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
