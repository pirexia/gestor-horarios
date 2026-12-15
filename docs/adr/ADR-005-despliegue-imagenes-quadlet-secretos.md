# ADR-005 · Despliegue: imágenes por digest, cadena de publicación firmada, Quadlet *rootless* y secretos por unidad

- **Estado**: PROPUESTA (2026-12-15). Las decisiones que formaliza ya las aprobó el usuario con la especificación `docs/specs/0.12-imagenes-quadlet-secretos.md` (APROBADA el 2026-12-15: OPEN-12-01 a OPEN-12-18 con la opción A; DEC-163 a DEC-180). Este ADR pasa a ACEPTADA cuando el usuario lo apruebe; hasta entonces no cambia nada de lo implementado.
- **Paso**: 0.12 · Imágenes, Quadlet y secretos (paso crítico, DEC-164).
- **Formaliza** (DEC-178): OPEN-12-02, 04, 05, 06 y 07 y DEC-167 a DEC-175; además recoge, porque son estructurales, OPEN-12-01, 03, 08, 10, 11, 12, 14, 15 y 18 y las dos decisiones del usuario tomadas durante la implementación (2026-12-15, §5.3).
- **Completa, sin sustituir**: ADR-001 («Consecuencias»: «ejecutar `optimize` en la imagen o en el arranque de `prod` queda para los pasos 0.12 y 0.13»; aquí se decide: en el arranque). **Aplica** ADR-002 §2 (migraciones en unidad de un solo uso con `horarios_owner`; ni API ni worker con credenciales privilegiadas) y ADR-003 §8 (cuarto rol en Quadlet). **No toca** ADR-004 (los comandos de consola siguen escribiendo en `platform_audit_logs`).
- **Se apoya en**: D-04 (repositorio público), D-20 (infraestructura de la empresa con Podman y Quadlet), D-23 (RTO/RPO, en el 0.13), D-28 (prefijo `horarios-`, colas `database`), D-32, D-34, D-36 (una sola URL), D-43, D-45, D-46, D-50 a D-53; `CLAUDE.md` §6 y §10; skill `contenedores-y-red`; plan §10.
- **Afecta a**: INV-001 (credenciales por proceso), INV-002 e INV-003 (no se debilitan en despliegue), INV-008 (nada de datos de salud en registros ni imágenes), INV-011 (contenedores en UTC; la lógica no depende de ello), INV-012 (worker y planificador como unidades propias), INV-015 (el humo es el E2E real del paso); pasos 0.13 (máquinas, TLS, copias, monitorización), 1.2 (sesión y cookies amplían la guarda), 1.4 (secreto de Entra por organización), 1.16 (correo y Teams), 1.20 (E2E contra Entra real en staging, restauración medida).
- Lo que este ADR fija **sin decisión expresa del usuario** va marcado **[ADR]**. Las **desviaciones** de la implementación respecto a la letra de la spec aprobada se listan en § «Desviaciones respecto a la spec» para que el usuario las vea al aprobar.

## Contexto

Hasta el 0.11 el producto solo existía en local (`compose.yaml`) y en CI. El 0.12 tiene que dejarlo **desplegable** en un servidor con Podman y Quadlet *rootless* sin depender de nada que no esté en el repositorio o en el gestor de secretos del host, y **verificado en CI antes de que exista ningún servidor** (el 0.13 trae las máquinas, DEC-165). Varias piezas condicionan toda la vida del producto y no son de un módulo: qué se publica y cómo se demuestra que lo desplegado es lo probado; cómo se reparten las credenciales de los cuatro roles de base de datos entre procesos (un error da `BYPASSRLS` a un proceso HTTP, R-01); qué impide arrancar con una configuración insegura; y cómo se enruta el mismo origen sin dar a ningún contenedor el control de los demás.

### Hechos del código verificados para este ADR (2026-12-15, `develop` en `e43003f`, PR #134 a #141)

