# ADR-003 · Modelo de datos núcleo: tablas, privilegios explícitos, cuarto rol, estados de organización y auditoría particionada

- **Estado**: ACEPTADA (2026-12-05, por el usuario). Las decisiones de producto y de esquema que formaliza ya están aprobadas en la especificación `docs/specs/0.8-modelo-datos-nucleo.md` (APROBADA el 2026-12-05; DEC-46 a DEC-90) y en el plan (D-48, D-49, D-50). Tres hallazgos de la primera redacción de este ADR los decidió el usuario el 2026-12-05 y se registran en la spec como **DEC-88** (privilegios de funciones explícitos, §7.7), **DEC-89** (el disparador de archivada exime a `horarios_owner`; enmienda DEC-77, §10) y **DEC-90** (unicidades parciales sobre filas no dadas de baja en `branches.code` y `roles.name`, §6). Lo que este ADR añade por su cuenta sin decisión expresa está marcado como **[añadido por el ADR]**.
- **Correcciones previas a la mezcla** (2026-12-05, revisión de `doc-reviewer`; solo redacción y precisiones, ninguna decisión cambia): privilegios de `horarios_platform` sobre la secuencia de `module_subscriptions` (§7.3); exclusión no impuesta por la base de datos de las archivadas en la sincronización y enumeración con consulta propia (§11); alcance del disparador de roles de sistema a `INSERT` y a `UPDATE` que fije `system_key` (§11); autoconcesión del propietario en la prueba de `pg_default_acl` (§7.8); pendiente P-07.
- **Paso**: 0.8 · Modelo de datos núcleo (paso crítico).
- **Sigue el patrón de**: PE ADR-029 (identificadores públicos y convenciones de tipos), PE ADR-034 (persona y usuario separados; esquema de permisos completo antes del resolutor), PE ADR-044 (vocabulario cerrado de ámbitos y `applicable_scopes`) y PE ADR-045 (módulos por organización; escritor único impuesto por privilegios). **Se aparta de ellos** donde se indica en § «Relación con plataforma-educativa».
- **Formaliza**: D-48 (DEC-25 y DEC-26 del 0.7), D-49 (correo único) y D-50 (cuarto rol).
- **Modifica, sin sustituir**: D-45 / ADR-002 D1 («tres roles» pasa a cuatro, por D-50) y ADR-002 §9 (la sonda del 0.7 no desaparece, DEC-74). **Precisa** ADR-002 §6.2 (qué revela la función de inicio de sesión, R-04). ADR-002 sigue vigente en todo lo demás.
- **Afecta a**: INV-001, INV-003, INV-004, INV-008, INV-011, INV-015; pasos 0.9 (auditoría), 0.10 (generador), 0.12 (cuarto rol en Quadlet), 1.1 (`CORE`), 1.2 (función de inicio de sesión), 1.4 (Entra), 1.5 (`PERM`), 1.6 (backoffice y estados), 1.9 (ancla `equipo`), 1.18 (purga y anonimización), 1.19 (carga de 3.000 personas).

## Contexto

El 0.7 construyó el **mecanismo** de aislamiento (ADR-002) sobre una raíz de sonda (`probe_organizations`). El 0.8 crea las tablas reales del núcleo y fija decisiones que son **poco reversibles con usuarios reales dentro**: unicidad del correo, forma de las FK, quién puede leer la raíz, cómo se protege la auditoría y qué hace el esquema con una organización archivada.

Hechos del repositorio que condicionan este ADR (leídos el 2026-12-05 en la rama `docs/spec-0-8-modelo-datos-nucleo`):

1. `App\Support\Database\OrganizationSchema` tiene `create()`, `createRoot()`, `foreign()` y `enableRls()`. `create()` no añade `public_id`; `foreign()` crea la FK compuesta **sin acción explícita** (`NO ACTION`), siempre `NOT NULL`, con su índice hijo.
2. `infra/postgres/init-roles.sh` concede por **`ALTER DEFAULT PRIVILEGES FOR ROLE horarios_owner`** `SELECT, INSERT, UPDATE, DELETE` sobre toda tabla nueva y `USAGE, SELECT` sobre toda secuencia nueva **a `horarios_app` y a `horarios_platform`**. Los privilegios de plataforma sobre las colas salen de esos valores por defecto; la migración `2026_12_04_000001` solo los recorta. El script **no concede `EXECUTE` explícito** sobre `app.current_organization_id()`: los roles lo tienen porque PostgreSQL concede `EXECUTE` a `PUBLIC` al crear una función.
3. `OrganizationContext::runFor()` fija el contexto **en la conexión por defecto** (`$app['db']->connection()`).
4. `PlatformConnectionGuard` veta `pgsql_platform` en HTTP y durante un trabajo de organización; está escrita para una sola conexión (`CONNECTION = 'pgsql_platform'`).
5. `tests/Feature/Core/ArchitectureTest.php` (T-17, REQ-CORE-055) ya detecta `newEloquentBuilder` **y** `#[UseEloquentBuilder]` (patrón `/newEloquentBuilder|UseEloquentBuilder/`, con caso de prueba del atributo).
6. `config/organizations.php`: `shared_tables` con `migrations`, `jobs`, `job_batches` y `failed_jobs`; `security_definer_functions` y `platform_jobs` vacíos.

Vocabulario: el de ADR-002 (organización, contexto, tabla de organización). **Catálogo** = tabla compartida de plataforma, sin `organization_id` ni RLS, de solo lectura para la aplicación.

## Decisión

### 1. Tablas del núcleo y su propietario lógico (DEC-65, DEC-74)

El esquema detallado (columnas, `CHECK`, índices y privilegios por tabla) es el de la especificación §5.1 y no se repite aquí. Este ADR fija su clasificación, que es lo estructural:

| Clase | Tablas | Creación | Módulo propietario (DEC-65) |
|-------|--------|----------|-----------------------------|
| Raíz (`shared_tables`: `raiz`) | `organizations` | `createRoot()`, política `id = app.current_organization_id()` | `CORE` |
| De organización | `branches`, `people`, `module_subscriptions` | `create(<t>, 'organizations', …)` | `CORE` |
| De organización | `users`, `user_identities` | ídem | `AUTH` |
| De organización | `roles`, `role_permissions`, `role_assignments` | ídem | `PERM` |
| De organización, particionada | `audit_logs` | `createPartitioned()` + `partition()` (§10) | `CORE` |
| Catálogo (`shared_tables`: `catalogo`) | `modules` | sin ayudante; sin RLS | `CORE` |
| Catálogo (`shared_tables`: `catalogo`) | `permissions`, `role_templates`, `role_template_permissions` | sin ayudante; sin RLS | `PERM` |

