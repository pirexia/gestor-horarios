# ADR-004 · Auditoría transversal: contrato `Auditable`, escritura en la misma transacción, vías prohibidas, rastro de plataforma y cobertura por tabla

- **Estado**: ACEPTADA por el usuario el 2026-12-08 (DEC-110), antes de implementar la entrega 1 del paso 0.9.
- **Paso**: 0.9 · Auditoría e i18n transversales (crítico, spec §0).
- **Formaliza** el *cómo* estructural de la especificación `docs/specs/0.9-auditoria-i18n.md` (APROBADA el 2026-12-08; DEC-92 a DEC-120). **No repite** la spec: lo que allí está decidido (forma de `changes`, lista de eventos, cupo, columnas de `platform_audit_logs`…) se cita por su DEC.
- **No sustituye** a ningún ADR ni D-xx. **Se apoya en** ADR-002 (§6 contexto, §7 colas, §9 T-17) y ADR-003 (§3 tercera capa, §7 privilegios explícitos, §10 disparador de archivada, §12 `audit_logs`). **Resuelve** ADR-002 D9 (registro de intentos cruzados, aplazado al 0.9) y ADR-003 P-05 (auditoría de la plataforma sobre archivadas, vía DEC-119).
- **Afecta a**: INV-001, INV-002, INV-003, INV-008, INV-009, INV-011, INV-012, INV-015; pasos 0.10 (*stubs* del generador), 1.1 a 1.6 (auditoría de sus tablas, §5.9 de la spec), 1.12 (edición masiva del cuadrante), 1.14 (atributos sensibles), 1.18 (retención y purga, **[PVJ]**).
- Lo que este ADR fija **sin decisión expresa del usuario** va marcado **[ADR]**. Lo que chocaba con el texto de la spec se planteó en **Q-01 a Q-04**, **decididas por el usuario el 2026-12-08 (opción A en las cuatro)**; la spec queda enmendada en consecuencia.

## Contexto

INV-003 exige auditar toda escritura y la lectura de datos sensibles. El 0.8 dejó `audit_logs` particionada y de solo anexar, pero nadie escribe en ella. La spec del 0.9 dice **qué** se exige; este ADR fija **cómo**, porque varias piezas condicionan a los ~30 módulos que vendrán: el contrato de cada modelo, el punto exacto del ORM donde se engancha la auditoría, qué vías de escritura quedan prohibidas y cómo se demuestra que ninguna tabla se escribe sin rastro.

### Hechos del código verificados para este ADR (2026-12-08, rama `feature/CORE-auditoria-i18n`)

