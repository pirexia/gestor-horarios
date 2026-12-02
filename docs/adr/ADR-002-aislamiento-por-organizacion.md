# ADR-002 · Aislamiento por organización: RLS, scope, contexto, caché y colas

- **Estado**: ACEPTADA (2026-12-01). Las seis preguntas abiertas de la primera redacción las decidió el usuario el 2026-12-01 (§ «Decisiones del usuario») y el ADR en su conjunto lo aprobó ese mismo día. Decisiones D-45 a D-47 del plan.
- **Paso**: 0.7 · Núcleo multi-organización ⚠️
- **Sigue el patrón de**: PE ADR-033 (implementación del aislamiento multi-tenant), adaptado. **Se aparta de él** en el ámbito de la variable de PostgreSQL (por transacción, no por sesión: D2) y en el contrato obligatorio de los jobs (D4). También se citan PE ADR-047 §4.4 (un `REVOKE` incluye la secuencia y se prueba) y PE ADR-077 §5.3 (purga de `jobs` por igualdad exacta del identificador en el *payload*).
- **Afecta a**: INV-001, INV-003, INV-012; D-02, D-28, D-36, D-37, D-43; pasos 0.8 (ADR-003), 0.9 (registro de intentos cruzados), 0.10 (generador y tests de arquitectura), 0.11 (`ARCHITECTURE.md`, RAT en `PRIVACY.md`), 0.12 (roles y secretos en Quadlet), 1.2 y 1.4 (inicio de sesión), 1.6 (backoffice) y 1.16 (notificaciones).
- **No sustituye a ningún ADR ni D-xx.**
- **Alcance**: solo el mecanismo de aislamiento. Las tablas núcleo (`organizations`, `users`, etc.) son el ADR-003 (paso 0.8); el módulo `CORE`, el paso 1.1.

## Contexto

D-02 fija la organización como tenant técnico con RLS, y la branch como ámbito de permisos (no frontera de datos). INV-001 exige el aislamiento «a nivel de framework (RLS más scope global), nunca solo en el controlador». El paso 0.7 debe decidir **cómo**, antes de la primera migración de negocio (0.8): varias piezas (columna `organization_id` en cada tabla, claves foráneas compuestas, roles de base de datos) son caras de cambiar con el esquema escrito.

Diferencias con plataforma-educativa que obligan a adaptar PE ADR-033 en lugar de copiarlo:

1. **Una sola URL (D-36).** PE resuelve el tenant por subdominio antes de autenticar; aquí la organización sale de la sesión, de modo que **antes de autenticar no hay organización** y el inicio de sesión tiene que encontrarla (D5).
2. **Colas con el *driver* `database` (D-28).** El hallazgo `sev:media` del `db-reviewer` en el 0.4 sigue abierto: `jobs`, `job_batches` y `failed_jobs` no tienen `organization_id` ni RLS, y su `payload` y `exception` pueden llevar datos de una organización (`memory.md`, «Problemas abiertos»).
3. **Estado actual verificado en el repositorio** (2026-12-01, rama `feature/CORE-nucleo-multiorganizacion`): la API y los tests se conectan con el usuario `horarios` que crea la imagen de PostgreSQL, que es **superusuario** (`compose.yaml`, `DB_USERNAME: ${POSTGRES_USER}`). Un superusuario ignora RLS incluso con `FORCE`: con esa conexión, cualquier test de aislamiento daría verde aunque las políticas no existieran. Además, `phpunit.xml` fuerza `CACHE_STORE=array` y `QUEUE_CONNECTION=sync`, con lo que hoy no se probaría ni el prefijo de Redis ni el *worker* real.
4. **El *worker* de colas** es un proceso de larga vida que encadena trabajos de organizaciones distintas: es el vector de fuga más probable.

Vocabulario de este ADR: **organización** = tenant; **contexto** = la organización en curso; **tabla de organización** = tabla con columna `organization_id` de propiedad.

## Decisiones del usuario (2026-12-01)

