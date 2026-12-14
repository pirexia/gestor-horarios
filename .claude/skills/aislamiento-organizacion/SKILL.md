---
name: aislamiento-organizacion
description: Usa esta skill al escribir, modificar o revisar código de backend que lea o escriba datos de negocio de una organización (personas, equipos, branches, cuadrantes, guardias, ausencias, teletrabajo, festivos, informes). Aplica a endpoints, consultas (Eloquent, DB::table, SQL nativo, vistas), jobs en cola, comandos artisan, tareas programadas, listeners, seeders y tests. Úsala también al preguntar si puede filtrarse algún dato de otra organización o de otro branch o equipo, y al revisar antes de mezclar. Garantiza que el organization_id se resuelva y se aplique siempre (INV-001), incluso fuera de peticiones HTTP. No la uses para estilos, changelog ni preguntas generales.
---

# Aislamiento por organización

`INV-001` es la invariante más crítica. Una fuga entre organizaciones expone horarios, ausencias y datos de personal de otra empresa: incidente `sev:crítica` (D-02: organización = tenant; branch = ámbito de permisos, no frontera de datos).

## Dos niveles distintos, no los confundas

| Nivel | Qué es | Cómo se garantiza |
|-------|--------|-------------------|
| **Organización** | Frontera de datos | **RLS en PostgreSQL (barrera primaria, D-45)** más el scope y el `OrganizationBuilder` de Eloquent (secundaria). Nunca se cruza. |
| **Branch / equipo / propio** | Ámbito de permiso dentro de la organización | Resolutor de ámbito en la política (`permisos-y-roles`). Un equipo puede abarcar varios branches. |

## Reglas

1. **El filtrado está en el framework, no en el controlador.** Tres capas (ADR-002 §1): **RLS** (primaria; `FORCE ROW LEVEL SECURITY`, política con `USING` y `WITH CHECK` sobre `app.current_organization_id()`), `OrganizationScope` (scope global) y `BelongsToOrganization`/`OrganizationBuilder`, que mantiene el predicado aun sin scope (`withoutGlobalScopes()`, `newQueryWithoutScopes()`, `update`/`delete` masivos) y en `forceDelete`, y rellena `organization_id` al crear. Las tablas se crean con `OrganizationSchema`.
   - **El contexto** se fija solo con `OrganizationContext::runFor($id, fn)`: abre la transacción y ejecuta `set_config('app.organization_id', …, true)` (equivalente a `SET LOCAL`), y lo restaura al salir. **Sin contexto falla en cerrado**: `OrganizationContextMissing` en Eloquent y ninguna fila en RLS. Nunca se fija a mano.
   - **Cuatro roles**: `horarios_owner` (solo migraciones), `horarios_app` (API y worker, sin `BYPASSRLS`) y `horarios_platform` (`BYPASSRLS`; solo consola, planificador y la lista cerrada de jobs de plataforma; **nunca HTTP ni jobs de organización**: lo impone `PlatformConnectionGuard`) y `horarios_resolver` (D-50: `BYPASSRLS`, solo `SELECT (id, public_id)` en `organizations`, solo consola por la conexión `pgsql_resolver`, vetada en HTTP y en trabajos de organización).
2. **El `organization_id` nunca viene del cliente.** Se deduce de la sesión (D-36: una sola URL). Si aparece como parámetro de entrada, es un fallo.
3. **Los contextos sin petición HTTP son los peligrosos**: jobs, comandos, tareas programadas (generar cuadrantes, cargar festivos, enviar recordatorios de guardia), listeners y seeders. El `organization_id` viaja en el payload y el worker lo aplica (`OrganizationCallQueuedHandler`, skill `colas-y-workers`). Una tarea programada por organización no recorre datos en línea: usa `OrganizationDispatcher::dispatchForEach()`, que despacha un job por organización dentro de su `runFor()`. Un comando de organización recorre con `runFor()` por iteración.
4. **404, no 403**, al pedir un recurso de otra organización: no revelar su existencia (mismo cuerpo, cabeceras y código que un `public_id` inexistente o mal formado). Se registra el intento como evento de seguridad estructurado `security.resource_not_found` (organización y actor internos, alias del recurso, `public_id` si es un ULID; sin fila en `audit_logs`). Va por `PublicIdResolver`; un `ModelNotFoundException` suelto se mapea igual como red de seguridad, pero `*OrFail`, `sole` y la vinculación implícita de modelos en rutas están vetados (T-17). Límite reconocido: no se distingue lo ajeno de lo inexistente.
5. **Ninguna consulta cruzada** salvo en el backoffice de plataforma (módulo BO, aplicación aparte; patrón del ADR-046 de plataforma-educativa), que solo ve métricas agregadas y accede a datos con *break-glass* auditado.
6. **Datos compartidos de catálogo** (festivos nacionales de Nager.Date, zonas horarias, países) viven en tablas sin `organization_id`, de solo lectura para las organizaciones. Los festivos locales y los cargados por CSV son de la organización.
7. **Redis y colas**: claves con prefijo de organización; ninguna caché compartida que mezcle datos de dos organizaciones. Los almacenes `redis` y `database` resuelven el prefijo en cada operación (`{prefijo}:o{id}:` y `{prefijo}:platform:` sin contexto); `OrganizationCacheGuard` rechaza otros drivers (solo `array` en `testing`).

