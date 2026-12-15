# RUNBOOK — Operación

> **Estado**: VIGENTE para lo que existe hoy (entorno local, fase 0) · Última revisión: 2026-12-14 (paso 0.11, entrega 3; REQ-CORE-922). Los procedimientos de servidores, copias y servicios externos están marcados «Pendiente del paso X» y no tienen procedimiento todavía. Entorno y roles de base de datos: [`SYSADMIN.md`](SYSADMIN.md).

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
- Hoy el único entorno es el local (WSL2 y Podman, [`SYSADMIN.md`](SYSADMIN.md)); no hay staging ni producción. Los comandos van en contenedores (`podman exec …` o el servicio `tools`).
- El runbook es público: no se anotan en él hosts, direcciones, contactos, nombres de la empresa ni datos reales. Eso va al repositorio documental de la empresa, fuera de Git.
- Los apartados 1 a 3 son anteriores a este formato (pasos 0.8 y 0.9) y conservan el suyo; su verificación en un entorno desplegado no está registrada.


## 1. Partición anual de `audit_logs`

`audit_logs` tiene una partición por año (límites en UTC), creada por migración, y ninguna `DEFAULT`. Hoy existen 2026, 2027 y 2028. Nada las crea automáticamente (DEC-80).

### 1.1 Comprobación en la última entrega del año

Toda versión publicada antes de fin de año debe llevar la partición del año siguiente. En la última entrega del año, comprueba que existe (en local; el acceso en servidores llega con los pasos 0.12 y 0.13):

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
   - Contraseñas de roles de base de datos (`HORARIOS_*_PASSWORD`): cambia el valor en `.env` (ignorado por Git) y reafirma las contraseñas con `infra/postgres/init-roles.sh`, que es idempotente ([`SYSADMIN.md`](SYSADMIN.md) §5, «Volumen ya existente»); recrea después los contenedores que las reciben.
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

**Pendiente del paso 0.12** (Quadlet *rootless* en staging y producción). Hasta entonces solo existe el entorno local ([`SYSADMIN.md`](SYSADMIN.md)). Las reglas de red y reinicio aplicables (`Wants=` más `After=`, nunca `Requires=`; **prohibido `compose down` en servidores**) las recoge la skill `contenedores-y-red`; la reversión de código de la §3 sigue valiendo.

## 9. Entra ID caído o mal configurado; SMTP o Teams sin responder

**Pendiente del paso 1.4 (Entra ID) y del paso 1.16 (correo y Teams).** Esas integraciones no existen todavía, así que no hay degradación que describir.