| # | Decisión | Justificación breve |
|---|----------|---------------------|
| **D1** | **Tres roles**: `horarios_owner` (solo migraciones), `horarios_app` (API, *worker* y **toda la suite de tests**; sin superusuario ni `BYPASSRLS`) y `horarios_platform` (`BYPASSRLS`, **ya en el 0.7**, solo comandos y tareas de plataforma, **nunca peticiones HTTP**). `FORCE` RLS en toda tabla con `organization_id`. Roles creados por un script de inicialización en `compose.yaml` y en el CI | La poda de colas, el listado de organizaciones del planificador y la función de inicio de sesión necesitan el rol de plataforma desde ya. Con toda la suite como `horarios_app`, un contexto olvidado falla en el PR y no en producción |
| **D2** | **Contexto en PostgreSQL por transacción** (`SET LOCAL`, en la práctica `set_config(…, true)`). Un middleware y un gancho del *worker* abren la transacción por petición y por job | El valor muere con la transacción: no puede pasar a otra petición ni a otro job por una conexión reutilizada, y no veta un *pooler* por transacción. **El `architect` recomendaba el ámbito de sesión**; la discrepancia y su riesgo quedan en § «Riesgos de D2» |
| **D3** | **Sin contexto**: el ORM lanza un error tipado (`OrganizationContextMissing`); RLS devuelve cero filas y rechaza escrituras | Fallo en cerrado en las dos capas |
| **D4** | **Jobs**: contrato obligatorio para todo trabajo encolado más una **lista cerrada de jobs de plataforma**, vigilada por un test de arquitectura. Se mantiene el estampado de la organización en el *payload* y los ganchos del *worker* | Un trabajo sin organización deja de ser un olvido silencioso: o declara que es de plataforma y figura en la lista, o falla |
| **D5** | **Inicio de sesión con una sola URL**: función `SECURITY DEFINER` acotada que devuelve solo el ID de la organización. Si un correo puede estar en dos organizaciones lo decide el ADR-003 | No expone ninguna tabla; un único punto de cruce, registrado y probado |
| **D6** | **Tablas de colas**: opción A (compartidas, con privilegios recortados, sin RLS); **poda diaria**; **retención de 7 días** en `failed_jobs` y `job_batches` | Solo configuración y una migración; probado en PE. Siete días cubren un fin de semana largo y una semana de diagnóstico |
| **D7** | **`failed_jobs.exception`**: se **sanea** (se eliminan los valores ligados y se trunca), se poda y se purga por organización. El *payload* **no se cifra**. Va al RAT | Los *payloads* solo llevan identificadores; el dato personal que queda en riesgo es el de la excepción, y se ataca en origen |
| **D8** | **Autovacuum de `jobs`**: valores iniciales conservadores, **a medir**; sin cifras inventadas | No hay medición todavía |
| **D9** | Caché con prefijo `o{id}:`; FK compuestas `(organization_id, id)`; el **test de catálogo de RLS** y el **ayudante de migración** nacen en el 0.7 y el 0.10 los reutiliza; el **registro de intentos de acceso cruzado se aplaza al 0.9** | Lo que protege el esquema tiene que existir antes de la primera tabla (0.8); el registro de intentos encaja con la auditoría transversal del 0.9 |
| **D10** | Los tests de aislamiento corren en el job de CI existente **«API (Pint, Larastan, Pest)»**, sin cambiar los checks requeridos. El E2E real usa **rutas registradas solo en el entorno `testing`**, con un test que lo comprueba | No se toca la protección de ramas del 0.6 (renombrar o añadir un check requerido la rompe sin avisar) |

## Decisión (detalle)

### 1. Reparto de responsabilidades: RLS es la barrera primaria

| Capa | Papel | Si falla |
|------|-------|----------|
| **RLS en PostgreSQL** | **Barrera primaria.** Cubre Eloquent, `DB::table()`, SQL nativo, informes y una consola en producción | Fuga: `sev:crítica` |
| **Scope global de Eloquent** | **Segunda barrera** y ergonomía: añade el predicado indexado, rellena `organization_id` al crear, impide cambiarlo, da semántica 404 | Sin fuga (RLS sigue): consultas peores y errores confusos |
| **Claves foráneas compuestas** | Impiden referenciar una fila de otra organización (RLS **no** protege la integridad referencial) | Referencias cruzadas |
| **Tests de catálogo, de roles y de arquitectura** | Impiden que una tabla, un modelo, un job o una conexión nuevos se salten el sistema | Erosión silenciosa tabla a tabla |

Se sigue PE ADR-033 §1 y se rechaza la formulación «RLS como red de seguridad del scope».

### 2. Roles de PostgreSQL (D1)

| Rol | Uso | Atributos y privilegios |
|-----|-----|-------------------------|
| `horarios_owner` | Propietario del esquema. **Solo migraciones** | `LOGIN`, sin `SUPERUSER`, sin `BYPASSRLS`; sujeto a sus políticas por `FORCE` |
| `horarios_app` | **Runtime de la API y del *worker*, y toda la suite de tests** | `LOGIN`, sin `SUPERUSER`, sin `BYPASSRLS`, sin `CREATEROLE`/`CREATEDB`. Solo `SELECT, INSERT, UPDATE, DELETE` (nunca `TRUNCATE`, que se salta RLS, ni `REFERENCES` ni `TRIGGER`). Sin `TEMPORARY` |
| `horarios_platform` | **Solo comandos artisan, tareas programadas y la lista cerrada de jobs de plataforma (§7.2)**: poda de colas, listado de organizaciones activas, propietario de la función de §6.2 y, en el 1.6, el backoffice (D-37: *break-glass* auditado) | `BYPASSRLS`. Credenciales y conexión propias (`pgsql_platform`). **Nunca en una petición HTTP**: además del test de arquitectura, la resolución de la conexión `pgsql_platform` lanza una excepción si el proceso está atendiendo una petición |

- Los roles, el esquema `app` y la función de §3 los crea un **script de inicialización** de PostgreSQL, el mismo en `compose.yaml` y en el CI (y en el 0.12, en Quadlet). El usuario de arranque de la imagen (superusuario) solo lo ejecuta; ningún proceso de la aplicación tiene sus credenciales.
- Privilegios por defecto (`ALTER DEFAULT PRIVILEGES FOR ROLE horarios_owner`) sobre tablas **y secuencias**; todo `REVOKE` posterior incluye la secuencia y tiene su test (PE ADR-047 §4.4).
- **En producción**, las migraciones corren en una unidad de un solo uso con el secreto de `horarios_owner`; los contenedores `api` y `worker` no lo reciben (detalle en el 0.12).
- El acceso entre organizaciones es **un rol y una conexión distintos**, nunca una bandera en una variable (PE ADR-033 §5).

### 3. Variable por transacción, función y política (D2, D3)

La variable `app.organization_id` se fija **dentro de una transacción** y **con parámetro ligado**. `SET LOCAL` no admite *bind*; `set_config` con tercer argumento `true` es su equivalente exacto y sí lo admite:

```sql
select set_config('app.organization_id', ?, true)   -- = SET LOCAL; muere con la transacción
```

Fuera de una transacción, `set_config(…, true)` no tiene efecto útil (dura lo que la sentencia). Por eso **toda consulta de negocio corre dentro de una transacción abierta por el punto de entrada** (§6).

