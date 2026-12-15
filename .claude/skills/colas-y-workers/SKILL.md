---
name: colas-y-workers
description: Reglas de colas, jobs y workers (INV-012). Úsala al escribir o cambiar un Job (ShouldQueue), un listener asíncrono, una tarea programada (generación de cuadrantes, carga de festivos, recordatorios de guardia, sincronización con Entra), una exportación, un correo, un aviso a Teams, onQueue, config/queue.php o el worker de compose.yaml o Quadlet, y al desplegar código que afecte a trabajos encolados.
---

# Colas y workers

`INV-012`: lo pesado va a la cola, nunca en la petición HTTP: generar o validar un cuadrante entero, importar CSV, exportar para la nómina, cargar festivos, enviar correos y avisos a Teams. Un job se ejecuta en otro proceso, más tarde, con código posiblemente distinto y sin petición.

## Decisión vigente

- **Driver `database`** (D-28): tablas `jobs` y `failed_jobs`. Redis es caché, **no** cola. Horizon no se usa. Antes de apoyarte en cualquier pieza, comprueba `composer.json`.
- Las colas concretas y sus workers se fijan en la fase 1 y se documentan aquí y en `SYSADMIN.md`. Regla de partida: una conexión para lo corto (correo, avisos) y otra para lo largo (validación de cuadrante anual, exportación de nómina), porque el `retry_after` es **de la conexión**, no de la cola. Siempre `timeout` del job < `retry_after`, con margen.
- **Toda cola con `->onQueue()` debe estar en un worker**, comprobado por un test. Una cola nueva exige tocar el worker de `compose.yaml` **y** `infra/quadlet/horarios-worker.container` (ADR-005).

## Reglas para escribir un job

1. **Categoría obligatoria** (ADR-002 §7, test de arquitectura): toda clase propia `ShouldQueue` (job, listener, correo, notificación) implementa `OrganizationJob` o `PlatformJob`. Un `PlatformJob` solo corre sin contexto y con `pgsql_platform` si figura en la lista cerrada `platform_jobs` de `config/organizations.php` (ampliarla exige aprobación del usuario).
2. **La organización va en el payload, y no la pones tú**: `OrganizationPayload` estampa `organization_id` al encolar (el del contexto vigente) y `OrganizationCallQueuedHandler` ejecuta `call()` y `failed()` dentro de `runFor()` con ese ID, en la misma transacción que el borrado de la fila de `jobs`. Un job de organización sin `organization_id` (o encolado en crudo) falla sin ejecutarse ni reintentarse. El contexto no se hereda: si queda contexto o transacción al terminar un job, el worker se detiene (`ResidualOrganizationContext`) y se purga `pgsql_platform` tras cada intento. **No fijes la organización a mano en `handle()`**: encola dentro de `runFor()`.
2 bis. **Auditoría**: el mismo estampado añade `audit_actor_user_id` y `audit_request_id` en el primer nivel del payload (identificadores, sin datos personales) y el worker los restaura con `origin = queue`. Un payload de la versión anterior sin ellos corre con actor `sistema`: no los hagas obligatorios en un job.
3. **El idioma del destinatario va en el payload** y se aplica al enviar (skill `i18n`).
4. **Zona horaria**: el job no usa la zona del servidor. Las tareas programadas por organización (recordatorio de guardia «mañana empiezas») se despachan desde el planificador con `Schedule::command(…)` y `OrganizationDispatcher::dispatchForEach()` (un job por organización, nunca un job de plataforma repartidor), y se calculan con la zona de la ubicación de cada persona (skill `tiempo-y-turnos`).
5. **IDs y valores simples**, no modelos completos.
6. **Idempotente** (los jobs de plataforma, siempre: no tienen la transacción de organización del gancho): la cola entrega al menos una vez. Reejecutar no debe duplicar avisos, intervenciones ni filas. Si no puede serlo, `tries = 1` y salida explícita; nunca `queue:retry` a ciegas.
7. **`failed()`** cuando el estado de negocio queda a medias (exportación fallida, importación parcial), para dejarlo en un estado terminal visible.
8. **Secretos en el payload** (URL de Workflow de Teams, tokens): `ShouldBeEncrypted`.
8 bis. **En un job solo van IDs y valores simples; nunca datos de salud ni retributivos.** No se mete en un payload el motivo de una ausencia (`INV-008`), un diagnóstico, una baja médica ni un importe de nómina o de compensación: el job recibe el ID y carga el dato dentro, con su permiso y su auditoría. Un payload va **sin cifrar, sin RLS** y se conserva **hasta 7 días en `failed_jobs`** (y en los registros de la excepción saneada), legible por quien tenga acceso a esas tablas, la plataforma incluida. Un test de arquitectura de módulos lo vigilará cuando exista ABS (nombres de propiedades de datos de salud en las clases `ShouldQueue`).
9. **Exportaciones**: permiso, auditoría con detalle, cola larga y enlace caducable.
10. **Servicios externos** (SMTP, Teams, Nager.Date, Graph): tiempo de espera corto, reintentos con *backoff* y degradación visible; un fallo de Teams no bloquea el correo.