- Migraciones en `apps/api/database/migrations`, con una cabecera que nombra el módulo propietario; **sin modelos Eloquent ni módulos** en el 0.8. El 1.1, el 1.2 y el 1.5 las trasladan a su módulo **con el mismo nombre de fichero** (Laravel registra el nombre, no la ruta). Así `app/Modules/` sigue vacío hasta el 1.1, como fija ADR-001 §3.
- **Desviación de ADR-002 §9 (DEC-74)**: la sonda del 0.7 **se conserva** para probar el mecanismo (centinelas, colas, sabotajes) y se añaden la batería sobre `branches` (REQ-CORE-081) y el E2E real sobre `branches` (REQ-CORE-082). Motivo: los sabotajes del 0.7 (quitar `FORCE`, romper la política) son más baratos y seguros sobre una tabla de *fixtures* que sobre una tabla real cuyas migraciones viajan a producción.

### 2. FK a la raíz y caché por operación (D-48: DEC-25, DEC-26, DEC-48)

- **Toda tabla de organización referencia `organizations (id)` con `ON DELETE RESTRICT`** desde `organization_id`, creada por `OrganizationSchema::create()`. Efectos: un contexto que apunte a una organización inexistente no puede escribir filas huérfanas, y borrar una organización con datos falla con `restrict_violation` (23001). La comprobación de FK no pasa por RLS, así que la raíz no necesita política adicional para esto. El catálogo lo exige (categoría `organization_fk` de `RlsCatalog`, REQ-CORE-064).
- **Prefijo de caché por operación (DEC-26)** como mecanismo de ADR-002 §8, que fija el efecto (prefijo `o{id}:` por organización, `platform:` sin contexto) y no el mecanismo: los almacenes `redis` y `database` son subclases cuya propiedad `$prefix` consulta `OrganizationContext::cachePrefix()` en cada operación, y `OrganizationCacheGuard` impide arrancar con un almacén fuera de la lista blanca. Este ADR **no cambia** ese mecanismo; lo registra como la forma vigente de cumplir ADR-002 §8.

### 3. Alcance de la tercera capa (DEC-47, DEC-78; issue #66)

Reparto de ADR-002 §1, precisado:

| Capa | Qué cubre |
|------|-----------|
| **RLS forzada** (primaria) | Todo: Eloquent, query builder, SQL nativo, consola, informes |
| **`OrganizationScope`** (secundaria) | Consultas Eloquent con el scope registrado: predicado indexado, 404 para lo ajeno |
| **`OrganizationBuilder`** (secundaria) | Además, la ruta sin scope: `newQueryWithoutScopes()`, `withoutGlobalScopes()`, `newModelQuery()` de las operaciones de instancia, `update`/`delete`/`forceDelete` masivos, agrupando los `where` del llamante para que un `orWhere` no escape |

**Solo la RLS** frena: `insert`, `upsert`, `updateOrInsert`, `insertOrIgnore`; `update(['organization_id' => …])` masivo (el predicado fija la fila de origen, no el valor nuevo; lo frena `WITH CHECK`); `DB::table()`; `getQuery()` y `toBase()`; pivotes sin modelo; `truncate` (que además `horarios_app` no tiene); `fromQuery()`; SQL crudo. **Latentes** (la RLS los cubre, el Builder no los agrupa): `union`, `having`, `fromSub`.

Reglas que se derivan:

- Esas construcciones siguen **prohibidas fuera de `app/Support`** por T-17 (REQ-CORE-055), que ya incluye `newEloquentBuilder` y `#[UseEloquentBuilder]` (hecho 5 del contexto: la condición de DEC-47 está cumplida).
- Los tests de RLS se ejecutan con la política **activa**; los del scope, en una ronda con la RLS desactivada para aislarlo (REQ-CORE-081).
- El 0.8 **no cambia** el Builder. El docblock de `OrganizationBuilder` es la lista operativa; este ADR es la fuente de la decisión. Sin D-xx nueva (DEC-78); el issue #66 se cierra citando esta sección.

### 4. Claves foráneas: acciones, nulos e índice (DEC-50; issue #29)

1. **Entre tablas de organización**: FK compuesta `(organization_id, <x>_id) → <padre> (organization_id, id)` (ADR-002 §4), con acción **`NO ACTION`** (por defecto) o **`RESTRICT`** (si se quiere rechazo inmediato, no diferible). **Prohibidas `CASCADE`, `SET NULL` y `SET DEFAULT`**, en `ON DELETE` y en `ON UPDATE`. Motivo: un borrado o una puesta a nulo en cascada no pasa por el ORM ni deja auditoría (INV-003), y borra datos de forma silenciosa (INV-004). La prohibición incluye la forma con lista de columnas `ON DELETE SET NULL (<columna>)` (PostgreSQL 15 y posteriores), que **no** anularía `organization_id`: el motivo de la regla es la auditoría, no la anulación de la columna de propiedad.
2. **A la raíz**: `RESTRICT` (§2).
3. **[añadido por el ADR] De una tabla de organización a un catálogo** (`role_permissions.permission_id → permissions`, `module_subscriptions.module_id → modules`, `roles.system_key → role_templates (system_key)`) y **entre catálogos** (`role_template_permissions → role_templates, permissions`; `permissions.module_id → modules`): FK **simple** (el catálogo no tiene `organization_id`), con la misma regla de acciones: `NO ACTION` o `RESTRICT`, nunca `CASCADE`/`SET NULL`/`SET DEFAULT`. Una fila de catálogo no se borra mientras algo la referencie; la retirada de permisos y módulos se resuelve con la sincronización desde el código (fuera del 0.8, DEC-55). Motivo: un `CASCADE` desde un catálogo borraría concesiones de **todas** las organizaciones a la vez, saltándose la RLS (la acción referencial no pasa por las políticas).
4. **`OrganizationSchema::foreign()`** se amplía con:
   - **columna anulable** opcional (caso: `role_assignments.branch_id`). La FK es `MATCH SIMPLE` (la de PostgreSQL por defecto): con `branch_id` nulo no se comprueba; con valor, debe existir en la misma organización. **Prohibido `MATCH FULL`**, que rechazaría la fila porque `organization_id` nunca es nulo;
   - **acción de borrado restringida** por tipo a `NO ACTION` o `RESTRICT`; cualquier otro valor no compila o lanza;
   - **índice hijo `(organization_id, <columna>)`** siempre, salvo omisión expresa cuando otro índice empieza por esas dos columnas (el catálogo lo comprueba igual).
5. El catálogo (REQ-CORE-065) recorre **todas** las FK de las tablas de organización y de los catálogos y falla con `CASCADE`, `SET NULL`, `SET DEFAULT` o sin índice hijo.

### 5. Tipos e identificadores (DEC-54, DEC-55, DEC-60, DEC-81)