1. **Transacción en todo punto de entrada.** `ResolveOrganization` envuelve el resto de la petición en `runFor()`; `OrganizationCallQueuedHandler` envuelve `call()` y `failed()` en `runFor()`; `RunsInOrganization` y `SyncRoleTemplates` también. `runFor()` abre la transacción **en la conexión por defecto** y solo dentro de su *callback* `hasContext()` es verdadero. Matiz: las retrollamadas `afterCommit` se ejecutan dentro de `transaction()` **después** de confirmar y **antes** del `finally` de `runFor()`: ven `hasContext() = true` sin transacción ni `app.organization_id` en PostgreSQL.
2. **Las operaciones de instancia de Eloquent pasan por el constructor.** En Laravel 13 (`vendor`, leído): `performUpdate()` llama a `setKeysForSaveQuery($query)->update($dirty)`; `performDeleteOnModel()` a `->delete()`; `SoftDeletes::runSoftDelete()` a `->update([deleted_at…])`; el `forceDelete()` de instancia a `->forceDelete()`; `increment()`/`decrement()` de instancia a `->increment()`/`->decrement()`; `performInsert()` a `insertGetId()`/`insert()` (por `passthru`). El constructor de esas llamadas es un `OrganizationBuilder` cuyo `getModel()` **es la propia instancia** (`newModelQuery()` hace `setModel($this)`). En una operación masiva (`Model::query()->update(…)`) el modelo del constructor es una instancia vacía. **Consecuencia**: el constructor no puede distinguir «masivo» de «instancia» mirando el método llamado; DEC-99 (b) tal como está escrita rompería `save()`, `delete()` y el borrado lógico si se implementa de forma literal.
3. **Vías masivas que DEC-99 no lista**: `Builder::touch($columna)` (actualiza cualquier columna con `toBase()->update()`, sin pasar por `update()`), `incrementEach`/`decrementEach`, e `insert`, `insertGetId`, `insertOrIgnoreReturning` e `insertOrIgnoreUsing` por `passthru` (`Model::insert([...])` no dispara eventos). T-17 no prohíbe `->insert(` (comentario del propio test: «no se distingue por texto de `Model::create()`»), ni `toBase(`, ni `setEventDispatcher` (que es lo que hace `Event::fake()`), ni `setKeysForSaveQuery`.
4. **T-17 no prohíbe `toBase()`**, aunque ADR-003 §3 dice que «siguen prohibidas fuera de `app/Support` por T-17» `getQuery()` **y** `toBase()`. El patrón solo cubre `getQuery|getBaseQuery`. Discrepancia preexistente (§ Hallazgos).
5. **Restauración**: `SoftDeletes::restore()` dispara `restoring`, luego `save()` (con `updating`/`updated`) y luego `restored`. Con oyentes posteriores ingenuos quedarían dos filas (`updated` y `restored`).
6. **Un oyente que devuelve `false` corta la propagación** en `Dispatcher::dispatch()` también en los eventos posteriores (`created`, `updated`…): un oyente de un módulo registrado antes que el de auditoría podría impedir la fila sin error.
7. **Los nombres de tabla se usan por constante o variable**: `OrganizationSchema::ROOT_TABLE`, `$platform->table($table)`. Una búsqueda de literales `'users'` no ve esas escrituras. Con literal exacto entre comillas, hoy solo aparecen en `OrganizationSchema` (constantes) y `SyncRoleTemplates` (incluida una clave de registro `'roles' =>`); sin comillas, decenas (comentarios, claves de configuración `organizations.*`, claves de idioma).
8. **`T17_SUPPORT_EXPECTED`** ya es una **lista cerrada y exacta** de los ficheros de `app/Support` que usan construcciones privilegiadas (`DB::`, conexiones `pgsql_*`, `getQuery`…); añadir uno rompe REQ-CORE-055.
9. **`OrganizationSchema::partition()`** copia privilegios con `has_table_privilege()` y solo para `horarios_app` (`APP_ROLE`). `has_table_privilege` **no** ve privilegios por columna, e `information_schema.column_privileges` mezcla los de columna con los heredados de la tabla.
10. **Las sondas del 0.7** (`tests/Fixtures/Models`) extienden `OrganizationModel`: `OrganizationModel` no puede declarar `Auditable` como abstracto sin romperlas (DEC-103).
11. **No existe un reloj inyectado** (`Clock`) en `app/`. `psr/clock` está en `vendor` solo como dependencia transitiva de Carbon y de `symfony/clock`; **no** está en `composer.json`.
12. **`users` y otras tablas `pendiente`** ya tienen privilegios de escritura de `horarios_app` (por ejemplo `GRANT UPDATE (email, …) ON users`, más el `INSERT` del conjunto habitual de `create()`).
13. **No hay modelo de `roles`** (lo crea el 1.5) y la tabla está `pendiente` en el mapa; DEC-109 pide aun así `auditable_type` = alias del rol.
14. **Web**: `vue/compiler-sfc` es una exportación oficial del paquete `vue` (declarado en `apps/web/package.json`); `@vue/compiler-sfc` solo es transitiva.
15. Existen `Translator::handleMissingKeysUsing()`, `Relation::enforceMorphMap()` y el vaciado de instancias `scoped` del contenedor por trabajo en el *worker* (`QueueServiceProvider`).

## Decisión

### 1. Registro único de auditoría: tipos, eventos y cobertura [ADR]

Una sola fuente, `App\Support\Audit\AuditRegistry`, alimentada por `config/audit.php` (núcleo) y, desde el 1.1, por la entrada de cada módulo en su proveedor (módulos compilados, ADR-001 §3; nada cargado en ejecución). Contiene:

| Sección | Contenido | De dónde sale lo que exige la spec |
|---------|-----------|------------------------------------|
| **Tipos** | Por **tabla**: alias (`^[a-z][a-z0-9_]*$`) y, si existe, la clase del modelo | DEC-94 |
| **Cobertura** | Por tabla: una o varias vías (`modelo`, `explicita` con sus ficheros escritores, `plataforma`, `pendiente` con su paso), opcionalmente acotadas por operación o columnas (caso `organizations`, `module_subscriptions` de §5.9) | DEC-118 |
| **Eventos** | Código → claves admitidas de `context` y su tipo; claves comunes a todo evento: `origin` (`http`, `console`, `scheduler`, `queue`, `migration`) y `command` | DEC-95, DEC-97, DEC-102 |

- El ***morph map* estricto se deriva del registro** (`Relation::enforceMorphMap()` con las entradas que tienen clase), no al revés. Así una tabla **sin modelo** (hecho 13: `roles` en DEC-109) tiene alias igualmente, y `auditable_type` es siempre el mismo alias que usará el modelo cuando llegue. Es una precisión de DEC-94, no un cambio: el alias del *morph map* sigue siendo obligatorio para todo modelo.
- Consecuencia de `enforceMorphMap` global: **todo** modelo que participe en una relación polimórfica (notificaciones en base de datos del 1.16, por ejemplo) necesita alias aunque no sea auditable.

### 2. Contrato `Auditable` (DEC-93, DEC-100, DEC-103)

