# SYSADMIN — Entorno de desarrollo

> **Estado**: VIGENTE para el entorno local y para las unidades de staging y producción **tal como las valida el CI** (§6); ningún servidor existe todavía · Última revisión: 2026-12-15 (paso 0.12, entrega 7; REQ-CORE-957). Cubre el entorno local (WSL2 + Podman) y lo que los pasos 0.1 a 0.10 han dejado: servicios y perfiles, roles de PostgreSQL y privilegios explícitos (0.7 y 0.8), caché y colas por organización, planificador, E2E real, registro de auditoría y rastro de plataforma (0.9), particiones de `audit_logs` y plantillas de rol (0.8). El generador de módulos (`make:module`, 0.10) **no** se documenta aquí: está en [`CONTRIBUTING.md`](CONTRIBUTING.md). Staging y producción (Quadlet): unidades, secretos y consola en §6 (paso 0.12) y máquinas reales en el paso 0.13; los procedimientos de despliegue, reversión e incidencia, en [`RUNBOOK.md`](RUNBOOK.md).

## 1. Requisitos

- WSL2 con Podman 5 y `podman-compose`. El host no ejecuta PHP ni PostgreSQL: todo va en contenedores.
- Memoria: `.wslconfig` limita WSL a 10 GB, compartidos con plataforma-educativa (PE). El perfil por defecto consume unos 90 MB.

## 2. Puesta en marcha

```bash
podman network create --subnet 10.89.20.0/24 horarios-net   # una sola vez
cp .env.example .env     # y rellena POSTGRES_PASSWORD y las cuatro contraseñas de roles (§5), p. ej. con openssl rand -hex 16
podman compose up -d
podman ps --filter name=horarios-
```

`.env` está ignorado por Git. Nunca datos reales (repositorio público).

## 3. Servicios y puertos

Todos escuchan solo en `127.0.0.1`. Convención: puerto de PE + 10, para convivir con plataforma-educativa (D-28).

| Servicio | Contenedor | Puerto host | Estado |
|----------|------------|-------------|--------|
| PostgreSQL 19 | `horarios-postgres` | 5442 | paso 0.3 |
| Redis 8 | `horarios-redis` | 6389 | paso 0.3 |
| Mailpit (UI / SMTP) | `horarios-mailpit` | 8035 / 1035 | paso 0.3 |
| API | `horarios-api` | 8010 | paso 0.4 |
| Worker de colas | `horarios-worker` | — | paso 0.4, perfil `worker` |
| Planificador (`schedule:work`) | `horarios-scheduler` | — | paso 0.7, perfil `worker`; lleva las credenciales de `horarios_platform` |
| Herramientas (migraciones y suite) | `horarios-tools` | — | perfil `tools` |
| Semilla del E2E real | `horarios-e2e-seed` | — | paso 0.7, perfil `e2e`; de un solo uso |
| API del E2E real | `horarios-e2e-api` | 8021, 8022 y 8023 | paso 0.7, perfil `e2e` |
| Web (Vite) | `horarios-web` | 5183 | paso 0.5 |
| Simulador OIDC (D-32) | por decidir (patrón `_sso-simulator` de PE) | 8090 | puerto reservado; el paso en que nace se fija antes del 1.4 |

Puertos de PE que no se deben usar: 5432, 6379, 8000, 5173, 3900, 9000.

## 4. Operación