- **Convenciones de tipos** (PE ADR-029; skill `postgres-rendimiento`): instantes `TIMESTAMPTZ` (INV-011); fechas civiles `date` (ninguna en el 0.8); cadenas `text`; importes en céntimos enteros (ninguno en el 0.8); enumerados `text` con `CHECK`; `tid` y `oid` de Entra como `uuid`. Prohibidos en tablas de organización, raíz y catálogos: `varchar`, `char`, `timestamp without time zone`, `real`, `double precision`, `money`. Las tablas del *framework* del registro quedan fuera (ADR-002 §7.5). REQ-CORE-066 lo comprueba en el catálogo.
- **`public_id`**: ULID de 26 caracteres **en minúsculas**, `text NOT NULL`, `CHECK (public_id ~ '^[0-7][0-9a-hjkmnp-tv-z]{25}$')`; `UNIQUE (organization_id, public_id)` en tablas de organización y `UNIQUE (public_id)` en la raíz. Lo genera la aplicación con **un único generador en minúsculas**: el *trait* `HasUlids` de Laravel (que aplica `strtolower`) o `strtolower((string) Str::ulid())`. `Str::ulid()` convertido a texto da **mayúsculas**, y el `CHECK` lo rechazaría: el `CHECK` exige minúsculas a propósito para que no convivan dos grafías del mismo identificador. La clave interna `bigint` nunca sale de la aplicación (PE ADR-029).
- **El ayudante añade `public_id` por defecto**; solo se omite en una **lista cerrada** de tablas no expuestas: `role_permissions`, `module_subscriptions` y `audit_logs` (DEC-81). REQ-CORE-063 falla si una tabla de organización sin `public_id` no está en la lista. Resuelve la discrepancia con la skill `modulo-nuevo` (R-05).
- **Catálogos** (`modules`, `permissions`, `role_templates`, `role_template_permissions`): sin `public_id`; se identifican hacia fuera por su código estable (`code`, `key`, `system_key`). No son datos personales ni enumerables con riesgo (DEC-55).
- **`audit_logs`** no se expone por identificador: la consulta del 1.1 es solo por filtros (rango de `occurred_at`, actor, entidad auditada) (DEC-81).
- **Tablas escritas a mano** (sin el ayudante) con `organization_id`: el catálogo exige `bigint NOT NULL DEFAULT app.current_organization_id()` (REQ-CORE-063, issue #29).

### 6. Unicidades sin `organization_id`: lista cerrada (D-49; DEC-49, DEC-66, DEC-67, DEC-68)

Regla general (spec 0.7 §6): **toda unicidad de una tabla de organización incluye `organization_id`**. Excepciones, cerradas y vigiladas por REQ-CORE-083:

| Unicidad | Decisión | Motivo |
|----------|----------|--------|
| `users (email_normalized)` | **Un correo normalizado, una sola organización en toda la plataforma** (D-49). Sobre **todas** las filas, también las de usuarios desactivados; la anonimización del 1.18 libera el correo (DEC-66) | Con una sola URL (D-36, D-47) el inicio de sesión parte del correo; con un correo en varias organizaciones la función devolvería varias y la interfaz tendría que pedir elegir |
| `user_identities (entra_tenant_id, entra_object_id)` | Una identidad de Entra pertenece a un solo usuario de la plataforma; un `tid` pertenece a una sola organización (lo garantiza la configuración del 1.4) (DEC-68) | Coherencia con D-47 y D-49; el emparejamiento por `oid`+`tid` (skill `entra-id`) no puede ser ambiguo |

- **Normalización (DEC-67)**: recortar espacios, Unicode NFC y minúsculas de la dirección completa; sin reglas de proveedor (ni puntos ni `+etiqueta`). La aplica **un único servicio del núcleo**; la base de datos solo comprueba la forma (`CHECK`: sin mayúsculas, sin espacios en los extremos, con `@`). `email` conserva lo escrito para mostrarlo.
- El índice único de `user_identities` usa la semántica **por defecto** de nulos (`NULLS DISTINCT`): las identidades `local` (ambos nulos) no chocan entre sí. **Prohibido `NULLS NOT DISTINCT`** en esta unicidad.
- **Riesgo aceptado** (D-49, R-09): dar de alta en la organización B un correo que ya existe en A falla, lo que revela a quien da de alta que el correo está en uso en la plataforma. El 1.1 lo traduce a un error genérico, auditado y con límite de intentos.
- **Unicidades en tablas con borrado lógico (DEC-90, decidida por el usuario el 2026-12-05)**: `branches (organization_id, code)` y `roles (organization_id, name)` son **índices únicos parciales** `WHERE deleted_at IS NULL`: un código de branch o un nombre de rol propio dado de baja se puede volver a usar. Sigue incluyendo `organization_id` (no amplía la lista cerrada). Los índices parciales no pueden ser destino de FK; ninguna FK apunta a ellos (todas van a `(organization_id, id)`). **`users (email_normalized)` no cambia**: sigue siendo total, sobre todas las filas (D-49, DEC-66).
- **Reversibilidad: baja**. Pasar a unicidad por organización con usuarios reales exige rediseñar el inicio de sesión (selector de organización) y la función de §8.

### 7. Privilegios explícitos, sin valores por defecto (DEC-59, DEC-76, DEC-82, DEC-86; spec §5.6)

1. **`init-roles.sh` deja de conceder privilegios por defecto a cualquier rol** (tablas y secuencias): se retiran `horarios_app` y `horarios_platform` de los dos `ALTER DEFAULT PRIVILEGES`. Una tabla nueva nace **inaccesible** para la aplicación hasta que su migración conceda (falla en cerrado).
2. **El ayudante concede el conjunto habitual** (`create`, `createPartitioned`, `partition`) y **cada migración lo ajusta** a lo de la spec §5.1; los privilegios por columna se conceden por columna. Ninguna migración confía en un valor por defecto.
3. **`horarios_platform` solo tiene lo que una migración le concede**: en el núcleo, `SELECT (id, status)` en `organizations`, `INSERT` en `module_subscriptions` (DEC-76) y **`USAGE` sobre la secuencia de `module_subscriptions.id`**, sin la cual ese `INSERT` falla al tomar el siguiente valor. Ese `INSERT` debe dar **`organization_id` explícito**: la plataforma escribe sin contexto, y el `DEFAULT app.current_organization_id()` devolvería `NULL` (la columna es `NOT NULL`, así que falla en cerrado). Lee la raíz por **`BYPASSRLS` más ese privilegio de columnas**: `BYPASSRLS` exime de las políticas (también de `FORCE`) pero no concede privilegios de tabla.
4. **Las colas del 0.7 conservan exactamente lo decidido** (inventario de la spec §5.6). Una migración nueva del 0.8 lo concede **explícitamente** (idempotente), porque en una base nueva sin valores por defecto la plataforma se quedaría sin `SELECT, DELETE` y la poda y la purga fallarían. Las migraciones ya aplicadas no se tocan. Las migraciones de *fixtures* de la sonda conceden también de forma explícita.
5. **Raíz (DEC-59)**: `horarios_app` lee su fila y solo actualiza `name`, `default_locale` y `updated_at`; ni `status` ni `public_id`; sin `INSERT` ni `DELETE`. El alta y los cambios de estado (`INSERT`, `UPDATE (status)` para la plataforma) llegan con el 1.6.
6. **Cambiar los valores por defecto no retira lo ya concedido** en una base existente: el script (idempotente) y las migraciones reafirman. Se documenta en `SYSADMIN.md`.
7. **Funciones (DEC-88, decidida por el usuario el 2026-12-05)**: `ALTER DEFAULT PRIVILEGES FOR ROLE horarios_owner` y `FOR ROLE horarios_platform` **`REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC`**, y `REVOKE EXECUTE ON FUNCTION app.current_organization_id() FROM PUBLIC` con `GRANT EXECUTE` explícito a `horarios_app` y `horarios_platform` (`horarios_owner` es su propietario); toda función que la aplicación deba ejecutar recibe su `GRANT EXECUTE` explícito, y el catálogo compara los privilegios de ejecución con la lista cerrada y comprueba `pg_default_acl`. Motivo: hoy la aplicación la ejecuta solo por la concesión implícita a `PUBLIC` (hecho 2), lo que contradice «privilegios explícitos» (DEC-82, DEC-86) y haría que `horarios_resolver` tuviera `EXECUTE` sobre una función, contra REQ-CORE-061 («ningún privilegio sobre ninguna función»). Las funciones de disparador no necesitan `EXECUTE` del rol que dispara (PostgreSQL lo comprueba al crear el disparador, no al ejecutarlo); **se verifica con test** en la implementación.
8. **Verificación**: REQ-CORE-061 y 077 comparan los privilegios de `horarios_app`, `horarios_platform` y `horarios_resolver` sobre **todas** las tablas, particiones, secuencias y funciones con una **lista cerrada**, y comprueban que `pg_default_acl` no concede nada a ninguno de los tres. La comprobación de `pg_default_acl` **excluye la autoconcesión al propietario** (la entrada de `horarios_owner` o `horarios_platform` sobre sus propios objetos que PostgreSQL muestra al materializar la ACL por defecto) y falla con cualquier concesión a otro rol o a `PUBLIC`.

### 8. Resolución de `public_id` de organización: cuarto rol (D-50; DEC-52, DEC-75; issues #34 y #40)

- **Rol `horarios_resolver`**, conexión **`pgsql_resolver`**: `LOGIN`, **`BYPASSRLS`**, sin `SUPERUSER`, `CREATEROLE`, `CREATEDB` ni `REPLICATION`, no propietario de nada; `CONNECT` explícito a la base (el script revoca `PUBLIC`) y `USAGE` del esquema `public`; **solo `SELECT (id, public_id)` en `organizations`** y nada más: ni otras tablas, ni secuencias, ni funciones, ni el esquema `app`. Fuera de los privilegios por defecto. Credenciales propias, solo en `.env` (`HORARIOS_RESOLVER_PASSWORD` ≥ 16 caracteres para el script; `DB_RESOLVER_USERNAME`/`DB_RESOLVER_PASSWORD` para la aplicación).
- **Uso único**: la implementación real de `OrganizationResolver`, **solo en consola** (comandos con `--organization=<public_id>`, DEC-21). En HTTP la organización sale de la sesión (D-36) y nunca se traduce un `public_id` de organización.
- **Antes del contexto**: la resolución ocurre antes de `runFor()` y la conexión no se reutiliza dentro de él (DEC-41 del 0.7).
- **Veto**: la misma guarda que `pgsql_platform` (REQ-CORE-032 y 056): resolver `pgsql_resolver` durante una petición HTTP o un trabajo de organización lanza y no abre la conexión. La guarda actual es de una sola conexión (hecho 4): se generaliza a una lista cerrada de conexiones privilegiadas (`pgsql_platform`, `pgsql_resolver`), con test y sabotaje por conexión.
- **Comprobación del rol**: como `PlatformActiveOrganizations` con la plataforma, el resolutor comprueba que `current_user` es exactamente `horarios_resolver` con `BYPASSRLS` y sin superusuario; si no, error tipado, **nunca `null` en silencio** (cero filas por falta de `BYPASSRLS` no puede pasar por «no existe»).
- **Procesos que reciben las credenciales**: solo el servicio `tools` (comandos con `--organization`; en el 0.12, la unidad equivalente). **Nunca** `api` ni `worker`.
- `horarios_platform` **no se amplía** para esto.
- **Modifica D-45 / ADR-002 D1**: los roles pasan a ser cuatro. ADR-002 sigue vigente en lo demás.

### 9. Función `SECURITY DEFINER` del inicio de sesión: contrato (DEC-53; issue #31; implementación en el 1.2)

**Contrato** (el 0.8 no la crea; deja el índice único de `users (email_normalized)` que la sostiene):

1. `SECURITY DEFINER`, **propiedad de `horarios_platform`** (rol con `BYPASSRLS`: la raíz y `users` tienen RLS forzada y la función trabaja sin contexto), con **`SET search_path` fijo** (`pg_catalog, pg_temp` y referencias cualificadas), registrada en `config/organizations.php` → `security_definer_functions` (REQ-CORE-036).
2. **`REVOKE EXECUTE … FROM PUBLIC` explícito** y **`GRANT EXECUTE` solo a `horarios_app`**.
3. **Decisión sobre la valoración de DEC-53**: **sí** a `ALTER DEFAULT PRIVILEGES FOR ROLE horarios_platform REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC` (y para `horarios_owner`), en `init-roles.sh` (DEC-88, §7.7). Motivo: una función futura de plataforma que se olvide del `REVOKE` nacería ejecutable por cualquiera con `CONNECT`; con el valor por defecto retirado, el olvido falla en cerrado. Coste: una línea en el script y una comprobación en el test de `pg_default_acl`.
4. **Entrada**: el correo **ya normalizado** (§6). **Salida**: **un** ID interno de organización o `NULL`; con D-49 nunca varios. Ningún otro dato.
5. **Precisión a ADR-002 §6.2 (R-04)**: ADR-002 dice que la función «no devuelve si el usuario existe». Con D-49, **devolver un ID equivale a que el correo existe**. Es aceptable porque el dato solo llega al servidor; el 1.2 debe garantizar que **ni la respuesta HTTP ni su tiempo** distingan «correo inexistente» de «contraseña errónea».
6. Si filtra por estado de la organización (`activa`, §10) o del usuario (`activo`), lo decide el 1.2; los privilegios de columna que necesite `horarios_platform` sobre `users` llegan con él.
7. **Variante por `tid` de Entra** (ADR-002 §6.2): puede no hacer falta, porque el flujo de Entra también empieza por el correo (correo → organización → tenant configurado). Lo decide el 1.4.
8. **Restricción de creación** (pendiente registrado P-01): no puede crearla una migración ejecutada como `horarios_owner` sin dar a `horarios_owner` la capacidad de `SET ROLE horarios_platform` (y con ella `BYPASSRLS`), lo que contradice DEC-84; tampoco `horarios_platform`, que no tiene DDL (DEC-80). El vehículo lo fija el 1.2 dentro de ese límite.

### 10. Estados de una organización y disparadores (DEC-69, DEC-77, DEC-83, DEC-85; OPEN-CORE-I del 0.7)

**Estados** (`organizations.status`, `text` con `CHECK`): `activa`, `suspendida`, `archivada`, `en_purga`. **Solo `activa` cuenta como activa**: es la única con inicio de sesión (filtro del 1.2) y la única que enumera `ActiveOrganizations` para el planificador (REQ-CORE-074).

| Estado | Barrera en base de datos (0.8) |
|--------|--------------------------------|
| `activa` | — |
| `suspendida` | Ninguna (sin sesión ni jobs, nada escribe) |
| `archivada` | **Disparador de solo lectura** en toda tabla de organización: rechaza `INSERT`, `UPDATE` y `DELETE` de filas de esa organización **con cualquier rol salvo `horarios_owner`** (DEC-89, que enmienda DEC-77): `horarios_app` y `horarios_platform` quedan bloqueados |
| `en_purga` | **Exento** del disparador de solo lectura (la purga debe poder borrar); no se sale de él |

**Transiciones** (disparador `BEFORE UPDATE OF status` en `organizations`; cualquier otra se rechaza): `activa` ↔ `suspendida`; `activa` → `archivada`; `suspendida` → `archivada`; `archivada` → `activa`; `archivada` → `en_purga` (**irreversible**; única entrada a `en_purga`, DEC-85). Que `archivada` → `activa` sea **solo de la plataforma** lo garantiza el privilegio: solo `horarios_platform` tendrá `UPDATE (status)`, desde el 1.6.

**Mecanismo de los disparadores** (el *cómo*, que la spec deja al ADR):

- Funciones de disparador **no `SECURITY DEFINER`** (no amplían el registro de §9), propiedad de `horarios_owner`, en el esquema `app`, con `search_path` fijo.
- El de **solo lectura** es `BEFORE INSERT OR UPDATE OR DELETE … FOR EACH ROW`; lee `organizations.status` por clave primaria con el `organization_id` de `NEW` y de `OLD`. Se ejecuta con los derechos de quien escribe: `horarios_app` lee su raíz bajo RLS (contexto) y `horarios_platform` por `BYPASSRLS` + `SELECT (id, status)`. **Si la fila de la raíz no es visible, rechaza** (falla en cerrado; en ese caso la RLS también la habría rechazado).
- **Excepción de `horarios_owner` (DEC-89, decidida por el usuario el 2026-12-05)**: si `current_user` es `horarios_owner`, el disparador no actúa, con la misma comprobación que el de roles de sistema (DEC-79). Motivo: las migraciones con relleno de datos (*expand/contract*) deben poder actualizar también las filas de organizaciones `archivada`; `horarios_owner` solo ejecuta migraciones y el comando de plantillas (que ya excluye las archivadas, §11), y sigue sujeto a la RLS (`FORCE`), así que solo escribe dentro de un contexto. Ningún rol de la aplicación es miembro de `horarios_owner`. **Sabotaje**: ampliar la excepción a `horarios_app` o a `horarios_platform` pone REQ-CORE-074 en rojo; quitarla pone en rojo el caso de relleno como `horarios_owner`.
- Se aplica a **toda tabla de organización que referencia `organizations`** (no a la sonda del 0.7); en `audit_logs` se declara en la tabla padre y PostgreSQL lo clona en cada partición. El catálogo comprueba su presencia en cada tabla y partición (REQ-CORE-074).
- **Lectura de una organización archivada por la plataforma**: aplazada al backoffice (1.6, DEC-83). En el 0.8 ningún rol lee datos de negocio de una organización archivada por ninguna vía nueva.
- **Plazos** de conservación y de purga: **[PVJ]**; ninguno se fija aquí.

### 11. Roles de sistema, plantillas globales y sincronización (DEC-64, DEC-71, DEC-72, DEC-79, DEC-84, DEC-87)

- **Modelo de autorización en el esquema**: `roles` (por organización) × `permissions` (catálogo) en `role_permissions`, **con el ámbito máximo en la concesión** (`scope`: `organizacion`, `branch`, `equipo`, `propio`) y **sin permisos de denegación** (DEC-64: «denegar por defecto» se cumple por ausencia). `permissions.applicable_scopes` acota qué ámbitos admite cada permiso (vocabulario cerrado, como PE ADR-044 §4.1); que la concesión esté dentro lo valida el servidor (INV-010). La **asignación** (`role_assignments`) aporta el **ancla**: organización o branch; `equipo` excluida por `CHECK` hasta el 1.9 (DEC-71).
- **Roles predefinidos (DEC-72)**: copia por organización de los 8 de D-15, con `system_key`; **no borrables ni editables**; se personalizan clonando. **El código de autorización nunca compara `system_key`**: la clave solo sirve para aprovisionar y sincronizar (test de arquitectura en el 1.5).
- **Plantillas globales (DEC-84)**: `role_templates` (una por clave) y `role_template_permissions` (plantilla × permiso × ámbito), catálogos de plataforma. `roles.system_key` las referencia por FK. Las escriben solo las migraciones de módulo, como `horarios_owner` (sin RLS, no necesitan contexto).
- **Protección en base de datos (DEC-79)**: un disparador rechaza, en `roles`, el `INSERT` de una fila con `system_key` no nulo, el `UPDATE` de una fila con `system_key` y el `UPDATE` que ponga un `NEW.system_key` no nulo (convertir un rol propio en uno de sistema), y el `DELETE` de una fila con `system_key`; e `INSERT`, `UPDATE` y `DELETE` en `role_permissions` de un rol de sistema, **salvo si `current_user` es `horarios_owner`**. Ningún rol de la aplicación es miembro de `horarios_owner`, así que no puede adoptar su identidad.
- **Sincronización (DEC-84, DEC-87)**: un comando idempotente, ejecutado **solo por el servicio `tools`** tras las migraciones que cambien una plantilla:
  1. enumera las organizaciones con **`pgsql_platform`** mediante **una consulta propia de `id` y `status`** (no con `ActiveOrganizations`, que solo devuelve las `activa`; la plataforma solo enumera, DEC-22 del 0.7); sincroniza `activa` y `suspendida`, no `archivada` ni `en_purga`. Excluirlas es **una decisión explícita del comando**, no un impedimento de la base de datos: tras DEC-89, `pgsql_owner` está exento del disparador de archivada y podría escribir en ellas;
  2. para cada una, entra en su contexto con `runFor()` y **escribe con `pgsql_owner`**, igualando los `role_permissions` de sus roles de sistema con la plantilla, sin tocar los roles propios ni otras organizaciones.
  - Como `runFor()` actúa sobre la **conexión por defecto** (hecho 3), el comando fija `pgsql_owner` como conexión por defecto durante su ejecución (igual que `migrate --database=pgsql_owner`) y usa `pgsql_platform` **solo** para enumerar. `runFor()` no cambia.
  - **`horarios_owner` no recibe `BYPASSRLS`**; el disparador de DEC-79 no cambia. El servicio `tools` recibe las credenciales de plataforma, limitadas a este comando; `api` y `worker` no.

### 12. `audit_logs`: solo anexar y particionada por año (DEC-51, DEC-63, DEC-80, DEC-81; issue #29)

- **Se particiona ya**, por **rango anual de `occurred_at`**, con límites en **instantes UTC**: `FOR VALUES FROM ('AAAA-01-01 00:00:00+00') TO ('AAAA+1-01-01 00:00:00+00')`, escritos **con el desplazamiento explícito** para que no dependan del `TimeZone` de la sesión que migra. Una fila del 31 de diciembre a las 23:30 en `Atlantic/Azores` cae en la partición del año siguiente (su instante UTC), y es correcto.
- **`OrganizationSchema::createPartitioned()`** crea la tabla padre con la clave de partición en la PK (`(id, occurred_at)`) y en la unicidad compuesta `UNIQUE (organization_id, id, occurred_at)`; aplica RLS forzada al padre, la FK `RESTRICT` a la raíz y las concesiones explícitas. **`OrganizationSchema::partition()`** crea cada partición, **llama a `enableRls()`** sobre ella (ADR-002 §3: la política del padre no protege el acceso directo a la partición) y le **concede explícitamente** lo mismo que al padre (`SELECT, INSERT` a `horarios_app`; nada a la plataforma ni al resolutor).
- El catálogo admite la unicidad de tres columnas **solo** en tablas particionadas (REQ-CORE-079).
- **Sin partición `DEFAULT`**: una inserción fuera de rango falla de forma visible y, con ella, la operación auditada (skill `auditoria`).
- **No se usa como destino de FK**: es una **regla del proyecto**, no un límite del motor (PostgreSQL admite FK hacia tablas particionadas desde la versión 12). Nada debe referenciar filas de auditoría: su unicidad incluye `occurred_at` y su retención se aplicará por partición.
- **Particiones por migración (DEC-80)**: cada versión deja creadas la del año en curso y la del siguiente; **ningún rol de la aplicación tiene DDL** y no hay tarea programada de particiones. Un test con el **reloj real** falla en CI si falta la del año siguiente.
- **Solo anexar**: `horarios_app` tiene solo `SELECT, INSERT` (y uso de la secuencia) en el padre y en cada partición; nunca `UPDATE`, `DELETE` ni `TRUNCATE`. Un error se corrige con otra fila que lo anula.
- **Sin FK al actor ni al objeto (DEC-63)**: guarda IDs internos sin restricción para que el rastro sobreviva a la purga física y a la anonimización. Sin IP ni agente de usuario en el 0.8 (lo decide el 0.9). Sin `public_id` ni `updated_at`.
- **Desviación consciente de la skill `postgres-rendimiento`** («no particiones sin números»): las cifras están **[A MEDIR]** con la carga de 3.000 personas (1.19). La justificación es cualitativa: es la tabla de mayor crecimiento, solo anexar, con retención que se aplicará por partición en lugar de con borrados masivos, y particionarla después obliga a reescribirla.

### 13. Módulos por organización (DEC-55, DEC-70)

- `modules` es catálogo; `module_subscriptions` es de organización, con RLS. **Dos niveles**: la **plataforma** pone un módulo disponible (crea la fila: `INSERT` solo para `horarios_platform`, DEC-76) y el **Administrador de organización** lo activa o desactiva (`horarios_app` solo `UPDATE (enabled, enabled_changed_at, updated_at)`; sin `INSERT` ni `DELETE`). El escritor de cada nivel lo impone el privilegio, no el controlador (como PE ADR-045 §4.4).
- La ausencia de fila equivale a **no disponible** (falla en cerrado). Los esenciales están siempre disponibles y activos (el mecanismo, en el 1.1).
- La sincronización del catálogo desde los descriptores de módulo queda **fuera del 0.8** (ADR-001 §3 aplaza el descriptor al 1.1); en el 0.8 solo los tests rellenan los catálogos, como `horarios_owner`.

## Motivo

- **Lo poco reversible se decide ahora**: unicidad del correo, FK compuestas y sus acciones, partición de la auditoría y `public_id` cuestan una migración con parada si se cambian con datos reales; los disparadores, los privilegios y la guarda de conexiones cuestan una migración pequeña.
- **Falla en cerrado en cada capa nueva**: sin privilegios por defecto, una tabla olvidada es inaccesible, no expuesta; sin partición `DEFAULT`, un año sin partición es un error visible, no filas en un cajón; con el disparador de archivada, un job rezagado o un SQL nativo no escriben en una organización archivada; con la comprobación del rol del resolutor, la falta de `BYPASSRLS` es un error, no un «no existe».
- **Mínimo privilegio por rol y por uso**: el resolutor solo puede leer dos columnas de una tabla; la plataforma solo enumera; el propietario escribe datos solo dentro de un contexto. Ninguna conexión privilegiada llega a `api` ni a `worker`.
- **Un equipo pequeño durante tres años** no puede depender de recordar reglas: cada una tiene su comprobación en el catálogo o en un test de arquitectura y un sabotaje que la pone en rojo.

## Alternativas descartadas

- **Correo único por organización** (PE ADR-034 §1): con una sola URL obligaría a un selector de organización en el inicio de sesión y a una función que devuelve varias; el usuario eligió la unicidad global (D-49).
- **Índice parcial de correo solo para usuarios activos**: libera el correo de un desactivado en otra organización mientras su rastro sigue vivo; el usuario eligió todas las filas hasta la anonimización (DEC-66).
- **Ampliar `horarios_platform` con `SELECT (id, public_id)`** para resolver `public_id`: suma a un rol que ya enumera, purga y será el del backoffice una capacidad más; un rol dedicado de dos columnas acota el daño de una credencial filtrada (DEC-52).
- **Función `SECURITY DEFINER` ejecutable por `horarios_app`** para resolver `public_id`: el código HTTP podría traducir identificadores de cualquier organización, justo lo que D-36 evita.
- **`BYPASSRLS` para `horarios_owner`** (para que el comando de sincronización enumere y escriba con un solo rol): las migraciones de datos dejarían de estar sujetas a la RLS; descartado por DEC-84.
- **Escribir los roles de sistema con `pgsql_platform`** o eximir a la plataforma en el disparador de DEC-79: la plataforma pasaría a escribir datos de negocio por `BYPASSRLS`, contra DEC-22 del 0.7.
- **`ON DELETE CASCADE` o `SET NULL`** en FK de organización o de catálogo: borrado o anulación masivos fuera del ORM, sin auditoría, y en los catálogos a través de todas las organizaciones.
- **`audit_logs` sin particionar con un disparador de revisión** (PE ADR-034 §3): correcto a cero filas, pero convertirla después exige reescribir la tabla más grande con el servicio en marcha; el usuario eligió particionar ya (DEC-51).
- **Particiones mensuales** o **tarea programada de particiones**: más particiones que mantener sin cifras que lo justifiquen, y DDL para un rol de la aplicación; descartadas por DEC-51 y DEC-80.
- **Partición `DEFAULT`**: oculta el olvido de una partición y luego bloquea la creación de la del rango que contiene filas.
- **Permisos de denegación** (PE ADR-034 §2, ADR-044 §4.3): la denegación se cumple por ausencia y una columna de efecto añade una retícula de resolución que el 1.5 no necesita hoy; añadirla después es *expand* (DEC-64).
- **Roles predefinidos editables por la organización**: una versión nueva no podría añadir permisos de módulos nuevos sin pisar cambios de la organización; se clona (DEC-72).
- **Disparador de archivada `SECURITY DEFINER`**: ampliaría el registro de funciones privilegiadas sin necesidad, porque todo rol que escribe ya puede leer `status` de su organización.
- **Mantener los privilegios por defecto del script** y recortar tabla a tabla: es el fallo que motivó #56 en el 0.7 (privilegios de plataforma heredados sin que nadie los decidiera); con los valores por defecto, olvidar un `REVOKE` expone, y sin ellos, olvidar un `GRANT` falla en cerrado.
- **Disparador de archivada sin excepciones** (redacción original de DEC-77), **dejar las archivadas sin relleno** o **reactivarlas durante la migración**: la primera impide las migraciones *expand/contract* con relleno; la segunda obliga al código a tolerar valores ausentes para siempre; la tercera abre una ventana en la que la organización vuelve a admitir escrituras. El usuario eligió eximir solo a `horarios_owner` (DEC-89).
- **Unicidad total de `branches.code` y `roles.name`**: un código o un nombre dado de baja quedaría bloqueado para siempre en esa organización; el usuario eligió índices parciales (DEC-90). El correo no sigue esta regla (D-49).
- **Retirar la sonda del 0.7** (ADR-002 §9): los sabotajes del mecanismo se harían sobre tablas reales con migraciones de producción (DEC-74).

## Consecuencias y riesgos

**A favor**

- Las tablas que copiarán los ~30 módulos nacen con su forma completa: FK compuestas con acciones acotadas, `public_id`, tipos, privilegios explícitos y disparador de archivada, todo comprobado por catálogo.
- El inventario de privilegios deja de depender del orden de ejecución del script: cada privilegio lo concede una migración identificable.
- Los issues #29, #31, #34, #40 y #66 quedan resueltos o con su contrato escrito.

**En contra, y se asume**

- **Un rol, una conexión y unas credenciales más** (`horarios_resolver`): script de roles, `compose.yaml`, CI, perfil `e2e` y, en el 0.12, Quadlet. La guarda pasa a cubrir dos conexiones.
- **Cada migración concede sus privilegios**: más líneas por tabla; el ayudante concede el conjunto habitual para que no se repita a mano.
- **Coste del disparador de archivada** (R-13): una búsqueda por clave primaria en la raíz por cada fila escrita. **[A MEDIR]** en el 1.19.
- **Partición anual por migración** (R-14): si no hay entrega en todo un año, la partición del año siguiente no existe y el 1 de enero posterior fallan las escrituras auditadas. Lo vigila el test en CI; en producción, el procedimiento de `RUNBOOK.md` de la última entrega del año.
- **Oráculo de existencia de correos** entre organizaciones (R-09): mitigado en el 1.1, aceptado por D-49.
- **Una organización con filas de auditoría no se puede borrar de `organizations`** mientras existan (FK `RESTRICT`), y `horarios_app` no puede borrar auditoría. La purga del 1.18 tendrá que decidir con qué rol y privilegio borra `audit_logs` de una organización `en_purga`, o si la fila de la raíz se conserva como lápida; plazos **[PVJ]**.
- **La excepción de `horarios_owner` en el disparador de archivada** (DEC-89) deja a las migraciones escribir en organizaciones archivadas: una migración de datos mal escrita podría alterar una organización «congelada». Se compensa con la revisión obligatoria de `db-reviewer` en toda migración y con que `horarios_owner` sigue sujeto a la RLS.
- **Zona del branch sin vigencia** (R-08): cambiarla afectará a conversiones futuras; es del 1.10 y el 1.12.

**Reversibilidad**

| Pieza | Reversibilidad |
|-------|----------------|
| Disparadores (archivada, transiciones, roles de sistema, zona) | Alta: una migración |
| Privilegios explícitos y valores por defecto | Alta: script y migración |
| Cuarto rol y su guarda | Alta: quitar rol, conexión y credenciales |
| Plantillas y comando de sincronización | Alta |
| Denegaciones, ancla `equipo`, columnas nuevas de catálogo | Alta: *expand* |
| Partición anual de `audit_logs` | Media-baja: cambiar la granularidad exige reescribir la tabla |
| `public_id` ULID y su unicidad por organización | Baja |
| Correo único en la plataforma (D-49) | **Baja** con usuarios reales |
| FK compuestas y FK a la raíz | Baja |

## Pruebas que lo demuestran

Condiciones del 0.7 (ADR-002 §9): PostgreSQL 19 real, suite como `horarios_app`, migraciones como `horarios_owner`; cada requisito se ve en rojo una vez con su sabotaje (matriz de la spec §10.2). Datos solo sintéticos («Organización Ficticia A» y «B», branch `FIC-A-01`, `persona.a1@example.com`, `tid` `00000000-0000-4000-8000-00000000000a`).

| Sección | Requisitos | Sabotaje representativo |
|---------|-----------|-------------------------|
| §1 tablas y sonda | REQ-CORE-080, 081, 082 | Tabla nueva sin registrar; quitar scope y política en `branches` (E2E en rojo) |
| §2 FK a la raíz | REQ-CORE-060, 064 | FK a la raíz con `CASCADE` o sin FK; política de raíz con `OR … IS NULL` |
| §3 tercera capa | REQ-CORE-055, 081 | Uso de `DB::table()` o `#[UseEloquentBuilder]` en un módulo de *fixtures*; scope quitado con la RLS desactivada |
| §4 FK | REQ-CORE-065, REQ-AUTH-001, REQ-PERM-004 | FK de sonda `CASCADE`/`SET NULL`; `foreign()` sin índice; FK simple a `branches` |
| §5 tipos e identificadores | REQ-CORE-062, 063, 066 | Ayudante sin `public_id`; columna `varchar` o `timestamp`; `organization_id` anulable en tabla a mano |
| §6 unicidades globales | REQ-CORE-083, REQ-AUTH-002, 003, 006 | Unicidad `(organization_id, email_normalized)`; índice parcial solo de activos; normalizador sin NFC |
| §6 unicidades parciales (DEC-90) | REQ-CORE-067, REQ-PERM-002 | Índice total (sin `WHERE deleted_at IS NULL`) en `branches.code` o `roles.name`: el alta tras la baja falla; índice parcial en `users.email_normalized`: REQ-AUTH-002 en rojo |
| §7 privilegios | REQ-CORE-061, 071, 076, 077 | Devolver un rol a `ALTER DEFAULT PRIVILEGES`; `GRANT UPDATE (status)` a `horarios_app`; omitir la migración de colas (la poda falla en base nueva); devolver `EXECUTE` a `PUBLIC` sobre `app.current_organization_id()` o en los valores por defecto de funciones (DEC-88) |
| §8 cuarto rol | REQ-CORE-061, 073 | `GRANT SELECT (name)` al resolutor; quitarle `BYPASSRLS`; quitar el veto en HTTP o en trabajos de organización; resolver con la conexión por defecto |
| §9 función de inicio de sesión | REQ-AUTH-002 (índice); el resto, en el 1.2 | — (contrato) |
| §10 estados | REQ-CORE-074 | Contar `archivada` como activa; quitar el disparador de una tabla; admitir `activa` → `en_purga`; bloquear también `en_purga`; extender la excepción de `horarios_owner` a `horarios_app` o `horarios_platform`, o quitarla (DEC-89) |
| §11 roles y plantillas | REQ-PERM-001 a 006 | Quitar la excepción de `horarios_owner`; quitar del disparador el `INSERT` con `system_key` o el `UPDATE` que lo fija; sincronizar sin contexto o con `pgsql_platform`; quitar del comando la exclusión de `archivada` (la base de datos no lo impide con `pgsql_owner`, así que el test lo comprueba sobre el comando) |
| §12 auditoría | REQ-CORE-077, 078, 079 | `partition()` sin `enableRls()`; partición `DEFAULT`; límites en hora local; borrar la partición del año siguiente; `GRANT UPDATE` en una partición |

## Relación con plataforma-educativa (se citan, no se copian)

| ADR de PE | Qué se sigue | Dónde se aparta este ADR, y por qué |
|-----------|--------------|-------------------------------------|
| PE ADR-029 | `bigint` interno y `public_id` ULID; `TIMESTAMPTZ`, `text`, céntimos, enumerados con `CHECK`, `NULLS NOT DISTINCT` cuando la regla lo pide | `public_id` único **por organización** (no global) en tablas de organización: la búsqueda siempre va dentro del contexto y el índice compuesto sirve al predicado de la RLS. Minúsculas fijadas por `CHECK` |
| PE ADR-034 | Persona e identidad separadas (`users.person_id NOT NULL`, 1:0..1); permisos como catálogo sin organización; esquema de permisos antes del resolutor; `audit_logs` única, polimórfica y solo anexar | Correo **global** (D-49) frente a por tenant; `audit_logs` **particionada ya** y **sin FK al actor** (DEC-51, DEC-63); **sin `deny`** (DEC-64); sin `created_by`/`updated_by` ni `mfa_required` en el 0.8 (MFA obligatoria para locales, D-17) |
| PE ADR-044 | Vocabulario de ámbitos **cerrado y central**; `applicable_scopes` por permiso; conceder un ámbito no admitido se rechaza | Ámbitos propios del producto (`organizacion`, `branch`, `equipo`, `propio`); sin `deny`; ver P-02 sobre el módulo `PERM` |
| PE ADR-045 | Módulos como catálogo más suscripción por organización con RLS; ausencia de fila = desactivado; escritor impuesto por privilegios | **Dos niveles** (plataforma pone disponible, organización activa; DEC-70) frente a la potestad única del Super Admin de PE; ver P-03 sobre `depends_on` |

## Riesgos y pendientes registrados

Hallazgos de la primera redacción. **Resueltos por el usuario el 2026-12-05**: H-01 → DEC-88 (§7.7), H-02 → DEC-89 (§10), H-04 → DEC-90 (§6). **Aplicadas como correcciones técnicas**: H-08 (§4.1, §5, §12). Los siguientes quedan **registrados sin resolver**; ninguno bloquea el 0.8.

- **P-01 · Quién crea la función `SECURITY DEFINER` del inicio de sesión (antes H-03; lo decide el 1.2).** Debe ser propiedad de `horarios_platform`. Una migración ejecutada como `horarios_owner` no puede asignársela sin que `horarios_owner` pueda hacer `SET ROLE horarios_platform` (y con ello obtener `BYPASSRLS`, contra DEC-84), y `horarios_platform` no tiene DDL (DEC-80). La vía que respeta las dos decisiones es el script de roles (superusuario, idempotente, `plpgsql` para no validar el cuerpo antes de que existan las tablas). Su coste: un cambio de la función se despliega con el script y no con `migrate`.
- **P-02 · Módulo `PERM` frente a PE ADR-044 §4.10 (antes H-05; 1.5).** PE concluyó que un módulo de permisos separado de `CORE` obliga a otros módulos a importarlo y viola INV-007 desde el primer día, y dejó el núcleo de autorización en `App\Support\Authorization`. DEC-65 asigna `roles`, `permissions` y su familia al módulo `PERM`. El 1.5 debe decidirlo con ese precedente delante.
- **P-03 · `modules.depends_on` (antes H-06; 1.1).** PE ADR-034 §5 y ADR-045 §9 descartaron guardar en la tabla las dependencias entre módulos: «se desincroniza en el primer despliegue en que no se ejecute el comando, y en silencio». La spec §5.1 la incluye como `text[]`. El 1.1 decide si la fuente de verdad es el descriptor de código, con la columna como copia comprobada por test.
- **P-04 · Catálogos sin retirada (antes H-07; 1.1 / 0.10).** `permissions` y `modules` no tienen `retired_at` (PE: «un permiso retirado se marca, nunca se borra»). Con FK `NO ACTION` (§4.3), un permiso concedido no se podrá borrar. La sincronización necesitará una columna de retirada (*expand*, reversible).
- **P-05 · Auditoría de la plataforma sobre organizaciones archivadas (antes H-09; 1.6).** No podrá escribirse en el `audit_logs` de la propia organización, porque el disparador de archivada rechaza a `horarios_platform` (DEC-89 solo exime a `horarios_owner`). El backoffice necesitará un registro de plataforma propio (PE lo llama `admin_action_logs`).
- **P-06 · Fila raíz de una organización `archivada` (antes H-10; 1.6).** El disparador de solo lectura solo alcanza a las tablas que **referencian** `organizations`, así que no la cubre: `horarios_app` con su contexto podría cambiar `name` o `default_locale`. Hoy es inalcanzable (sin sesión ni jobs). Si se quiere la garantía en el esquema, el disparador de transiciones puede rechazar también cualquier `UPDATE` de una fila `archivada` que no sea de `status`.
- **P-07 · Vehículo para recorrer organizaciones en una migración con relleno (revisión de `doc-reviewer`; lo decide la primera migración *expand/contract* que lo necesite).** DEC-89 permite a `horarios_owner` escribir en organizaciones archivadas, pero `horarios_owner` sigue sujeto a la RLS (`FORCE`) y sin contexto ve **cero filas** de la raíz, así que una migración no puede enumerar por sí misma las organizaciones que debe recorrer con `runFor()`. Este ADR no fija el vehículo (por ejemplo, enumerar con `pgsql_platform` como el comando de §11 o rellenar desde un comando del servicio `tools` tras `migrate`); queda pendiente y debe decidirse antes de esa migración, sin dar `BYPASSRLS` a `horarios_owner` (DEC-84).

## Nota para la aceptación

- **Antes H-11.** ADR-002 figura en el índice como ACEPTADA, sin indicar que su D1 («tres roles») y su §9 (retirada de la sonda) quedan modificados por este ADR (D-50, DEC-74). Como los ADR son inmutables, al aceptar este ADR la sesión puede añadir esa nota en la fila de ADR-002 del índice (`docs/adr/README.md`), sin tocar el fichero de ADR-002.
- **DEC-88, DEC-89 y DEC-90** deben figurar en la tabla de decisiones de la spec del 0.8 (§4), con REQ-CORE-061, 067, 074 y REQ-PERM-002 actualizados, antes de aceptar este ADR, para que la spec y el ADR no se contradigan.