- Interfaz `App\Support\Audit\Auditable` con `auditValuePolicy(): array<string, AuditValue>` (enumerado `valor` | `oculto`) y `sensitiveAttributes(): list<string>`. **Sin implementación por defecto**: el *trait* del mecanismo (`RecordsAudit`) aporta el comportamiento, nunca la política.
- `OrganizationModel` **no** implementa la interfaz (hecho 10): la obligación la impone REQ-CORE-084 sobre `app/` y `tests/Fixtures/Modules`. Todo el mecanismo de §3 y §5 se activa por `instanceof Auditable`; las sondas del 0.7 quedan fuera (DEC-103).
- El modelo raíz (1.1) implementa la misma interfaz y su constructor incorpora la misma guarda que `OrganizationBuilder` (§5), compartida en un *trait* de `app/Support/Audit`.
- La redacción por patrón (DEC-96) la aplica el registrador **por encima** de la política; ninguna política la puede desactivar.

### 3. Enganche al ciclo de vida: el gancho previo arma, el constructor escribe y audita [ADR; decidido en **Q-01**]

1. **Gancho previo** (oyentes `creating`, `updating`, `deleting`, `restoring` registrados por `RecordsAudit`): valida y prepara **todo** lo que puede fallar en PHP (política completa, redacción, claves y valores de `context`, codificación JSON) y **arma un testigo de un solo uso** en la instancia con la operación prevista. No escribe nada.
2. **Constructor** (`OrganizationBuilder`, o el del modelo raíz): en `insert`/`insertGetId`/`update`/`delete`/`forceDelete`/`increment`/`decrement` de un modelo `Auditable`, **exige y consume** el testigo de la instancia (`getModel()`, hecho 2). Ejecuta la sentencia de negocio y, **a continuación, en la misma conexión**, inserta la fila de auditoría con los valores anteriores (`getOriginal()`) y posteriores (`getAttributes()` y lo que recibe la sentencia) y, en las altas, el `id` devuelto.
3. **Sin testigo, error tipado y nada se escribe**: así falla una operación masiva (instancia vacía, sin testigo) y así falla una operación de instancia con los eventos desactivados (`saveQuietly`, `withoutEvents`, `Event::fake()`, `unsetEventDispatcher`), porque el gancho previo no corrió. Es la garantía en ejecución de DEC-99; la prohibición textual de T-17 queda como primera línea.
4. **Correspondencia** (forma de `changes` de DEC-96):

| Operación de instancia | Testigo | Sentencia | Fila |
|------------------------|---------|-----------|------|
| `save()` de alta, `create()` | `creating` | `insertGetId`/`insert` | `created` |
| `save()` de modificación, `update()`, `increment()` | `updating` | `update`/`increment` | `updated`; sin fila si solo cambia `updated_at` (*touch*) |
| `delete()` con borrado lógico | `deleting` | `update(deleted_at)` | `deleted` (solo `deleted_at`) |
| `delete()` físico o `forceDelete()` | `deleting` | `delete`/`forceDelete` | `deleted` (todos los `before` de las columnas `valor`) |
| `restore()` | `restoring` (prevalece sobre el `updating` interno) | `update(deleted_at = null)` | **una** fila `restored` (hecho 5) |

5. **Precisión a DEC-96** [ADR]: si al restaurar hay además otras columnas modificadas en memoria, la fila `restored` las incluye según la política. Registrar solo `deleted_at` dejaría un cambio sin rastro.
6. **Riesgo residual del testigo**: si otro oyente cancela la operación (`return false` en `updating`) **después** de que el de auditoría lo haya armado, el testigo queda en la instancia y una escritura posterior por el constructor de **esa misma instancia** lo consumiría. El testigo se descarta al empezar cualquier operación nueva de la instancia; la implementación lo prueba con un sabotaje. Lo que no cubre lo protege la revisión de `security-reviewer`.

### 4. Misma transacción y fallo en cerrado (DEC-98, verificada)

- **Verificación de DEC-98**: es viable tal como está especificada. Toda escritura de un modelo de organización ocurre dentro de `runFor()` (hecho 1): fuera de él, el gancho de `BelongsToOrganization` lanza `OrganizationContextMissing` y, si los eventos están desactivados, la RLS rechaza la escritura. La fila de auditoría va en la misma transacción.
- **Comprobaciones del registrador**, todas con error tipado antes de escribir:
  1. hay contexto (`organizationId()`);
  2. la conexión del modelo es **la conexión en la que `runFor()` fijó el contexto** (la conexión por defecto; en `roles:sync-templates`, `pgsql_owner`, ADR-003 §11). Un modelo con otra conexión no se puede auditar en la misma transacción;
  3. `transactionLevel() > 0` en esa conexión. Esto cierra el caso de las retrollamadas `afterCommit` (hecho 1), en las que hay contexto en memoria pero ya no hay transacción.
