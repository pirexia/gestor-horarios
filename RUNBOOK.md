# RUNBOOK — Operación

> **Estado**: VIGENTE para lo que existe hoy: entorno local y, desde el paso 0.12, despliegue con unidades Quadlet *rootless* (§8), **verificado en CI y no en un servidor** (todavía no existe ninguno) · Última revisión: 2026-12-15 (paso 0.12, entrega 7; REQ-CORE-957). Copias, restauración y servicios externos siguen marcados «Pendiente del paso X» y no tienen procedimiento todavía; lo que depende de máquinas reales (instalación en el servidor, TLS, custodia de secretos, monitorización) es del paso 0.13. Entorno, roles de base de datos y staging y producción: [`SYSADMIN.md`](SYSADMIN.md).

## Cómo usar este runbook

Cada procedimiento nuevo sigue el mismo formato:

| Campo | Qué dice |
|-------|----------|
| Síntoma | Qué se observa |
| Impacto | Qué se ve afectado |
| Diagnóstico | Cómo confirmarlo |
| Actuación | Qué hacer, en orden |
| Verificación | Cómo comprobar que quedó resuelto |
| A quién avisar | Un **rol**, nunca un nombre ni un contacto personal |
| Verificado | `sí` o `no`, con la fecha de la última prueba real del procedimiento |

Reglas:

- Este documento **solo describe lo que existe**. Lo que depende de un paso futuro lleva «Pendiente del paso X» y ningún procedimiento inventado.
- Hoy el único entorno que existe es el local (WSL2 y Podman, [`SYSADMIN.md`](SYSADMIN.md)); staging y producción tienen sus unidades y su procedimiento (§8) pero **ninguna máquina todavía** (paso 0.13). Los comandos van en contenedores (`podman exec …` o el servicio `tools`; en servidores, `horarios-consola.sh`).
- El runbook es público: no se anotan en él hosts, direcciones, contactos, nombres de la empresa ni datos reales. Eso va al repositorio documental de la empresa, fuera de Git.
- Los apartados 1 a 3 son anteriores a este formato (pasos 0.8 y 0.9) y conservan el suyo; su verificación en un entorno desplegado no está registrada.


## 1. Partición anual de `audit_logs`

`audit_logs` tiene una partición por año (límites en UTC), creada por migración, y ninguna `DEFAULT`. Hoy existen 2026, 2027 y 2028. Nada las crea automáticamente (DEC-80).

### 1.1 Comprobación en la última entrega del año

Toda versión publicada antes de fin de año debe llevar la partición del año siguiente. En la última entrega del año, comprueba que existe (en local; el acceso en servidores llega con el paso 0.13):

```bash
podman exec horarios-postgres psql -U horarios -d horarios -c "select c.relname, pg_get_expr(c.relpartbound, c.oid) from pg_inherits i join pg_class c on c.oid = i.inhrelid where i.inhparent = to_regclass('audit_logs') order by 1"
```

El CI falla si las migraciones no crean las particiones del año en curso y del siguiente (REQ-CORE-079). Ese test mira el repositorio, no la base desplegada: en producción solo cubre el riesgo esta comprobación.

### 1.2 Cómo añadirla

Con una **migración nueva**, una por año. No se modifica una migración ya publicada.

1. Copia `apps/api/database/migrations/2026_12_08_000015_create_audit_logs_2028_partition.php` con fecha de nombre nueva y cambia el año: `OrganizationSchema::partition('audit_logs', 'audit_logs_AAAA', 'AAAA-01-01 00:00:00+00', '<AAAA+1>-01-01 00:00:00+00')` en `up()` y `OrganizationSchema::dropIfWithoutStorage('audit_logs_AAAA')` en `down()`.
2. Añade la partición a las listas cerradas de los tests: `tests/Feature/Core/PrivilegesTest.php` y `AL_PARTITIONS` y `AL_DOWN_PARTITIONS` en `tests/Feature/Core/Schema/AuditLogsTest.php`. En ese mismo fichero, adelanta un año la fecha «fuera de rango» del test de REQ-CORE-079 (si no, falla) y actualiza los textos «Hoy existen 2026, 2027 y 2028» de este documento y de `SYSADMIN.md`.
3. Aplica la migración como `horarios_owner` (en local: `podman compose --profile tools run --no-deps --rm tools php artisan migrate --database=pgsql_owner`).

### 1.3 Si falta una partición

**Síntoma**: las inserciones en `audit_logs` fallan con SQLSTATE 23514 (`no partition of relation "audit_logs" found for row`) y fallan con ellas las operaciones auditadas, a partir del 1 de enero (UTC) del año sin partición.

**Actuación**: añadir la partición de ese año (§1.2), desplegar y aplicar la migración, y repetir las operaciones que fallaron.

### 1.4 Privilegios de la partición nueva

