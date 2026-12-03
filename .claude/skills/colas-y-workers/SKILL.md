---
name: colas-y-workers
description: Reglas de colas, jobs y workers (INV-012). Úsala al escribir o cambiar un Job (ShouldQueue), un listener asíncrono, una tarea programada (generación de cuadrantes, carga de festivos, recordatorios de guardia, sincronización con Entra), una exportación, un correo, un aviso a Teams, onQueue, config/queue.php o el worker de compose.yaml o Quadlet, y al desplegar código que afecte a trabajos encolados.
---

# Colas y workers

`INV-012`: lo pesado va a la cola, nunca en la petición HTTP: generar o validar un cuadrante entero, importar CSV, exportar para la nómina, cargar festivos, enviar correos y avisos a Teams. Un job se ejecuta en otro proceso, más tarde, con código posiblemente distinto y sin petición.

## Decisión vigente

- **Driver `database`** (D-28): tablas `jobs` y `failed_jobs`. Redis es caché, **no** cola. Horizon no se usa. Antes de apoyarte en cualquier pieza, comprueba `composer.json`.
- Las colas concretas y sus workers se fijan en la fase 1 y se documentan aquí y en `SYSADMIN.md`. Regla de partida: una conexión para lo corto (correo, avisos) y otra para lo largo (validación de cuadrante anual, exportación de nómina), porque el `retry_after` es **de la conexión**, no de la cola. Siempre `timeout` del job < `retry_after`, con margen.
- **Toda cola con `->onQueue()` debe estar en un worker**, comprobado por un test. Una cola nueva exige tocar el worker de `compose.yaml` **y** el de Quadlet.

## Reglas para escribir un job

1. **La organización va en el payload** y se aplica al empezar `handle()`. Sin petición no hay organización en curso (skill `aislamiento-organizacion`).
2. **El idioma del destinatario va en el payload** y se aplica al enviar (skill `i18n`).
3. **Zona horaria**: el job no usa la zona del servidor. Las tareas programadas por organización (recordatorio de guardia «mañana empiezas») se calculan con la zona de la ubicación de cada persona (skill `tiempo-y-turnos`).
4. **IDs y valores simples**, no modelos completos.
5. **Idempotente** (los jobs de plataforma, siempre: no tienen la transacción de organización del gancho): la cola entrega al menos una vez. Reejecutar no debe duplicar avisos, intervenciones ni filas. Si no puede serlo, `tries = 1` y salida explícita; nunca `queue:retry` a ciegas.
6. **`failed()`** cuando el estado de negocio queda a medias (exportación fallida, importación parcial), para dejarlo en un estado terminal visible.
7. **Secretos en el payload** (URL de Workflow de Teams, tokens): `ShouldBeEncrypted`.
8. **Exportaciones**: permiso, auditoría con detalle, cola larga y enlace caducable.
9. **Servicios externos** (SMTP, Teams, Nager.Date, Graph): tiempo de espera corto, reintentos con *backoff* y degradación visible; un fallo de Teams no bloquea el correo.

## Despliegue

- Los workers deben entender trabajos encolados por la versión anterior: **no renombres ni muevas una clase de job ni cambies su constructor** en la misma entrega (expand/contract).
- **Reinicia los workers tras desplegar**: cargan el código al arrancar y no reconectan solos tras reiniciar PostgreSQL. `--max-time` y `Restart=always` no sustituyen ese reinicio.
- Dependencias entre unidades Quadlet: `Wants=` + `After=`, nunca `Requires=`/`BindsTo=` (skill `contenedores-y-red`).

## Antes de cerrar

- [ ] ¿Va a cola? ¿Cola presente en los dos ficheros de worker y test en verde?
- [ ] ¿`timeout` < `retry_after`?
- [ ] ¿Organización, idioma y zona resueltos dentro del job? ¿Idempotente? ¿`failed()`?
- [ ] ¿Secretos cifrados? ¿Payload compatible con la versión anterior?
- [ ] ¿Test del job con organización, reintento y fallo?
