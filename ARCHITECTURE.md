# ARCHITECTURE — Arquitectura del Gestor de Horarios

> **Estado**: VIGENTE · Última revisión: 2026-12-15 (paso 0.12, entrega 7; REQ-CORE-958).
> Este documento **resume y enlaza**; no copia los ADR ni el plan. Si algo aquí contradice un ADR, manda el ADR, y es una discrepancia `sev:media` (`CLAUDE.md` §7).
> Fuente de verdad: [`PLAN-IMPLEMENTACION.md`](PLAN-IMPLEMENTACION.md) (decisiones D-xx en §0, módulos en §6, invariantes en §8). Estado del trabajo: [`memory.md`](memory.md). Cómo contribuir: [`CONTRIBUTING.md`](CONTRIBUTING.md).

## 1. Visión

El **Gestor de Horarios** planifica horarios, guardias, teletrabajo y ausencias de personal repartido en varias delegaciones (branches) y países. Hoy es **interno** y está pensado para ser **SaaS después** (D-01): el modelo de datos admite varias organizaciones desde el primer día, aunque en producción solo haya una.

Principios que condicionan todo lo demás:

- **API primero** (`INV-006`): la SPA no hace nada que la API no ofrezca; el contrato es OpenAPI, escrito a mano (ADR-001).
- **Una organización es un tenant** y su frontera de datos es la base de datos, no el código (`INV-001`, ADR-002).
- **Modular**: cada funcionalidad es un módulo activable por organización, con fronteras vigiladas por tests (`INV-007`).
- **Denegar por defecto** (`INV-002`), **auditar** (`INV-003`) y **minimizar datos de salud** (`INV-008`).
- **Repositorio público**: nunca datos reales ni secretos (`CLAUDE.md` §4).

Estado: fase 0 (cimientos). Existen el esqueleto de API y web, el aislamiento por organización, el modelo de datos núcleo, la auditoría transversal, el registro de idiomas y el generador de módulos. **Todavía no hay ningún módulo de negocio** (ver §5).

## 2. Mapa del repositorio

| Ruta | Contenido |
|------|-----------|
| `apps/api` | API Laravel 13 (PHP 8.4): `apps/api/app/Support` (núcleo transversal), `apps/api/app/Modules` (módulos), `config`, `database`, `lang`, `openapi`, `tests` |
| `apps/web` | SPA Vue 3 + TypeScript + Vite: `src`, `e2e` (Playwright) y `scripts` (comprobaciones propias: `lint:i18n`, `lint:docs`, reglas de módulos) |
| `infra` | Imágenes (`infra/containers`), arranque de PostgreSQL (`infra/postgres`), unidades Quadlet de despliegue con su validación (`infra/quadlet`), humo de despliegue (`infra/smoke`) y librería de guiones (`infra/lib`) |
| `docs` | Decisiones (`docs/adr`), especificaciones (`docs/specs`), plantilla de módulo (`docs/modulos/_PLANTILLA`), expediente de cumplimiento (`docs/cumplimiento`) y sistema de gestión de seguridad (`docs/security/isms`) |
| `.github` | Flujos de CI (`.github/workflows`), plantillas de PR e issues y `CODEOWNERS` |
| `.claude` | Agentes, skills, ganchos y ajustes de Claude Code (el proceso de trabajo, no el producto) |
| `compose.yaml` | Pila de desarrollo con Podman |

Documentos raíz: [`README.md`](README.md), [`ARCHITECTURE.md`](ARCHITECTURE.md), [`SYSADMIN.md`](SYSADMIN.md) (entorno y operación local), [`SECURITY.md`](SECURITY.md), [`PRIVACY.md`](PRIVACY.md), [`RUNBOOK.md`](RUNBOOK.md), [`CONTRIBUTING.md`](CONTRIBUTING.md), [`CHANGELOG.md`](CHANGELOG.md), [`LICENSE`](LICENSE), [`PLAN-IMPLEMENTACION.md`](PLAN-IMPLEMENTACION.md) y [`CLAUDE.md`](CLAUDE.md).

## 3. Capas y contenedores