- **Orden que garantiza el cierre**: como toda validación en PHP ocurre en el gancho previo (§3.1), tras la sentencia de negocio solo queda un `INSERT`. Si ese `INSERT` falla, PostgreSQL aborta la transacción y nada se confirma, **aunque el llamante capture la excepción** (solo un *savepoint* intermedio podría salvar algo, y lo revertiría junto con el cambio). Este orden es estructural: validar después de la sentencia abriría un hueco de fallo en abierto si el llamante captura el error.
- El registrador escribe con el *query builder* en `app/Support/Audit` (no hay modelo Eloquent de `audit_logs`: sería auditable de sí mismo), sin `id` ni `created_at` (DEC-116) y con `organization_id` explícito del contexto (también lo cubre el `DEFAULT`). `occurred_at` sale del reloj (§12).
- Registro estructurado `audit.write_failed` con clase y SQLSTATE, sin valores.

### 5. Vías silenciosas prohibidas (DEC-99; ampliada por **Q-02**)

**(a) T-17, fuera de `app/Support`**: los métodos de DEC-99 (a). **Ampliación (Q-02)**: `toBase(`, `setKeysForSaveQuery`, `setEventDispatcher`, `->touch(` con argumento, `incrementEach`/`decrementEach` masivos, y `Event::fake` en código de `app/`.

**(b) Guarda en ejecución** del constructor sobre modelos `Auditable` (§3.3): **toda** sentencia de escritura sin testigo de instancia lanza un error tipado. Además de los cinco métodos de DEC-99 (b), cubre `incrementEach`, `decrementEach`, `touch` con columnas, `upsert`, `insert`, `insertGetId`, `insertOrIgnore`, `insertUsing`, `insertOrIgnoreUsing` e `insertOrIgnoreReturning` (los de `passthru` se interceptan declarándolos en el constructor, que tiene prioridad sobre `__call`), y la macro `restore` masiva de `SoftDeletingScope` (pasa por `update`).

- **Excepción explícita**: una actualización masiva cuya **única** columna es la de `updated_at` del modelo (`Builder::touch()` sin argumento, y la propagación de `$touches` por `Relation::touch()`), porque DEC-96 no audita los *touch*. Con cualquier otra columna, error.
- **No afecta** a modelos no auditables (sondas del 0.7: REQ-CORE-026 sigue en verde) ni al *query builder* de `app/Support`, que gobierna el mapa de cobertura (§11).
- **Consecuencias**: `MassPrunable` es incompatible con un modelo auditable (la retención del 1.18 lo tendrá en cuenta); un test con `Event::fake()` sin excepciones hace fallar las escrituras auditables (se usa `Event::fakeExcept` o `fakeFor`); la edición masiva del cuadrante (1.12) necesita una decisión nueva, como dice DEC-99.

### 6. Actor y correlación (DEC-101, DEC-102)

- **Servicio de ámbito por ejecución** (`AuditExecution`, *scoped* en el contenedor: se vacía por petición y por trabajo, hecho 15) con actor, `request_id` y `origin`. El registrador nunca lee la petición directamente.
- **HTTP**: *middleware* **global y el primero de la pila** (antes de `ResolveOrganization`, para que también lo lleven el 401 y el 404) genera el ULID en minúsculas, ignora cualquier `X-Request-Id` entrante y lo devuelve en la respuesta. El actor sale de una interfaz `AuditActorResolver`; en el 0.9 su única implementación con usuario es la de prueba, registrada solo en `testing` (patrón de DEC-24 del 0.7).
- **Consola**: el oyente de `CommandStarting` (el mismo punto que ya usa `PlatformQueueMaintenance`) genera el `request_id` y fija `sistema`, `origin = console` y el comando.
- **Planificador**: `origin = scheduler`. Las tareas programadas son subprocesos de `schedule:run`; el mecanismo para que el hijo sepa que lo lanzó el planificador **se verifica al implementar** (pendiente PA-01).
- **Colas**: el mismo `createPayloadUsing` de `OrganizationPayload` estampa, en el primer nivel, `audit_actor_user_id` y `audit_request_id` junto a `organization_id` (DEC-102). `OrganizationCallQueuedHandler`, al entrar en `runFor()` para `call()` y `failed()`, los **valida** (entero positivo; ULID en minúsculas) y los restaura con `origin = queue`; un valor ausente o mal formado equivale a ausente: actor `sistema` y `request_id` nuevo (un valor mal formado haría fallar el `CHECK` y, con él, el trabajo). Al salir se limpia, y la comprobación de contexto residual de `Queue::looping()` (ADR-002 §7.3) incluye también este estado.

### 7. Eventos explícitos (DEC-95, DEC-97, DEC-109)