`OrganizationSchema::partition()` copia a la partición los privilegios del padre, también los **por columna** (`INSERT` sin `id` ni `created_at`). Tras aplicar la migración, comprueba con `\dp audit_logs_AAAA` que `horarios_app` solo tiene `INSERT` de esas columnas; si no es así, la partición no se creó con `partition()`: repítela. Una partición sin ellos hace fallar las inserciones auditadas.

### 1.5 Alarma de partición

Una alarma que avise antes de que falte la partición del año siguiente (antes de 2029) **no existe todavía**: es monitorización (D-34) y se propone para el paso 0.13 (DEC-158 de la especificación del 0.11). Hasta entonces vale la comprobación de §1.1.

## 2. Un comando de colas falla por no poder auditar

`queue:retry`, `queue:forget`, `queue:flush`, la poda y `organizations:purge-queue` escriben una fila de inicio en `platform_audit_logs` **antes** de operar. Si no pueden, no ejecutan nada y terminan con código distinto de cero y un mensaje traducido; en el registro técnico queda `audit.write_failed` con la clase de excepción y el SQLSTATE.

1. Comprueba la conexión de `horarios_platform` y que la tabla `platform_audit_logs` existe (migración `2026_12_09_000002`).
2. Revisa el SQLSTATE: privilegios (`42501`), base de datos no disponible o falta de espacio.
3. Resuelve la causa y repite el comando. No hay forma de saltarse la auditoría, y es deliberado.
4. Si falla la fila de **fin**, el comando ya hizo su trabajo: el código distinto de cero avisa de que falta el rastro de fin. Anótalo en el registro de operaciones.
5. `queue:clear` y `queue:retry-batch` están vetados: usa `organizations:purge-queue` o `queue:retry`.

## 3. Reversión de una versión

En producción **se revierte el código, no las migraciones de auditoría**: el esquema es compatible con la versión anterior.

El `down()` de las migraciones `2026_12_08_000012` a `000015` se niega a borrar una partición (o la tabla) con datos almacenados. En desarrollo, una reversión de varias migraciones que se detenga ahí deja borradas las particiones vacías ya revertidas: se recuperan volviendo a ejecutar `migrate`.

## 4. Sospecha de fuga entre organizaciones o de datos de salud expuestos

**Síntoma**: una persona o un test muestra datos de una organización en otra, un usuario ve datos fuera de su ámbito, o un dato de salud o el motivo de una ausencia aparece donde solo debe verse «Ausencia» (INV-001, INV-002, INV-008). Hoy no hay datos de negocio ni usuarios reales: aplica a entornos de desarrollo y a la suite.

**Impacto**: `sev:crítica` (`CLAUDE.md` §7): fuga entre organizaciones o datos personales o de salud expuestos.

**Diagnóstico**:

1. **Detén el trabajo** en curso sobre lo demás: no se corrige «de paso».
2. Anota qué se vio, dónde y cuándo, **sin copiar los datos**. Si hay un test o un E2E que lo reproduzca, guárdalo con datos sintéticos.
3. Comprueba si el aislamiento de base de datos sigue activo: la RLS y los roles de [`SYSADMIN.md`](SYSADMIN.md) §5 («Comprobación», `rolbypassrls` solo en `horarios_platform` y `horarios_resolver`) y la suite `tests/Feature/Core`.

**Actuación**:

1. Abre un **security advisory privado** de GitHub (Security → Advisories) con la severidad y el detalle técnico (D-53). No abras un issue público con etiqueta `sev:*` ni título descriptivo: delataría una vulnerabilidad sin corregir. Si hace falta seguimiento público, solo un issue neutro, sin etiqueta `sev:*` ni descripción, titulado «Incidencia de seguridad, ver advisory privado».
2. **Preserva** la evidencia: no ejecutes `organizations:purge-queue`, la poda de colas ni `migrate:fresh`, y no borres registros ni volúmenes hasta que se decida. El rastro está en `audit_logs` y `platform_audit_logs`.
3. Limita la exposición con la medida más pequeña que sirva (p. ej. parar el servicio afectado: `podman compose stop api`); nunca `compose down`.
4. Los plazos legales de notificación son **[PVJ]**: los fija el DPO. La gestión del incidente (clasificación, fases, roles y notificación) está en el [plan de respuesta a incidentes del ISMS](docs/security/isms/respuesta-incidentes.md).

**Verificación**: un test de aislamiento (dos organizaciones, RLS real) o un E2E que falla con el fallo presente y pasa con la corrección.

**A quién avisar**: mantenedor del proyecto y DPO (roles).

**Verificado**: no. Procedimiento sin probar.

## 5. Secreto expuesto (en Git, en un registro o en un issue)

**Síntoma**: aparece un secreto (contraseña de un rol de base de datos, `APP_KEY`, token, clave privada, URL con credenciales) en un commit, un PR, un issue, un comentario, un registro o una salida de comando. Puede avisar *secret scanning*, `npm run lint:docs` (familia D10e, que solo cubre patrones de secretos conocidos: lista no exhaustiva; el control principal es *secret scanning*) o una persona.