```mermaid
flowchart LR
    U[Navegador] -->|HTTPS, cookie de sesión| W[SPA Vue]
    W -->|/api| A[API Laravel]
    A -->|horarios_app, RLS| P[(PostgreSQL)]
    A -->|prefijo por organización| R[(Redis)]
    A -->|encola en la tabla jobs| P
    K[Worker de colas] -->|horarios_app, RLS| P
    S[Planificador] -->|horarios_platform, solo lista cerrada| P
    A -. correo .-> M[SMTP / Mailpit]
    K -. correo .-> M
```

- **Colas con el *driver* `database`** (D-28): no hay un servicio de colas aparte; el worker lee la tabla `jobs`.
- **Servicios del `compose.yaml`** (desarrollo): `postgres`, `redis`, `mailpit`, `api` y `web`; con perfiles, `worker` y `scheduler` (perfil `worker`), `tools` (migraciones y suite de tests) y los servicios del E2E real (perfil `e2e`). Puertos, usuarios y comandos: [`SYSADMIN.md`](SYSADMIN.md).
- El host no ejecuta PHP ni PostgreSQL: todo va en contenedores.
- **Staging y producción**: ver «Despliegue en staging y producción» más abajo (paso 0.12; máquinas y copias, paso 0.13).

### Despliegue en staging y producción (paso 0.12, ADR-005)

Topología de las unidades Quadlet *rootless* de `infra/quadlet`, **validada en CI y no en un servidor** (no existe ninguno todavía; las máquinas, el TLS, las copias y la monitorización son del paso 0.13). Decisiones: [ADR-005](docs/adr/ADR-005-despliegue-imagenes-quadlet-secretos.md) (en estado PROPUESTA hasta que el usuario lo apruebe).

```mermaid
flowchart LR
    U[Navegador] -->|mismo origen, HTTP interno hasta el paso 0.13| E[horarios-entrada: Traefik con configuración en fichero]
    E -->|/api| A[horarios-api]
    E -->|resto| W[horarios-web: nginx con la SPA]
    A -->|horarios_app, sslmode=require| P[(horarios-postgres)]
    A -->|contraseña, prefijo por organización| R[(horarios-redis)]
    K[horarios-worker] -->|horarios_app| P
    S[horarios-scheduler] -->|horarios_app y horarios_platform| P
    M[horarios-migrate, un solo uso] -->|horarios_owner| P
    Y[horarios-roles-sync, un solo uso] -->|horarios_owner y horarios_platform| P
    C[horarios-consola.sh, bajo demanda] -->|horarios_platform y horarios_resolver| P
```

- **Imágenes**: dos (API y web), de la etapa `prod` de los `Containerfile`; `build-images` las construye, las escanea, las publica en GHCR por **digest**, las firma sin claves, adjunta el SBOM como atestación firmada y las **promueve a `staging` y `main` sin reconstruir**. Las unidades llevan el digest, nunca una etiqueta móvil.
- **Punto de entrada**: Traefik con proveedor de **fichero** únicamente y **sin acceso al *socket* de Podman**; reparte `/api` a la API y el resto a la web, que no conoce la API (una sola URL, D-36). Ninguna unidad del repositorio publica un puerto.
- **Una unidad por proceso**: API, *worker* (`queue:work`) y planificador (`schedule:work`, una réplica) son unidades separadas de la misma imagen; migraciones y sincronización de plantillas de rol son unidades **de un solo uso** (ADR-002 §2). Red externa `horarios-net` que no se destruye; `Wants=` más `After=`, nunca `Requires=`.
- **Credenciales por proceso** (INV-001): cada unidad recibe solo los secretos de Podman que le corresponden (matriz en [`SYSADMIN.md`](SYSADMIN.md) §6.2): `horarios_owner` solo en las unidades de un solo uso, `horarios_platform` solo en el planificador, `roles-sync` y la consola, y `horarios_resolver` solo en la consola. Una segunda barrera, la guarda de arranque (`DeploymentGuard`), impide arrancar un proceso con una credencial vetada o con una configuración insegura.
- **Sin estado en la aplicación**: la caché de arranque va en un `tmpfs`; la reversión es volver al digest anterior, nunca revertir migraciones ([`RUNBOOK.md`](RUNBOOK.md) §8).
- **Pendiente del paso 0.13**: máquinas, *linger*, DNS, TLS y HSTS, puerto de entrada, certificados de PostgreSQL, copias con archivo continuo de WAL y restauración medida, monitorización.

