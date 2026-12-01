# SYSADMIN — Entorno de desarrollo

> Estado: paso 0.7 (tramo 1: roles de base de datos y RLS). Cubre solo el entorno local (WSL2 + Podman). Staging y producción (Quadlet) llegan en los pasos 0.12 y 0.13.

## 1. Requisitos

- WSL2 con Podman 5 y `podman-compose`. El host no ejecuta PHP ni PostgreSQL: todo va en contenedores.
- Memoria: `.wslconfig` limita WSL a 10 GB, compartidos con plataforma-educativa (PE). El perfil por defecto consume unos 90 MB.

## 2. Puesta en marcha

```bash
podman network create --subnet 10.89.20.0/24 horarios-net   # una sola vez
cp .env.example .env     # y rellena POSTGRES_PASSWORD y las tres contraseñas de roles (§5), p. ej. con openssl rand -hex 16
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
| Web (Vite) | `horarios-web` | 5183 | paso 0.5 |
| Simulador OIDC (D-32) | por decidir (patrón `_sso-simulator` de PE) | 8090 | puerto reservado; el paso en que nace se fija antes del 1.4 |

Puertos de PE que no se deben usar: 5432, 6379, 8000, 5173, 3900, 9000.

## 4. Operación

- **Red externa**: `horarios-net` no se destruye. **Prohibido `compose down` en servidores**; en desarrollo evítalo igualmente (tira toda la pila y, en servidores, la resolución de nombres; la red es externa y `compose` no la borra, pero la regla de `contenedores-y-red` se mantiene). Para parar: `podman compose stop`; para recrear uno: `podman compose up -d --no-deps <servicio>`.
- **Conexión a la base de datos**: `podman exec -it horarios-postgres psql -U horarios -d horarios` (superusuario de arranque de la imagen: solo para administración; la aplicación nunca lo usa, §5).
- **Reinicio desde cero** (solo desarrollo, destruye datos): `podman compose rm -sf && podman volume rm horarios-postgres-data horarios-redis-data`.
- **Perfiles**: por defecto PostgreSQL, Redis, Mailpit y API. El worker de colas va en un perfil aparte: `podman compose --profile worker up -d worker`.
- **Imagen de la API**: `infra/containers/api/Containerfile`, con destinos `dev` (el compose, con `apps/api` montado) y `prod`. Construir: `cd apps/api && podman build --target dev -t localhost/horarios-api:dev -f ../../infra/containers/api/Containerfile .` (ADR-001).
- **Comandos de la API** (siempre dentro del contenedor): `podman exec horarios-api vendor/bin/pest`, `vendor/bin/pint --test`, `vendor/bin/phpstan analyse --memory-limit=1G`, `composer require …`.
- **Base de datos de tests**: `horarios_test`. La crea el script de inicialización de roles (§5), ya no a mano. `phpunit.xml` la fuerza, y fuerza también el usuario `horarios_app`, para que ningún test toque la base de desarrollo ni corra con permisos de más.
- **Migraciones**: `podman exec horarios-api php artisan migrate --database=pgsql_owner`. Con la conexión por defecto (`horarios_app`) fallan a propósito: no tiene `CREATE`.
- **Variable de la web**: `API_PROXY_TARGET` (por defecto `http://api:8000`) fija a dónde reenvía Vite `/api`; el compose la define. El servicio `web` no tiene `healthcheck`: es solo de desarrollo.
- **Imagen de la web**: `infra/containers/web/Containerfile`, con destinos `dev` (Vite en el compose, con `apps/web` montado y `/api` reenviado a la API), `build` y `prod` (nginx). Construir `dev`: `podman compose build web`. Construir `prod`: `podman build --target prod -f infra/containers/web/Containerfile apps/web`.
- **Comandos de la web** (en el host hay Node; no hay PHP): desde `apps/web`, `npm run typecheck`, `lint`, `lint:i18n`, `test`, `test:e2e` (API simulada) y `E2E_REAL=1 npm run test:e2e:real` (contra el compose, `http://127.0.0.1:5183`).
- **Comprobación**: `curl -s localhost:8010/api/health` devuelve `{"status":"ok"}`; la misma respuesta a través de la web en `localhost:5183/api/health`.
- **Laravel Boost** (MCP de Claude Code): `.mcp.json` ejecuta `podman exec -i … horarios-api php artisan boost:mcp`; necesita el contenedor `horarios-api` en marcha. No ejecutes `boost:install`: escribe `CLAUDE.md` y `AGENTS.md` en `apps/api`.