- `AuditRecorder::record(Auditable $modelo, string $evento, array $cambios, array $contexto)`: mismas comprobaciones de §4, código y claves contra el registro (§1).
- **Variante por alias e identificador** para escritores sin modelo de `app/Support` (hoy, `SyncRoleTemplates`): solo la pueden usar los ficheros declarados como escritores `explicita` de esa tabla en el mapa; lo comprueba REQ-CORE-058.
- `roles:sync-templates`: la fila se inserta en la conexión `pgsql_owner` dentro del `runFor()` de cada organización, después de los cambios de cada rol (DEC-109). `horarios_owner` es propietario de `audit_logs` y está sujeto a la RLS por `FORCE`.

### 8. Lectura sensible (DEC-100, DEC-114)

- `sensitiveAttributes()` se añaden a `getHidden()`: fuera de `toArray`/`toJson`.
- **Acceso solo con fila previa** [ADR]: el *trait* intercepta la lectura de esos atributos (`getAttributeValue`) y lanza un error tipado si en la ejecución en curso no existe un **testigo de lectura** para (alias, id). `AuditRecorder::recordRead()` inserta la fila `read` y, solo si el `INSERT` termina bien, registra el testigo en `AuditExecution`. Así «una ruta que intenta devolverlo sin `recordRead`» falla por construcción, no por revisión.
- **Respuesta después de confirmar**: verificado. `ResolveOrganization` construye la respuesta dentro de `runFor()` y la devuelve al núcleo después de confirmar; si la confirmación falla, el manejador de excepciones sustituye la respuesta. *Streaming* prohibido para datos sensibles (ADR-002 §6.2).
- **Cupo**: `RateLimiter` de Laravel sobre la caché con prefijo de organización (DEC-26), clave por usuario; orden permiso → ámbito → cupo → fila → datos.
- Consecuencia para el 1.14: un uso interno del valor que no lo revela (una regla que consulta el tipo de motivo) también necesita testigo o una vía interna explícita; lo decide su especificación.

### 9. «No encontrado» por identificador (DEC-113)

Un único resolutor de `public_id` en `app/Support` para la vinculación de rutas: valida la forma, consulta bajo el scope y, si no encuentra, lanza un error tipado con el alias y el `public_id` (o `malformed = true`). El manejador de excepciones lo **renderiza igual que cualquier 404** y emite `security.resource_not_found` (D-34). Sin fila en `audit_logs`.

### 10. Rastro de plataforma `platform_audit_logs` (DEC-111, DEC-115, DEC-119)

- Escritor propio `PlatformAuditRecorder` en `app/Support/Audit`, **solo con `pgsql_platform`** (la guarda de conexiones privilegiadas sigue vetándola en HTTP y en trabajos de organización). Mismo registro de eventos y de claves de `context` (§1).
- **Dos modos de transacción**, explícitos en cada llamada:
  - **Misma transacción** que la escritura de plataforma que audita (alta de suscripción en el 1.6, DEC-119).
  - **Confirmada antes** de una operación destructiva: la fila de inicio se confirma en su propia transacción antes del primer borrado (purga, `queue:*`); si no se puede, la operación no empieza.
- **Comandos de colas del *framework*** (`queue:retry`, `queue:forget`, `queue:flush`, poda): no se sobrescriben. El oyente de `CommandStarting`/`CommandFinished` de la lista cerrada `PlatformQueueMaintenance::COMMANDS` escribe la fila de inicio (una excepción en `CommandStarting` impide que el comando se ejecute) y la de fin; los **recuentos se miden** contando filas de `failed_jobs`/`job_batches` antes y después, nunca leyendo identificadores ni *payloads*.
- Desde HTTP (backoffice del 1.6), `pgsql_platform` sigue vetada: quién escribe el rastro en una petición del backoffice lo decide el 1.6 (pendiente PA-02).

### 11. Anexo inmutable y privilegios por columna en particiones (DEC-116, DEC-117; #91, #79)

- Lo que fija la spec §6.1 se mantiene: `INSERT` por columna sin `id` ni `created_at`, disparador `BEFORE INSERT … FOR EACH ROW` declarado en el padre y clonado en las particiones (PostgreSQL admite disparadores de fila `BEFORE` en tablas particionadas si no cambian la clave de partición; `created_at` no lo es).
- **`partition()` lee los privilegios por columna de `pg_attribute.attacl` (con `aclexplode`)**, no de `information_schema.column_privileges` [ADR]: esta última lista también los privilegios heredados de la tabla y copiaría como «de columna» lo que en el padre es de tabla, con lo que la comparación exacta de REQ-CORE-057 fallaría. Los privilegios de tabla se copian como hoy, pero **para cada rol con concesión en el padre** (hecho 9), no solo para `horarios_app`.
- La función del disparador sigue ADR-003 §7.7 (DEC-88): esquema `app`, propiedad de `horarios_owner`, no `SECURITY DEFINER`, `search_path` fijo, sin `EXECUTE` para `PUBLIC` y en la lista cerrada de funciones del catálogo.
- Riesgo aceptado R-12 de la spec: `horarios_owner` puede fijar `id`.