1. **Imágenes**: `infra/containers/api/Containerfile` y `infra/containers/web/Containerfile` con bases por digest. La etapa `prod` de la API usa `ENTRYPOINT ["sh", "/var/www/html/bin/entrypoint.sh"]`, `USER www-data` y `CMD ["frankenphp", "php-server", …]`; las de worker, planificador y migraciones cambian solo la orden. Ambas llevan la etiqueta `org.opencontainers.image.source` (#138: sin ella, el `GITHUB_TOKEN` recibió `denied` al publicar la web).
2. **`apps/api/bin/entrypoint.sh`**: `php artisan deployment:guard -- "$@"`, después `php artisan optimize` y `exec "$@"`, con `set -eu`: cualquier fallo impide arrancar.
3. **`DeploymentGuard`** (`app/Support/Database`): condiciones `app.debug`, `app.key`, `database.default`, `database.default_role`, `database.sslmode.<conexión>` (admitidos `require`, `verify-ca`, `verify-full`), `database.url.<conexión>`, `cache.store` (≠ `redis`), `queue.connection` (≠ `database`) y credenciales vetadas por tipo de proceso (`credentials.owner|platform|resolver`, `credentials.db_url`, `credentials.pg_client` para `PGPASSWORD`, `PGUSER`, `PGSERVICE`, `PGPASSFILE`, `POSTGRES_PASSWORD`). Registra `deployment.guard_failed` con nombres de condición, sin valores. `resolveEnvironment()` considera a la vez el entorno de la aplicación y el `APP_ENV` real del proceso (`getenv`, `$_ENV`, `$_SERVER`): basta un valor no exento para que actúe (cierra la evasión con `--env=local` de #135).
4. **`DeploymentProcess`**: dos clasificaciones distintas. `fromCommand()`/`fromArtisanArguments()` (estricta, la usa `deployment:guard` desde el *entrypoint*): `frankenphp` es `Http`; `schedule:work|run` es `Scheduler`; una lista cerrada de órdenes exactas más `migrate*` y `optimize*` es `Console`; **todo lo demás, también `sh -c …` o una orden ilegible, es `Worker`**. `longRunningFromArtisanArguments()` (la usa el arranque de la aplicación en `AppServiceProvider::boot`): solo detecta procesos largos (`queue:work|listen`, `schedule:work|run`, con abreviaturas de Symfony) y devuelve `null` para el resto de la consola.
5. **`PostgresVersionGuard`**: escucha `MigrationsStarted` y `NoPendingMigrations`; exige `server_version_num` ≥ 190001 en todo entorno no exento salvo `staging` (≥ 190000).
6. **`infra/quadlet/`**: nueve unidades `.container` (`postgres`, `redis`, `api`, `worker`, `scheduler`, `web`, `migrate`, `roles-sync`, `entrada`), `horarios-consola.sh`, `entorno/aplicacion.env.example`, `traefik/{traefik,dinamico}.yml`, `redis/horarios-redis.sh` y `lint/quadlet-lint.sh` (reglas Q1 a Q10 más INV, H1, S1, P1, C1, T1 y W1, con control positivo por regla).
7. **Workflows**: `build-images.yml` (jobs `images`, `publish`, `promote`, `scan-published`), `quadlet-lint.yml`, `humo-despliegue.yml` y `scorecard.yml`; ninguno es check requerido (OPEN-12-09 sigue pendiente de la confirmación del usuario al cierre).
8. **`infra/lib/container-runtime.sh`** existe y su único consumidor es `infra/smoke/humo-despliegue.sh` (OPEN-12-14 A).

## Decisión

### 1. Imágenes (DEC-167; §6.1 de la spec)

- Dos imágenes de aplicación, **API** y **web**, de la etapa `prod` de los `Containerfile` existentes (ADR-001 §2). La API, sin `tests/`, `phpunit.xml*`, `.env*` (salvo `.env.example`), `auth.json`, `.git` ni dependencias de desarrollo; la web, solo `dist` y `nginx.conf` sobre nginx sin privilegios, sin `node_modules`, fuentes, `.env*`, `*.map`, `proxy_pass` ni `upstream` (DEC-175). Lo comprueba `infra/containers/check-images.sh` con control positivo.
- **Toda imagen base y de servicio va con etiqueta legible y digest** (`FROM` y `Image=`), mantenida por Renovate (DEC-167).
- **Ninguna caché con valores de entorno se hornea en la imagen** (OPEN-12-06 C rechazada).
- Contenedores en UTC; ninguna imagen fija otra zona (INV-011).

### 2. Cadena de publicación: construir, escanear, firmar y promocionar sin reconstruir (OPEN-12-07 A, OPEN-12-08 A, DEC-166)

| Evento | Qué hace | Publica |
|--------|----------|---------|
| `pull_request` | Construye `api` y `web` `prod`, comprueba contenido, Trivy de imagen (`HIGH,CRITICAL`, `ignore-unfixed`, salida 1, `.trivyignore`) | No |
| *push* a `develop` | Lo anterior y, en el job `publish`: reconstruye, escanea **antes de subir**, sube `sha-<40 hex>`, resuelve el **digest**, firma el digest, adjunta el SBOM CycloneDX (Trivy) como atestación firmada y **verifica** firma y atestación | Sí, por digest |
| *push* a `staging` o `main`, etiqueta `vX.Y.Z` | **No reconstruye**: localiza `sha-<commit>`, verifica firma y atestación y añade la etiqueta de rama o versión **al mismo digest** (`imagetools create`). La etiqueta semver debe apuntar a un commit de `main` | Solo etiqueta |
| `schedule` semanal | Trivy sobre los digests etiquetados `staging` y `main` (si existen) | No |

- **Firma sin claves** (cosign, OIDC de GitHub). La verificación exige **identidad exacta** `https://github.com/<propietario>/gestor-horarios/.github/workflows/build-images.yml@refs/heads/develop`, emisor `https://token.actions.githubusercontent.com` y **el commit** (`--certificate-github-workflow-sha`). Como `staging` y `main` solo avanzan por avance rápido (D-44), el commit promocionado es el mismo que firmó `develop`; por eso la promoción exige la identidad de `develop` y no la de su propia rama [ADR].
- **`sha-<commit>` es inmutable** [ADR]: si ya existe, el job falla antes de subir nada; una publicación a medias la resuelve una persona, nunca una re-subida silenciosa.
- **Permisos por job**: `contents: read` en general; `packages: write` e `id-token: write` solo en `publish`; `packages: write` sin `id-token` en `promote`. Ningún PAT (plan §10).
- **Herramientas** (DEC-166): CLI del *runner* (`docker build`, `docker buildx imagetools`) para construir, subir y etiquetar; Trivy (ya dependencia) para escaneo y SBOM; **una sola acción nueva**, `sigstore/cosign-installer` fijada por SHA con `cosign-release` fijado, concentrada en `build-images.yml`. Que su licencia sea Apache-2.0 lo afirma el comentario del workflow; este ADR **no lo ha verificado** (la spec §6.12 lo dejaba «a justificar»).
- **Visibilidad de los paquetes**: privados (OPEN-12-08 A, coherente con el plan §10: el servidor descarga con un PAT de solo lectura de paquetes). Que los paquetes publicados estén efectivamente en privado **no está verificado** por este ADR.

### 3. Despliegue por digest y reversión (DEC-168, DEC-174)

- Las unidades de la aplicación llevan `Image=ghcr.io/<propietario>/gestor-horarios-{api,web}@sha256:` con un **marcador de ceros** que sustituye el despliegue; `quadlet-lint check --release` rechaza el marcador y `<propietario>`. Ninguna unidad arranca una etiqueta móvil (Q6) y `AutoUpdate=` está prohibido.
- **Orden de despliegue**: descargar por digest y verificar la firma → `horarios-migrate` con la imagen **nueva** → `horarios-roles-sync` → reinicio de api, worker, planificador y web → salud. Si la migración falla, no se reinicia nada y la versión anterior sigue sirviendo sobre el esquema compatible (expand/contract, `CLAUDE.md` §10).
- **Reversión = volver al digest anterior**; las migraciones no se revierten en servidores (DEC-174, `RUNBOOK.md` §3).
- Una réplica de la API; el corte breve del reinicio se asume y se documenta (OPEN-12-13 A, R-08).

### 4. Topología Quadlet *rootless* (OPEN-12-02 A, 03 A, 04 A, 11 A, 15 A; DEC-171, DEC-172)

| Unidad | Proceso | Tipo | Dependencias | Salud |
|--------|---------|------|--------------|-------|
| `horarios-postgres` | PostgreSQL 19.0 por digest, `ssl=on`, `log_statement=none`, `log_error_verbosity=terse`, `log_min_error_statement=panic` | Servicio, `Restart=always` | Ninguna | `pg_isready` |
| `horarios-redis` | Redis 8 por digest, con contraseña, sin persistencia | Servicio | Ninguna | guion propio |
| `horarios-api` | `frankenphp php-server` | Servicio, `Notify=healthy` | `Wants=`+`After=` postgres y redis | `php -r` contra `/api/health` (sin `curl`, H-08) |
| `horarios-worker` | `php artisan queue:work --tries=3 --max-time=3600` | Servicio | Ídem | proceso 1 es `queue:work` |
| `horarios-scheduler` | `php artisan schedule:work` (una réplica) | Servicio | Ídem | proceso 1 es `schedule:work` |
| `horarios-web` | nginx sin privilegios | Servicio | **Ninguna** (no conoce la API, DEC-175) | `wget` a `http://127.0.0.1:8080/` |
| `horarios-entrada` | Traefik por digest | Servicio | `Wants=`+`After=` api y web | `traefik healthcheck --ping` |
| `horarios-migrate` | `php artisan migrate --database=pgsql_owner --force` | `oneshot`, sin `Restart` | `Wants=`+`After=` postgres | — |
| `horarios-roles-sync` | `php artisan roles:sync-templates` | `oneshot` | `After=` postgres y migrate | — |
| `horarios-consola.sh` | Guion, no unidad: contenedor efímero bajo demanda | — | — | — |

Reglas (DEC-172; `quadlet-lint` con control positivo por regla y lista de excepciones cerrada):

- **Red externa por nombre** (`Network=horarios-net`), creada una vez fuera del ciclo de vida; ninguna unidad la crea ni la borra; prohibido referenciar unidades `.network` (Q3). Motivo: Quadlet puede añadir dependencias fuertes hacia las unidades `.network`/`.volume` que se referencian (aviso de §6.3 de la spec; **no verificado** con la salida del generador, se evita por construcción).
- **`Wants=` más `After=`; nunca `Requires=` ni `BindsTo=`** (Q1). La API reintenta si PostgreSQL arranca después.
- **Ninguna IP literal** (Q2). **Única excepción** [decidida en la implementación, #140]: `127.0.0.1` dentro de un `HealthCmd`, porque la sonda corre dentro del propio contenedor y nginx solo escucha en IPv4 (con `localhost` resolvía a `::1` y la web nunca quedaba sana en el humo). El control positivo pone en rojo `127.0.0.1` fuera de un `HealthCmd`.
- **Sin puerto publicado en ninguna unidad del repositorio** [ADR]: PostgreSQL, Redis, API y web solo se alcanzan por nombre; el punto de entrada tampoco publica: el 0.13 fija su puerto con una extensión de despliegue (`horarios-entrada.container.d`), para no dejar puertos de host en un repositorio público (R-10).
- **Endurecimiento** (OPEN-12-15 A; regla H1): `NoNewPrivileges=true` y `DropCapability=ALL` en todas; `AddCapability` solo donde se necesita (`NET_BIND_SERVICE` en la API, porque el binario de FrankenPHP la trae como atributo de fichero; `CHOWN DAC_OVERRIDE FOWNER SETGID SETUID` en PostgreSQL). Prohibidos `Privileged`, `PodmanArgs`, `GlobalArgs`, `ExecStartPre`, `SecurityLabel*`, `Mount`, `UserNS`, `Network=host`, entre otras (Q5). Volúmenes con `:Z` (Q5).
- **Valores de seguridad fijos en la unidad** (regla S1) [ADR]: `APP_DEBUG=false`, conexión `pgsql` con `horarios_app`, `DB_SSLMODE=require`, `CACHE_STORE=redis`, `QUEUE_CONNECTION=database`, `LOG_CHANNEL=stderr` van como `Environment=`, que pesa más que `EnvironmentFile=`. La plantilla `entorno/aplicacion.env.example` solo lleva lo que cambia entre instalaciones (`APP_ENV`, `APP_URL`, `APP_NAME`) y con marcadores.
- **Cachés de arranque en `tmpfs`** (OPEN-12-06 A, regla C1): `bootstrap/cache` es un `tmpfs` (`rw,nosuid,nodev,mode=1777`) en api, worker, planificador, migraciones, roles-sync y consola. Nunca en disco ni en la imagen. **`mode=1777` y no `uid=33,gid=33`** porque `podman --tmpfs` no admite `uid`/`gid` (el primer humo real con Podman 5.7.0 falló con «unknown mount option uid=33»). Consecuencia en Riesgos (RA-03).
- **Registros por la salida estándar y de error** (DEC-173); JSON y `/metrics` en el 0.13 (D-34).
- **Sin datos reales** (DEC-177): marcadores, `example.com`, ningún host ni IP.

### 5. Secretos por unidad (OPEN-12-05 A; DEC-169, DEC-170)

#### 5.1 Mecanismo

Secretos de Podman con nombre fijo, **entregados como variables de entorno** (`Secret=<nombre>,type=env,target=<VAR>`), sin cambios en Laravel. La excepción es Redis: su contenedor lee el secreto como fichero desde su guion, para que la contraseña no pase por la línea de órdenes del servidor. Ningún valor en Git, en la imagen, en una unidad, en una plantilla ni en un registro (DEC-169; Q8). La custodia en el host (controlador por defecto de Podman) y la creación de los valores reales son del 0.13.

#### 5.2 Matriz implementada (fuente de Q7 en `quadlet-lint` y de la fase de secretos del humo)

| Secreto | api | worker | scheduler | web | entrada | migrate | roles-sync | consola | postgres | redis |
|---------|-----|--------|-----------|-----|---------|---------|------------|---------|----------|-------|
| `horarios-app-key` | sí | sí | sí | — | — | sí | sí | sí | — | — |
| `horarios-db-app` | sí | sí | sí | — | — | **no** | **no** | **no** | inicialización | — |
| `horarios-db-owner` | **nunca** | **nunca** | **nunca** | — | — | sí | sí | **nunca** | inicialización | — |
| `horarios-db-platform` | **nunca** | **nunca** (DEC-41 A) | sí | — | — | — | sí | sí | inicialización | — |
| `horarios-db-resolver` | **nunca** | **nunca** | **nunca** | — | — | — | — | sí | inicialización | — |
| `horarios-db-superusuario` | — | — | — | — | — | — | — | — | sí | — |
| `horarios-redis` | sí | sí | sí | — | — | — | — | — | — | sí |

- **Celdas «solo si se demuestra» de DEC-170, resueltas**: `APP_KEY` **sí** en migraciones, roles-sync y consola, porque la guarda la valida en todo proceso no exento; `horarios_app` **no**, porque esas órdenes no la necesitan.
- «Inicialización»: PostgreSQL recibe las cuatro contraseñas de rol solo para `init-roles.sh` al crear el volumen (`HORARIOS_DATABASES=horarios`: sin `horarios_test`).
- **Una celda nueva exige cambiar este ADR** (la spec §6.4 lo dice de sí misma o de ADR-005); `quadlet-lint` la pone en rojo y la guarda de arranque es la segunda barrera (§6).

#### 5.3 Decisiones del usuario durante la implementación (2026-12-15)

- **`roles:sync-templates` va en su propia unidad de un solo uso** (`horarios-roles-sync`, con `owner` y `platform`), no dentro de `horarios-migrate` ni en la consola: necesita `horarios_owner`, que la consola no recibe, y la guarda clasifica por la orden (un `sh -c "migrate && roles:sync"` contaría como `Worker` y vetaría la credencial).
- **La lista cerrada de la consola** (`horarios-consola.sh`) es `queue:failed`, `queue:retry`, `queue:forget`, `queue:flush` y `organizations:purge-queue`; esas órdenes `queue:*` (gestionan `failed_jobs`, no procesan trabajos) están **también** en la lista de consola de `DeploymentProcess`, para que no cuenten como `Worker` y no se les vete `horarios_platform`. La consola rechaza además `--env`, `--database` y `--connection`, exige que la unidad de la API lleve un digest real y se niega a arrancar si el fichero de entorno instalado contiene credenciales de rol o variables `PG*`/`POSTGRES_*`.

#### 5.4 Creación y rotación

- **Creación**: valor aleatorio generado en el host y pasado a Podman por la entrada estándar; contraseñas de rol de 16 caracteres o más (regla de `init-roles.sh`).
- **Rotación de una contraseña de rol**: secreto nuevo → reafirmar con `init-roles.sh` (idempotente) como superusuario → reiniciar **solo** las unidades que la reciben según §5.2 → comprobar salud y que el valor antiguo ya no autentica. Implica un corte breve de esas unidades (R-09).
- **`APP_KEY`**: se crea en el 0.12; su rotación con re-cifrado sigue pendiente del paso que cifre datos de negocio (`RUNBOOK.md` §5).
- **Periodicidades** de rotación y retención de imágenes: **[A DECIDIR]** por la empresa (DEC-179). Purga de imágenes antiguas aplazada (OPEN-12-16 A).

### 6. Guardas de despliegue y clasificación de procesos (issue #28; OPEN-12-12 A, OPEN-12-18 A)

1. **Cuándo actúan**: con cualquier `APP_ENV` distinto de `local` y `testing` (un valor desconocido cuenta como despliegue). El entorno efectivo es el **más estricto** entre el de la aplicación y el `APP_ENV` real del proceso: `--env=local` en la línea de órdenes **no apaga** la guarda (issue #135, parte de `--env`, resuelta en #139).
2. **Qué comprueban**: las condiciones del hecho 3, cada una con su nombre en el evento y sin valores. Se suman a las guardas previas de caché y colas.
3. **Veto de credenciales por proceso** (REQ-CORE-932):

   | Proceso | Vetado |
   |---------|--------|
   | `Http`, `Worker` | `DB_OWNER_*`, `DB_PLATFORM_*`, `DB_RESOLVER_*`, `DB_URL`, variables de cliente de PostgreSQL |
   | `Scheduler` | `DB_OWNER_*`, `DB_RESOLVER_*`, `DB_URL`, variables de cliente |
   | `Console` (lista cerrada) | `DB_URL` |

   Además, cualquier `url` configurada en una conexión `pgsql*` falla en todo proceso (pisa usuario y contraseña al abrir la conexión).
4. **Dos puntos de control con clasificaciones distintas** [ADR, ajustado en #134]:
   - **Arranque de la aplicación** (`AppServiceProvider::boot`, siempre): vigila **solo HTTP** (cualquier SAPI que no sea `cli`/`phpdbg`) **y los procesos de larga duración** de consola (`queue:work|listen`, `schedule:work|run`, también abreviados). No toca la consola genérica (`route:list`, `tinker`, `about`, `package:discover` durante la construcción). En HTTP, el fallo se responde como un 503 mínimo con cabeceras de seguridad.
   - **`deployment:guard` desde el *entrypoint*** (cada contenedor de la imagen `prod`): **clasificación estricta** de la orden real del contenedor; lo no listado o ilegible es `Worker`, el veto más fuerte. Por eso las unidades de un solo uso escriben `php artisan …` sin `sh -c`.
5. **Versión de PostgreSQL** (D-43, OPEN-12-12 A): las migraciones fallan antes de migrar (también si no hay nada pendiente) por debajo de 19.1 en cualquier entorno no exento salvo `staging`, que admite 19.0 mientras no exista la 19.1. La unidad de PostgreSQL fija hoy la 19.0, la última publicada según su comentario: **producción no puede migrar hasta que exista una 19.1** y se actualice el digest.
6. **`sslmode`** (OPEN-12-18 A): al menos `require` en todas las conexiones; `verify-full` cuando PostgreSQL esté en otro host. La unidad de PostgreSQL arranca con `ssl=on` y certificado en el volumen `horarios-postgres-tls`; sin él **no arranca** (falla en cerrado). Certificados, del 0.13.
7. **Arranque de la imagen `prod`**: guarda → `optimize` (incluye `modules:cache`, ADR-001 §3) en el `tmpfs` → proceso principal como PID 1. Si cualquiera falla, el contenedor no arranca.

### 7. Mismo origen y punto de entrada (OPEN-12-04 A; D-36; DEC-175, DEC-176)

- **Traefik con configuración en fichero** (proveedor `file` únicamente, `dinamico.yml` montado en lectura): `Path(/api) || PathPrefix(/api/)` → `http://horarios-api:8000`; el resto → `http://horarios-web:8080`; con comprobación de salud por servicio. **Sin proveedor docker/podman ni acceso al *socket* de Podman**: el *socket* equivale a controlar todos los contenedores del usuario (regla T1). Destinos por nombre, que se resuelven en cada conexión: recrear un contenedor no exige reiniciar los demás. Sin *dashboard*, sin registro de accesos, sin telemetría.
- **La web no hace de proxy** (W1: ni `proxy_pass` ni `upstream`). La CSP de partida de la SPA (DEC-176) y sus cabeceras las sirve nginx en todas las respuestas; las de la API las emite la aplicación (no dependen del punto de entrada).
- **HTTP interno** en el 0.12. TLS, HSTS y el puerto publicado, del 0.13.
- Esto **se aparta de la regla 4 de la skill `contenedores-y-red`**, que describe Traefik descubriendo contenedores por el *socket* (H-05, abierto).

### 8. PostgreSQL y Redis de despliegue (OPEN-12-02 A, OPEN-12-03 A)

- **Unidad propia de PostgreSQL** válida para staging y producción; si en el 0.13 la empresa ofrece un PostgreSQL gestionado, la unidad no se instala y rigen sus requisitos (versión, `sslmode`, `log_statement=none`, base sin `horarios_test`, los cuatro roles). Copias, PITR y restauración, en el 0.13 (D-23).
- **Unidad propia de Redis** con contraseña, sin puerto publicado y sin persistencia (no es fuente de verdad, plan §7.1).

### 9. Humo de despliegue: el E2E real del paso (OPEN-12-01 B; REQ-CORE-936 (E2E), 952 a 954)

`infra/smoke/humo-despliegue.sh`, en `humo-despliegue.yml` (PR y *push* a `develop`), **lee las unidades** y las traduce a `podman run` (variables, secretos, capacidades, `tmpfs`, volúmenes, salud); una clave que no sabe traducir lo rompe en cerrado. Divergencias admitidas y únicas: prefijo `horarios-smoke-`, imágenes construidas en el job, fichero de entorno generado desde la plantilla, puerto publicado del punto de entrada y sin systemd.

**Qué cubre**: red por nombre y secretos sintéticos por entrada estándar; migraciones y roles-sync dos veces (idempotencia); que migrar con `APP_ENV=production` sobre 19.0 falla; organización sintética; api, worker, planificador, web y entrada sanos; secretos presentes y ausentes por proceso y capacidades efectivas; `bootstrap/cache` es `tmpfs`; Playwright (proyecto `humo`, 4 pruebas) por el mismo origen: CSP sin violaciones al cargar y cambiar de idioma, cabeceras de la SPA y de la API, `/` a la web y `/api/*` a la API; reinicio de la API con la web sirviendo 200 todo el tiempo; reinicio de PostgreSQL con reconexión de la API sin reiniciarla (y reinicio consciente de worker y planificador); seis sabotajes de guarda (secreto de más en API y worker, `APP_DEBUG`, `DB_CONNECTION` vacío, `sslmode=prefer`, `CACHE_STORE=database`) que deben terminar con código distinto de cero; rotación de `horarios_app` reiniciando solo api, worker y planificador, con la antigua rechazada y la nueva aceptada; reversión a la imagen API publicada anterior sobre el esquema nuevo (falla en cerrado si no la encuentra, salvo `HUMO_PRIMERA_VERSION=1` explícito); y que ningún valor de secreto aparece en el registro del job.

**Qué no cubre**: systemd y el generador en ejecución (`Notify=healthy`, `Restart=`, orden de arranque de unidades, *linger*); SELinux en `enforcing` (el *runner* no lo tiene); el Podman del servidor; TLS verificado (`require` con certificado autofirmado de un día; `verify-full` no); puerto publicado, TLS y HSTS; descarga por digest desde GHCR y verificación de firma **en el host**; la imagen exacta publicada (ver RA-01); `horarios-consola.sh` (no se ejecuta en el humo, ver HA-02); `roles:sync-templates` con organizaciones reales (en el registro del humo sincroniza 0 organizaciones, porque la organización sintética se siembra después); una reversión que cruce un cambio de esquema real (ver RA-02).

## Verificado y no verificado (2026-12-15)

| Afirmación | Estado | Evidencia (DEC-155: por commit, PR o digest) |
|------------|--------|-----------------------------------------------|
| Humo de despliegue completo en CI con Podman 5.7.0 del *runner*, con reversión **VERIFICADA** y registro sin valores de secreto | **Verificado en CI real** | *Push* a `develop` de `e43003f` (#141); antes, PR y *push* de #140 |
| Las seis guardas del humo terminan con código 1 y registran solo nombres de condición | **Verificado en CI real** | Ídem |
| Migrar con `APP_ENV=production` sobre PostgreSQL 19.0 falla | **Verificado en CI real** | Ídem |
| Publicación, firma, atestación del SBOM y verificación con identidad exacta y commit de la **API** y de la **web** en el *push* a `develop` | **Verificado en CI real** | *Push* de `e43003f`: API `sha256:dc903bf2…`, web `sha256:923b5268…`. El primer intento (`be02cc7`, #137) publicó la API y la web recibió `denied`; corregido en #138 |
| `quadlet-lint`: reglas con control positivo y generador de Podman 5.7.0 que acepta las unidades y rechaza una clave desconocida | **Verificado en CI real** | *Push* de `e43003f` |
| Promoción a `staging`/`main` y etiqueta semver sin reconstruir | **No verificado**: `staging` y `main` no han avanzado | — |
| Escaneo programado de imágenes publicadas | **No verificado**: aún no ha corrido con imágenes etiquetadas | — |
| Paquetes de GHCR en privado (OPEN-12-08 A) | **No verificado** por este ADR | — |
| Unidades arrancadas por systemd *rootless*, SELinux `enforcing`, Podman del servidor, TLS, puerto de entrada | **No verificado** (0.13) | — |
| Demostración en rojo de cada control de la spec §9 (REQ-CORE-960) | **No verificado** por este ADR (pendiente del cierre del paso) | — |
| Que el generador no añada dependencias fuertes hacia la red | **No verificado** (se evita por construcción) | — |

## Reparto con el 0.13 (DEC-165)

Quedan para el 0.13: máquinas, *linger*, instalación de las unidades en `~/.config/containers/systemd/`, primer arranque real y las tres pruebas obligatorias de `contenedores-y-red`; DNS, certificados, TLS y HSTS; el puerto publicado del punto de entrada (`horarios-entrada.container.d`); los certificados de PostgreSQL (`horarios-postgres-tls`); creación y custodia de los secretos reales y, si se elige, gestor de secretos de la empresa (OPEN-12-05 C); credencial de lectura de GHCR y política de verificación de firmas en el host; copias, PITR, copia fuera del host y restauración medida (D-23); registros JSON, `/metrics`, monitorización y alarma de partición (D-34); comprobación de SELinux en `enforcing`; segunda réplica de la API (OPEN-12-13).

## Motivo

- **Lo desplegado es lo firmado y lo promocionado es lo probado en `develop`**: promoción por digest sin reconstruir y verificación atada a identidad y commit. Con la opción B de OPEN-12-07, `staging` y `main` desplegarían una imagen distinta.
- **Dos barreras independientes para la credencial privilegiada** (R-01): Q7 en CI sobre el texto de las unidades y la guarda en el arranque sobre el entorno real del proceso. Cualquiera de las dos sola tiene huecos (una unidad editada en el servidor; un proceso lanzado a mano).
- **Reversible y barato para un equipo pequeño**: secretos de Podman como variables de entorno no añaden código ni dependencias (la alternativa de ficheros más cargador propio sigue disponible con un ADR nuevo); Traefik por fichero es una configuración de 40 líneas sin acceso al *socket*; el humo reutiliza las unidades en vez de duplicarlas.
- **Verificar sin servidor** sin dar por bueno un verde vacío (R-02): el humo arranca las imágenes reales con los parámetros reales y prueba reinicios, rotación y reversión.

## Consecuencias

- Toda unidad nueva o secreto nuevo exige tocar la matriz de `quadlet-lint` (Q7), el humo y este ADR; toda clave Quadlet nueva exige su traducción en el humo o el humo falla.
- Toda cola nueva con `onQueue()` exige tocar `compose.yaml` **y** `horarios-worker.container`.
- Toda orden artisan nueva que deba ejecutarse con credenciales privilegiadas en servidores exige entrar en la lista cerrada de `DeploymentProcess` y, si va por la consola, en la de `horarios-consola.sh`, con decisión del usuario.
- Las unidades de un solo uso no admiten `sh -c` ni encadenar órdenes.
- Mientras no exista PostgreSQL 19.1, **producción no puede migrar** con la unidad tal como está; staging sí.
- Hasta que el 0.13 provea certificados, PostgreSQL de despliegue no arranca fuera del humo.
- El paso 1.2 amplía la guarda con `SESSION_*` y dominios con estado (spec §4.2).
- Reiniciar PostgreSQL exige reiniciar a mano worker y planificador (no reconectan solos; skill `colas-y-workers`).

## Alternativas descartadas

- **Construir y publicar en cada rama** (OPEN-12-07 B): `staging` y `main` desplegarían algo distinto de lo probado. **Publicar solo con semver** (C): staging sin imagen.
- **`config:cache` en la construcción** (OPEN-12-06 C): hornea secretos en la imagen. **Cachés sin entorno en la construcción** (B): más piezas y el autodescubrimiento seguiría dependiendo del arranque.
- **Secretos como ficheros con cargador `*_FILE`** (OPEN-12-05 B): código y patrón nuevos para un beneficio que hoy cubren la guarda (`APP_DEBUG` falso) y `zend.exception_ignore_args`. Queda como vía de evolución.
- **Traefik con el *socket* de Podman** (OPEN-12-04 B): un compromiso de Traefik controlaría todos los contenedores del usuario. **nginx de la web como proxy** (D): rechazada por la regla 1 de `contenedores-y-red` y la guarda del plan §10.
- **Validación solo estática** (OPEN-12-01 A) o **esperar al 0.13** (D): verde vacío o paso sin E2E (contra INV-015). **systemd de usuario en el *runner*** (C): frágil y con otro Podman de todos modos.
- **Ejecutar comandos de plataforma dentro del planificador** (OPEN-12-11 C): no tiene `horarios_resolver` y mezclaría credenciales. **Una unidad plantilla por comando** (B): rígida con argumentos.
- **Una sola clasificación estricta también en el arranque de la aplicación**: rompía la consola genérica y la construcción (`package:discover` sin entorno) [ADR, #134].
- **`uid=33,gid=33` en el `tmpfs`**: no lo admite `podman --tmpfs`.
- **Red como unidad `.network`**: Quadlet puede atar las unidades a ella con dependencias fuertes.

## Riesgos

Los de la spec §14 siguen vigentes (R-01 a R-10). Este ADR añade:

- **RA-01 · El humo no prueba el digest publicado.** En el *push* a `develop`, `humo-despliegue.yml` construye sus propias imágenes con Podman y `build-images.yml` publica otras construidas con Docker en el job `publish` (que también reconstruye respecto al job `images`). Las definiciones son las mismas y las bases van por digest, pero la construcción no está demostrada como reproducible bit a bit: lo firmado y lo probado por el humo son **construcciones distintas del mismo commit**. Mitigación posible (no decidida): que el humo del *push* a `develop` descargue y verifique el digest recién publicado.
- **RA-02 · Reversión débil.** La reversión verificada usó la imagen del commit inmediatamente anterior, sin cambio de esquema entre ambos; no demuestra aún expand/contract ante una migración real. Lo cubrirá la primera entrega con migraciones; la demostración en rojo de la spec §9 (migración que rompe la versión anterior) sigue pendiente.
- **RA-03 · `bootstrap/cache` con `mode=1777`.** Cualquier usuario del contenedor puede escribir en un directorio cuyos ficheros PHP se incluyen. El contenedor ejecuta un único usuario sin privilegios, sin `NoNewPrivileges` desactivado ni capacidades añadidas (salvo `NET_BIND_SERVICE` en la API) y el bit pegajoso impide borrar ficheros ajenos; se acepta. Si Podman admite `uid`/`gid` en `--tmpfs` en el futuro, se vuelve a ellos.
- **RA-04 · Secretos en el entorno del proceso** (OPEN-12-05 A): legibles en `/proc/<pid>/environ` por el mismo usuario y heredados por subprocesos. Se suma a R-04 (secretos en claro en el host).
- **RA-05 · Podman del *runner* distinto del del servidor** (R-03 agravado por la desviación D-1): el generador de 5.7.0 puede aceptar claves que el del servidor rechace o al revés.
- **RA-06 · Imagen de despliegue con `APP_ENV=local`** (M-3, #135 abierto): la guarda no actúa. Ver § «Decisiones abiertas».

## Decisiones abiertas (no las resuelve este ADR)

- **M-3 · Marca de imagen que anule la exención de `APP_ENV=local`/`testing`** (issue #135, `sev:media`, abierto). Hoy un `APP_ENV` mal puesto en el fichero de entorno de un servidor apaga el veto de credenciales, `app.debug` y `sslmode`. La parte de `--env` está resuelta; la marca de imagen **no la ha decidido el usuario**. Opciones a plantear: (A) variable fijada en la etapa `prod` del `Containerfile` que la guarda trata como despliegue con independencia de `APP_ENV`; (B) `Environment=` fijo en las unidades que rechace `local`/`testing` (solo cubre Quadlet); (C) aceptar el riesgo y documentarlo. Recomendación del arquitecto: **A**, porque la imagen `prod` no tiene ningún uso legítimo en `local` y la barrera viaja con el artefacto firmado; requiere decisión expresa del usuario y, si cambia REQ-CORE-931, una DEC nueva.
- **OPEN-12-09 · Checks requeridos** («Imágenes (build, contenido y Trivy)», «Quadlet (validación)» y el humo): pendiente de la confirmación del usuario al cambiar la protección de ramas (DEC-180). Hasta entonces se puede mezclar en rojo (H-02).
- **DEC-179**: periodicidad de rotación, retención de imágenes y plazos ante CVE, **[A DECIDIR]** por la empresa.
- **OPEN-12-16**: purga de imágenes antiguas, aplazada.

## Desviaciones respecto a la spec aprobada (para que el usuario las confirme al aprobar este ADR)

- **D-1 · Podman de `quadlet-lint` y del humo**: OPEN-12-10 A decía «generador de Quadlet de una imagen de Podman fijada por digest a la versión prevista del servidor». La implementación usa **el Podman del *runner*** (5.7.0), imprime su versión y falla por debajo de la mayor mínima (5 en `quadlet-lint`). No hay una imagen de Podman fijada por digest. Es una desviación de una respuesta aprobada: o se acepta con este ADR o se corrige.
- **D-2 · Matriz de secretos**: la spec §6.4 no tenía columna `roles-sync` ni `entrada`, ponía `roles:sync-templates` dentro de `migrate` y la consola con `roles:sync-templates` en su lista (REQ-CORE-949). La matriz vigente es la de §5.2 de este ADR, por las decisiones del usuario de §5.3.
- **D-3 · Excepción de Q2** (`127.0.0.1` en `HealthCmd`): DEC-172 fijaba la lista de excepciones «cerrada y vacía, ampliable solo con aprobación del usuario». Esta excepción entró en #140; **no consta** en el repositorio una aprobación expresa del usuario. Aprobar este ADR la aprobaría.

## Pruebas que lo demuestran

- **Pest** (entrega 1, REQ-CORE-931 a 935): una sonda por condición de la guarda, veto por proceso, `--env`, versión de PostgreSQL y cabeceras de la API.
- **`quadlet-lint control`** (REQ-CORE-945 a 951): un sabotaje por regla en rojo con su identificador; **`generator-control`**: el generador rechaza una clave desconocida.
- **`check-images.sh`**, **`check-images-workflow`**, **`check-web-image`**, **`check-humo`** y **`check-scorecard`** (Vitest en `apps/web/scripts`): contenido de imágenes y forma de los workflows.
- **Humo de despliegue** (§9): E2E real del paso.

## Hallazgos para la sesión (se reportan, no se arreglan aquí)

Abiertos de la spec §15, según lo comprobado el 2026-12-15:

- **H-02** (`sev:media`): ningún job de imágenes ni de Quadlet es requerido; depende de OPEN-12-09.
- **H-05** (`sev:baja`): la skill `contenedores-y-red` sigue diciendo que `container-runtime.sh` «se crea en el paso 0.4», describe Traefik por el *socket* (regla 4) y usa `curl` en el ejemplo de salud. Contradice este ADR y lo implementado.
- **H-07** (`sev:media`): `init-roles.sh` sigue revocando `CONNECT` de `PUBLIC` en `postgres` y `template1`. Con la unidad propia (OPEN-12-02 A) no afecta a terceros; vuelve a importar si el 0.13 elige un PostgreSQL compartido.
- **H-10** (proceso): este ADR no ha comprobado el contenido del issue #28.
- **H-11** (`sev:baja`): el plan no marca el 0.12 como crítico (no se ha encontrado la marca en `PLAN-IMPLEMENTACION.md`).
- `RUNBOOK.md` §8 sigue «Pendiente del paso 0.12» (lo cubre la entrega 7, REQ-CORE-957).

Nuevos de este ADR:

- **HA-01** (`sev:media`): RA-01, el humo no prueba el digest publicado.
- **HA-02** (`sev:media`, INV-015): REQ-CORE-949 se verifica con «T, E», pero `horarios-consola.sh` no se ejecuta en el humo; solo lo cubren `quadlet-lint` y sus pruebas. Falta el E2E que demuestre la lista cerrada, el rechazo de una orden fuera de ella y la fila en `platform_audit_logs`.
- **HA-03** (`sev:baja`): el humo ejecuta `roles:sync-templates` antes de sembrar la organización sintética (sincroniza 0 organizaciones), así que no prueba la sincronización con credenciales de despliegue sobre una organización existente.
- **HA-04** (`sev:baja`): D-3, excepción de Q2 sin aprobación expresa registrada.