**Impacto**: el secreto debe darse por **comprometido** aunque se borre: el repositorio es público y el historial de Git, las ediciones de issues y los registros conservan el valor (`CLAUDE.md` §4).

**Actuación** (en este orden):

1. **Revoca y rota primero.** Un commit nuevo que lo borre **no basta**.
   - Contraseñas de roles de base de datos (`HORARIOS_*_PASSWORD`): cambia el valor en `.env` (ignorado por Git) y reafirma las contraseñas con `infra/postgres/init-roles.sh`, que es idempotente ([`SYSADMIN.md`](SYSADMIN.md) §5, «Volumen ya existente»); recrea después los contenedores que las reciben. En servidores (unidades Quadlet), el procedimiento es el de §8.9.
   - `APP_KEY`: cámbiala solo con un plan de re-cifrado si hay datos cifrados que conservar. Hoy el entorno no tiene datos reales; el procedimiento con datos cifrados queda **pendiente del paso en que se cifren datos de negocio**.
   - Tokens, claves o credenciales de un servicio externo: revócalos en su emisor y emite otros.
2. **Evalúa la exposición**: si llegó a una rama publicada, un PR, un issue, un registro de CI o una captura, asume que alguien lo copió. Si *push protection* lo bloqueó antes de entrar, anótalo y rota igualmente si el valor era real.
3. **No pegues el valor** en ninguna parte (ni en el issue de seguimiento): describe el tipo y dónde estaba.
4. **Historial**: reescribir una rama protegida es una decisión del usuario, no una operación de rutina (están prohibidos `reset`, `rebase` y `push --force`). Mientras no se decida, la rotación es la única protección real: es lo único que cuenta, porque el valor puede seguir en cachés y *forks*; a GitHub se le puede pedir que retire las vistas en caché, pero eso no sustituye a rotar. Si el contenido es un dato real de personas, es además una incidencia de datos personales: ve a §4.
5. Registra el incidente en un **security advisory privado** con la severidad que corresponda (`CLAUDE.md` §7, D-53), sin el valor. Si hace falta seguimiento público, solo un issue neutro sin etiqueta `sev:*`.

**Verificación**: el secreto antiguo ya no autentica, el nuevo sí y la aplicación arranca con él (`curl -s localhost:8010/api/health`); `npm run lint:docs` y la suite en verde.

**A quién avisar**: mantenedor del proyecto y, si hay datos personales, DPO (roles).

**Verificado**: no. Procedimiento sin probar.

## 6. Colas y trabajos fallidos

**Síntoma**: trabajos en `failed_jobs`, o trabajos que no avanzan.

**Impacto**: tareas asíncronas sin ejecutar. Hoy no hay trabajos de negocio.

**Diagnóstico** (el servicio `tools` tiene las credenciales de plataforma; sin `--no-deps` compose tumba contenedores en marcha):

```bash
podman compose --profile tools run --no-deps --rm tools php artisan queue:failed
podman logs --tail 100 horarios-worker
```

`queue:failed` es solo lectura y no se audita. Un fallo con el registro `queue.job.contract_violation` es un trabajo sin `organization_id`: no se reintenta ([`SYSADMIN.md`](SYSADMIN.md) §5, «Colas por organización»).

**Actuación**:

1. Resuelve la **causa** antes de reintentar.
2. Reintentar: `queue:retry <id>`. Descartar uno: `queue:forget <id>`. Vaciar todos los fallidos: `queue:flush`. Purgar lo de una organización: `organizations:purge-queue --organization=<public_id>`. Todos van con el mismo prefijo `podman compose --profile tools run --no-deps --rm tools php artisan …`, dejan fila en `platform_audit_logs` y piden confirmación o `--force` donde procede.
3. `queue:clear` y `queue:retry-batch` están **vetados**: usa `organizations:purge-queue` o `queue:retry`.
4. Si un comando no se ejecuta por no poder auditar: §2.
5. Un *worker* que termina con `queue.worker.residual_context` se reinicia solo (`restart: unless-stopped`): investiga la causa, no lo silencies.
6. La poda diaria de fallidos y lotes la hace el planificador con la retención de `QUEUE_RETENTION_HOURS`.

**Verificación**: `queue:failed` sin la entrada y el *worker* consumiendo (`podman logs horarios-worker`).

**A quién avisar**: mantenedor del proyecto (rol).

**Verificado**: no registrado para este apartado (los comandos y sus rastros están cubiertos por la suite de la aplicación, REQ-CORE-093).

## 7. Restauración desde copia y PITR; RTO y RPO

**Pendiente del paso 0.13.** Los objetivos decididos son RTO 4 h y RPO 1 h (D-23). La copia diaria, el archivo continuo de WAL y la restauración medida no existen todavía: su procedimiento no se escribe hasta entonces. Su medición y la validación final, en el paso 1.20.