### 12. Mapa de cobertura (DEC-118, REQ-CORE-058; precisado por **Q-03** y **Q-04**)

El test cruza tres fuentes que ya existen o crea este paso: el registro (§1), el catálogo de PostgreSQL y la lista cerrada `T17_SUPPORT_EXPECTED` (hecho 8).

- **(a) a (c)** de REQ-CORE-058, sin cambios.
- **(d) Escritores sin modelo**: se ancla en `T17_SUPPORT_EXPECTED`, no en los literales. Cada fichero de esa lista figura en el registro **o** como escritor `explicita`/`plataforma` de tablas concretas, **o** como «no escribe tablas de organización» (infraestructura, lectura, esquema), con una lista cerrada. Un fichero nuevo de `app/Support` con construcciones de escritura sin clasificar ya rompe REQ-CORE-055, y su clasificación la revisa `security-reviewer`. La búsqueda de literales entre comillas exactas (`'users'`) se mantiene como **comprobación complementaria dentro de `app/Support`**. Hoy sus falsos positivos son pocos y conocidos (hecho 7); no detecta constantes ni variables, y por eso no puede ser la barrera principal (Q-03).
- **(e) Privilegios del catálogo**: `pendiente` admite **exactamente** los privilegios que la aplicación tiene hoy sobre la tabla, en lista cerrada del mapa; cualquier privilegio nuevo exige cambiar la vía (Q-04; hecho 12).

### 13. Reloj (spec R-05) [ADR]

Interfaz propia `App\Support\Time\Clock` con `now(): CarbonImmutable` en UTC e implementación `SystemClock` sobre `Date::now()`, que respeta los ayudantes de viaje en el tiempo de Laravel (`travelTo`, `freezeTime`) en los tests. **Sin dependencia nueva y sin implementar PSR-20**: `psr/clock` solo es transitiva (hecho 11), y usarla directamente obligaría a declararla en `composer.json` sin beneficio hoy. Adoptar PSR-20 después es un cambio local. Es una precisión a la redacción de R-05 («interfaz propia sobre PSR-20»).

### 14. i18n (REQ-CORE-095 a 099)

Ninguna decisión es estructural más allá de dos precisiones [ADR]:

- `lint:i18n` importa **`vue/compiler-sfc`** (exportación del paquete `vue`, ya declarado), **nunca `@vue/compiler-sfc`** (transitiva). Con eso DEC-106 cumple «sin dependencia nueva».
- Los registros de idiomas de la API (PHP) y de la web (TypeScript) siguen siendo independientes en ejecución; DEC-108 los compara **como texto** desde `lint:i18n`, sin que una aplicación importe código de la otra.

## Motivo

- **Fallo en cerrado por construcción**: la guarda del constructor es el único punto por el que pasa **toda** escritura Eloquent (hecho 2). Ponerla allí cubre a la vez las operaciones masivas, las silenciosas y las que T-17 no ve por texto, sin depender del orden de los oyentes (hecho 6).
- **Validar antes y escribir después** convierte cualquier fallo de auditoría en una transacción abortada por PostgreSQL, que no se puede confirmar aunque el código capture la excepción.
- **Una fuente para alias, eventos y cobertura**: un equipo pequeño mantiene un solo sitio por módulo, y el test lo cruza con el catálogo y con la lista cerrada de T-17 que ya existe.
- **Sin dependencias nuevas** (reloj, compilador de plantillas, recuentos de colas medidos por el oyente).

## Consecuencias

**A favor**

- Ningún módulo puede escribir en una tabla auditable sin dejar fila, ni por la API masiva, ni por la silenciosa, ni con eventos desactivados; y una tabla nueva sin vía declarada rompe el CI.
- #91 y #79 se cierran; #90 queda con su mecanismo y su calendario (§5.9 de la spec).

**En contra, y se asume**

- **Acoplamiento a internos de Eloquent** (`performUpdate`, `runSoftDelete`, `restore`, `passthru`, `setModel($this)`): cada subida de Laravel puede moverlos. Lo vigilan REQ-CORE-085 y 088, con un caso por fila de la tabla de §3.4, como ya ocurre con `OrganizationCallQueuedHandler`.
- **Una sentencia más por escritura** (R-08 de la spec, **[A MEDIR]** en el 1.19).
- `MassPrunable`, `Event::fake()` sin excepciones y la edición masiva quedan vetados para modelos auditables (§5).
- El patrón de redacción `*_key` (DEC-96) oculta también columnas que no son secretas, como `roles.system_key` y `roles.name_key`. Si el 1.5 necesita sus valores en el rastro, hará falta una decisión nueva.
- `enforceMorphMap` obliga a dar alias a todo modelo polimórfico (§1).