## Planificador y fallos

- En `routes/console.php` solo `Schedule::command(…)` con comandos de la lista cerrada (`PlatformQueueMaintenance::COMMANDS` para el mantenimiento de colas; `queue:work` nunca). La retención sale de `organizations.queue.retention_hours`.
- `failed_jobs.exception` se **sanea** (`ExceptionSanitizer`): sin mensaje de `QueryException`/`PDOException`, sin argumentos en la traza, truncado a `failed_exception_max_bytes`. No pongas datos personales en el mensaje de tus excepciones: el resto de mensajes se conserva.
- **Comandos `queue:*` clasificados**: cada uno está auditado (`queue:retry`, `queue:forget`, `queue:flush`, poda: fila de inicio antes de ejecutar y de fin en `platform_audit_logs`), es solo lectura o está vetado (`queue:clear` y `queue:retry-batch`; alternativas `organizations:purge-queue` y `queue:retry`). Un test exige clasificar todo `queue:*`. Una tarea programada nueva con un comando auditado lleva `->before(PlatformAuditOrigin::markScheduler(...))`.
- El worker corre como `horarios_app`; poda, `queue:retry` y `queue:flush` usan `horarios_platform` (solo en consola, con herramientas): `podman compose --profile tools run --no-deps --rm tools php artisan queue:retry …`.

## Despliegue

- Los workers deben entender trabajos encolados por la versión anterior: **no renombres ni muevas una clase de job ni cambies su constructor** en la misma entrega (expand/contract).
- **Reinicia los workers tras desplegar**: cargan el código al arrancar y no reconectan solos tras reiniciar PostgreSQL. `--max-time` y `Restart=always` no sustituyen ese reinicio.
- Dependencias entre unidades Quadlet: `Wants=` + `After=`, nunca `Requires=`/`BindsTo=` (skill `contenedores-y-red`).

## Antes de cerrar

- [ ] ¿Va a cola? ¿Cola presente en los dos ficheros de worker y test en verde?
- [ ] ¿`timeout` < `retry_after`?
- [ ] ¿Implementa `OrganizationJob` o `PlatformJob` (y, si es de plataforma, está en la lista cerrada)? ¿Idioma y zona resueltos dentro del job? ¿Idempotente? ¿`failed()`?
- [ ] ¿Secretos cifrados? ¿Payload compatible con la versión anterior?
- [ ] ¿Test del job con organización, reintento y fallo?

## Topes de sesión de la base de datos

El rol `horarios_app` (API y worker) corta una sentencia a los 5 min (`statement_timeout`) y una transacción ociosa a los 5 min (`idle_in_transaction_session_timeout`); `horarios_platform` (planificador y consola), a los 15 min y 5 min (`infra/postgres/init-roles.sh`). Un job pesado debe trocearse en lotes con su propia transacción corta, y `timeout` del job va por debajo de estos topes.