Función auxiliar en el esquema `app`:

```sql
CREATE FUNCTION app.current_organization_id() RETURNS bigint
    LANGUAGE sql STABLE PARALLEL SAFE
AS $$ SELECT nullif(current_setting('app.organization_id', true), '')::bigint $$;
```

`nullif(…, '')` hace que «nunca fijada», «fuera de la transacción» y «limpiada» den todas `NULL`.

Política, idéntica en toda tabla de organización:

```sql
ALTER TABLE <t> ENABLE ROW LEVEL SECURITY;
ALTER TABLE <t> FORCE  ROW LEVEL SECURITY;
CREATE POLICY organization_isolation ON <t>
    USING      (organization_id = app.current_organization_id())
    WITH CHECK (organization_id = app.current_organization_id());
```

Reglas no negociables:

- **`FORCE`** además de `ENABLE` (sin él, el propietario se salta la política).
- **`WITH CHECK`** además de `USING` (sin él se puede escribir en otra organización).
- **Sin contexto, cero filas y escrituras rechazadas** (D3): `organization_id = NULL` no es verdadero, así que la lectura no devuelve nada y `WITH CHECK` rechaza la escritura. Queda **prohibido** añadir `OR app.current_organization_id() IS NULL` o cualquier variante; el test de catálogo compara el predicado literal.
- `organization_id bigint NOT NULL DEFAULT app.current_organization_id()`: un `INSERT` nativo que olvide la columna también queda bien.
- La raíz (`organizations`) lleva su propia política `USING (id = app.current_organization_id())`; el alta y el listado de organizaciones van por `horarios_platform`.
- **Vistas**: siempre `WITH (security_invoker = true)` (una vista normal se ejecuta con los privilegios de su propietario y salta RLS). **Vistas materializadas** sobre datos de organización: prohibidas (no admiten RLS) salvo ADR.
- **Funciones `SECURITY DEFINER`**: prohibidas salvo las de un registro explícito (en el 0.7, solo la de §6.2), con `SET search_path` fijado.
- **Particiones** (D-24 deja tablas preparadas para particionar): cada partición lleva también `ENABLE`, `FORCE` y la política, o `horarios_app` no tiene privilegios sobre ella. PE ADR-033 §5 afirma que la política del padre se propaga; no se ha verificado en PostgreSQL 19 para el acceso directo a una partición, así que se exige en las dos y el test de catálogo lo comprueba.

### 4. Claves foráneas compuestas (D9)

En toda tabla de organización: `UNIQUE (organization_id, id)` en el padre y `FOREIGN KEY (organization_id, <x>_id) REFERENCES <padre> (organization_id, id)` en el hijo (PE ADR-033 §6). La comprobación de una FK la hace el sistema saltándose RLS, así que sin esto una guardia de la organización A puede apuntar a un equipo de B. Coste: un índice único por tabla. El ADR-003 escribe todas las FK del núcleo con esta forma.

### 5. Ayudante de migración, scope global y modelo base (D9)

- **Ayudante de migración** (nace en el 0.7): crea una tabla de organización con `organization_id` y su `DEFAULT`, `UNIQUE (organization_id, id)`, `ENABLE`, `FORCE` y la política en un solo sitio. Las migraciones se ejecutan con la conexión de `horarios_owner`. El generador del 0.10 lo usa en su *stub*.
- Todo modelo de negocio extiende un modelo base de organización con un *trait* que aplica el scope global, rellena `organization_id` en `creating` desde el contexto y prohíbe cambiarlo en `updating`.
- `withoutGlobalScope(<scope de organización>)` y la conexión `pgsql_platform` quedan **prohibidos** en `app/Modules/**` salvo una lista de excepciones explícita; lo comprueba un test de arquitectura, no la revisión.
- Las tablas **compartidas** (catálogos: países, zonas horarias, festivos nacionales de Nager.Date; infraestructura del *framework*) se declaran en un registro de configuración (`config/organizations.php`, `shared_tables`). Una tabla es de organización por defecto; el test de catálogo falla si aparece una que no sea ni una cosa ni la otra.
- El nombre `organization_id` queda **reservado a la columna de propiedad**. Una referencia a una organización desde una tabla de plataforma se llama `affected_organization_id` (patrón de PE ADR-047 §4.2), para que los tests de catálogo no necesiten listas de exenciones.

### 6. Contexto de organización

#### 6.1 Servicio y operaciones

Un servicio único (`OrganizationContext`, nombre en la implementación), con estado inicial «sin organización»:

| Operación | Efecto |
|-----------|--------|
| `runFor(org, closure)` | Abre una transacción (o un *savepoint* si ya hay una), fija la variable con `set_config(…, true)` y el prefijo de caché (§8), ejecuta, y al salir **restaura explícitamente** el valor anterior de la variable y del prefijo, también si lanza. Confirma o revierte la transacción |
| `organizationId()` | Devuelve el ID o **lanza** `OrganizationContextMissing`; nunca `null` |

La restauración explícita al salir de `runFor()` es necesaria aunque el ámbito sea transaccional: un `SET LOCAL` dentro de un *savepoint* liberado sigue vigente hasta el final de la transacción exterior (caso de los tests, que corren dentro de la transacción de `RefreshDatabase`, y de un `runFor()` anidado).

#### 6.2 Resolución por contexto de ejecución