- **Red externa**: `horarios-net` no se destruye. **Prohibido `compose down` en servidores**; en desarrollo evítalo igualmente (tira toda la pila y, en servidores, la resolución de nombres; la red es externa y `compose` no la borra, pero la regla de `contenedores-y-red` se mantiene). Para parar: `podman compose stop`; para recrear uno: `podman compose up -d --no-deps <servicio>`.
- **Conexión a la base de datos**: `podman exec -it horarios-postgres psql -U horarios -d horarios` (superusuario de arranque de la imagen: solo para administración; la aplicación nunca lo usa, §5).
- **Reinicio desde cero** (solo desarrollo, destruye datos): `podman compose rm -sf && podman volume rm horarios-postgres-data horarios-redis-data`.
- **Perfiles**: por defecto PostgreSQL, Redis, Mailpit y API. El worker de colas y el planificador van en el perfil `worker`: `podman compose --profile worker up -d worker scheduler`. `tools` (migraciones y suite, §5) y `e2e` (`e2e-seed` y `e2e-api`, puertos 8021 a 8023 en `127.0.0.1`; procedimiento en los comentarios de `compose.yaml`) son perfiles que no arrancan con el resto.
- **Imagen de la API**: `infra/containers/api/Containerfile`, con destinos `dev` (el compose, con `apps/api` montado) y `prod`. Construir: `cd apps/api && podman build --target dev -t localhost/horarios-api:dev -f ../../infra/containers/api/Containerfile .` (ADR-001).
- **Comandos de la API** (siempre dentro del contenedor): `podman exec horarios-api vendor/bin/pint --test`, `vendor/bin/phpstan analyse --memory-limit=1G`, `composer require …`. **Suite y migraciones** van por el servicio `tools` (§5), que es el único con las credenciales de `horarios_owner` y `horarios_platform`: `podman compose --profile tools run --no-deps --rm tools vendor/bin/pest`. **`--no-deps` es obligatorio** (#45): sin él, `compose run` con las dependencias levantadas ha dejado parados `horarios-api`, `horarios-web` y `horarios-mailpit`; con él no se toca ningún contenedor en marcha.
- **Base de datos de tests**: `horarios_test`. La crea el script de inicialización de roles (§5), ya no a mano. `phpunit.xml` la fuerza, y fuerza también el usuario `horarios_app`, para que ningún test toque la base de desarrollo ni corra con permisos de más.
- **Migraciones**: `podman compose --profile tools run --no-deps --rm tools php artisan migrate --database=pgsql_owner`. Con la conexión por defecto (`horarios_app`) fallan a propósito: no tiene `CREATE`.
- **Variable de la web**: `API_PROXY_TARGET` (por defecto `http://api:8000`) fija a dónde reenvía Vite `/api`; el compose la define. El servicio `web` no tiene `healthcheck`: es solo de desarrollo.
- **Imagen de la web**: `infra/containers/web/Containerfile`, con destinos `dev` (Vite en el compose, con `apps/web` montado y `/api` reenviado a la API), `build` y `prod` (nginx). Construir `dev`: `podman compose build web`. Construir `prod`: `podman build --target prod -f infra/containers/web/Containerfile apps/web`.
- **Comandos de la web** (en el host hay Node; no hay PHP): desde `apps/web`, `npm run typecheck`, `lint`, `lint:i18n`, `test`, `test:e2e` (API simulada). El E2E real (`test:e2e:real`) necesita semilla, manifiesto y las APIs del perfil `e2e`: §5, «E2E real en local».
- **Comprobación**: `curl -s localhost:8010/api/health` devuelve `{"status":"ok"}`; la misma respuesta a través de la web en `localhost:5183/api/health`.
- **Laravel Boost** (MCP de Claude Code): `.mcp.json` ejecuta `podman exec -i … horarios-api php artisan boost:mcp`; necesita el contenedor `horarios-api` en marcha. No ejecutes `boost:install`: escribe `CLAUDE.md` y `AGENTS.md` en `apps/api`.

## 5. Roles de PostgreSQL (ADR-002 D1, paso 0.7; cuarto rol y privilegios explícitos, paso 0.8)

La aplicación no se conecta nunca como el superusuario de la imagen: un superusuario ignora RLS incluso con `FORCE`, y cualquier test de aislamiento daría verde sin políticas. Hay cuatro roles, sin `SUPERUSER` (el cuarto, `horarios_resolver`, es de D-50, paso 0.8):

| Rol | Uso | Atributos |
|-----|-----|-----------|
| `horarios_owner` | Propietario del esquema. **Solo migraciones** (`--database=pgsql_owner`) | `LOGIN`; sin `BYPASSRLS`: `FORCE` RLS también le alcanza |
| `horarios_app` | **API, worker y toda la suite de tests** (conexión por defecto `pgsql`) | `LOGIN`; sin `BYPASSRLS`, `CREATEROLE` ni `CREATEDB`; solo `SELECT, INSERT, UPDATE, DELETE` (nunca `TRUNCATE`, `REFERENCES` ni `TRIGGER`); sin `TEMPORARY` |
| `horarios_platform` | Solo comandos artisan, tareas programadas y jobs de plataforma; **nunca una petición HTTP** (conexión `pgsql_platform`, con guarda) | `LOGIN`, `BYPASSRLS` |
| `horarios_resolver` | Solo traduce el `public_id` de una organización a su ID interno, **solo en consola** (conexión `pgsql_resolver`, con la misma guarda que la de plataforma: vetada en HTTP y en trabajos de organización) | `LOGIN`, `BYPASSRLS`; sin `SUPERUSER`, `CREATEROLE`, `CREATEDB` ni `REPLICATION`; `CONNECTION LIMIT 10`, `statement_timeout` 30 s y transacción ociosa 1 min; no es propietario de nada; `CONNECT` y `USAGE` de `public`; sin privilegios por defecto. Su único privilegio de tabla, `SELECT (id, public_id)` en `organizations`, llega con la migración de esa tabla (paso 0.8) |

Los crea `infra/postgres/init-roles.sh`, que además crea las bases (`$POSTGRES_DB` y `horarios_test`) con `horarios_owner` como propietario, el esquema `app` y la función `app.current_organization_id()` (con `EXECUTE` explícito solo para `horarios_app` y `horarios_platform`). **Ya no concede privilegios por defecto sobre tablas ni secuencias a ningún rol** (DEC-82, DEC-86) y retira `EXECUTE` de `PUBLIC` en las funciones nuevas de `horarios_owner` y `horarios_platform` (DEC-88). Es **idempotente**: se puede ejecutar las veces que haga falta y reafirma los atributos y las contraseñas.

**Variables** (en `.env`, nunca en Git): `HORARIOS_OWNER_PASSWORD`, `HORARIOS_APP_PASSWORD`, `HORARIOS_PLATFORM_PASSWORD` y `HORARIOS_RESOLVER_PASSWORD`, de **al menos 16 caracteres** (el script se niega a menos; p. ej. `openssl rand -hex 16`). Solo en CI se admiten más cortas, con `HORARIOS_CI=1` y valores sintéticos.

**Quién recibe qué credencial** (compose):

| Contenedor | `DB_USERNAME` | `DB_OWNER_*` | `DB_PLATFORM_*` | `DB_RESOLVER_*` |
|------------|---------------|--------------|-----------------|-----------------|
| `postgres` | — (las cuatro contraseñas, solo para el script) | — | — | — |
| `api` y `worker` | `horarios_app` | no | no (DEC-41 A: el worker las recibirá cuando exista el primer job de plataforma, con su propio worker) | no |
| `scheduler` (perfil `worker`: `schedule:work`) | `horarios_app` | no | sí (enumera organizaciones y poda con `horarios_platform`) | no |
| `tools` (perfil `tools`: migraciones, suite y comandos con `--organization`) | `horarios_app` | sí | sí | sí |
| `e2e-seed` (perfil `e2e`) | `horarios_app` | sí | sí | sí |

En staging y producción las migraciones corren en una unidad de un solo uso (`horarios-migrate`) con el secreto de `horarios_owner` y ninguna otra unidad lo recibe (§6.2). Un test de contenido (`tests/Unit/CredentialIsolationTest.php`) falla si `app/`, `routes/` o `bootstrap/` mencionan `PDO(`, `DB::build`, `connectUsing`, `pgsql_platform`, `pgsql_resolver`, `DB_PLATFORM_`, `DB_RESOLVER_` o `DB_OWNER_` fuera de `App\Support\Database`; `DB_URL` solo alimenta la conexión por defecto.

**Privilegios explícitos, sin valores por defecto** (paso 0.8; script + migraciones `2026_12_01_000001`, `2026_12_03_000001`, `2026_12_04_000001` y `2026_12_05_000001`): una tabla nueva nace **inaccesible** para `horarios_app`, `horarios_platform` y `horarios_resolver` hasta que su migración concede lo mínimo (`App\Support\Database\OrganizationSchema` concede por defecto a `horarios_app` solo `SELECT, INSERT` y, con `INSERT`, el uso de la secuencia de `id`, también en las particionadas; `UPDATE` lo concede cada migración por columna, y cualquier otro conjunto se pide de forma explícita). Nunca `TRUNCATE`, `REFERENCES` ni `TRIGGER`. Un test de catálogo compara con una lista cerrada los privilegios de los tres roles y de `PUBLIC` sobre todas las tablas, secuencias, columnas y funciones, y comprueba `pg_default_acl`. **Sobre una base ya inicializada**, repetir `init-roles.sh` retira las entradas de `pg_default_acl` de la versión anterior pero **no retira lo ya concedido a las tablas existentes**: lo reafirman las migraciones (la `2026_12_05_000001` fija de forma explícita y con reversión las tablas de colas y `migrations`). En las tablas de colas: `horarios_app` tiene DML en `jobs` y `job_batches`, solo `INSERT` en `failed_jobs` (el worker registra el fallo) y el uso de las secuencias de `jobs` y `failed_jobs`; `horarios_platform`, solo `SELECT` y `DELETE` en las tres (poda, purga y `queue:failed`). En `migrations`, ambos solo `SELECT`. Las bases `postgres` y `template1` no admiten `CONNECT` de `PUBLIC`.

### Volumen nuevo

`podman compose up -d`: la imagen ejecuta el script una sola vez al inicializar el volumen (`/docker-entrypoint-initdb.d/10-roles.sh`).

### Volumen ya existente (aplicación a mano)

Un volumen ya inicializado **no** reaplica el script. Con las cuatro variables en `.env` (desde el paso 0.8 hay que **añadir `HORARIOS_RESOLVER_PASSWORD`**, o compose se niega a arrancar):

```bash
podman compose up -d --no-deps postgres      # recrea el contenedor (el volumen se conserva) para que reciba las variables
podman exec horarios-postgres bash /docker-entrypoint-initdb.d/10-roles.sh
podman compose up -d --no-deps api           # la API pasa a `horarios_app` (y sin credenciales de owner ni platform)
```

Si `podman compose up -d --no-deps postgres` falla porque `api` o `web` dependen del contenedor (`el nombre horarios-postgres ya está en uso`), el contenedor no se recrea y el script se aplica por la entrada estándar, pasando las contraseñas por nombre (sin valores en la línea de órdenes):

```bash
set -a; . ./.env; set +a
podman exec -i -e HORARIOS_OWNER_PASSWORD -e HORARIOS_APP_PASSWORD -e HORARIOS_PLATFORM_PASSWORD -e HORARIOS_RESOLVER_PASSWORD horarios-postgres bash -s < infra/postgres/init-roles.sh
```

Verificado en desarrollo (2026-12-02). Después de operar con `podman compose` conviene comprobar `podman ps -a`: durante esa verificación desaparecieron `horarios-web` y `horarios-mailpit` y se paró `horarios-api` (causa sin diagnosticar); `podman compose up -d` los recupera.

Las tablas que ya creó el superusuario (las de colas del paso 0.4) **siguen siendo suyas**: `horarios_app` no puede leerlas, y `REQ-CORE-030` exige que todas sean de `horarios_owner`. En desarrollo, sin datos que conservar, se recrean: `podman compose --profile tools run --no-deps --rm tools php artisan migrate:fresh --database=pgsql_owner` (destruye los datos de la base de desarrollo). En un entorno con datos, `ALTER TABLE … OWNER TO horarios_owner` por cada tabla y secuencia, y la migración de privilegios, se hacen con una migración, no a mano.

En CI el mismo script se ejecuta como paso explícito de `ci-api.yml` (los servicios no montan ficheros antes del *checkout*) con contraseñas sintéticas.

### Comprobación

```bash
podman exec horarios-postgres psql -U horarios -d horarios -c "select rolname, rolsuper, rolbypassrls from pg_roles where rolname like 'horarios_%'"
podman compose --profile tools run --no-deps --rm tools vendor/bin/pest tests/Feature/Core   # atributos, propietarios, privilegios y conexión por defecto
```

### Redis en los tests (paso 0.7, tramo 2)

Los tests de caché y bloqueos de organización (REQ-CORE-016, 017 y 047) usan el **Redis real** del compose (`horarios-redis`) y escriben **solo en la base 15** (`REDIS_CACHE_DB=15` en `phpunit.xml`), que vacían antes y después de cada test; la caché de desarrollo (base 1) no se toca. En CI, el servicio `redis` de `ci-api.yml` ya lo cubre. `phpunit.xml` fija además `APP_ENV`, `CACHE_STORE` y `CACHE_PREFIX` en `<server>` porque el compose los inyecta en el entorno real y Laravel lee `$_SERVER` antes que `$_ENV`.

Los tests de `tests/Feature/CoreCommitted/**` (transacciones reales, `TRUNCATE`, RLS desactivada en las tablas de sonda) **no admiten paralelismo sobre una base compartida**: ni `--parallel`, ni dos suites a la vez, ni apuntar a la base de desarrollo. Exigen la base dedicada `horarios_test` y un solo proceso; la conexión del propietario fija `lock_timeout = 5s` para que una colisión falle pronto. Antes de vaciar Redis, el test comprueba que la conexión de caché apunta a la base 15 y borra a mano las claves de bloqueo (que viven en la conexión `default`, no en la 15).

### Caché de organización: drivers admitidos y límites (paso 0.7, DEC-26)

- Solo los almacenes de caché `redis` y `database` aíslan por organización: su prefijo (`{global}:o{id}:` o `{global}:platform:`) se resuelve **en cada operación**, incluidos los bloqueos, así que un servicio que retenga un repositorio (limitador de tasa, inyección en el constructor) sigue al contexto vigente. La aplicación **no arranca** si `cache.default` o `cache.limiter` apuntan a otro driver (`array`, `file`, `memcached`, `failover`…); solo `APP_ENV=testing` admite además `array`. En despliegue: `CACHE_STORE=redis` (o `database`); también en el E2E real de CI.
- **Los almacenes no admitidos siguen existiendo en `config/cache.php`** (Laravel 13 fusiona sus valores por defecto: `file`, `memcached`, `failover`, `dynamodb`, `octane`, `storage`, `session`), así que quitarlos de la configuración no sirve: los frena la guarda de arranque (que vigila `cache.default`, `cache.limiter` y `session.store`) y la prohibición en `app/` de `Cache::store()`, `Cache::driver()`, `Cache::flush()`, `Redis::` y `cache:clear` (T-17).
- **`Cache::flush()`, `php artisan cache:clear` y `optimize:clear` vacían la caché de TODAS las organizaciones y la de plataforma** (el almacén `redis` o `database` completo del prefijo global) **y reinician el limitador de intentos** (inicios de sesión, MFA): no son operaciones de una organización. Ejecútalas solo como operación de plataforma y con conciencia de ese efecto; en el E2E, el prefijo `horarios-e2e` mantiene aparte las claves de Redis.
- **Sesiones y limitador de tasa (paso 1.2)**: no deben resolverse con un contexto cambiante en curso ni usar un cliente Redis propio (`ThrottleRequestsWithRedis` salta el almacén): la clave del limitador incluye la organización o el identificador previo a autenticar, y la sesión usa un almacén aparte del de organización.
- **Cupo de lecturas sensibles (REQ-CORE-091, DEC-114)**: solo es fiable con `CACHE_STORE=redis`. Con el almacén `database` el contador del limitador comparte la transacción de la petición: si esta se revierte (el 429 la revierte siempre, y cualquier fallo posterior también), el intento contado desaparece con ella y el cupo no limita nada. En producción y staging, `CACHE_STORE=redis`; `database` es válido para el aislamiento por organización, no para este cupo.
- **Variable del cupo**: `AUDIT_READ_QUOTA_PER_MINUTE` (por defecto 30 lecturas sensibles por minuto, por usuario y organización; mínimo 1; cifra operativa **[A MEDIR]**). Superado: `429` con `Retry-After`, sin dato ni fila `read`, y evento estructurado `audit.read_quota_exceeded`.
- **Idioma por defecto**: es-ES (D-18). La API lo toma de `config/locales.php` y `APP_LOCALE=es` y `APP_FALLBACK_LOCALE=es` en el `.env` (el `.env.example` de la API aún trae `en`: `.env.example` lo edita el usuario). En `local` y `testing` una clave de idioma ausente lanza excepción; en staging y producción registra `i18n.missing_key` (clave e idioma, sin valores) y sirve el texto es-ES.
- **Transacción por petición (D-51)**: la petición se revierte si lanza una excepción o responde 5xx; un 4xx devuelto con `return` **confirma** lo escrito. Una petición que lanza no conserva nada de lo que escribió en base de datos (sesión `database`, contadores).

### Colas por organización (paso 0.7, tramos 3a y 3b: ADR-002 §7, DEC-35 a DEC-41)

- **Contrato**: todo trabajo encolado lleva `organization_id` en el primer nivel del *payload* (estampado automático con el contexto vigente). El *worker* ejecuta cada trabajo de organización en una transacción con ese contexto (subclase de `CallQueuedHandler` registrada en el contenedor: `App\Support\Queue\OrganizationCallQueuedHandler`); un trabajo de organización **sin** `organization_id`, o encolado en crudo (manejador distinto del de Laravel), **falla sin ejecutarse y sin reintentos** aunque el *worker* use `--tries=3`, y deja el registro `queue.job.contract_violation` (sin *payload*). Los trabajos de la lista cerrada `config/organizations.php › platform_jobs` (vacía en el 0.7) corren sin contexto y son los únicos que pueden usar `pgsql_platform`; el *worker* **no** recibe `DB_PLATFORM_*` (DEC-41 A: el primer job de plataforma real llegará con su *worker*).
- **Detención por contexto residual**: si antes de tomar un trabajo queda contexto o una transacción abierta, el *worker* **termina con código distinto de cero** y registra `queue.worker.residual_context`; con `Restart=always` o `restart: unless-stopped` el gestor de procesos lo levanta limpio. Un *worker* que solo se pausase quedaría vivo con estado sucio.
- **Tras actualizar Laravel**: el gancho depende de una clase interna del *framework*; los tests de `tests/Feature/CoreCommitted/Queue/` (REQ-CORE-011, 039 y 040) fallan si cambia su comportamiento. Reiniciar los *workers* tras cada despliegue.
- **`failed_jobs.exception` saneada**: sin el mensaje de `QueryException` ni `PDOException` (que lleva valores ligados y, según el controlador, la línea `DETAIL`), con la traza sin argumentos y truncada a `QUEUE_FAILED_EXCEPTION_MAX_BYTES` bytes (16 384 por defecto; cifra operativa, no legal). El *payload* no se cifra: solo identificadores y valores simples.
- **Tests del *worker***: ejecutan el comando real `queue:work` en el proceso del test sobre la cola `database` (`phpunit.xml` sigue con `sync`), en `tests/Feature/CoreCommitted/Queue/`, sin paralelismo (vacían `jobs`, `job_batches` y `failed_jobs` como `horarios_owner`).
- **Planificador (3b, DEC-36, DEC-37, DEC-41 A)**: servicio `scheduler` aparte del *worker* (`podman compose --profile worker up -d scheduler`; en staging y producción, su propia unidad Quadlet `horarios-scheduler`, §6.1), con `DB_PLATFORM_*` y sin `DB_OWNER_*`. Tareas en `routes/console.php`: poda diaria (03:00 y 03:10 UTC, no normativa) de `failed_jobs` (`queue:prune-failed`) y `job_batches` (`queue:prune-batches`) con la retención `QUEUE_RETENTION_HOURS` (168 h = 7 días por defecto, **mínimo 1**: vacío, no numérico o 0 valen 1, porque `--hours=0` borraría todos los fallos y lotes sin terminar; nunca horas escritas en el código). Los comandos de mantenimiento de colas de una **lista cerrada** (`App\Support\Queue\PlatformQueueMaintenance::COMMANDS`; `queue:work` nunca está, ni `organizations:purge-queue`, que abre la conexión de plataforma directamente) corren con `horarios_platform`: un *listener* de inicio de comando desvía `queue.failed.database` y `queue.batching.database` y restaura al terminar; solo en consola. Las tareas por organización las reparte `App\Support\Queue\OrganizationDispatcher` desde el proceso del planificador: enumera con `ActiveOrganizations` (solo IDs; **falla** si la conexión de plataforma no tiene `BYPASSRLS`, error tipado `ActiveOrganizationsUnavailable`) y despacha un job por organización dentro de `runFor()`; desde el paso 0.8 el enumerador real (`DatabaseActiveOrganizations`) devuelve solo las organizaciones en estado `activa`. Un fallo con una organización no impide el reparto a las demás y se notifica al final (`queue.dispatch.organization_failed`). Si el planificador arranca con credenciales sin `BYPASSRLS`, no hace nada en silencio: el reparto lanza el error.
- **Purga a demanda**: `php artisan organizations:purge-queue --organization=<public_id> [--force] [--include-reserved]` (comando de plataforma; en `tools`: desde el paso 0.8 necesita, además de las credenciales de plataforma, las de `horarios_resolver` para traducir el `public_id`, que va en minúsculas). Borra de `jobs` y `failed_jobs` las filas cuyo `organization_id` **de primer nivel** del *payload* es igual al de la organización (igualdad exacta, no subcadena); `job_batches` se limpia con la poda. **Pide confirmación siempre** (`--force` para uso no interactivo; sin interacción y sin `--force` no borra). Los trabajos **ya reservados por un *worker*** se omiten salvo `--include-reserved`, y la salida dice cuántos se omitieron. Salida y registro (`queue.purge.organization`): contadores, más el actor (usuario del SO, host e instante UTC); nunca *payloads*. Desde el 0.9 (entrega 3) deja además su rastro en `platform_audit_logs` (ver «Rastro de plataforma»): sin poder escribirlo, **no borra** y termina con código distinto de cero. **Exhaustiva sobre lo estampado (#57)**: no hay prefiltro SQL; se recorren todas las filas de `jobs` y `failed_jobs` y se decide con `json_decode` en PHP (valor entero de primer nivel, `===`), de modo que un *payload* no compacto, con otro orden de claves o con Unicode escapado sí se purga. Los *payloads* que no son JSON o no llevan `organization_id` entero **no se pueden atribuir** y se ignoran: la salida (y el registro, campo `unattributable`) dice cuántos hay, sin valores, para que el operador sepa que la purga solo cubre lo estampado con la organización (el contrato de jobs lo garantiza para lo nuevo). El `statement_timeout` de plataforma (15 min) acota cada consulta.
- **Tope de sentencia de `horarios_platform`**: `statement_timeout = 15min` (`init-roles.sh`; la poda y la purga recorren tablas sin índice por organización, así que se acota en vez de dejarlas sin límite). Sesiones nuevas; en un volumen ya inicializado: `ALTER ROLE horarios_platform SET statement_timeout = '15min';` como superusuario (o repetir `init-roles.sh`).
- **`queue:retry` y los privilegios** (issue #56): `horarios_platform` tiene **solo `SELECT` y `DELETE`** en `jobs`, `failed_jobs` y `job_batches`, y ni `USAGE` ni `UPDATE` en `jobs_id_seq` y `failed_jobs_id_seq`; lo fija de forma explícita la migración `2026_12_05_000001_grant_explicit_queue_table_privileges` (con `down()`). `queue:retry` lee y borra el fallo con la conexión de plataforma (lista cerrada) y **vuelve a encolar con la conexión por defecto, `horarios_app`**, así que no necesita `INSERT` de plataforma (un test lo ejecuta con los roles reales). Al repetir `init-roles.sh` sobre una base ya migrada se reafirma el recorte (idempotente); en un volumen nuevo lo hacen las migraciones, porque las tablas aún no existen.
- **Topes de la sesión de migraciones y de plataforma** (`init-roles.sh`): `horarios_owner` lleva `lock_timeout = 10s` (una migración que no consigue su bloqueo falla pronto en vez de encolarse detrás de una transacción larga) y `horarios_platform`, además de `statement_timeout = 15min`, `idle_in_transaction_session_timeout = 5min`. Se aplican a las sesiones nuevas; en un volumen existente, repetir el script o `ALTER ROLE horarios_owner SET lock_timeout = '10s'; ALTER ROLE horarios_platform SET idle_in_transaction_session_timeout = '5min';`.
- **Contraseñas y registro del servidor**: el script fija `log_statement = 'none'` y `log_min_error_statement = 'panic'` en su sesión antes de los `ALTER ROLE … PASSWORD`, para que no queden en el registro. **No actives `log_statement = ddl` ni `all` en staging o producción** sin mantener esa protección en cualquier otra herramienta que cambie contraseñas.
- **`HORARIOS_CI`**: solo se admite el valor `1` (cualquier otro es un error) y el script avisa por stderr cuando se usa; relaja la longitud mínima de contraseña y es solo para CI con valores sintéticos.
- **Migraciones de privilegios**: si falta un rol (`horarios_app` u `horarios_platform`) fallan con un mensaje que remite a `init-roles.sh`, en lugar de quedar registradas sin haber hecho nada.
- **Topes de sesión de `horarios_app`** (`init-roles.sh`): `idle_in_transaction_session_timeout` y `statement_timeout` de 5 min (valores generosos; las migraciones corren como `horarios_owner` y no los llevan). Un job pesado se trocea en lotes cortos, no se sube el tope. Se aplican a las sesiones nuevas; en un volumen ya inicializado: `ALTER ROLE horarios_app SET idle_in_transaction_session_timeout = '5min'; ALTER ROLE horarios_app SET statement_timeout = '5min';` como superusuario (o repetir `init-roles.sh`, idempotente). El test de `RolesTest` falla si faltan.
- **Guardas de arranque de colas**: la aplicación no arranca si `queue.failed.driver` no es `database-uuids` o si la cola `database` usa una conexión distinta de la por defecto (`DB_QUEUE_CONNECTION` vacío). El `timeout` de un job debe ser menor que `retry_after` (90 s; test de arquitectura).
- **`QUEUE_CONNECTION=sync`** queda **fuera del contrato** de jobs (no pasa por el *worker* real ni por su gancho): solo `testing` lo usa; un test lo vigila en `compose.yaml`, `.env.example` y los *workflows*.
- **Registro de la aplicación**: las excepciones de base de datos, HTTP y correo se escriben saneadas (clase y SQL sin valores), no con su mensaje.
- `config/queue.php`: `batching.database` y `failed.database` valen `pgsql` por defecto (DEC-44); antes caían a `sqlite` sin `DB_CONNECTION`.
- **E2E real de aislamiento (paso 0.7, 3c; DEC-30 a DEC-33, DEC-43)**: Playwright contra APIs reales en `APP_ENV=testing`, una por organización, con el router `apps/api/tests/Fixtures/E2E/server.php` (`php -S`). La organización «autenticada» de cada proceso sale de la variable `HORARIOS_E2E_ORGANIZATION_ID` (ID interno; solo `tests/Fixtures/E2E/`, nunca `.env.example` ni `app/`); sin variable no hay rutas de prueba, y con ella fuera de `testing` o con un valor inválido el proceso responde 500. `tests/Fixtures/E2E/seed.php` migra desde cero y siembra A y B, también en `organizations` y con sus `branches` sintéticas (REQ-CORE-082) (se niega fuera de `APP_ENV=testing`, de bases `*_test`/`*_e2e` y de servidores que no sean `127.0.0.1`, `localhost`, `::1` o `postgres`) y escribe el manifiesto (`E2E_MANIFEST`). Es, junto con el paso propio del spec de consola (REQ-CORE-093 y 094), el **único** paso con las credenciales de `horarios_owner`, `horarios_platform` y `horarios_resolver`; `start.sh` lanza después las APIs y **se niega a arrancar** si las recibe, en el entorno o en `.env`/`.env.testing` (en compose, `e2e-api` monta `/dev/null` sobre `apps/api/.env` para que un `.env` de desarrollo con esas credenciales no llegue a las APIs; el montaje puede dejar un `apps/api/.env` vacío en el host si no existía —está ignorado por Git—, y por eso `e2e-api` lleva un `APP_KEY` solo de pruebas, sustituible con `E2E_APP_KEY`; la ruta `/api/_testing/crypt-probe` del E2E comprueba que cifra). `start.sh` resuelve la raíz de la API desde su propia ubicación, rechaza también `.env` con el usuario `horarios_owner` o `horarios_platform` o con `DB_URL`, y solo admite `E2E_ENV_DIR` en los tests (`APP_ENV=testing` y `E2E_TEST_HARNESS=1`). En CI son tres pasos de preparación (dependencias, siembra, APIs), el paso «Playwright real» (`npm run test:e2e:real:sin-consola`, sin credenciales ni `E2E_CONSOLE`) y el paso «Playwright real (solo consola; con credenciales de CI)» (`npm run test:e2e:real:consola`, con `E2E_CONSOLE` y las credenciales de CI); en local, dos servicios del perfil `e2e`: `podman compose --profile e2e run --no-deps --rm e2e-seed` (un solo uso; siembra `horarios_test`, así que no ejecutar a la vez que Pest) y `podman compose --profile e2e up -d --no-deps e2e-api` (solo con las credenciales de `horarios_app`). El resto del procedimiento está en «E2E real en local», más abajo. **El perfil `e2e` es solo local y temporal**: las APIs de A y B no tienen autenticación (la organización sale de una variable del proceso) y, al estar en `horarios-net`, otros contenedores de la red las alcanzan; con `APP_DEBUG` verdadero las respuestas de error incluyen trazas. No se levanta en servidores ni se deja en marcha. La demostración en rojo (RLS rota como superusuario o `horarios_owner`, y la edición local del scope **y** del predicado de `newModelQuery()` del modelo base) se hace en local y no se commitea. La imagen de producción no lleva `tests/`, `phpunit.xml` ni cachés de pruebas (`.dockerignore`); la etapa `build` del `Containerfile` falla si los lleva y el job `image-prod` de `ci-api` construye la imagen y lo comprueba.

### E2E real en local

La API sin organización del perfil `e2e` (puerto 8023) **no sirve la SPA**: `E2E_BASE_URL` tiene que apuntar a un Vite que le reenvíe `/api`, como en CI (`.github/workflows/ci-e2e-real.yml`). Se usa un Vite aparte en el puerto 5184, porque `horarios-web` (5183) reenvía a la API de desarrollo. La semilla recrea `horarios_test`: no ejecutarla a la vez que Pest.

```bash
# En la raíz del repositorio
podman compose --profile e2e run --no-deps --rm e2e-seed      # migra, siembra y escribe el manifiesto
podman compose --profile e2e up -d --no-deps e2e-api          # A en 8021, B en 8022 y sin organización en 8023

# En apps/web, en otra terminal (se deja en marcha)
API_PROXY_TARGET=http://127.0.0.1:8023 npx vite --host 127.0.0.1 --port 5184 --strictPort

# En apps/web
E2E_REAL=1 E2E_MANIFEST="$PWD/../api/storage/framework/testing/e2e-manifest.json" \
  E2E_API_A_URL=http://127.0.0.1:8021 E2E_API_B_URL=http://127.0.0.1:8022 E2E_BASE_URL=http://127.0.0.1:5184 \
  E2E_CONSOLE='cd ../.. && podman compose --profile e2e run --no-deps --rm -T e2e-console php tests/Fixtures/E2E/console.php' \
  npm run test:e2e:real
# E2E_CONSOLE (solo testing): vía del spec de consola (console-audit.real.spec.ts) para ejecutar organizations:purge-queue y
# roles:sync-templates contra la base del E2E y leer sus rastros. e2e-console recibe las mismas credenciales que e2e-seed.
# `npm run test:e2e:real` ejecuta todo (proyectos `real` y `real-consola`); en CI se separan en dos pasos.

# Al terminar: parar Vite (Ctrl+C) y, en la raíz
podman compose --profile e2e stop e2e-api
```

### Rastro de plataforma `platform_audit_logs` (paso 0.9, entrega 3; REQ-CORE-093, DEC-111 y DEC-115)

- **Qué es**: tabla compartida (categoría `plataforma` del registro de `config/organizations.php`), sin `organization_id` y sin RLS: la organización afectada va en `affected_organization_id`, **sin clave foránea** (el rastro sobrevive a la purga de la organización) y puede estar en cualquier estado, también `archivada` o `en_purga`. Solo anexar: `horarios_platform` tiene `INSERT` **por columna** (sin `id` ni `created_at`, que fija la base de datos con el disparador `set_audit_created_at`); `horarios_app` y `horarios_resolver`, nada; **ningún rol de la aplicación lee, corrige, borra ni vacía** la tabla. Se consulta como `horarios_owner` (el backoffice de lectura llega con el 1.6). Sin particionar; retención **[PVJ]** (1.18).
- **Qué se registra** (códigos en `config/audit.php`, clave `platform_events`; `context` con lista cerrada, sin identificadores de trabajos ni *payloads*): `organizations:purge-queue` (`queue.purge_started` y `queue.purge_finished`, con la organización afectada y los contadores), `queue:retry` (`queue.retry_*`), `queue:forget` (`queue.forget_*`), `queue:flush` (`queue.flush_*`) y la poda diaria (`queue.prune_failed_*` y `queue.prune_batches_*`, con las horas de retención). `queue:failed` es solo lectura y no se audita. En `retry`, `forget`, `flush` y la poda, `affected_organization_id` es `NULL`: no se leen *payloads* ni se deduce ninguna organización de los trabajos.
- **Orden y fallo en cerrado**: la fila de **inicio** se inserta y **confirma** antes de ejecutar (en la purga, antes del primer borrado). Si no se puede escribir, la purga termina con código distinto de cero **sin borrar** y los comandos `queue:*` **no se ejecutan** (código distinto de cero y mensaje traducido; en el registro técnico, `audit.write_failed` con la clase de excepción y el SQLSTATE, sin valores). Si el comando falla a mitad, queda la de inicio sin la de fin. Si falla la fila de **fin**, el comando termina con código distinto de cero y mensaje traducido; lo ya hecho no se deshace.
- **Los recuentos de `retry`, `forget`, `flush` y la poda son aproximados**: son la diferencia de filas de `failed_jobs` (o de `job_batches` en la poda de lotes) antes y después de ejecutar. Con *workers* u otros procesos escribiendo en esas tablas a la vez (un fallo nuevo durante la ejecución resta de lo contado), la cifra puede no coincidir con lo realmente borrado. Los contadores de la purga sí son exactos: salen de las sentencias que la propia purga ejecuta.
- **Actor** (`actor_type`): `consola` si lo lanza una persona en consola; `sistema` si lo lanza el planificador. Además, usuario del sistema operativo y *host*. **Origen `scheduler` (PA-01)**: las tareas de `routes/console.php` que ejecutan un comando de la lista auditada se marcan con `->before(PlatformAuditOrigin::markScheduler(...))`; `schedule:run` pasa el `Context` de Laravel al subproceso (`__LARAVEL_CONTEXT`) y éste lo hereda. La misma orden a mano en el contenedor no lo recibe y figura como `consola`. Es una marca de procedencia, no una credencial. **Una tarea programada nueva con un comando auditado debe llevar el mismo `->before()`.** El mismo origen `scheduler` aparece en el `context` de `audit_logs` de lo que escriba un comando lanzado por el planificador.
- **Comandos de colas vetados**: `queue:clear` y `queue:retry-batch` terminan con error y mensaje traducido (alternativas: `organizations:purge-queue` y `queue:retry`); todo comando `queue:*` está clasificado (auditado, solo lectura o vetado) y un test lo vigila.
- **Consulta** (como `horarios_owner`): `select occurred_at, actor_type, event, affected_organization_id, context from platform_audit_logs order by id desc limit 50;`
- **Reversión de la migración** (`2026_12_09_000002_create_platform_audit_logs_table`): `down()` se niega si la tabla tiene datos almacenados. La ejecuta el usuario, **antes** que la de `2026_12_09_000001` (comparten la función del disparador).

### Registro de auditoría `audit_logs` (paso 0.9, entrega 1; REQ-CORE-057 y 086, issue #91)

- **Quién escribe**: la aplicación (`horarios_app`), en la **misma transacción** que el cambio de negocio y con fallo en cerrado: si la fila no se puede escribir, el cambio no se confirma. Los escritores sin modelo (`roles:sync-templates`) usan `horarios_owner` dentro del contexto de cada organización.
- **Solo anexar frente a la aplicación**: `horarios_app` tiene `INSERT` **por columna**, sin `id` ni `created_at` (lo fija el disparador `set_audit_created_at` para cualquier rol), y ni `UPDATE` ni `DELETE`; `horarios_platform` no tiene acceso. **No es inmutable frente a `horarios_owner`**: el propietario puede modificar y borrar filas y fijar `id` (riesgo R-12 aceptado: solo ejecuta migraciones y comandos de `tools`, revisados por `db-reviewer`). Quien tenga esas credenciales puede alterar el rastro; protégelas.
- **Particiones nuevas**: `OrganizationSchema::partition()` copia a cada partición los privilegios de tabla y los de columna del padre, de todos los roles. Una partición creada de otra forma queda sin ellos y las inserciones fallan.
- **Reversión** (la ejecuta el usuario): primero `2026_12_09_000002_create_platform_audit_logs_table` y después `2026_12_09_000001_make_audit_logs_append_columns_immutable` (comparten la función del disparador). La primera se niega si `platform_audit_logs` tiene datos; la segunda no borra datos: devuelve el `INSERT` de tabla a `horarios_app` y retira disparador y `CHECK`.

### Particiones de `audit_logs` (paso 0.8, DEC-51 y DEC-80)

- `audit_logs` está particionada por rango de `occurred_at`, una partición por año con límites en UTC. Existen **2026, 2027 y 2028** (`audit_logs_2026` a `audit_logs_2028`).
- Las crean **solo las migraciones** (`2026_12_08_000013` a `000015`, como `horarios_owner`): ningún rol de la aplicación tiene DDL y no hay tarea programada que las cree.
- **No hay partición `DEFAULT`**. Si falta la del año de una fila, la inserción falla (SQLSTATE 23514, `no partition of relation "audit_logs" found for row`) y con ella la operación auditada.
- El CI falla si faltan las del año en curso o del siguiente (REQ-CORE-079, con el reloj real). Comprobación, alta de una partición y reversión: [`RUNBOOK.md`](RUNBOOK.md).

### Zonas horarias de los branches (paso 0.8, DEC-62)

`branches.timezone` tiene dos barreras con fuentes de `tzdata` distintas: el servidor (`App\Support\Time\IanaTimezone`, lista de PHP) y la base de datos (disparador `enforce_branch_timezone`, `pg_timezone_names`: nombres `Área/Lugar` fuera de `Etc/`, `posix/` y `right/`, o `UTC`). Si una actualización de imagen deja un nombre válido en PHP y ausente en PostgreSQL, **el alta falla en la base de datos** (SQLSTATE 23514): fallo visible, no dato incoherente. Se resuelve actualizando `tzdata` de la imagen que va por detrás; el test de `BranchesTest` (REQ-CORE-070) lo detecta en CI.

### Sincronización de plantillas de rol (paso 0.8, DEC-84 y DEC-87)

**Cuándo**: después de migrar una versión que cambie una plantilla de rol (`role_template_permissions`). Es **idempotente**: ante la duda, se ejecuta. Nadie lo lanza automáticamente.

**Cómo** (solo desde `tools`, que tiene las credenciales de `horarios_owner` y `horarios_platform`; en staging y producción, la unidad `horarios-roles-sync`, que recibe `horarios_owner` y `horarios_platform`; `RUNBOOK.md` §8.5):

```bash
podman compose --profile tools run --no-deps --rm tools php artisan migrate --database=pgsql_owner
podman compose --profile tools run --no-deps --rm tools php artisan roles:sync-templates
```

Iguala los permisos de los roles de sistema de las organizaciones `activa` y `suspendida` con las plantillas; no toca las `archivada` ni `en_purga`, ni los roles propios. Una organización que vuelva de `archivada` a `activa` queda desfasada hasta la siguiente ejecución. El registro lleva `event.category = roles.templates_synced` y solo contadores.

**Código de salida distinto de 0** (la salida dice cuál; el ID que muestra es el interno de la organización):

| Causa | Efecto | Qué hacer |
|-------|--------|-----------|
| Ya hay otra ejecución en curso (bloqueo consultivo de sesión) | No se lee ni se escribe nada | Esperar a que termine y repetir |
| Una plantilla concede un permiso con un ámbito que no admite | No se escribe en ninguna organización | Corregir la migración del módulo y repetir |
| La conexión de plataforma no tiene su rol, o una conexión no responde | No se escribe nada | Revisar `DB_PLATFORM_*`, `DB_OWNER_*` y PostgreSQL |
| Falla una organización (p. ej. `lock_timeout` de 10 s porque se está cambiando su estado) | Sus cambios se revierten; las demás se sincronizan | Resolver la causa (SQLSTATE de la salida) y repetir |
| A una organización le faltan roles de sistema | Se sincronizan los que tiene; el comando **no crea roles** | El alta de roles de sistema es de la creación de organizaciones (1.6) |

## 6. Staging y producción (unidades Quadlet *rootless*, paso 0.12)

> **Qué es y qué no es**: lo que sigue describe lo que el repositorio ya contiene (`infra/quadlet/`, ADR-005) y que **se valida en CI**, no en un servidor: no existe todavía ninguna máquina de staging ni de producción. Máquinas, *linger*, DNS, certificados y TLS, puerto del punto de entrada, copias, monitorización, custodia real de secretos y credencial de lectura de GHCR en el host: **pendiente del paso 0.13**. Procedimientos de despliegue, reversión, rotación y fallo de la guarda: [`RUNBOOK.md`](RUNBOOK.md) §8. Decisiones: [ADR-005](docs/adr/ADR-005-despliegue-imagenes-quadlet-secretos.md). Staging admite solo datos sintéticos (`CLAUDE.md` §4).

### 6.1 Unidades y ficheros

| Fichero en `infra/quadlet/` | Qué es |
|-----------------------------|--------|
| `horarios-postgres.container` | PostgreSQL 19.0 por digest, `ssl=on` con certificado en el volumen `horarios-postgres-tls`, `log_statement=none`; crea los cuatro roles al inicializar el volumen (`HORARIOS_DATABASES=horarios`: sin `horarios_test`) |
| `horarios-redis.container` y `redis/horarios-redis.sh` | Redis 8 con contraseña (el secreto se lee como fichero, no pasa por la línea de órdenes), sin persistencia |
| `horarios-api.container`, `horarios-worker.container`, `horarios-scheduler.container` | API (FrankenPHP), `queue:work` y `schedule:work` de la misma imagen `prod` de la API |
| `horarios-web.container` | nginx sin privilegios con la SPA; no conoce la API |
| `horarios-entrada.container` y `traefik/` | Traefik con configuración en fichero, **sin proveedor docker/podman ni acceso al *socket* de Podman**; `/api` a la API, el resto a la web; sin *dashboard* ni registro de accesos |
| `horarios-migrate.container`, `horarios-roles-sync.container` | De un solo uso: migraciones (`horarios_owner`) y sincronización de plantillas de rol |
| `horarios-consola.sh` | **No es una unidad**: guion de la consola de plataforma (§6.4) |
| `entorno/aplicacion.env.example` | Plantilla de variables **no secretas** (`APP_ENV`, `APP_URL`, `APP_NAME`), con marcadores |
| `lint/quadlet-lint.sh` | Validación (reglas Q1 a Q10 más INV, H1, S1, P1, C1, T1 y W1, cada una con control positivo): `sh infra/quadlet/lint/quadlet-lint.sh check`, `control` y, con Podman, `generate` y `generator-control` |

Rasgos comunes de las unidades (reglas de `quadlet-lint`): red **externa por nombre** `horarios-net` (se crea una vez a mano; ninguna unidad la crea ni la borra); `Wants=` más `After=`, nunca `Requires=`; ninguna IP literal (única excepción: `127.0.0.1` dentro de un `HealthCmd`); **ningún puerto publicado** en el repositorio; `NoNewPrivileges=true` y `DropCapability=ALL`, con `AddCapability` solo donde se necesita (`NET_BIND_SERVICE` en la API; las de inicialización en PostgreSQL); volúmenes con `:Z`; imágenes **por digest** y sin `AutoUpdate=`; valores de seguridad fijos en la propia unidad (`APP_DEBUG=false`, conexión `pgsql` con `horarios_app`, `DB_SSLMODE=require`, `CACHE_STORE=redis`, `QUEUE_CONNECTION=database`, `LOG_CHANNEL=stderr`); la caché de arranque (`bootstrap/cache`) en un `tmpfs`, nunca en disco ni en la imagen. Los contenedores corren en UTC (INV-011). El entorno del proceso incluye los secretos (RA-04 del ADR-005: legibles por el mismo usuario en `/proc`).

**Imágenes**: dos, API y web, de la etapa `prod` de los `Containerfile` (ADR-001), publicadas en GHCR por `build-images` solo desde `develop`, escaneadas con Trivy antes de subir, **firmadas sin claves** y con el SBOM CycloneDX como atestación. Sin datos personales: la imagen y el registro **no reciben datos de personas**. Los paquetes se publican **privados** por diseño; que lo estén **no está verificado**. Verificación y promoción: [`RUNBOOK.md`](RUNBOOK.md) §8.4 y §8.6.

**Registros** por la salida estándar y de error del contenedor (`LOG_CHANNEL=stderr`); JSON, `/metrics` y monitorización: paso 0.13 (D-34).

### 6.2 Matriz de secretos por unidad

Los secretos son **secretos de Podman con nombre fijo**, entregados como variable de entorno (`Secret=<nombre>,type=env,target=<VARIABLE>`); la excepción es Redis, que lo lee como fichero. Ningún valor está en Git, en la imagen, en una unidad ni en una plantilla. Esta matriz es la fuente de la regla Q7 de `quadlet-lint` y de la fase de secretos del humo: **una celda nueva exige cambiar el ADR-005**, `quadlet-lint` y el humo.

| Secreto (variable) | api | worker | scheduler | web | entrada | migrate | roles-sync | consola | postgres | redis |
|--------------------|-----|--------|-----------|-----|---------|---------|------------|---------|----------|-------|
| `horarios-app-key` (`APP_KEY`) | sí | sí | sí | — | — | sí | sí | sí | — | — |
| `horarios-db-app` (`DB_PASSWORD`) | sí | sí | sí | — | — | no | no | no | inicialización | — |
| `horarios-db-owner` (`DB_OWNER_PASSWORD`) | **nunca** | **nunca** | **nunca** | — | — | sí | sí | **nunca** | inicialización | — |
| `horarios-db-platform` (`DB_PLATFORM_PASSWORD`) | **nunca** | **nunca** | sí | — | — | — | sí | sí | inicialización | — |
| `horarios-db-resolver` (`DB_RESOLVER_PASSWORD`) | **nunca** | **nunca** | **nunca** | — | — | — | — | sí | inicialización | — |
| `horarios-db-superusuario` (`POSTGRES_PASSWORD`) | — | — | — | — | — | — | — | — | sí | — |
| `horarios-redis` (`REDIS_PASSWORD`; fichero en Redis) | sí | sí | sí | — | — | — | — | — | — | sí |

- «Inicialización»: PostgreSQL recibe las cuatro contraseñas de rol solo para `init-roles.sh`, al crear el volumen.
- `horarios-app-key` va en migraciones, `roles-sync` y consola porque la guarda de arranque valida `APP_KEY` en todo proceso no exento; `horarios-db-app` **no**, porque esas órdenes no la necesitan.
- El worker no recibe `horarios_platform` (DEC-41 A): solo el planificador, `roles-sync` y la consola.
- **Segunda barrera**: la guarda de arranque (`deployment:guard` desde el *entrypoint*, más la del arranque de la aplicación) falla si un proceso recibe una credencial vetada para su tipo (`RUNBOOK.md` §8.10): HTTP y *worker* no admiten `DB_OWNER_*`, `DB_PLATFORM_*`, `DB_RESOLVER_*`, `DB_URL` ni variables de cliente de PostgreSQL; el planificador no admite owner ni resolver; la consola, `DB_URL`.

### 6.3 Crear los secretos

Reglas: valor **aleatorio generado en el host** y pasado a Podman **por la entrada estándar**; nunca en la línea de órdenes, en un fichero ni en el historial del intérprete; contraseñas de rol de **16 caracteres o más** (regla de `init-roles.sh`); sin reutilizar valores entre secretos.

```bash
# Contraseñas de rol y de Redis y superusuario: el valor sale de openssl y entra por la entrada estándar (no queda en el historial)
for nombre in horarios-db-owner horarios-db-app horarios-db-platform horarios-db-resolver horarios-db-superusuario horarios-redis; do
  openssl rand -hex 16 | podman secret create "$nombre" -
done
# APP_KEY de Laravel (AES-256): base64: más 32 bytes aleatorios
printf 'base64:%s' "$(openssl rand -base64 32)" | podman secret create horarios-app-key -
podman secret ls    # solo muestra nombres e identificadores, no valores
```

Los secretos se crean **antes del primer arranque** y con el mismo usuario *rootless* que ejecuta las unidades. `podman secret create` falla si el nombre ya existe: para **rotar** (los secretos de Podman no se editan) se sigue [`RUNBOOK.md`](RUNBOOK.md) §8.9. **Custodia** de los valores (el controlador por defecto de Podman los guarda en disco con permisos, **sin cifrar**, riesgo R-04 de la especificación; la alternativa de un gestor de la empresa es del paso 0.13) y periodicidad de rotación (DEC-179): **a decidir por la empresa**. Los valores reales **no** van en este repositorio. El procedimiento está probado en CI con valores sintéticos (el humo crea los secretos así, con otro prefijo); en un servidor, no.

### 6.4 Consola de plataforma (`horarios-consola.sh`)

Equivale al servicio `tools` de `compose.yaml` **en servidores**. Lanza **un contenedor efímero** con la misma imagen por digest que la unidad `horarios-api` instalada, la red `horarios-net` y **solo** `horarios_platform` y `horarios_resolver` (más `APP_KEY`); **nunca `horarios_owner`**. Uso:

```bash
horarios-consola.sh <orden> [opciones…]
horarios-consola.sh organizations:purge-queue --organization=<public_id>
horarios-consola.sh queue:failed
```

**Lista cerrada de órdenes** (cualquier otra termina con código 64): `queue:failed`, `queue:retry`, `queue:forget`, `queue:flush` y `organizations:purge-queue`. Rechaza además `--env`, `--database` y `--connection`; se niega a arrancar si la unidad de la API aún lleva el marcador de digest o una imagen sin digest, y si `entorno/aplicacion.env` contiene credenciales de rol de la base o variables `PG*`/`POSTGRES_*`. `roles:sync-templates` **no** está en la consola (necesita `horarios_owner`): vive en `horarios-roles-sync` (`RUNBOOK.md` §8.5). Las órdenes auditadas dejan su fila en `platform_audit_logs` como en local (ADR-004), y si no pueden escribirla no operan (`RUNBOOK.md` §2). Ampliar la lista exige una decisión del usuario y cambiar a la vez `horarios-consola.sh` y `DeploymentProcess`.

**No verificado**: el guion no se ejecuta en el humo de despliegue (solo lo cubren `quadlet-lint` y sus pruebas): falta el E2E que demuestre la lista cerrada, el rechazo de una orden fuera de ella y la fila de auditoría (ADR-005 HA-02).

### 6.5 Verificación en CI antes de que exista un servidor

| Workflow | Qué comprueba |
|----------|---------------|
| `build-images` | Construye `api` y `web` `prod`, comprueba su contenido (sin `tests/`, `.env`, `.git`, dependencias de desarrollo ni `node_modules`, `proxy_pass` o `upstream` en la web) y las escanea con Trivy; en el *push* a `develop`, publica por digest, firma y atestigua; promueve a `staging`/`main` sin reconstruir; escaneo semanal de los digests etiquetados |
| `quadlet-lint` | Las reglas de las unidades con su control positivo y el generador de Quadlet del Podman del *runner* (versión 5.7.0; **no** una imagen fijada por digest, desviación D-1 del ADR-005) |
| `humo-despliegue` | El E2E real del paso: arranca las imágenes con los parámetros de las unidades (Podman, sin systemd) y prueba migraciones, guardas, salud, cabeceras y CSP por el mismo origen, reinicios, rotación y reversión |
| `scorecard` | OpenSSF Scorecard en la rama por defecto y semanal; sin PAT, así que la comprobación de protección de ramas puede quedar sin evaluar |

Ningún job de imágenes ni de Quadlet es **requerido** todavía: depende de la confirmación del usuario al cambiar la protección de ramas (OPEN-12-09), y hasta entonces se puede mezclar en rojo. **No cubren**: systemd y el generador en ejecución, SELinux en `enforcing`, el Podman del servidor, TLS verificado, descarga por digest y verificación de firma en el host, ni la imagen exacta publicada (el humo construye las suyas; RA-01 del ADR-005).

## 7. Pendiente

- **Paso 0.13**: máquinas de staging y producción, *linger*, instalación real de las unidades y las tres pruebas obligatorias de `contenedores-y-red`; DNS, certificados, TLS y HSTS; puerto publicado del punto de entrada (`horarios-entrada.container.d`); certificados de PostgreSQL (`horarios-postgres-tls`); custodia de los secretos reales y credencial de lectura de GHCR; copias, PITR y restauración medida (D-23); registros JSON, `/metrics` y monitorización (D-34); comprobación de SELinux en `enforcing`.
- **ADR-005 en estado PROPUESTA**: hasta que el usuario lo apruebe, no cambia nada de lo implementado; abiertos: M-3 (marca de imagen que anule `APP_ENV=local`), OPEN-12-09 (checks requeridos) y DEC-179 (rotación y retención).
- **PostgreSQL 19.1**: producción no puede migrar hasta que exista (`RUNBOOK.md` §8.5).