## 4. Multiorganización

**Organización = tenant** y **branch = ámbito de permisos** dentro de la organización (D-02). La organización es la frontera de datos; la branch, no (un equipo puede abarcar varias branches).

El aislamiento tiene **tres capas** (ADR-002 §1; skill `aislamiento-organizacion`):

| Capa | Papel |
|------|-------|
| **RLS en PostgreSQL** | **Barrera primaria** (D-45): `FORCE ROW LEVEL SECURITY` con una política sobre `organization_id` que lee la variable de la transacción. Sin contexto, ninguna fila |
| **Scope global y constructor de Eloquent** | Barrera secundaria: añade el predicado, rellena `organization_id` al crear e impide cambiarlo; sin contexto lanza una excepción |
| **Caché y colas con prefijo** | El prefijo de organización se resuelve en cada operación de Redis; el `organization_id` viaja estampado en el *payload* de los trabajos (D-46) |

Además: claves foráneas compuestas (una fila no puede referenciar otra organización) y tests de catálogo, de roles y de arquitectura que impiden que una tabla, modelo, job o conexión nuevos se salten el sistema.

**Cuatro roles de base de datos** (D-45 y D-50; ADR-002 §2 y ADR-003 §8):

| Rol | Uso |
|-----|-----|
| `horarios_owner` | Propietario del esquema; **solo migraciones** |
| `horarios_app` | API, worker y suite de tests; sin `BYPASSRLS` |
| `horarios_platform` | `BYPASSRLS`; solo consola, planificador y la lista cerrada de jobs de plataforma; **nunca una petición HTTP** |
| `horarios_resolver` | `BYPASSRLS` con `SELECT` de dos columnas de `organizations`, solo para traducir el identificador público de una organización en la consola |

La organización se deduce de la sesión (una sola URL, D-36) y **nunca viene del cliente**. Pedir un recurso de otra organización responde «no encontrado», igual que uno inexistente. El modelo de datos núcleo (organizaciones, branches, personas, usuarios, roles y auditoría particionada) está en ADR-003.

**Transacción por petición, en cerrado** (D-51, ADR-004 §4): una petición autenticada con organización abre una transacción que se **revierte** ante una excepción o una respuesta 5xx y se confirma con un 4xx devuelto con `return`. La auditoría se escribe en esa misma transacción.

## 5. Módulos

Cada módulo es un *bounded context* con código de 2 a 8 letras mayúsculas, **activable por organización**, que declara sus permisos y dependencias (plan §6; skill `modulo-nuevo`). **Hoy no existe ningún módulo real**: `apps/api/app/Modules` está vacío y el directorio de módulos de la web (`modules`, dentro de `apps/web/src`) no existe. Los módulos de prueba viven en `apps/api/tests/Fixtures/Modules`.

| Código | Módulo | Fase | Estado |
|--------|--------|------|--------|
| `CORE` | Núcleo (organización, branches, personas, usuarios, configuración, auditoría y registro de módulos) | 0-1 | Esquema y mecanismos del núcleo implementados en `apps/api/app/Support`; el módulo llega con el paso 1.1 |
| `AUTH` | Identidad (login local, MFA, Entra ID) | 1 | No creado (pasos 1.2 a 1.4) |
| `PERM` | Autorización (roles, permisos y ámbitos) | 1 | No creado (paso 1.5) |
| `BO` | Backoffice de plataforma | 1 | No creado (paso 1.6) |
| `ORG` | Departamentos, equipos y membresías | 1 | No creado (paso 1.9) |
| `CAL` | Festivos, calendarios y periodos | 1 | No creado (paso 1.10) |
| `SCHED` | Planificación: motor de reglas y cuadrante | 1 | No creado (pasos 1.11 y 1.12) |
| `TELE` | Teletrabajo | 1 | No creado (paso 1.13) |
| `ABS` | Ausencias y vacaciones | 1 | No creado (paso 1.14) |
| `ONCALL` | Guardias | 1 | No creado (paso 1.15) |
| `NOTIF` | Notificaciones | 1 | No creado (paso 1.16) |
| `ICS` | Feed de calendario externo | 1 | No creado (paso 1.16b) |
| `REP` | Informes y exportación para nómina | 1 | No creado (paso 1.17) |
| `PRIV` | Derechos RGPD y retención | 1 | No creado (paso 1.18) |
| `SYNC` | Sincronización con Entra | 2 | No creado |
| `HOOK` | API pública e integraciones | 2 | No creado |
| `TIME` | Registro de jornada | 3 (sin fecha) | No creado; solo si el usuario lo decide (D-29) |
| `DESK` | Reserva de puesto | 3 | No creado |
| `SAAS` | Multi-organización comercial | 3 | No creado |
| `PWA` | Móvil | 3 | No creado |