| Contexto | Cómo entra la organización |
|----------|---------------------------|
| **HTTP autenticado** | Middleware `ResolveOrganization`, justo después de iniciar la sesión y antes de cualquier acceso a datos de negocio: lee el `organization_id` guardado en la sesión al autenticar y **envuelve el resto de la petición en `runFor()`** (una transacción por petición). Dentro, **reverifica** que el usuario sigue existiendo y activo en esa organización (la propia consulta va bajo RLS); discrepancia → sesión invalidada, 401 y evento de seguridad (D-34). El `organization_id` **nunca** viene del cliente (ni ruta, ni cabecera, ni formulario) |
| **HTTP sin autenticar** (`/api/health`, inicio de sesión, *callback* OIDC) | Sin contexto. Para encontrar la organización al iniciar sesión (D5), `horarios_app` solo tiene `EXECUTE` sobre una función `SECURITY DEFINER` propiedad de `horarios_platform`, con `search_path` fijo, que recibe el correo normalizado (o el `tid` de Entra) y devuelve **solo el ID de la organización**. No devuelve si el usuario existe ni ningún otro dato. Si un correo puede pertenecer a dos organizaciones (y entonces la función devuelve varias y la interfaz pide elegir) lo decide el ADR-003 |
| **Recurso de otra organización** | 404, nunca 403 (no revela su existencia). **El registro del intento se aplaza al 0.9** (auditoría transversal) |
| **Respuestas en *streaming*** | Se ejecutan después del middleware, fuera de la transacción: sin contexto, fallan en cerrado. Las exportaciones van a la cola (INV-012) |
| **Jobs, listeners en cola, correos y notificaciones en cola** | §7 |
| **Planificador** | No procesa datos de organización en línea: obtiene los IDs de organizaciones activas por `horarios_platform` y **despacha un job por organización** (INV-012). Las tareas de plataforma (poda de colas) corren sin contexto |
| **Comandos artisan** | Sin contexto por defecto. Un comando que toque datos de negocio usa un *trait* que exige `--organization=<public_id>` o itera con `runFor()`; sin él, Eloquent lanza `OrganizationContextMissing` y el SQL nativo devuelve cero filas. `tinker` sin contexto no ve nada |
| **Seeders** (`REQ-SEED`) | Como los comandos: generan por organización con `runFor()` |
| **Tests** | Ayudante `inOrganization($org, fn)` sobre `runFor()`; el `TestCase` base comprueba en `tearDown` que el contexto queda limpio y falla si no |

### 7. Colas: jobs, *payload*, *worker* y tablas

**7.1 La organización viaja en el *payload*, estampada por el *framework*.** `Queue::createPayloadUsing()` añade `organization_id` (el interno, o `null` sin contexto) en el primer nivel del *payload* de **todo** trabajo encolado: jobs propios, listeners en cola, `Mailable` y notificaciones en cola.

**7.2 Contrato obligatorio y lista cerrada de jobs de plataforma (D4).**

- Todo trabajo encolado es **de organización** salvo que figure en la **lista cerrada de jobs de plataforma** (`config/organizations.php`, `platform_jobs`). Las clases propias que implementan `ShouldQueue` declaran su categoría con una interfaz de marca (de organización o de plataforma); un test de arquitectura falla si una clase no la declara, o si declara «plataforma» y no está en la lista (o al revés).
- Al tomar un trabajo, el gancho del *worker* aplica el contrato: **de organización con `organization_id = null` → el trabajo falla sin ejecutarse** (fallo en cerrado). Esto cubre también los correos, notificaciones y listeners en cola, que no son clases propias: si se encolan sin contexto, fallan.
- Los jobs de plataforma corren **sin contexto** y son los únicos trabajos que pueden usar `pgsql_platform`.

**7.3 Gancho del *worker*: una transacción por job (D2).** El plan dice «middleware de job que fije la organización». Se implementa con un gancho global del *worker*, no con `middleware()` en cada clase, porque los correos, notificaciones y listeners en cola no son clases donde declararlo:

- Al empezar el trabajo (`JobProcessing`): comprueba el contrato de 7.2 y, si es de organización, entra en `runFor()` con la organización del *payload* (abre la transacción y fija la variable).
- Al terminar bien (`JobProcessed`): confirma. Al fallar (`JobExceptionOccurred`, `JobFailed`): **revierte**, de modo que un job que falla a medias no deja escrituras parciales.
- `Queue::looping()`: antes de tomar el siguiente trabajo comprueba que no queda contexto ni transacción abierta; si queda, **aborta el *worker*** (Quadlet lo reinicia). Mejor un *worker* caído que un job leyendo la organización anterior.
- El orden exacto de los eventos frente al borrado o la liberación del trabajo en `jobs` y la inserción en `failed_jobs` se fija al implementar y lo verifica T-05. Si los eventos no permiten envolver la ejecución con limpieza garantizada, se evalúa la tubería global del *dispatcher* (`Bus::pipeThrough`) como mecanismo, sin cambiar el comportamiento descrito.

**7.4 Contenido del *payload*.** Solo identificadores y valores simples (skill `colas-y-workers`, regla 4). **El *payload* no se cifra** (D7): no debe haber nada personal que cifrar. Un trabajo que necesite un secreto (la URL de un Workflow de Teams, D-33) lleva el ID del equipo y lee el secreto cifrado en `handle()`. Para `NOTIF` (1.16), el job lleva el ID de la notificación y construye el mensaje en `handle()`. Lotes (`Bus::batch`): sin *callbacks* que capturen modelos o datos, porque se serializan en `job_batches.options`.

**7.5 Tablas `jobs`, `job_batches` y `failed_jobs` (D6).** Son tablas del *framework* sin `organization_id` y **sin RLS**: el *worker* toma trabajos de cualquier organización antes de saber de cuál son.

