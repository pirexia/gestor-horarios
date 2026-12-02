---
name: aislamiento-organizacion
description: Usa esta skill al escribir, modificar o revisar código de backend que lea o escriba datos de negocio de una organización (personas, equipos, branches, cuadrantes, guardias, ausencias, teletrabajo, festivos, informes). Aplica a endpoints, consultas (Eloquent, DB::table, SQL nativo, vistas), jobs en cola, comandos artisan, tareas programadas, listeners, seeders y tests. Úsala también al preguntar si puede filtrarse algún dato de otra organización o de otro branch o equipo, y al revisar antes de mezclar. Garantiza que el organization_id se resuelva y se aplique siempre (INV-001), incluso fuera de peticiones HTTP. No la uses para estilos, changelog ni preguntas generales.
---

# Aislamiento por organización

`INV-001` es la invariante más crítica. Una fuga entre organizaciones expone horarios, ausencias y datos de personal de otra empresa: incidente `sev:crítica` (D-02: organización = tenant; branch = ámbito de permisos, no frontera de datos).

## Dos niveles distintos, no los confundas

| Nivel | Qué es | Cómo se garantiza |
|-------|--------|-------------------|
| **Organización** | Frontera de datos | Scope global en el modelo base **y** RLS en PostgreSQL (`app.organization_id` por transacción). Nunca se cruza. |
| **Branch / equipo / propio** | Ámbito de permiso dentro de la organización | Resolutor de ámbito en la política (`permisos-y-roles`). Un equipo puede abarcar varios branches. |

## Reglas

1. **El filtrado está en el framework, no en el controlador.** Scope global más RLS como segunda barrera.
2. **El `organization_id` nunca viene del cliente.** Se deduce de la sesión (D-36: una sola URL). Si aparece como parámetro de entrada, es un fallo.
3. **Los contextos sin petición HTTP son los peligrosos**: jobs, comandos, tareas programadas (generar cuadrantes, cargar festivos, enviar recordatorios de guardia), listeners y seeders. El `organization_id` viaja en el payload y se fija al arrancar; un job que recorre todas las organizaciones fija y libera el contexto en cada iteración.
4. **404, no 403**, al pedir un recurso de otra organización: no revelar su existencia. Se registra el intento.
5. **Ninguna consulta cruzada** salvo en el backoffice de plataforma (módulo BO, aplicación aparte; patrón del ADR-046 de plataforma-educativa), que solo ve métricas agregadas y accede a datos con *break-glass* auditado.
6. **Datos compartidos de catálogo** (festivos nacionales de Nager.Date, zonas horarias, países) viven en tablas sin `organization_id`, de solo lectura para las organizaciones. Los festivos locales y los cargados por CSV son de la organización.
7. **Redis y colas**: claves con prefijo de organización; ninguna caché compartida que mezcle datos de dos organizaciones.

8. **El modelo no es la única barrera, y no todas las operaciones pasan por el scope** (paso 0.7). `insert`/`upsert`/`update` masivos y `DB::table()` se saltan los eventos y el scope: los para RLS (`WITH CHECK`), y hay test con RLS activa que lo prueba. Las operaciones sobre una **instancia** (`save`, `update`, `delete`, `increment`, `fresh`, `refresh`) tampoco pasan por el scope: el modelo base las controla por evento y con el predicado de `newModelQuery()`. `organization_id` e `id` van en `$hidden`. Fuera de `app/Support`, prohibidos `withoutGlobalScope(s)`, `newQueryWithoutScope(s)`, `DB::table/select/statement/unprepared`, `*Raw` y las conexiones `pgsql_platform`/`pgsql_owner` (lista blanca explícita en el test de arquitectura).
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