### 5.1 Anatomía de un módulo

```
apps/api/app/Modules/<Modulo>/
├── Domain/          entidades, eventos e interfaces públicas; Domain/Models/ = modelos Eloquent
├── Application/     casos de uso y DTOs
├── Infrastructure/  <Modulo>ServiceProvider (autodescubierto), descriptor, repositorios, listeners, jobs
├── Http/            controladores, requests, resources y routes.php
└── Database/migrations/

apps/web/src/modules/<modulo>/
├── shell.ts         rutas, navegación y bloques del panel
├── api/ y types/    superficie pública
├── locales/         es-ES, en y pt-PT
└── views/ components/ composables/   internos
```

Una capa no existe hasta que tiene contenido. Los tests de un módulo viven en `apps/api/tests/Feature/<Modulo>/`. La parte web de un módulo (esqueleto y carga de sus `locales`) llega con el paso 1.7: hoy el generador no toca `apps/web`.

### 5.2 Registro y descriptor

- El proveedor de cada módulo se **autodescubre** (ADR-001 §3, `apps/api/app/Support/Modules/ModuleLoader.php`): solo mira `apps/api/app/Modules`, no hay plugins dinámicos (plan §3).
- El proveedor registra el **descriptor** (`apps/api/app/Support/Modules/ModuleDescriptor.php`): `code`, `name_key`, `phase`, `depends_on`, `essential` y `declaredPermissions()` (clave `modulo.recurso.accion` con su prefijo y ámbitos, subconjunto de `organizacion`, `branch`, `equipo` y `propio`).
- El **registro en memoria** (`apps/api/app/Support/Modules/ModuleRegistry.php`) rechaza en el arranque, con error tipado: código repetido o fuera de formato, dependencia inexistente, ciclo, módulo esencial que depende de uno no esencial, y permisos mal formados o sin el prefijo del módulo (`REQ-CORE-902`).
- **No escribe en base de datos**: sincronizar los catálogos `modules` y `permissions` desde los descriptores llega con los pasos 1.1 y 1.5.
- **Activación por organización**: el *middleware* `module-enabled` es hoy un alias provisional que deniega (ver §6).

## 6. Reglas de frontera y registro de módulos

Resumen de lo que vigilan los tests (spec [0.10-generador-modulos](docs/specs/0.10-generador-modulos.md) §5.5 y §17; `INV-007`). Cada regla tiene su **control positivo** (una sonda que la pone en rojo), de modo que ninguna es un verde vacío.