| Tabla | Privilegios de `horarios_app` | Motivo |
|-------|------------------------------|--------|
| `jobs` | `SELECT, INSERT, UPDATE, DELETE` (sin `TRUNCATE`) | La API encola y el *worker* reserva y borra |
| `job_batches` | `SELECT, INSERT, UPDATE, DELETE` | El *worker* actualiza los contadores del lote |
| `failed_jobs` | **Solo `INSERT`** (y `USAGE` de su secuencia) | El *worker* registra el fallo; leer, reintentar y podar es tarea de `horarios_platform`. Mismo endurecimiento que PE tras su fallo 6 del 0.7 |

- Con el *driver* `database` y una transacción por petición, el trabajo encolado durante la petición se confirma con ella: si la petición revierte, el trabajo no existe. Es el comportamiento deseado.
- Las tres tablas van al registro de tablas compartidas (§5) en la categoría «infraestructura del *framework*», con la excepción de convenciones de tipos (`varchar`, enteros como instantes) que ya documentó PE ADR-056 (AR-04).
- Colas con nombres **compartidos**; no hay una cola por organización.

**7.6 Saneado de `failed_jobs.exception` (D7).** Laravel guarda el texto completo de la excepción, y una `QueryException` incluye los valores ligados de la consulta (datos personales posibles). El registro de fallos pasa por un proveedor propio que envuelve al de Laravel (sin dependencia nueva) y, antes de insertar: sustituye los valores ligados por marcadores, conserva la clase, el SQL sin valores y la traza, y **trunca** el resultado a una longitud máxima (cifra a fijar al implementar). El saneado tiene test (T-12).

**7.7 Poda diaria (D6).** El planificador ejecuta a diario, como tarea de plataforma con `pgsql_platform`, `queue:prune-failed --hours=168` y `queue:prune-batches --hours=168 --unfinished=168 --cancelled=168` (**7 días**). Como `failed_jobs` solo admite `INSERT` para `horarios_app`, la poda, `queue:failed` y `queue:retry` corren con el proveedor de fallos apuntando a `pgsql_platform` (configuración sobrescrita para esos comandos o comando propio; se decide al implementar). La **purga de una organización** borra sus filas de `jobs` y `failed_jobs` por igualdad exacta del `organization_id` del primer nivel del *payload*, nunca por subcadena (PE ADR-077 §5.3).

**7.8 Autovacuum de `jobs` (D8).** `jobs` tiene muchas altas y bajas; las tuplas muertas hinchan el índice de `queue` y ralentizan la reserva (`FOR UPDATE SKIP LOCKED`). Se ajusta **solo en esta tabla** (skill `postgres-rendimiento`: nunca global), con una migración sobre `autovacuum_vacuum_scale_factor`, `autovacuum_vacuum_threshold` y sus equivalentes de `analyze`. **Valores: [A MEDIR].** Hasta medir, la tabla se queda con los valores globales de PostgreSQL y se vigila `pg_stat_user_tables.n_dead_tup` y `last_autovacuum` de `jobs`. Las cifras se fijan con la carga de 3.000 personas (`REQ-SEED`, D-24) y se escriben en ese paso con la medición que las justifica.

### 8. Redis (D9)

| Recurso | Segregación |
|---------|-------------|
| Caché | Prefijo `o{organization_id}:` tras el prefijo global `horarios` (D-28), fijado por `runFor()` y restaurado al salir. Como el almacén guarda su prefijo al resolverse, al cambiar de organización se llama a `Cache::forgetDriver()`. Sin contexto, prefijo `platform:`, que ningún código de módulo usa para datos de negocio |
| Bloqueos (`Cache::lock`, `ShouldBeUnique`) | Heredan el prefijo de la organización en curso |
| Limitación de tasa | La clave incluye la organización (o el identificador previo a autenticar, en el inicio de sesión) |
| Sesiones | Fuera de este ADR (paso 1.2). Son previas a la organización y no se mezclan con la caché de organización |

Las escrituras en Redis no son transaccionales con PostgreSQL: una petición que revierte puede dejar una entrada de caché. Es aceptable porque la caché se puede reconstruir (§7.1 del plan, ISO 22301) y nunca es fuente de verdad.

### 9. Tests de aislamiento sobre PostgreSQL real (D1, D10)

**Condiciones de ejecución**

- PostgreSQL 19 real (D-43), base `horarios_test`, con las **migraciones como `horarios_owner`** y **toda la suite como `horarios_app`** (D1). Nunca como superusuario.
- Los tests de caché usan el almacén `redis` y los de colas el *driver* `database` con un *worker* real en el proceso, sobrescribiendo para esos tests el `array` y el `sync` de `phpunit.xml`.
- Corren en el job existente **«API (Pint, Larastan, Pest)»** de `ci-api.yml`; no se añade ni se renombra ningún check requerido (D10).
- **El test de catálogo de RLS (T-10) y el ayudante de migración nacen en el 0.7**; el 0.10 los reutiliza en el generador. Mientras no exista ninguna tabla de negocio (el 0.7 va antes que el 0.8), la batería usa una tabla de sonda creada **con el ayudante**; en el 0.8 se reapunta a `branches` y la sonda desaparece.
- **E2E real**: las rutas de sonda que necesita se registran **solo en el entorno `testing`**; un test comprueba que en cualquier otro entorno no existen (T-18).
- Cada test cita `INV-001` (y `INV-012` los de colas). **Cada uno se demuestra en rojo una vez**, con el sabotaje indicado, en el PR que lo introduce (norma del 0.6: un control no probado no cuenta).