## 5. Roles de PostgreSQL (ADR-002 D1, paso 0.7)

La aplicación no se conecta nunca como el superusuario de la imagen: un superusuario ignora RLS incluso con `FORCE`, y cualquier test de aislamiento daría verde sin políticas. Hay tres roles, sin `SUPERUSER`:

| Rol | Uso | Atributos |
|-----|-----|-----------|
| `horarios_owner` | Propietario del esquema. **Solo migraciones** (`--database=pgsql_owner`) | `LOGIN`; sin `BYPASSRLS`: `FORCE` RLS también le alcanza |
| `horarios_app` | **API, worker y toda la suite de tests** (conexión por defecto `pgsql`) | `LOGIN`; sin `BYPASSRLS`, `CREATEROLE` ni `CREATEDB`; solo `SELECT, INSERT, UPDATE, DELETE` (nunca `TRUNCATE`, `REFERENCES` ni `TRIGGER`); sin `TEMPORARY` |
| `horarios_platform` | Solo comandos artisan, tareas programadas y jobs de plataforma; **nunca una petición HTTP** (conexión `pgsql_platform`, con guarda) | `LOGIN`, `BYPASSRLS` |

Los crea `infra/postgres/init-roles.sh`, que además crea las bases (`$POSTGRES_DB` y `horarios_test`) con `horarios_owner` como propietario, el esquema `app`, la función `app.current_organization_id()` y los privilegios por defecto sobre tablas y secuencias. Es **idempotente**: se puede ejecutar las veces que haga falta y reafirma los atributos y las contraseñas.

**Variables** (en `.env`, nunca en Git): `HORARIOS_OWNER_PASSWORD`, `HORARIOS_APP_PASSWORD` y `HORARIOS_PLATFORM_PASSWORD`. El compose las pasa a la imagen de PostgreSQL y a la API (`DB_PASSWORD`, `DB_OWNER_PASSWORD`, `DB_PLATFORM_PASSWORD`). En desarrollo la API recibe también las credenciales de `owner` y `platform`; en producción no (paso 0.12: las migraciones corren en una unidad de un solo uso con el secreto de `horarios_owner`).

### Volumen nuevo

`podman compose up -d`: la imagen ejecuta el script una sola vez al inicializar el volumen (`/docker-entrypoint-initdb.d/10-roles.sh`).

### Volumen ya existente (aplicación a mano)

Un volumen ya inicializado **no** reaplica el script. Con las tres variables en `.env`:

```bash
podman compose up -d --no-deps postgres      # recrea el contenedor (el volumen se conserva) para que reciba las variables
podman exec horarios-postgres bash /docker-entrypoint-initdb.d/10-roles.sh
podman compose up -d --no-deps api           # la API pasa a `horarios_app`
```

Las tablas que ya creó el superusuario (las de colas del paso 0.4) **siguen siendo suyas**: `horarios_app` no puede leerlas, y `REQ-CORE-030` exige que todas sean de `horarios_owner`. En desarrollo, sin datos que conservar, se recrean: `podman exec horarios-api php artisan migrate:fresh --database=pgsql_owner` (destruye los datos de la base de desarrollo). En un entorno con datos, `ALTER TABLE … OWNER TO horarios_owner` por cada tabla y secuencia, y los `GRANT` de las tablas de colas del 0.7 (REQ-CORE-044), se hacen con una migración, no a mano.

En CI el mismo script se ejecuta como paso explícito de `ci-api.yml` (los servicios no montan ficheros antes del *checkout*) con contraseñas sintéticas.

### Comprobación

```bash
podman exec horarios-postgres psql -U horarios -d horarios -c "select rolname, rolsuper, rolbypassrls from pg_roles where rolname like 'horarios_%'"
podman exec horarios-api vendor/bin/pest tests/Feature/Core   # REQ-CORE-007, 029 a 032: atributos, propietarios y conexión por defecto
```

## 6. Pendiente

- Privilegios recortados de las tablas de colas (`failed_jobs` solo `INSERT`), contexto de organización, scope, middleware, colas y caché: tramos siguientes del paso 0.7.
- Roles y secretos en Quadlet (staging y producción): paso 0.12.
- Despliegue de la web: la imagen `prod` (nginx sin privilegios, solo estáticos) existe desde el 0.5; su unidad Quadlet, la CSP estricta y el enrutado de `/api` llegan con el 0.12.