| Regla | Qué prohíbe o exige | Requisito y test |
|-------|---------------------|------------------|
| **Frontera entre módulos** (DEC-136) | De otro módulo solo se usa su **superficie pública: todo `Domain` salvo `Domain\Models`**. Ningún módulo usa `App\Http`, `App\Providers` ni `Tests\`. El núcleo (todo el código de la aplicación salvo el de los módulos) **no usa ningún módulo**: los módulos se registran en el núcleo, no al revés | `REQ-CORE-908` · `apps/api/tests/Feature/Core/Architecture/ModuleBoundaryTest.php` |
| **Propiedad de tablas** (DEC-137) | Cada tabla de organización pertenece a **un solo módulo**, el que la declara en su cobertura de auditoría; los modelos de un módulo solo mapean tablas propias y sus migraciones solo crean o alteran tablas propias. La clave foránea entre módulos sí se permite; la lectura va por interfaz o evento. Las tablas del núcleo siguen sin dueño de módulo hasta que los pasos 1.1, 1.2 y 1.5 las trasladen | `REQ-CORE-909` · `apps/api/tests/Feature/Core/Architecture/ModuleTablesTest.php` |
| **Rutas con permiso** (DEC-142 y DEC-147) | Toda ruta de módulo lleva `permission:<modulo>.<recurso>.<accion>` con el prefijo del módulo dueño (el del fichero que la registra); si el módulo no es esencial, `module-enabled:<código>` va **antes**; no se admite `withoutMiddleware`. Se comprueba el *middleware* efectivo, incluido el del controlador. Excepciones: las rutas `api/_testing/*` de `TestingServiceProvider` (solo en `testing`) y la **lista cerrada de rutas públicas** de `apps/api/routes/api.php`, hoy solo `health` | `REQ-CORE-907` · `apps/api/tests/Feature/Core/Architecture/ModuleRoutesTest.php` |
| **Estructura obligatoria** (DEC-138) | Proveedor descubrible en `Infrastructure/<Modulo>ServiceProvider`, descriptor cuyo código corresponde al directorio, fichero de idioma en cada idioma del registro, modelos solo en `Domain\Models` y tests en `tests/Feature/<Modulo>` | `REQ-CORE-910` · `apps/api/tests/Feature/Core/Architecture/ModuleStructureTest.php` |
| **Dorado y generador** | El *fixture* `ZFIX` (`apps/api/tests/Fixtures/Modules/Zfix`) lo genera el propio comando y un test lo regenera y exige que salga **idéntico byte a byte**; participa en todas las reglas como caso válido permanente. Si cambia un *stub* del generador, se regenera el dorado y se revisa su diff | `REQ-CORE-911` · `apps/api/tests/Feature/Core/Modules/GoldenModuleTest.php` |
| **Web** (DEC-127) | De otro módulo solo se importa `api`, `types` o `shell`; todo directorio de módulo de la web tiene su `shell` registrado en `apps/web/src/navigation/modules.ts` y sus `locales` en todos los idiomas del registro | `REQ-CORE-912` y `913` · `apps/web/scripts/module-rules.mjs` y `apps/web/scripts/module-rules.spec.ts` (Vitest: lo ejecuta `npm test`, no `npm run lint`) |
| **E2E real del dorado** | El dorado se prueba contra la API real con rutas solo de `testing`: aislamiento, «no encontrado» y auditoría | `REQ-CORE-914` · `apps/web/e2e/generated-module.real.spec.ts` |

**Alias provisionales de *middleware*.** `permission` y `module-enabled` **existen pero deniegan siempre** (403 con cuerpo traducido y sin dato; fallo en cerrado): los sustituyen el paso 1.5 (`permission`, con los resolutores de ámbito) y el paso 1.1 (`module-enabled`). Una ruta de módulo no puede autorizarse antes. Como un módulo no puede importar `App\Http`, sus rutas usan el alias `organization` y no la clase del *middleware*.

**Listas de excepciones cerradas.** La de frontera empieza **vacía**, y la de rutas públicas solo contiene `health`. Ampliar cualquiera exige **aprobación del usuario** y su test; no se añade una excepción para que un test pase. Igual la lista de construcciones de consulta prohibidas del núcleo (`T17_ALLOWLIST` en `apps/api/tests/Feature/Core/ArchitectureTest.php`, vacía).

**Límites conocidos** (spec 0.10 §17.3):

- La regla web solo ve especificadores literales de `import`/`export … from`/`import()` resueltos con el alias `@` o rutas relativas; no ve `import.meta.glob`, `require` ni un alias de importación distinto de `@`.
- Las reglas de API no ven nombres de tabla en cadenas, SQL ni clases construidas en ejecución.
- El **segmento de ámbito** de una clave `permission:` lo valida el paso 1.5; hoy solo se comprueban el formato y el prefijo del módulo dueño.
- El test de aislamiento que genera `make:module` cubre el modelo y la RLS, no endpoints; la parte que intenta modificar filas ajenas solo es efectiva si el módulo concede `UPDATE` a `horarios_app`.

## 7. Flujos transversales

### 7.1 Petición HTTP

```mermaid
sequenceDiagram
    participant C as SPA
    participant A as API
    participant D as PostgreSQL
    C->>A: petición con cookie de sesión
    A->>A: identificador de correlación (AssignRequestId)
    A->>A: organización de la sesión (ResolveOrganization)
    A->>D: abre transacción y fija la organización (RLS)
    A->>A: module-enabled y permission con ámbito
    A->>D: consulta o escritura dentro de la transacción
    A->>D: fila de auditoría en la misma transacción
    A-->>C: respuesta (5xx o excepción revierte todo)
```

La sesión por cookie y el inicio de sesión llegan con los pasos 1.2 a 1.4 y los alias de autorización con los pasos 1.1 y 1.5; hoy el flujo se ejercita con *fixtures* (ADR-002 §6; ADR-004 §6).

### 7.2 Trabajo en cola

```mermaid
sequenceDiagram
    participant A as API
    participant J as tabla jobs
    participant K as Worker
    participant D as PostgreSQL
    A->>J: encola (el framework estampa organization_id en el payload)
    K->>J: toma el trabajo
    K->>K: sin organización y no es de plataforma: falla sin ejecutarse
    K->>D: transacción por trabajo con la organización del payload
    K->>D: ejecuta; si falla, revierte
```

- Todo trabajo es **de organización** salvo los de la **lista cerrada de plataforma** (`apps/api/config/organizations.php`, hoy vacía). Una clase `ShouldQueue` declara su categoría y un test de arquitectura lo exige.
- El *payload* lleva solo identificadores y `organization_id`: **nada de salud ni retribución** (`INV-008`); un trabajo que necesita un secreto lleva el ID y lo lee cifrado en `handle()`.
- `jobs` y `job_batches` no tienen RLS (el worker toma trabajos de cualquier organización antes de saber de cuál es); `failed_jobs` solo admite `INSERT` a `horarios_app`, con la excepción saneada, retención de 7 días y purga diaria por la consola de plataforma. Detalle: ADR-002 §7 y skill `colas-y-workers`.
- Una tarea programada por organización despacha **un job por organización** dentro de su contexto.

### 7.3 Comando de plataforma

Los comandos de consola y el planificador usan `horarios_platform` (`BYPASSRLS`) o `horarios_resolver`, nunca desde HTTP ni desde un trabajo de organización (lo impone un guardián de conexión). Sus operaciones dejan rastro en **`platform_audit_logs`** (ADR-004 §10): los comandos de colas auditados escriben su fila de inicio **antes** de operar y, si no pueden, **no se ejecutan** (procedimiento en [`RUNBOOK.md`](RUNBOOK.md)).

### 7.4 Lectura sensible

Orden fijo, para que un usuario sin derecho no consuma cupo ni deje filas: **permiso → ámbito → cupo → fila `read` → datos**. La fila de lectura se escribe antes de tocar los atributos, y se deniega sin usuario o con el cupo superado (429). Fundamento: ADR-004 §8 y skills `auditoria` y `permisos-y-roles`. El permiso real llega con el paso 1.5.

## 8. Auditoría e i18n

**Auditoría** (ADR-004; `INV-003`):

- Un **registro único** (`apps/api/app/Support/Audit/AuditRegistry.php`) con los tipos auditables por tabla, los eventos admitidos y el **mapa de cobertura**: una tabla nueva sin cobertura declarada falla un test.
- Los modelos implementan el contrato `Auditable` (política de valor por columna, `valor` u `oculto`, y atributos sensibles); se audita **en la misma transacción** y en cerrado: si no se puede auditar, no se escribe.
- Las vías que no disparan eventos de modelo (escrituras masivas, consulta directa, SQL) están vetadas fuera del núcleo.
- `audit_logs` es **solo anexar** y está particionada por año (ADR-003 §12): el mantenimiento anual está en [`RUNBOOK.md`](RUNBOOK.md).

**Idiomas** (D-18; skill `i18n`):

- **es-ES (por defecto), en y pt-PT**, con registro ampliable: `apps/api/config/locales.php` en la API y `apps/web/src/i18n/languages.ts` en la web. Añadir un idioma es añadir una entrada y sus ficheros.
- Ningún literal visible en el código (`INV-009`); `npm run lint:i18n` comprueba paridad de claves y parámetros, literales en plantillas y la coherencia entre ambos registros.
- Los textos legales no se traducen automáticamente y son borradores hasta la validación del DPO (D-35).

## 9. Tiempo

`INV-011` (skill `tiempo-y-turnos`): tres tipos de dato que nunca se mezclan.

| Concepto | Tipo en base de datos | Regla |
|----------|----------------------|-------|
| **Fecha civil** (día del cuadrante, festivo) | `date` | Sin zona; nunca se convierte |
| **Instante** (inicio real, auditoría) | `timestamptz` en UTC | Se calcula con la zona de la ubicación del turno |
| **Hora de pared de plantilla** | `time` más zona IANA de la ubicación | Es una receta: se convierte en instante al asignarla a una fecha |

La zona horaria se guarda siempre como nombre IANA, nunca como desplazamiento. Ningún cálculo usa la zona del servidor ni la del navegador. Este documento no describe los cálculos de turnos, descansos o cambios de hora: viven en la skill y en las especificaciones de los módulos que los usan.

## 10. Decisiones

- **Decisiones de producto**: `PLAN-IMPLEMENTACION.md` §0 (D-xx). Una D-xx se cambia con otra D-xx nueva.
- **Decisiones estructurales**: ADR en [`docs/adr`](docs/adr/README.md), **inmutables** (se sustituyen con un ADR nuevo). Las de plataforma-educativa que se reutilizan se citan, no se copian.
- **Especificaciones de pasos**: `docs/specs/`.

| ADR | Título | Estado |
|-----|--------|--------|
| [ADR-001](docs/adr/ADR-001-estructura-de-la-api.md) | Estructura de la API: OpenAPI a mano, imagen multietapa y autodescubrimiento de módulos | ACEPTADA |
| [ADR-002](docs/adr/ADR-002-aislamiento-por-organizacion.md) | Aislamiento por organización: RLS, scope, contexto, caché y colas. Su D1 («tres roles») y su §9 (retirada de la sonda) quedan modificados por ADR-003 (D-50, DEC-74) | ACEPTADA |
| [ADR-003](docs/adr/ADR-003-modelo-de-datos-nucleo.md) | Modelo de datos núcleo: tablas, privilegios explícitos, cuarto rol, estados de organización y auditoría particionada | ACEPTADA |
| [ADR-004](docs/adr/ADR-004-auditoria-transversal.md) | Auditoría transversal: contrato `Auditable`, escritura en la misma transacción, vías prohibidas, rastro de plataforma y cobertura por tabla | ACEPTADA |
| [ADR-005](docs/adr/ADR-005-despliegue-imagenes-quadlet-secretos.md) | Despliegue: imágenes por digest, cadena de publicación firmada, Quadlet *rootless* y secretos por unidad | PROPUESTA |

Un ADR nuevo obliga a añadirlo a esta tabla y a [`docs/adr/README.md`](docs/adr/README.md) en el mismo PR (lo comprueba `npm run lint:docs`).

## 11. Cómo crece

- **Módulos nuevos**: con el generador `php artisan make:module` (solo en `local` y `testing`), que crea la parte de API con sus *stubs* versionados. El procedimiento completo, lo que genera y lo que no, está en [`CONTRIBUTING.md`](CONTRIBUTING.md) (apartado «Crear un módulo»).
- **Sin plugins dinámicos** (plan §3, DEC-143): el generador escribe código fuente en tiempo de desarrollo, que se revisa y se commitea; nada se carga en ejecución que no esté en el repositorio.
- **Fases** (plan §12): fase 1 MVP (identidad, estructura, planificación, teletrabajo, ausencias, guardias, notificaciones, informes y derechos RGPD), fase 2 integraciones (Entra por Graph, webhooks) y fase 3 ampliación (SaaS, reserva de puesto, móvil).
- **Una decisión estructural nueva** (dependencia, patrón transversal, cambio de aislamiento) genera un ADR antes de implementarse.