| # | Qué prueba | Sabotaje que debe ponerlo en rojo |
|---|-----------|------------------------------------|
| T-01 | Autenticado en A, ningún *endpoint* devuelve, cuenta ni modifica datos de B; el `public_id` de B da **404** | Quitar el scope **y** la política |
| T-02 | SQL nativo (`DB::select`) en contexto A devuelve solo filas de A | `DROP POLICY` o quitar `ENABLE` |
| T-03 | `INSERT` con `organization_id` de B y `UPDATE` que mueve una fila a B, en contexto A → error | Quitar `WITH CHECK` |
| T-04 | Sin contexto: Eloquent → `OrganizationContextMissing`; SQL nativo → 0 filas; `INSERT` nativo → rechazado | Añadir `OR … IS NULL`; que `organizationId()` devuelva `null` |
| T-05 | Un *worker* procesa un job de A y luego uno de B: cada uno ve solo lo suyo; el contexto y la transacción quedan limpios entre ambos y al terminar; **un job que lanza revierte sus escrituras** y deja el contexto limpio | Quitar la reversión o la limpieza del gancho |
| T-06 | El *payload* de un job, un listener en cola, un correo y una notificación encolados en A lleva `organization_id = A` en el primer nivel | Quitar `createPayloadUsing` |
| T-07 | Un trabajo de organización encolado sin contexto **falla sin ejecutarse**; uno de la lista de plataforma se ejecuta sin contexto | Ejecutar los trabajos con `organization_id = null` |
| T-08 | Contexto o transacción abiertos antes de tomar el siguiente trabajo → el *worker* se detiene | Quitar el `looping()` |
| T-09 | Misma clave de caché en A y en B → valores distintos (almacén `redis`) | Quitar `forgetDriver()` o el prefijo |
| T-10 | **Catálogo de RLS**: toda tabla de `public` tiene `organization_id` + `ENABLE` + `FORCE` + política con el predicado exacto en `USING` y `WITH CHECK`, o está en el registro de compartidas; particiones incluidas; toda vista con `security_invoker`; ninguna función `SECURITY DEFINER` fuera del registro | Crear una tabla de sonda sin RLS, o una vista sin `security_invoker` |
| T-11 | FK compuesta: hijo de A apuntando a padre de B → rechazado | FK simple |
| T-12 | **Roles y colas**: el usuario de la conexión no es superusuario ni tiene `BYPASSRLS`, no es propietario de ninguna tabla y no tiene `TRUNCATE`; `horarios_app` no puede `SELECT`, `UPDATE` ni `DELETE` en `failed_jobs` pero sí `INSERT`; la `exception` guardada de una `QueryException` no contiene los valores ligados y respeta la longitud máxima | Conectar como `horarios` o `horarios_owner`; `GRANT SELECT ON failed_jobs`; quitar el saneado |
| T-13 | **Planificador**: existen las tareas diarias de poda con 168 horas; una tarea por organización despacha un job por organización activa | Quitar una tarea o cambiar las horas |
| T-14 | **Consola**: un comando que lee datos de negocio sin contexto falla | Fijar un contexto por defecto |
| T-15 | **Ámbito transaccional**: tras confirmar la transacción de `runFor()`, la misma conexión ya no ve el contexto; un `runFor()` anidado (B dentro de A) restaura A al salir | Fijar la variable con ámbito de sesión; quitar la restauración explícita |
| T-16 | **Conexión de plataforma**: usar `pgsql_platform` mientras se atiende una petición HTTP lanza una excepción | Quitar la guarda |
| T-17 | **Código**: todo modelo de módulo extiende el modelo base; `withoutGlobalScope` y `pgsql_platform` no aparecen fuera de su lista; toda clase `ShouldQueue` declara su categoría y la de plataforma está en `platform_jobs` | Añadir un uso o un job sin categoría en un módulo de `tests/Fixtures` |
| T-18 | Las rutas de sonda del E2E solo existen en el entorno `testing` | Registrarlas sin condición |

T-10, T-12 y T-17 son los que protegen a tres años: los demás prueban el código de hoy; estos impiden que el sistema se degrade con cada módulo nuevo sin que nadie lo note.

### 10. Texto de la excepción para `ARCHITECTURE.md` y el RAT

`ARCHITECTURE.md` y `PRIVACY.md` no existen todavía (paso 0.11). Este es el texto que deben recoger:

> **Excepción al aislamiento por RLS: tablas de colas.** `jobs`, `job_batches` y `failed_jobs` (*driver* `database`, D-28) no llevan `organization_id` ni RLS, porque el *worker* toma trabajos de cualquier organización antes de conocerla. Compensaciones: (1) el *payload* lleva solo identificadores y el `organization_id` en su primer nivel; no se cifra; (2) todo trabajo es de organización salvo una lista cerrada de trabajos de plataforma, y uno de organización sin `organization_id` falla sin ejecutarse; (3) el *worker* ejecuta cada trabajo en una transacción con la organización fijada, revierte si falla y se detiene si encuentra contexto residual; (4) el rol de runtime solo puede insertar en `failed_jobs`; leerla, reintentar y podar es tarea del rol de plataforma; (5) el texto de la excepción se sanea (sin valores ligados, truncado) antes de guardarse; (6) `failed_jobs` y los lotes se podan a diario con una retención de 7 días. **Riesgo residual aceptado**: código que corra con el rol de runtime puede leer o borrar trabajos **pendientes** de otra organización (identificadores) y lotes en curso.
>
> **RAT**: tratamiento «Ejecución diferida de tareas». Categorías: identificadores internos de personas y organizaciones; de forma residual, datos personales que el saneado no elimine del texto de una excepción (`failed_jobs.exception`). Finalidad: ejecución asíncrona (INV-012). Acceso: rol de plataforma. Conservación: hasta su ejecución (`jobs`) y 7 días (`failed_jobs`, `job_batches`). Se incluye en la purga de una organización por igualdad exacta del `organization_id` del *payload*.

