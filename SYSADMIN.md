# SYSADMIN — Entorno de desarrollo

> Estado: paso 0.4. Cubre solo el entorno local (WSL2 + Podman). Staging y producción (Quadlet) llegan en los pasos 0.12 y 0.13.

## 1. Requisitos

- WSL2 con Podman 5 y `podman-compose`. El host no ejecuta PHP ni PostgreSQL: todo va en contenedores.
- Memoria: `.wslconfig` limita WSL a 10 GB, compartidos con plataforma-educativa (PE). El perfil por defecto consume unos 90 MB.

## 2. Puesta en marcha

```bash
podman network create --subnet 10.89.20.0/24 horarios-net   # una sola vez
cp .env.example .env                                         # y rellena POSTGRES_PASSWORD (p. ej. openssl rand -hex 16)
podman compose up -d
podman ps --filter name=horarios-
```

`.env` está ignorado por Git. Nunca datos reales (repositorio público).

## 3. Servicios y puertos

Todos escuchan solo en `127.0.0.1`. Convención: puerto de PE + 10, para convivir con plataforma-educativa (D-28).

| Servicio | Contenedor | Puerto host | Estado |
|----------|------------|-------------|--------|
| PostgreSQL 18 | `horarios-postgres` | 5442 | paso 0.3 |
| Redis 8 | `horarios-redis` | 6389 | paso 0.3 |
| Mailpit (UI / SMTP) | `horarios-mailpit` | 8035 / 1035 | paso 0.3 |
| API | `horarios-api` | 8010 | paso 0.4 |
| Worker de colas | `horarios-worker` | — | paso 0.4, perfil `worker` |
| Web (Vite) | `horarios-web` | 5183 | paso 0.5 |
| Simulador OIDC (D-32) | por decidir (patrón `_sso-simulator` de PE) | 8090 | puerto reservado; el paso en que nace se fija antes del 1.4 |

Puertos de PE que no se deben usar: 5432, 6379, 8000, 5173, 3900, 9000.

## 4. Operación

- **Red externa**: `horarios-net` no se destruye. **Prohibido `compose down` en servidores**; en desarrollo evítalo igualmente (tira toda la pila y, en servidores, la resolución de nombres; la red es externa y `compose` no la borra, pero la regla de `contenedores-y-red` se mantiene). Para parar: `podman compose stop`; para recrear uno: `podman compose up -d --no-deps <servicio>`.
- **Conexión a la base de datos**: `podman exec -it horarios-postgres psql -U horarios -d horarios`.
- **Reinicio desde cero** (solo desarrollo, destruye datos): `podman compose rm -sf && podman volume rm horarios-postgres-data horarios-redis-data`.
- **Perfiles**: por defecto PostgreSQL, Redis, Mailpit y API. El worker de colas va en un perfil aparte: `podman compose --profile worker up -d worker`.
- **Imagen de la API**: `infra/containers/api/Containerfile`, con destinos `dev` (el compose, con `apps/api` montado) y `prod`. Construir: `cd apps/api && podman build --target dev -t localhost/horarios-api:dev -f ../../infra/containers/api/Containerfile .` (ADR-001).
- **Comandos de la API** (siempre dentro del contenedor): `podman exec horarios-api vendor/bin/pest`, `vendor/bin/pint --test`, `vendor/bin/phpstan analyse --memory-limit=1G`, `composer require …`.
- **Base de datos de tests**: `horarios_test` (`podman exec horarios-postgres createdb -U horarios horarios_test`, una sola vez). `phpunit.xml` la fuerza para que ningún test toque la base de desarrollo.
- **Variable de la web**: `API_PROXY_TARGET` (por defecto `http://api:8000`) fija a dónde reenvía Vite `/api`; el compose la define. El servicio `web` no tiene `healthcheck`: es solo de desarrollo.
- **Imagen de la web**: `infra/containers/web/Containerfile`, con destinos `dev` (Vite en el compose, con `apps/web` montado y `/api` reenviado a la API), `build` y `prod` (nginx). Construir `dev`: `podman compose build web`. Construir `prod`: `podman build --target prod -f infra/containers/web/Containerfile apps/web`.
- **Comandos de la web** (en el host hay Node; no hay PHP): desde `apps/web`, `npm run typecheck`, `lint`, `lint:i18n`, `test`, `test:e2e` (API simulada) y `E2E_REAL=1 npm run test:e2e:real` (contra el compose, `http://127.0.0.1:5183`).
- **Comprobación**: `curl -s localhost:8010/api/health` devuelve `{"status":"ok"}`; la misma respuesta a través de la web en `localhost:5183/api/health`.
- **Laravel Boost** (MCP de Claude Code): `.mcp.json` ejecuta `podman exec -i … horarios-api php artisan boost:mcp`; necesita el contenedor `horarios-api` en marcha. No ejecutes `boost:install`: escribe `CLAUDE.md` y `AGENTS.md` en `apps/api`.

## 5. Pendiente

- Roles de PostgreSQL (propietario, aplicación) y RLS: ADR-002 y paso 0.7.
- Despliegue de la web: la imagen `prod` (nginx sin privilegios, solo estáticos) existe desde el 0.5; su unidad Quadlet, la CSP estricta y el enrutado de `/api` llegan con el 0.12.