8. **El Builder no lo cubre todo; lo demás solo lo frena la RLS** (paso 0.7). Sin predicado de organización quedan `insert`/`upsert`/`updateOrInsert`/`insertOrIgnore`, `update(['organization_id' => …])` masivo (el predicado fija la fila de origen, no el valor nuevo), pivotes sin modelo (`attach`, `sync`…), `DB::table()`, `getQuery()`, SQL crudo y `unions`/`fromSub`: los para `WITH CHECK`/`USING`, y hay tests con RLS activa. Las operaciones sobre una **instancia** (`save`, `update`, `delete`, `increment`, `fresh`, `refresh`) las controla el modelo base por evento y con el predicado del Builder. `organization_id` e `id` van en `$hidden`; `organization_id` nunca es asignable en masa.
   - **T-17** (`tests/Feature/Core/ArchitectureTest.php`): fuera de `app/Support` están prohibidos `withoutGlobalScope(s)`, `newQueryWithoutScope(s)`, `DB::…`, `*Raw`, `getQuery`, `forceDelete`, otro constructor Eloquent, pivotes sin modelo, `upsert`/`updateOrInsert`/`truncate`, `union`/`fromSub` y las conexiones `pgsql_platform`/`pgsql_owner`. `T17_ALLOWLIST` está **vacía** (DEC-28): una excepción exige aprobación del usuario y su test de aislamiento.
9. **Caché**: el prefijo se resuelve por operación (también en repositorios retenidos); solo `redis` y `database` están admitidos. Sesión y limitador no se resuelven con contexto cambiante (1.2).
10. **`organization_id` referencia la raíz con `ON DELETE RESTRICT`** (DEC-25) y toda FK compuesta lleva su índice hijo `(organization_id, columna)`: lo hace `OrganizationSchema`.

## Qué revisar en cada cambio

- ¿Alguna consulta usa el constructor sin pasar por el modelo base? ¿`whereRaw`, SQL nativo o vistas que se salten el scope?
- ¿Los jobs reciben y restauran la organización?
- ¿Las relaciones con eager loading mantienen el filtro?
- ¿Las claves foráneas apuntan a registros de la misma organización (equipo y persona, turno y plantilla)?
- ¿Las exportaciones (nómina, informes, ICS) solo incluyen datos de la organización y del ámbito del solicitante?

## Test obligatorio

Todo módulo incluye un test que crea **dos organizaciones** con datos equivalentes y comprueba que, autenticado en la primera, ningún endpoint del módulo devuelve, modifica ni cuenta datos de la segunda. Y un segundo test de ámbito: un Gestor de equipo no ve otro equipo y un Admin de branch no ve otro branch. Sin ellos, el módulo no está terminado.

`make:module --entity` genera ese test para la entidad inicial (`tests/Feature/<Modulo>/<Nombre>IsolationTest.php`, REQ-CORE-906), pero **solo a nivel de modelo y de RLS**, no de endpoint: con dos organizaciones, el modelo de A no devuelve ni cuenta filas de B, sin contexto lanza `OrganizationContextMissing` y la RLS devuelve cero filas, el `public_id` de B pedido desde A es «no encontrado» con `PublicIdResolver`, y crear en A deja su fila `created` en `audit_logs`. Límites: el intento de modificar filas de B solo es efectivo si el módulo concede `UPDATE` a `horarios_app` (la tabla generada tiene solo `SELECT` e `INSERT`), y cuando el módulo tenga endpoints su especificación debe ampliar el test a listado, detalle, edición, exportación y acciones masivas, y añadir el test de ámbito. El generado **no sustituye** a este test obligatorio.

Los tests corren con RLS real (`horarios_app`, sin `BYPASSRLS`), en el contenedor de herramientas, que es el único con las credenciales de `horarios_owner` y `horarios_platform`:
`podman compose --profile tools run --no-deps --rm tools vendor/bin/pest` (migraciones: `… tools php artisan migrate --database=pgsql_owner`).