## Motivo

- **Asimetría del coste del error.** Una fuga entre organizaciones expone cuadrantes, ausencias y datos de personal de otra empresa: `sev:crítica` y notificable. El coste de este diseño es de días de implementación y un predicado indexado por consulta.
- **RLS es la única capa que no se olvida**: cubre el SQL nativo, los informes, un script de importación y una consola a las tres de la mañana.
- **Roles separados y tests de catálogo** no dependen de recordar nada, que es lo que necesita un equipo pequeño durante tres años. El estado actual (superusuario en la conexión) es la prueba: sin T-12, todo el sistema estaría desactivado sin síntomas.
- **El ámbito transaccional (D2)** elimina por construcción la fuga por conexión reutilizada, que en el ámbito de sesión dependía de limpiar bien en cada camino.
- **El contrato de jobs (D4)** convierte el olvido de la organización en un fallo visible, también para correos y notificaciones en cola.
- **Se adapta un diseño probado** (PE ADR-033) en lugar de una librería: `stancl/tenancy` y `spatie/laravel-multitenancy` no implementan RLS, ni fallo en cerrado, ni verificación de esquema.

## Consecuencias

**A favor**

- INV-001 deja de depender de la disciplina en su mayor parte; una tabla, un modelo, un job o una conexión que se salten el sistema rompen el *build*, no producción.
- El hallazgo del `db-reviewer` del 0.4 queda resuelto con una excepción explícita, acotada y probada (T-12, T-13).
- Con D2, **PgBouncer en modo *transaction* deja de estar vetado por este mecanismo** (el valor no sobrevive a la transacción). Adoptarlo sigue exigiendo evaluar otras funciones que dependen de la sesión (sentencias preparadas, bloqueos consultivos). **FrankenPHP en modo *worker*** tampoco queda vetado por la variable, pero el contexto en memoria de PHP (`OrganizationContext`, prefijo de caché) persistiría entre peticiones: adoptarlo exige un ADR que cubra ese estado.

**En contra, y se asume**

- Cada tabla de organización suma `UNIQUE (organization_id, id)`, una política y FK compuestas. El sobrecoste de RLS se **mide** con la carga de 3.000 personas (D-24).
- **Cambios de implementación del 0.7** (no los hace este ADR):
  - `compose.yaml`: script de inicialización que crea los tres roles, el esquema `app` y la función; la API y el *worker* con `horarios_app`; las migraciones con `horarios_owner`; credenciales de `horarios_platform` para comandos y planificador.
  - `ci-api.yml` (y `ci-e2e-real.yml`): el mismo script de roles, servicio de **Redis** para T-09, y la suite como `horarios_app`; sin cambiar el nombre del job ni los checks requeridos.
  - `phpunit.xml`: hoy fuerza `CACHE_STORE=array` y `QUEUE_CONNECTION=sync`; los tests de caché y colas deben poder usar `redis` y `database`, y la conexión debe ser la de `horarios_app`.
  - `SYSADMIN.md`: roles, secretos, script de inicialización y su aplicación a mano sobre un volumen existente; resuelve también el problema abierto de crear `horarios_test` a mano.
- La suite exige PostgreSQL y, para T-05 a T-09, Redis y un *worker* real. Más lenta.
- Las migraciones con relleno de datos deben fijar el contexto (por `FORCE`).
- `failed_jobs` puede contener datos personales residuales y entra en el RAT y en la purga por organización.

**Riesgos de D2 (decisión del usuario contra la recomendación del `architect`)**

El `architect` recomendaba el ámbito de sesión (como PE). Riesgos de la opción elegida, con su mitigación:

| Riesgo | Mitigación |
|--------|-----------|
| **Transacción abierta durante toda la petición y todo el job**: bloqueos y conexión retenidos más tiempo; un job que llama a un servicio externo (SMTP, Teams, Nager.Date) mantiene la transacción abierta durante la llamada | Tiempos de espera cortos en servicios externos (skill `colas-y-workers`, regla 9); `idle_in_transaction_session_timeout` y `statement_timeout` para `horarios_app` con valores **[A MEDIR]**; los jobs largos parten el trabajo en lotes, cada uno con su `runFor()` |
| **Fuera de la transacción el contexto «desaparece»** (respuestas en *streaming*, *callbacks* de `terminating`, código tras confirmar): las consultas devuelven cero filas y es difícil de depurar | Falla en cerrado (no es una fuga); Eloquent lanza `OrganizationContextMissing`, que sí es explícito; T-15 |
| **`DB::transaction` dentro de la petición pasa a ser un *savepoint***: un `commit` interno no confirma nada hasta el final de la petición | Documentado en la skill de aislamiento al alinearla; los efectos externos que deben ocurrir solo tras confirmar se encolan (con el *driver* `database`, el trabajo se confirma con la petición) |
| **`SET LOCAL` persiste tras liberar un *savepoint*** | Restauración explícita al salir de `runFor()` (§6.1); T-15 |
| Desviación respecto a PE: menos experiencia acumulada | La batería T-01 a T-18 se demuestra en rojo una vez |

**Reversibilidad**

- Políticas, roles, scope, middleware, contexto, ámbito de la variable, prefijo de caché, contrato de jobs y privilegios de las tablas de colas: **muy reversibles** (una migración y unos pocos ficheros). Pasar de transacción a sesión, si D2 da problemas, cambia `runFor()` y el gancho del *worker*, no el esquema.
- `organization_id` en cada tabla y FK compuestas: **poco reversibles** una vez escrito el núcleo (0.8). Por eso se deciden ahora.
- D5 condiciona la unicidad del correo en el ADR-003: **poco reversible** una vez haya usuarios reales.