## 8. Despliegue y reversión en servidores

> **Qué está probado y qué no** (ADR-005, «Verificado y no verificado»). **Verificado en CI**: las unidades Quadlet se validan con `quadlet-lint` (reglas y generador de Podman 5.7.0 del *runner*); el humo de despliegue (`infra/smoke/humo-despliegue.sh`, workflow `humo-despliegue`) arranca las imágenes reales con los parámetros de las unidades y prueba migraciones, `roles-sync`, guardas, reinicios, rotación de `horarios_app` y reversión; la publicación, la firma y la atestación se verificaron en el *push* a `develop` del commit `e43003f` (PR #134 a #141). **Verificado en servidor: no.** No existe todavía ningún servidor (paso 0.13): systemd *rootless*, SELinux en `enforcing`, el Podman del servidor, TLS, el puerto de entrada, la descarga desde GHCR y la verificación de firma en el host, la promoción a `staging` y `main` y el escaneo programado de imágenes publicadas **no se han ejecutado nunca**. Lo que sigue describe el procedimiento previsto con lo que ya existe en el repositorio; cada apartado dice qué parte está verificada. Máquinas, *linger*, DNS, certificados, copias, monitorización y custodia de secretos reales: **pendiente del paso 0.13**.

Reglas que rigen todo el apartado (`CLAUDE.md` §10 y skill `contenedores-y-red`): migraciones *expand/contract*; red externa `horarios-net` que no se destruye; `Wants=` más `After=`, nunca `Requires=`; **prohibido `compose down` en servidores**; ninguna IP escrita a mano; sin datos reales en staging. Las unidades no se editan a mano en el servidor salvo para sustituir el marcador de digest (§8.3).

### 8.1 Instalar las unidades *rootless*

**Qué se instala y dónde.** Todo en el directorio de unidades de usuario de Quadlet (`~/.config/containers/systemd/`, el que `horarios-consola.sh` espera por omisión; otro directorio con `HORARIOS_QUADLET_DIR`), con esta disposición, porque las unidades usan rutas relativas:

| Origen en el repositorio | Destino bajo el directorio de unidades |
|--------------------------|----------------------------------------|
| `infra/quadlet/horarios-*.container` (nueve unidades) | el propio directorio |
| `infra/quadlet/horarios-consola.sh` | el propio directorio (ejecutable) |
| `infra/quadlet/entorno/aplicacion.env.example` | `entorno/aplicacion.env` (se copia y se rellena: abajo) |
| `infra/quadlet/traefik/{traefik,dinamico}.yml` | `traefik/` |
| `infra/quadlet/redis/horarios-redis.sh` | `redis/` |
| `infra/postgres/init-roles.sh` | `postgres/init-roles.sh` (lo monta la unidad de PostgreSQL) |

1. **Red, una sola vez y fuera del ciclo de vida de las unidades**: `podman network create horarios-net` (el nombre es el de `Network=`; ninguna unidad la crea ni la borra). El direccionamiento lo decide el 0.13; no se escribe ninguna IP.
2. **Secretos**: créalos todos antes del primer arranque (`SYSADMIN.md` §6.3). Sin ellos las unidades no arrancan.
3. **`entorno/aplicacion.env`**: copia la plantilla y sustituye **solo** los marcadores `<…>`: `APP_ENV` (`staging` o `production`; cualquier otro valor no exento hace actuar la guarda y `local` o `testing` la **apagan**, ADR-005 M-3), `APP_URL` y `APP_NAME`. **El fichero no lleva secretos**: ninguna contraseña de rol, ni `DB_URL`, ni variables `PG*` o `POSTGRES_*` (las credenciales llegan solo como secretos de Podman; `horarios-consola.sh` se niega a arrancar si las encuentra). Los valores críticos de seguridad (`APP_DEBUG`, rol de la base, `sslmode`, caché, colas, registros) están fijados en cada unidad y el fichero no puede cambiarlos.
4. **Imágenes por digest**: sustituye el marcador (§8.3) en las unidades antes de cargarlas.
5. `systemctl --user daemon-reload` genera las unidades `horarios-<nombre>.service`.
6. **Orden de primer arranque**: `horarios-postgres` y `horarios-redis`; después `horarios-migrate` y `horarios-roles-sync` (de un solo uso, §8.5); después `horarios-api`, `horarios-worker`, `horarios-scheduler` y `horarios-web`; por último `horarios-entrada`. Las unidades de servicio llevan `Wants=` y `After=` entre sí (la API reintenta si PostgreSQL arranca después) y `Restart=always`; la web no depende de nadie.
7. **PostgreSQL de despliegue arranca con `ssl=on`** y el certificado en el volumen `horarios-postgres-tls`; **sin certificado no arranca** (falla en cerrado). Los certificados y el puerto publicado del punto de entrada (`horarios-entrada.container.d`) son del paso 0.13.

**Verificado**: las unidades y su traducción a `podman run` en CI (humo); la instalación con systemd *rootless* en un servidor, **no**.

### 8.2 Qué hay en cada unidad

| Unidad | Proceso | Tipo |
|--------|---------|------|
| `horarios-postgres` | PostgreSQL 19.0 por digest, `ssl=on` | servicio |
| `horarios-redis` | Redis 8 con contraseña, sin persistencia | servicio |
| `horarios-api` | `frankenphp php-server`; `Notify=healthy` | servicio |
| `horarios-worker` | `queue:work --tries=3 --max-time=3600` | servicio |
| `horarios-scheduler` | `schedule:work` (una réplica) | servicio |
| `horarios-web` | nginx sin privilegios (la SPA; no conoce la API) | servicio |
| `horarios-entrada` | Traefik con configuración en fichero y sin acceso al *socket* de Podman: `/api` a la API y el resto a la web | servicio |
| `horarios-migrate` | `migrate --database=pgsql_owner --force` | un solo uso |
| `horarios-roles-sync` | `roles:sync-templates` | un solo uso |

Ninguna unidad del repositorio publica un puerto. Una sola réplica de la API: el reinicio produce un corte breve que se asume (ADR-005, OPEN-12-13 A).

### 8.3 Sustituir el marcador de digest

Las unidades de la aplicación (`horarios-api`, `horarios-worker`, `horarios-scheduler`, `horarios-migrate` y `horarios-roles-sync`, que comparten la imagen de la API, y `horarios-web`) llevan en el repositorio `Image=ghcr.io/<propietario>/gestor-horarios-{api,web}@sha256:` seguido de 64 ceros. Ninguna unidad arranca una etiqueta móvil y `AutoUpdate=` está prohibido.

1. Trabaja sobre una **copia** del directorio `infra/quadlet` (no sobre las unidades instaladas). Sustituye `<propietario>` por el propietario real del repositorio en minúsculas y los 64 ceros por el digest real de cada imagen.
2. **Obtén el digest** de `sha-<commit de 40 hex>`: aparece en el registro del job `publish` de `build-images` («`<imagen>@sha256:… publicada, firmada y verificada`») o con `docker buildx imagetools inspect <imagen>:sha-<commit> --format '{{.Manifest.Digest}}'` (es la orden del propio workflow; en el servidor vale cualquier herramienta que resuelva el digest, y la verificación del §8.4 va siempre sobre el digest).
3. Valida la copia con `sh infra/quadlet/lint/quadlet-lint.sh check --release <copia>`: **rechaza** el marcador de ceros y `<propietario>` (regla Q6) y comprueba el resto de reglas. Sin `--release` el repositorio sigue pasando con el marcador. Solo cuando termina con código 0 se copian las unidades al directorio de Quadlet.
4. `systemctl --user daemon-reload`.

**Verificado**: la sustitución y `check --release` sobre una copia, con un digest de prueba, se ejecutaron al escribir este apartado (resultado: «check correcto»); el control positivo de `--release` lo ejecuta `quadlet-lint.sh control` en CI.

### 8.4 Verificar firma y atestación antes de desplegar

Cada imagen publicada por `develop` está firmada **sin claves** (cosign con OIDC de GitHub) y lleva el SBOM CycloneDX como atestación firmada. La verificación exige **la identidad exacta del workflow, el emisor y el commit**; una firma válida de otro workflow, otra rama u otro commit **no** vale:

```bash
identity="https://github.com/<propietario>/gestor-horarios/.github/workflows/build-images.yml@refs/heads/develop"
issuer="https://token.actions.githubusercontent.com"
commit="<commit de 40 hex que se despliega>"
for image in gestor-horarios-api gestor-horarios-web; do
  ref="ghcr.io/<propietario>/${image}@sha256:<digest de esa imagen>"
  cosign verify --certificate-identity "$identity" --certificate-oidc-issuer "$issuer" --certificate-github-workflow-sha "$commit" "$ref" > /dev/null
  cosign verify-attestation --type cyclonedx --certificate-identity "$identity" --certificate-oidc-issuer "$issuer" --certificate-github-workflow-sha "$commit" "$ref" > /dev/null
done
```

Son las mismas órdenes que ejecuta `build-images.yml` (jobs `publish` y `promote`). La identidad es siempre la de `develop`, también para imágenes promocionadas a `staging` o `main`: `staging` y `main` solo avanzan por avance rápido, así que el commit es el mismo que firmó `develop`. **Si la verificación falla, no se despliega**: no se corrige a mano ni se re-sube (la etiqueta `sha-<commit>` es inmutable; una publicación a medias la resuelve una persona). Descarga después por digest con `podman pull <imagen>@sha256:<digest>`; la credencial de solo lectura de paquetes de GHCR es del host y va fuera de Git (paso 0.13; los paquetes se publican privados por diseño, y que lo estén **no está verificado**).

**Verificado**: la firma, la atestación y su verificación con esa identidad y ese commit, en CI (*push* a `develop` de `e43003f`, API y web). **No verificado**: ejecutar `cosign` desde el servidor, ni la política de verificación de firmas en el host (paso 0.13).

### 8.5 Orden de despliegue: migraciones y `roles-sync`

Para cada versión nueva, en este orden (ADR-005 §3):

1. Sustituye el digest (§8.3), valida con `--release`, instala las unidades y `daemon-reload`.
2. Verifica firma y atestación y descarga por digest (§8.4).
3. **Migraciones con la imagen nueva, antes de reiniciar nada**: `systemctl --user start horarios-migrate.service`. Es una unidad de un solo uso (`Type=oneshot`, sin `Restart`) con **el único secreto de `horarios_owner`** que tiene la aplicación; si termina con código distinto de cero **el despliegue se detiene**: no se reinicia nada y la versión anterior sigue sirviendo sobre un esquema compatible (*expand/contract*). Mira el resultado con `systemctl --user status horarios-migrate.service` y `journalctl --user -u horarios-migrate.service`.
4. `systemctl --user start horarios-roles-sync.service`: sincroniza las plantillas de rol (`SYSADMIN.md` §5, «Sincronización de plantillas de rol»). Idempotente. Va en su propia unidad porque necesita `horarios_owner` y `horarios_platform` y la guarda clasifica los procesos por la orden (un `sh -c "migrate && …"` contaría como *worker* y vetaría la credencial): **no se encadenan órdenes ni se usa `sh -c` en las unidades de un solo uso**.
5. Reinicia **api, worker, scheduler y web** (`systemctl --user restart horarios-api.service horarios-worker.service horarios-scheduler.service horarios-web.service`). `horarios-entrada` no se reinicia: resuelve los destinos por nombre en cada conexión.
6. **Salud**: la API pasa a «sana» (`Notify=healthy`, sonda contra `/api/health`); `podman ps` muestra `healthy` en api, worker, scheduler y web; `curl -s <APP_URL>/api/health` devuelve `{"status":"ok"}` por el punto de entrada (cuando el 0.13 fije su puerto y TLS).
7. Un `queue:work` termina solo si detecta contexto residual (`queue.worker.residual_context`) y `Restart=always` lo levanta limpio: investiga la causa (§6).

**PostgreSQL 19.1**: las migraciones fallan antes de migrar (también si no hay nada pendiente) con PostgreSQL por debajo de 19.1 en cualquier entorno no exento **salvo `staging`**, que admite 19.0. La unidad fija hoy la 19.0, así que **producción no puede migrar hasta que exista una 19.1** y se actualice el digest de la unidad. Ver §8.10.

**Verificado en CI** (humo): migraciones y `roles-sync` dos veces (idempotencia); que migrar con `APP_ENV=production` sobre 19.0 falla; reinicio de la API con la web sirviendo 200 todo el tiempo; reinicio de PostgreSQL con reconexión de la API sin reiniciarla. El humo sincroniza **0 organizaciones** (la organización sintética se siembra después, ADR-005 HA-03). **No verificado en servidor**: el orden de arranque con systemd, `Notify=healthy` y `Restart=` reales.

### 8.6 Promoción a staging y `main`

`staging` y `main` avanzan solo por **avance rápido** de un commit que ya está en la rama anterior (`CLAUDE.md` §3; promociones: `develop` → `staging` → `main`, `main` solo cuando lo pide el usuario, con etiqueta semver). Al avanzar `staging` o `main`, o al crearse una etiqueta `vX.Y.Z` sobre un commit de `main`, el job `promote` de `build-images`:

- **no reconstruye**: localiza `sha-<commit>`, verifica firma y atestación con la identidad de `develop` y **añade la etiqueta** (`staging`, `main` o `vX.Y.Z`) **al mismo digest**;
- **falla** si no hay imagen publicada para ese commit, si la firma no verifica o si la etiqueta semver no apunta a un commit de `main`.

El despliegue sigue siendo **por digest**, nunca por la etiqueta: el digest es el de `sha-<commit>` (equivale al de la etiqueta de promoción). Una vez a la semana, `scan-published` ejecuta Trivy sobre los digests etiquetados `staging` y `main` si existen.

**No verificado**: ni `staging` ni `main` han avanzado todavía, así que la promoción y el escaneo programado **no se han ejecutado nunca**. Hasta la primera promoción real es una descripción de lo que dice el workflow, no un procedimiento probado.

### 8.7 Reversión

**Se revierte el código, nunca las migraciones** (§3; DEC-174). Las migraciones no se deshacen en servidores: el esquema es compatible con la versión anterior (*expand/contract*), y un cambio de esquema destructivo solo llega en una entrega posterior a la que dejó de usar lo viejo.

1. Toma el digest de la versión anterior (el de la entrega previa, el de la etiqueta de la promoción anterior o el del registro del job `publish` de aquel commit).
2. Verifica su firma y atestación (§8.4) y descárgalo por digest.
3. Sustituye el digest en las unidades (§8.3), valida con `--release`, instala y `daemon-reload`.
4. Reinicia **api, worker, scheduler y web**. **No ejecutes `horarios-migrate` ni nada que migre hacia atrás.** Los *workers* de la versión anterior procesan los trabajos que dejó la nueva (contrato de trabajos, skill `colas-y-workers`).
5. Comprueba la salud (§8.5, punto 6).

**Verificado en CI**: el humo revierte la API a la imagen publicada del commit inmediatamente anterior sobre el esquema ya migrado por la nueva y comprueba la salud (falla en cerrado si no encuentra la imagen anterior; solo la primera publicación admite `HUMO_PRIMERA_VERSION=1`). **Límite reconocido** (ADR-005 RA-02): entre esas dos versiones no hubo cambio de esquema, de modo que **no demuestra todavía** *expand/contract* ante una migración real; lo cubrirá la primera entrega con migraciones. **En servidor: no.**

### 8.8 Reinicios y operaciones prohibidas

- **Prohibido `compose down` en servidores** (arrastra la red y la resolución de nombres). Para una unidad: `systemctl --user restart <unidad>.service`. No se ejecutan `podman network rm horarios-net` ni se referencia una unidad `.network` (la red es externa).
- Reiniciar solo lo que cambia: recrear la API no exige reiniciar la web ni el punto de entrada.
- **Reiniciar PostgreSQL exige reiniciar a mano worker y planificador**: no reconectan solos (skill `colas-y-workers`). La API sí reintenta. El humo lo comprueba en CI (reconexión de la API sin reiniciarla; reinicio consciente de worker y planificador).
- **Consola de plataforma** (colas fallidas y purga por organización): no existe `podman compose run tools` en servidores; se usa `horarios-consola.sh` con una lista cerrada de órdenes (`SYSADMIN.md` §6.4). El procedimiento de §2 y §6 sigue valiendo cambiando el prefijo.

### 8.9 Rotación de contraseñas

**Contraseña de un rol de base de datos** (ADR-005 §5.4; spec 0.12 §6.5). Un rol tiene **una sola** contraseña: la rotación implica un **corte breve** de las unidades que lo reciben (R-09). Las unidades que reciben cada secreto son las de la matriz de `SYSADMIN.md` §6.2; para `horarios_app` son **api, worker y scheduler** y solo esas. Valores de 16 caracteres o más (regla de `init-roles.sh`), siempre por la entrada estándar: **nunca en la línea de órdenes, en un fichero ni en el historial del intérprete**.

1. **Genera el valor nuevo** en el host sin que quede escrito (p. ej. `openssl rand -hex 16`, que da 32 caracteres) y consérvalo solo hasta crear el secreto.
2. **Reafirma los roles con `init-roles.sh`** (idempotente) como superusuario, pasando **las cuatro** contraseñas de rol por la entrada estándar (la nueva y las tres vigentes, que salen de la custodia de la empresa, paso 0.13) y leyéndolas dentro del contenedor, como hace el humo: `podman exec -i --env PGUSER=horarios --env POSTGRES_DB=horarios --env HORARIOS_DATABASES=horarios horarios-postgres sh -c 'IFS= read -r HORARIOS_OWNER_PASSWORD; IFS= read -r HORARIOS_APP_PASSWORD; IFS= read -r HORARIOS_PLATFORM_PASSWORD; IFS= read -r HORARIOS_RESOLVER_PASSWORD; export HORARIOS_OWNER_PASSWORD HORARIOS_APP_PASSWORD HORARIOS_PLATFORM_PASSWORD HORARIOS_RESOLVER_PASSWORD; exec bash /docker-entrypoint-initdb.d/10-roles.sh'` con las cuatro líneas en ese orden por la entrada estándar (owner, app, platform, resolver).
3. **Para las unidades que reciben el secreto** (`systemctl --user stop horarios-api.service horarios-worker.service horarios-scheduler.service`), **sustituye el secreto** (`podman secret rm horarios-db-app` y `podman secret create horarios-db-app -` con el valor por la entrada estándar; los secretos de Podman no se editan) y **arráncalas** de nuevo. No se reinicia nada más.
4. **Comprueba**: las tres unidades sanas y `/api/health` responde; **el valor antiguo ya no autentica** y el nuevo sí, probándolo por el nombre de la red (`-h horarios-postgres`; la conexión local por `127.0.0.1` es de confianza en la imagen de PostgreSQL y no probaría nada), con la contraseña por la entrada estándar y esperando «password authentication failed» para la antigua; y que postgres, redis, web y entrada **no se han reiniciado**.
5. Anota la rotación en el registro de operaciones. La periodicidad **no está fijada** (DEC-179, a decidir por la empresa).

**`APP_KEY`**: se crea en el 0.12; su rotación con re-cifrado sigue **pendiente del paso en que se cifren datos de negocio** (§5). Laravel admite claves anteriores para descifrar durante una transición; su uso se especifica cuando haya datos cifrados.

**Verificado en CI** (humo, REQ-CORE-954): la rotación de `horarios_app` con este mismo orden (reafirmar con `init-roles.sh`, secreto nuevo, reinicio de solo api, worker y scheduler, antigua rechazada y nueva aceptada, el resto intacto) y que ningún valor de secreto aparece en el registro del job. **No verificado**: la rotación en un servidor con systemd; la rotación de `horarios_owner`, `horarios_platform` y `horarios_resolver` (las unidades que las reciben son otras: migrate y roles-sync para `owner`; scheduler, roles-sync y consola para `platform`; la consola para `resolver`) se rige por el mismo procedimiento pero **no se ha ejecutado**.

### 8.10 La guarda de despliegue falla

**Síntoma**: un contenedor de la imagen `prod` termina nada más arrancar con código distinto de cero (la unidad entra en bucle de reinicio por `Restart=always` y `RestartSec=5`, sin llegar a «sana»; una unidad de un solo uso queda en fallo); o la API responde `503` con `{"status":"unavailable"}` y las cabeceras de seguridad.

**Impacto**: el proceso **no arranca** a propósito: arrancar con una configuración insegura es peor. Si falla un reinicio de la API, la versión anterior ya no sirve (una réplica).

**Diagnóstico**: el evento se ve en el **registro del contenedor** (salida de error): `podman logs <contenedor>` o `journalctl --user -u <unidad>.service`, y es una línea JSON `{"event":"deployment.guard_failed","process":"<http|worker|scheduler|console>","conditions":[…]}` con **solo nombres de condición, nunca valores**. Las condiciones y su causa:

| Condición | Qué ha pasado |
|-----------|---------------|
| `app.debug` | `APP_DEBUG` verdadero |
| `app.key` | `APP_KEY` ausente o con formato no válido (falta el secreto `horarios-app-key`) |
| `database.default` | la conexión por defecto no es `pgsql` |
| `database.default_role` | la conexión por defecto no usa `horarios_app` |
| `database.sslmode.<conexión>` | `sslmode` distinto de `require`, `verify-ca` o `verify-full` |
| `database.url.<conexión>` | hay una `url` en una conexión (pisaría usuario y contraseña): `DB_URL` |
| `cache.store` | la caché no es `redis` |
| `queue.connection` | las colas no son `database` |
| `credentials.owner`, `credentials.platform`, `credentials.resolver` | una credencial de rol privilegiado llega a un proceso que no debe tenerla (tabla de `SYSADMIN.md` §6.2): suele ser un secreto de más en la unidad |
| `credentials.db_url`, `credentials.pg_client` | `DB_URL` o variables `PGPASSWORD`, `PGUSER`, `PGSERVICE`, `PGPASSFILE`, `POSTGRES_PASSWORD` en el entorno del proceso |

La guarda **no actúa con `APP_ENV` igual a `local` o `testing`**: un `APP_ENV` mal puesto la apaga (ADR-005 M-3, abierto). Se comprueba en `entorno/aplicacion.env`.

Aparte, `deployment.postgres_version_too_low` (campos `environment`, `minimum` y `found`) hace fallar `horarios-migrate` con una versión de PostgreSQL por debajo del mínimo (§8.5).

**Actuación**: corrige la causa en la unidad o en el fichero de entorno **del repositorio** (una unidad editada a mano en el servidor es justo lo que la guarda existe para cazar), vuelve a instalar y reinicia solo esa unidad. **Nunca** se desactiva la guarda ni se fija `APP_ENV=local` para sortearla. Una condición `credentials.*` que aparece sin haber tocado nada es una **posible exposición de una credencial privilegiada**: trátala como un incidente de seguridad (§4) antes de arreglarla.

**Verificación**: el contenedor arranca, `podman logs` no muestra el evento y `/api/health` responde.

**A quién avisar**: responsable de sistemas y mantenedor del proyecto (roles).

**Verificado**: en CI, el humo ejecuta seis sabotajes (secreto de más en la API y en el worker, `APP_DEBUG`, `DB_CONNECTION` vacío, `sslmode=prefer`, `CACHE_STORE=database`) que terminan con código 1 y solo registran nombres de condición. En servidor: no.

## 9. Entra ID caído o mal configurado; SMTP o Teams sin responder

**Pendiente del paso 1.4 (Entra ID) y del paso 1.16 (correo y Teams).** Esas integraciones no existen todavía, así que no hay degradación que describir.