**Reversibilidad**

| Pieza | Reversibilidad |
|-------|----------------|
| Testigo y guarda del constructor, registrador, actor y correlación | Alta: código de `app/Support` |
| Registro y mapa de cobertura | Alta: configuración y tests |
| Claves de auditoría en el *payload* | Alta: aditivas, compatibles con trabajos anteriores |
| Privilegios por columna, disparador de `created_at`, `CHECK` | Alta: migración con `down()` |
| `platform_audit_logs` | Media: el `down()` se niega con filas |
| Filas de auditoría ya escritas | **Nula**: solo anexar; lo que entra con valor queda hasta la retención **[PVJ]** |

## Pruebas que lo demuestran

Las de la spec §11 (matriz requisito × sabotaje). Este ADR añade casos obligatorios por mecanismo:

| Sección | Requisito | Caso añadido y sabotaje |
|---------|-----------|-------------------------|
| §3 | 085, 088 | Un caso por fila de §3.4, incluido `increment()` de instancia y `restore()` con una sola fila. Sabotajes: el constructor no exige testigo; `restore` deja dos filas |
| §3.3 | 088 | `saveQuietly()`, `withoutEvents()` y `Event::fake()` en tiempo de ejecución, además del texto. Sabotaje: el constructor acepta escrituras sin testigo |
| §4 | 087 | Escritura desde `DB::afterCommit` con contexto en memoria: error tipado. Excepción de auditoría capturada por el llamante: el cambio no se confirma. Sabotaje: validar en el gancho posterior |
| §5 | 088 | `Model::insert([...])`, `touch('deleted_at')` masivo, `incrementEach` y `upsert` sobre un auditable: error tipado. `$touches` sigue funcionando. Sabotaje: quitar una de las interceptaciones |
| §6 | 089 | *Payload* con `audit_request_id` mal formado: actor `sistema` y `request_id` nuevo, sin fallo del `CHECK` |
| §8 | 091 | Leer el atributo sensible por `getAttribute` sin testigo: error tipado |
| §11 | 057 | Partición de sonda sobre un padre con privilegios de tabla **y** de columna: copia exacta, sin privilegios de columna espurios |

## Alternativas descartadas

- **Auditoría por disparadores de PostgreSQL en cada tabla**: cubriría por construcción el SQL nativo y las operaciones masivas, y el actor podría viajar con `set_config`. Se descarta porque el plan fija el 0.9 como «auditoría en el ciclo de vida del ORM», porque la política de valores, la redacción y los eventos de negocio tendrían que duplicarse en SQL por tabla, y porque la lectura sensible no tiene disparador. **Es la vía de reversión** si la guarda del constructor resultara insuficiente con datos reales: exigiría un ADR nuevo.
- **Oyentes de los eventos posteriores** (`created`, `updated`…) como punto de escritura, que es lo que describe la spec §5.1.2: dependen del orden de los oyentes y de que ninguno devuelva `false` (hecho 6), y no detectan los eventos desactivados (ver Q-01).
- **Sobrescribir `performInsert`/`performUpdate`/`performDeleteOnModel` en el modelo base**: `SoftDeletes` redefine `performDeleteOnModel` en el mismo nivel de *trait* y obligaría a resolver el conflicto en cada modelo con `insteadof`. Además, las sondas no auditables comparten la base.
- **`Context` de Laravel** para el actor y la correlación en colas: se descartó ya para la organización (ADR-002); DEC-102 fija claves explícitas en el *payload*.
- **Detección de escritores solo por literales de tabla**: ruidosa y evadible con una constante (hecho 7).
- **`information_schema.column_privileges`** para copiar privilegios por columna (§11).
- **PSR-20 como dependencia directa** del reloj (§13).
- **Comandos propios en lugar de los `queue:*` del *framework***: más código que mantener; el oyente de la lista cerrada ya existe.

## Preguntas planteadas y decididas (usuario, 2026-12-08: opción A en las cuatro)

**Q-01 · Punto de escritura de la fila (afecta a la spec §5.1.2).** La spec describe el mecanismo «enganchado a los eventos posteriores del ciclo de vida».
- **A (recomendada)**: el gancho previo valida y arma un testigo; el constructor escribe la fila justo después de la sentencia de negocio (§3). Cumple DEC-98 y DEC-99 sin depender del orden de los oyentes, y la misma pieza sirve de guarda en ejecución.
- **B**: oyentes posteriores como dice §5.1.2, más el testigo solo como guarda. Requiere además un registro de testigos sin consumir que se compruebe antes de confirmar la transacción (un cambio en `runFor()`) para detectar un oyente que devuelve `false`. Más piezas y más superficie.
- **C**: oyentes posteriores sin más. Deja el hueco del hecho 6 y no cumple DEC-99 en ejecución.