## Hallazgo fuera del ámbito de este ADR

Las skills `aislamiento-organizacion` («Scope global más RLS como segunda barrera») y `postgres-rendimiento` («RLS es la segunda barrera, no la primera») llaman a la RLS «segunda barrera», en contradicción con §1 de este ADR. Discrepancia entre documentación (`sev:media`): si el ADR se acepta, hay que alinear las dos skills, y añadir a la de aislamiento el ámbito transaccional (D2) y el contrato de jobs (D4).

## Alternativas descartadas

- **Ámbito de sesión** (`set_config(…, false)`), recomendado por el `architect` y usado en PE: descartado por el usuario (D2). Exigía limpiar en cada camino y vetaba PgBouncer en modo *transaction* y FrankenPHP en modo *worker*.
- **Rol de plataforma en el 1.6**: la poda, el listado de organizaciones y la función de inicio de sesión lo necesitan ya (D1).
- **Solo la batería de aislamiento como `horarios_app`** y el resto de la suite como superusuario: el resto no detectaría un contexto olvidado (D1).
- **Tabla global de identificadores de inicio de sesión** legible por el runtime, o **código de organización en el formulario**: más superficie que la función acotada, o peor experiencia sin resolver el *callback* de Entra (D5).
- **Rol y conexión de colas propios** (`horarios_queue`): un rol, un secreto y una conexión más para proteger *payloads* que solo llevan identificadores (D6).
- **`organization_id` y RLS en `jobs`**: el *worker* no puede reservar trabajos sin conocer antes la organización; obligaría a ejecutarlo con `BYPASSRLS`, lo que desactiva RLS para el código de los jobs.
- **Cifrar el *payload* de los trabajos** (`ShouldBeEncrypted`) como medida general: los *payloads* solo llevan identificadores; el dato personal en riesgo está en la excepción, que se sanea (D7).
- **Retención de 72 horas o de 30 días**: la primera puede perder un fallo de fin de semana; la segunda cuadruplica el tiempo con datos residuales en una tabla sin RLS (D6).
- **Librería de terceros** (`stancl/tenancy`, `spatie/laravel-multitenancy`): no cubren RLS, ni fallo en cerrado, ni verificación de esquema.
- **Solo scope de Eloquent** o **solo RLS**: el primero no cubre SQL nativo ni la consola; el segundo no rellena `organization_id`, no da semántica 404 y empeora los planes.
- **Bandera de «modo plataforma» en una variable** en lugar de un rol con `BYPASSRLS`: cualquier ruta de código podría activarla.
- **Middleware de job por clase** como único mecanismo: no alcanza a correos, notificaciones ni listeners en cola (§7.3).
- **`Context` de Laravel** para transportar la organización: no se ha verificado en Laravel 13 cómo se limpia entre trabajos en un *worker* de larga vida; `createPayloadUsing` es explícito y está probado en PE.
- **Una cola por organización**: no aísla nada que no aísle el *payload* y multiplica la configuración de *workers*.
- **Base de datos o esquema por organización**: descartado por D-02.

## Enmiendas

Las ADR son inmutables; los cambios posteriores se registran aquí con fecha y no alteran el texto de arriba.

### Enmienda de 2026-12-02 (revisión del tramo 2 del paso 0.7; decisiones DEC-25 y DEC-26 de la especificación)

- **§4 y §5 · FK de `organization_id` a la raíz (DEC-25, decisión del usuario)**: `organization_id` de toda tabla de organización lleva una clave foránea a la tabla raíz de organizaciones con `ON DELETE RESTRICT`. El ayudante de migración recibe la raíz como parámetro (`OrganizationSchema::create($table, $rootTable, $columns)`); la raíz se crea antes que las hijas. Motivo: sin ella, un contexto inexistente escribe filas huérfanas y borrar una organización con datos no falla. La comprobación de una FK salta RLS, por lo que la raíz no necesita política adicional. El coste es una FK y su índice (`UNIQUE (organization_id, id)` ya existe) por tabla.
- **§4 · índice del lado hijo**: el ayudante `foreign()` crea también el índice `(organization_id, <columna>)` en la tabla hija (PostgreSQL no lo crea solo; sin él, borrar o actualizar el padre recorre la hija entera); se puede omitir solo si otro índice ya empieza por esas columnas, y el test de catálogo lo exige.
- **§8 · prefijo de caché por operación (DEC-26)**: el efecto que fija este ADR (prefijo `o{id}:` con contexto, `platform:` sin él, también para bloqueos) se mantiene; cambia el mecanismo. En lugar de descartar los almacenes resueltos con `Cache::forgetDriver()` al cambiar de organización, los almacenes `redis` y `database` resuelven el prefijo en **cada operación** desde el contexto vigente, de modo que un repositorio retenido por un servicio (limitador de tasa, inyección en constructor) no usa un prefijo obsoleto. Solo estos dos drivers están admitidos; la aplicación no arranca con otro (salvo `array` en `testing`).
- **§5 · modelo base**: las operaciones sobre una instancia cargada (`save`, `update`, `delete`, `increment`, `fresh`, `refresh`) no pasan por el scope global; el modelo base comprueba el `organization_id` original contra el contexto en `updating`/`deleting` y añade el predicado de organización a todas sus consultas (`newModelQuery()`). `id` y `organization_id` quedan en `$hidden`. La regla T-17 se amplía a todo `app/` salvo `app/Support` y prohíbe, además de `withoutGlobalScope(s)` y `pgsql_platform`, `newQueryWithoutScope(s)`, `DB::table/select/statement/unprepared`, las consultas `*Raw` y `pgsql_owner`, con lista blanca explícita.