**Q-02 · Completar la lista de vías prohibidas de DEC-99 (decidida por el usuario, OPEN-09-07).** La lista no incluye vías que existen en Laravel 13 (hecho 3).
- **A (recomendada)**: ampliar T-17 con `toBase(`, `setKeysForSaveQuery`, `setEventDispatcher`, `->touch(` con argumento, `incrementEach`/`decrementEach` y `Event::fake` en `app/`, y la guarda del constructor con todas las sentencias de §5 (b). Cierra también la discrepancia de `toBase()` con ADR-003 §3 (hecho 4).
- **B**: solo la guarda en ejecución, sin ampliar T-17. Menos ruido en el test, pero el error se ve en ejecución y no al revisar el código.
- **C**: mantener la lista literal de DEC-99. `Model::insert([...])` y `touch('deleted_at')` escribirían sin rastro.

**Q-03 · Ámbito de la regla (d) de REQ-CORE-058.** El requisito dice «un fichero de `app/`» y la spec §5.9.3 dice «dentro de `app/Support`»: las dos redacciones no coinciden. En los módulos, los literales `'roles'`, `'people'` o `'branches'` serán frecuentes como claves de recursos JSON y nombres de pivote, y T-17 ya prohíbe allí las escrituras sin modelo.
- **A (recomendada)**: limitar (d) a `app/Support`, anclada en la clasificación de `T17_SUPPORT_EXPECTED` (§12), con el literal exacto entre comillas como comprobación complementaria.
- **B**: literal exacto en todo `app/`, con una lista de excepciones por fichero que crecerá con cada módulo.
- **C**: literal sin comillas (palabra completa). Decenas de falsos positivos hoy (hecho 7).

**Q-04 · Regla (e) de REQ-CORE-058 frente al estado de §5.9.** Al cerrar el 0.9, `users`, `roles`, `role_assignments`, `branches`, `people` y parte de `organizations` y `module_subscriptions` estarán en `pendiente` y `horarios_app` ya tiene privilegios de escritura sobre ellas (hecho 12). Con la redacción actual («`modelo` o `explicita` para la aplicación»), el test falla en el primer commit.
- **A (recomendada)**: `pendiente` admite **exactamente** los privilegios que la aplicación tiene hoy sobre esa tabla (lista cerrada en el mapa). Cualquier privilegio nuevo exige cambiar la vía. No toca ninguna decisión del 0.8.
- **B**: revocar a `horarios_app` la escritura sobre las tablas `pendiente` hasta su paso. Es más estricto, pero cambia los privilegios aprobados en la spec del 0.8 (DEC-82, DEC-86), obliga a cada paso 1.x a volver a concederlos y requiere una decisión nueva.
- **C**: excluir `pendiente` de (e). Un privilegio nuevo sobre una tabla `pendiente` pasaría sin aviso.

## Pendientes registrados (no bloquean la entrega 1)

- **PA-01 · Origen `scheduler`** (§6): marcar como del planificador el subproceso que lanza `schedule:run` sin que lo herede una ejecución manual en el mismo contenedor. Se verifica en la entrega 3. Si no hay mecanismo fiable, se plantea al usuario antes de implementarlo.
- **PA-02 · Rastro de plataforma desde el backoffice HTTP** (1.6): `pgsql_platform` está vetada en HTTP (ADR-002 §2), pero DEC-119 sitúa allí las operaciones del backoffice.
- **PA-03 · Uso interno de atributos sensibles** (1.14, §8).
- **PA-04 · Migraciones con relleno que auditan** (DEC-120): dependen del vehículo de ADR-003 P-07, que sigue sin decidir.
- **PA-05 · Retención con `MassPrunable`** (1.18, §5).

## Hallazgos fuera del ámbito de este ADR (para la sesión)

- **H-01 (`sev:media`) · T-17 no prohíbe `toBase()`**, contra lo que afirma ADR-003 §3 (hecho 4). Hoy un módulo puede hacer `Modelo::query()->toBase()->update(…)`, que solo frena la RLS. La recoge Q-02 A; si se elige otra opción, necesita su propio issue.
- **H-02 (`sev:baja`) · Spec 0.9 §1.2, hecho 11**: dice que la API tiene un solo fichero de idioma (`timezones.php`). En el repositorio también hay `organizations.php` y `roles.php` en `lang/{es,en,pt_PT}`. No cambia ningún requisito, pero el test de paridad (REQ-CORE-096) los incluye.
- **H-03 (`sev:baja`, a verificar) · Excepción SQL capturada dentro de `runFor()`**: PostgreSQL responde a un `COMMIT` en una transacción abortada con una reversión. Si el controlador de PDO no la trata como error, la petición podría responder bien sin haber guardado nada. No rompe el fallo en cerrado de la auditoría, porque no se confirma nada, pero conviene comprobarlo con un test en el 0.9 y, si se confirma, abrir un issue sobre `runFor()`.
