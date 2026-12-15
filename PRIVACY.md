# PRIVACY — Registro de actividades de tratamiento (RAT)

> **Estado**: BORRADOR · Última revisión: 2026-12-15 (paso 0.12, entrega 7; REQ-CORE-959: GHCR, Sigstore y OpenSSF Scorecard en el apartado 4).
>
> **BORRADOR SIN VALOR JURÍDICO** · Pendiente de validación del DPO (D-35).
>
> Ninguna lectura jurídica de este documento es asesoramiento legal. Todo lo marcado **[PVJ]** está *pendiente de validación jurídica* (plan §7). El aviso de borrador se retira solo cuando la validación del DPO quede registrada como evidencia en el [índice de evidencias](docs/cumplimiento/indice-evidencias.md).

## 1. Alcance

Este documento es el **registro de actividades de tratamiento** del producto Gestor de Horarios (art. 30 RGPD; ISO/IEC 27701, D-26). Describe qué datos personales trata el producto, para qué, quién accede y con qué medidas.

- **No es** el aviso de privacidad que se entrega a la plantilla: ese texto se muestra en la aplicación y llega con los pasos 1.18 y 1.20 (D-35).
- Describe el **producto** (lo que el código hace o hará), no la infraestructura concreta de quien lo despliega.
- **Cada ficha declara su estado** (DEC-154): `implementado (paso, REQ)` si el tratamiento o su mecanismo existe en el código con sus tests, o `previsto (paso)` si todavía no se ha construido. **Ninguna medida de una ficha prevista se debe leer como existente**: es el diseño que fija el plan, que el paso correspondiente tendrá que implementar y verificar.
- Fuentes: `PLAN-IMPLEMENTACION.md` §0, §6, §7.3 y §8; [ADR-003](docs/adr/ADR-003-modelo-de-datos-nucleo.md), [ADR-004](docs/adr/ADR-004-auditoria-transversal.md) y las especificaciones de `docs/specs/`. El texto de las fichas de auditoría procede de la nota del paso 0.9, que este documento sustituye (DEC-153).
- Expediente relacionado: [matriz de normas](docs/cumplimiento/matriz-normas.md), [preguntas jurídicas abiertas](docs/cumplimiento/preguntas-abiertas.md) y política de seguridad en [`SECURITY.md`](SECURITY.md).

## 2. Roles: responsable y encargados [PVJ]

El plan contempla dos escenarios (D-01: interno ahora y SaaS después). Ambos son **borrador [PVJ]** hasta que el DPO los valide (CMP-OPEN-06 en las [preguntas abiertas](docs/cumplimiento/preguntas-abiertas.md)).

| Escenario | Responsable del tratamiento | Encargados | Fuente en el plan |
|-----------|-----------------------------|------------|-------------------|
| **Hoy: uso interno** (fases 1 y 2) | **La empresa** que usa el producto para su propio personal. Aloja el servicio en su infraestructura, de modo que **no hay subencargado de alojamiento** | **Microsoft** (Entra ID, Teams y, si se usa, el correo de Microsoft 365) y el **proveedor del SMTP** de la empresa (D-21), en la medida en que lo preste un tercero | D-01, D-20, D-21, D-33; §7.1 (ISO/IEC 27701) |
| **Futuro SaaS** (fase 3, `SAAS`) | **Cada organización cliente**, respecto de los datos de su personal | **La plataforma** (quien opera el servicio) actúa como encargada de cada organización cliente; los terceros que intervengan pasarían a ser subencargados o proveedores contratados por el cliente, según el caso | D-01; §7.1 (ISO/IEC 27701) |

Notas:

- El modelo de datos ya es multiorganización (D-01, D-02): cada organización es un tenant aislado por RLS (ADR-002). En el escenario interno solo hay una organización en producción.
- Los datos de los **operadores de la plataforma** (rastro de plataforma, ficha 3.2) tienen otro responsable posible en el escenario SaaS (el operador respecto de su propio personal). Queda como pregunta para el DPO (CMP-OPEN-06).
- GitHub (repositorio, CI y, desde el paso 0.12, el registro de imágenes GHCR) y Sigstore (firma de las imágenes) **no reciben datos de personas del producto** (`CLAUDE.md` §4; D-04): en ellos solo hay código, imágenes sin datos y metadatos del propio repositorio, y por eso no figuran como encargados. Detalle de qué recibe cada uno en el apartado 4.
- La titularidad del software (D-38) es una cuestión distinta del rol en el tratamiento, pendiente antes de la fase 3 (CMP-OPEN-05).

## 3. Tratamientos

Campos de cada ficha: **Estado**, finalidad, base jurídica, responsable / encargado, personas afectadas, datos tratados, categorías especiales, destinatarios y acceso, conservación, medidas y transferencias. En todas las fichas, la columna «Responsable / encargado» remite a los dos escenarios del apartado 2.

### 3.1 Registro de auditoría (`audit_logs`)

| Campo | Contenido |
|-------|-----------|
| **Estado** | **Implementado** (pasos 0.8 y 0.9; REQ-CORE-057, 058 y 084 a 092; ADR-003 §12 y ADR-004). Hoy lo alimentan la sincronización de plantillas de rol y los *fixtures* de prueba; los modelos de negocio que lo usarán llegan con los pasos 1.1 a 1.18 |
| **Finalidad** | Dejar constancia de quién creó, modificó, borró o restauró datos de la organización y de quién leyó datos sensibles, para responder ante una reclamación laboral, una inspección o una auditoría, para la seguridad de la información (ISO/IEC 27001 A.8.15) y para detectar accesos indebidos. |
| **Base jurídica** | Interés legítimo del responsable en la seguridad y trazabilidad del tratamiento y cumplimiento de obligaciones legales de documentación laboral. **[PVJ]** (CMP-OPEN-04) |
| **Responsable / encargado** | Apartado 2: hoy, la empresa es responsable; en el SaaS, cada organización cliente es responsable y la plataforma, encargada. **[PVJ]** |
| **Personas afectadas** | Usuarios de la aplicación (actor de la operación) y personas cuyos datos se modifican o consultan. |
| **Datos tratados** | Instante UTC del hecho; actor (identificador interno del usuario, o `sistema`); evento (`created`, `updated`, `deleted`, `restored`, `read` y los de cada módulo); tipo e identificador interno del objeto afectado; cambios de columnas (valor anterior y posterior solo si la política del modelo lo declara `valor`; si es `oculto`, solo que cambió); contexto (finalidad de la lectura, recuentos y códigos, origen y comando); identificador de correlación de la petición. **Nunca** secretos, contenido de datos de salud ni el motivo de una ausencia. |
| **Categorías especiales** | No se almacena su contenido. La lectura de datos de salud o retributivos deja una fila `read` sin valores (INV-003, INV-008). Los datos sensibles reales llegan con los pasos 1.14, 1.15, 1.17 y 1.18; hoy el mecanismo se prueba con *fixtures*. |
| **Destinatarios y acceso** | Solo anexar: la aplicación únicamente inserta; no puede modificar ni borrar (el propietario de la base de datos sí puede: riesgo aceptado R-12 de la spec 0.9, limitado a migraciones y herramientas de operación). Aún no existe pantalla de consulta; el acceso **previsto** es del rol Auditor/DPO de la propia organización (paso 1.1, consulta de la auditoría) y, en operación, del administrador de la plataforma con credenciales de propietario. Aislamiento por organización con RLS. |
| **Conservación** | **[PVJ]** (paso 1.18; CMP-OPEN-03). Hasta entonces no se purga. Al vencer, se purgará la fila entera. |
| **Medidas** | Escritura en la misma transacción que el cambio y fallo en cerrado; `INSERT` por columna; `created_at` fijado por la base de datos; redacción de secretos por patrón; cupo de lecturas sensibles por usuario, configurable (30 por minuto por defecto), para que el rastro no sirva de sondeo; particionado anual (mantenimiento en [`RUNBOOK.md`](RUNBOOK.md)). El cupo solo limita de forma efectiva con la caché en Redis (plan §12, paso 0.9). |
| **Transferencias** | Ninguna fuera del entorno de la plataforma. |

### 3.2 Rastro de operaciones de plataforma (`platform_audit_logs`)

| Campo | Contenido |
|-------|-----------|
| **Estado** | **Implementado** (paso 0.9; REQ-CORE-057 y 093; ADR-004 §10). Las operaciones del backoffice (altas de suscripción, cambios de estado de organización, *break-glass*) están **previstas** para el paso 1.6 |
| **Finalidad** | Dejar constancia de las operaciones de mantenimiento que ejecuta el operador de la plataforma sobre todas las organizaciones (purga de colas de una organización, reintento, olvido y vaciado de trabajos fallidos, poda diaria) y, en el futuro, de las altas de suscripción, cambios de estado de organización y accesos *break-glass* del backoffice (paso 1.6). |
| **Base jurídica** | Interés legítimo en la seguridad del servicio y rendición de cuentas del operador; en el SaaS, además, obligaciones del encargado ante el responsable. **[PVJ]** (CMP-OPEN-04) |
| **Responsable / encargado** | Apartado 2. En el escenario interno, la empresa (los operadores son su personal). En el SaaS, el papel del operador respecto de los datos de sus propios operadores está pendiente (CMP-OPEN-06). **[PVJ]** |
| **Personas afectadas** | Operadores de la plataforma (datos del operador). Las personas de las organizaciones no aparecen: no se registran identificadores de trabajos ni *payloads*. |
| **Datos tratados** | Instante; tipo de actor (`consola` o `sistema`); usuario del sistema operativo y *host* desde el que se ejecutó (datos del operador, riesgo R-11 de la spec 0.9); evento (`queue.purge_*`, `queue.retry_*`, `queue.forget_*`, `queue.flush_*`, `queue.prune_*`); organización afectada (identificador interno, sin clave foránea); contexto con recuentos aproximados y código de salida; identificador de correlación. |
| **Categorías especiales** | Ninguna. |
| **Destinatarios y acceso** | Solo `INSERT` para el rol de plataforma; ninguna lectura, corrección ni borrado desde la aplicación. Consulta, por ahora, como propietario de la base de datos; el backoffice de lectura está **previsto** con el paso 1.6. |
| **Conservación** | **[PVJ]** (paso 1.18; CMP-OPEN-03). El rastro sobrevive a la purga de la organización afectada. |
| **Medidas** | Fila de inicio confirmada antes de operar (si no se puede escribir, la operación no se ejecuta); fila de fin con recuentos; `INSERT` por columna; `created_at` fijado por la base de datos; comandos `queue:clear` y `queue:retry-batch` vetados. |
| **Transferencias** | Ninguna. |

### 3.3 Colas y trabajos fallidos (`jobs`, `job_batches`, `failed_jobs`)

| Campo | Contenido |
|-------|-----------|
| **Estado** | **Implementado** (paso 0.7, D-46, ADR-002 §7; REQ-CORE-001 a 056 de la spec 0.7; auditoría de la purga y de la poda, REQ-CORE-093 del 0.9) |
| **Finalidad** | Ejecutar en segundo plano las tareas pesadas de cada organización (INV-012) y conservar durante un tiempo corto los trabajos fallidos para diagnosticarlos y reintentarlos. |
| **Base jurídica** | Accesoria a la del tratamiento que encola el trabajo. **[PVJ]** |
| **Responsable / encargado** | Apartado 2. **[PVJ]** |
| **Personas afectadas** | Las del tratamiento que encola el trabajo (hoy, solo *fixtures* de prueba). |
| **Datos tratados** | En el *payload*, **solo identificadores y `organization_id`**, además del actor y el identificador de correlación de la petición que lo encoló (REQ-CORE-089); nada de salud ni de retribución (INV-008). Un trabajo que necesita un secreto lleva el identificador y lo lee cifrado al ejecutarse. En `failed_jobs`, la excepción **saneada** (sin valores de consulta). |
| **Categorías especiales** | Ninguna en el *payload* ni en la excepción, por contrato de los trabajos (D-46). |
| **Destinatarios y acceso** | `jobs` y `job_batches` no tienen RLS: el worker toma trabajos de cualquier organización antes de saber de cuál es, y ejecuta cada uno en el contexto de su organización. `failed_jobs` solo admite `INSERT` a la aplicación; la lectura, el reintento y la purga los hace la consola de plataforma con comandos auditados (ficha 3.2). |
| **Conservación** | `failed_jobs`: retención de 7 días y purga diaria (D-46, decisión técnica); purga por organización bajo demanda. Adecuación del plazo **[PVJ]** (CMP-OPEN-03). |
| **Medidas** | Contrato obligatorio de trabajos vigilado por test de arquitectura; lista cerrada de trabajos de plataforma; un trabajo sin organización que no es de plataforma falla sin ejecutarse; excepción saneada; poda y purga auditadas. |
| **Transferencias** | Ninguna. |

### 3.4 Registros de aplicación y eventos de seguridad

| Campo | Contenido |
|-------|-----------|
| **Estado** | **Implementado en parte**: eventos `security.resource_not_found` ante un recurso ajeno, inexistente o mal formado (paso 0.9; REQ-CORE-092). **Previstos**: eventos de inicio de sesión, bloqueos y cambios de rol (pasos 1.2 a 1.5) y la monitorización neutra con `event.category` (D-34; pasos 0.13 y siguientes) |
| **Finalidad** | Diagnóstico técnico y detección de accesos indebidos. |
| **Base jurídica** | Interés legítimo en la seguridad del servicio. **[PVJ]** |
| **Responsable / encargado** | Apartado 2. **[PVJ]** |
| **Personas afectadas** | Usuarios de la aplicación. |
| **Datos tratados** | **Solo identificadores** (plan §7.3: «los registros de aplicación no contienen datos personales: solo identificadores»): identificador público del recurso pedido (o la marca de mal formado), identificador de correlación e instante. |
| **Categorías especiales** | Ninguna. |
| **Destinatarios y acceso** | Operadores de la plataforma, por la salida estándar de los contenedores (D-34). |
| **Conservación** | **[PVJ]** (paso 1.18 y paso 0.13 para la retención de la infraestructura; CMP-OPEN-03). |
| **Medidas** | Registros JSON sin datos personales; el «no encontrado» es indistinguible para el cliente y no deja fila en `audit_logs`. |
| **Transferencias** | Ninguna prevista; depende del destino de los registros que fije el paso 0.13. |

### 3.5 Organizaciones, branches, personas, usuarios, identidades y roles

| Campo | Contenido |
|-------|-----------|
| **Estado** | **Esquema implementado** (paso 0.8; REQ-CORE-060 a 083, REQ-AUTH-001 a 006 y REQ-PERM-001 a 006; ADR-003). **Tratamiento previsto** (paso 1.1 y siguientes): hoy no hay pantallas ni API que den de alta personas reales |
| **Finalidad** | Mantener la estructura de la organización (branches, personas, usuarios) y sus permisos con ámbito, base de todos los demás tratamientos. |
| **Base jurídica** | **[PVJ]** (CMP-OPEN-15). |
| **Responsable / encargado** | Apartado 2. **[PVJ]** |
| **Personas afectadas** | Personal de la organización (también personas planificadas sin acceso a la aplicación) y usuarios con acceso. |
| **Datos tratados** | Los del esquema del 0.8 (detalle de columnas en la spec `docs/specs/0.8-modelo-datos-nucleo.md` §5.1): datos de la persona; usuario con su correo de inicio de sesión (único en toda la plataforma, D-49); identidad local o de Entra ID (`tid` + `oid`); asignaciones de rol con su ámbito; branch con su ubicación y zona horaria. La ubicación propia de la persona con vigencia (D-06) llega con el paso 1.10. |
| **Categorías especiales** | Ninguna en estas tablas. |
| **Destinatarios y acceso** | **Previsto**: según permisos con ámbito (INV-002; paso 1.5). Hoy los alias de autorización deniegan siempre. |
| **Conservación** | **[PVJ]** (paso 1.18). La anonimización del 1.18 libera el correo (DEC-66 de la spec 0.8). |
| **Medidas** | **Implementadas en el esquema**: RLS por organización, claves foráneas compuestas, privilegios explícitos, auditoría de escrituras con su cobertura por tabla (el registro de cobertura obliga a auditar cada tabla en su paso). **Previstas**: las pantallas, la importación y los permisos (pasos 1.1, 1.5 y 1.9). |
| **Transferencias** | Ninguna prevista. |

### 3.6 Autenticación local, MFA y Microsoft Entra ID

| Campo | Contenido |
|-------|-----------|
| **Estado** | **Previsto** (pasos 1.2, 1.3 y 1.4) |
| **Finalidad** | Identificar a los usuarios y proteger el acceso. |
| **Base jurídica** | **[PVJ]** |
| **Responsable / encargado** | Apartado 2; Microsoft como encargado para Entra ID en el escenario interno. **[PVJ]** |
| **Personas afectadas** | Usuarios de la aplicación. |
| **Datos tratados** | Por definir en los pasos 1.2 a 1.4. El plan fija: credencial local con MFA TOTP y códigos de respaldo (D-17); con Entra ID, emparejamiento por `oid` + `tid` y correo verificado, JIT opcional por dominio (D-12) y grupos para asignar roles (D-13). |
| **Categorías especiales** | Ninguna prevista. |
| **Destinatarios y acceso** | Por definir en esos pasos. |
| **Conservación** | **[PVJ]** (paso 1.18). |
| **Medidas** | **Previstas** (plan y `CLAUDE.md` §6): cookie de sesión `httpOnly`/`Secure`/`SameSite` con CSRF, sin JWT en el navegador; MFA obligatoria para usuarios locales; validación OIDC completa (firma, `iss`, `aud`, `tid`, `nonce`, PKCE); secreto de Entra cifrado por organización. |
| **Transferencias** | Las que implique Microsoft Entra ID. **[PVJ]** (CMP-OPEN-14) |

### 3.7 Planificación y calendarios

| Campo | Contenido |
|-------|-----------|
| **Estado** | **Previsto** (pasos 1.10, 1.11 y 1.12) |
| **Finalidad** | Planificar los cuadrantes de cada equipo y validar las reglas laborales configuradas (§7.2 del plan). |
| **Base jurídica** | **[PVJ]** |
| **Responsable / encargado** | Apartado 2. **[PVJ]** |
| **Personas afectadas** | Personal planificado. |
| **Datos tratados** | Por definir en esos pasos: estados de día, horarios, ubicación de la persona con vigencia para resolver sus festivos (D-06). |
| **Categorías especiales** | **Minimización prevista** (§7.3): en el cuadrante, toda ausencia de categoría especial aparece solo como «Ausencia». |
| **Destinatarios y acceso** | **Previsto**: según permisos con ámbito (equipo, branch, organización, propio). |
| **Conservación** | **[PVJ]** (paso 1.18). |
| **Medidas** | **Previstas**: un cuadrante publicado no se edita en silencio (INV-005); validación en el servidor (INV-010). |
| **Transferencias** | Ninguna prevista. El proveedor de festivos (Nager.Date) no recibe datos personales (apartado 4). |

### 3.8 Teletrabajo

| Campo | Contenido |
|-------|-----------|
| **Estado** | **Previsto** (paso 1.13) |
| **Finalidad** | Gestionar cupos y solicitudes de teletrabajo y la presencia mínima por equipo, con referencia al acuerdo de trabajo a distancia (Ley 10/2021). |
| **Base jurídica** | **[PVJ]** |
| **Responsable / encargado** | Apartado 2. **[PVJ]** |
| **Personas afectadas** | Personal que solicita teletrabajo y quienes lo aprueban. |
| **Datos tratados** | Por definir en el paso 1.13. |
| **Categorías especiales** | Ninguna prevista. |
| **Destinatarios y acceso** | **Previsto**: aprobación por la cadena configurada (D-14). |
| **Conservación** | **[PVJ]** (paso 1.18). |
| **Medidas** | **Previstas**: nadie aprueba su propia solicitud (D-14). |
| **Transferencias** | Ninguna prevista. |

### 3.9 Ausencias y vacaciones

| Campo | Contenido |
|-------|-----------|
| **Estado** | **Previsto** (paso 1.14) |
| **Finalidad** | Gestionar saldos, solicitudes y aprobaciones de ausencias y vacaciones y su impacto en la cobertura. |
| **Base jurídica** | **[PVJ]**; para el tipo de ausencia de categoría especial, la excepción aplicable del art. 9 RGPD está pendiente (CMP-OPEN-15). |
| **Responsable / encargado** | Apartado 2. **[PVJ]** |
| **Personas afectadas** | Personal que solicita ausencias y quienes las aprueban. |
| **Datos tratados** | Por definir en el paso 1.14. El plan fija que **nunca se guarda un diagnóstico** y que no hay adjuntos en el MVP (D-22). |
| **Categorías especiales** | **Sí (salud)**. **Diseño previsto** (§7.3, INV-008): el tipo concreto de una ausencia de categoría especial vive en una tabla separada y cifrada, con permiso propio (solo RRHH por defecto) y auditoría de lectura; en el cuadrante solo aparece «Ausencia». |
| **Destinatarios y acceso** | **Previsto**: RRHH para el tipo de ausencia; los demás roles ven solo «Ausencia». |
| **Conservación** | **[PVJ]** (paso 1.18). |
| **Medidas** | **Previstas**: las de «Categorías especiales» y la aprobación sin autoaprobación (D-14). El mecanismo de lectura auditada ya existe (ficha 3.1); su uso con datos reales, no. |
| **Transferencias** | Ninguna prevista. |

### 3.10 Guardias, intervenciones y compensación

| Campo | Contenido |
|-------|-----------|
| **Estado** | **Previsto** (paso 1.15, sub-pasos a, b y c) |
| **Finalidad** | Planificar guardias, registrar intervenciones (tiempo de trabajo que cuenta para los descansos, §7.2) y calcular la compensación por clase para la nómina (D-08 a D-11). |
| **Base jurídica** | **[PVJ]** |
| **Responsable / encargado** | Apartado 2. **[PVJ]** |
| **Personas afectadas** | Personal de guardia y quienes las coordinan o aprueban. |
| **Datos tratados** | Por definir en el paso 1.15: turnos y asignaciones, intervenciones, compensaciones. |
| **Categorías especiales** | Ninguna prevista. Los importes de compensación se tratarán como datos **retributivos sensibles**, con lectura auditada (spec 0.9). |
| **Destinatarios y acceso** | **Previsto**: según permisos con ámbito; exportación para nómina con permiso propio. |
| **Conservación** | **[PVJ]** (paso 1.18). |
| **Medidas** | **Previstas**: exclusión de solapes en base de datos, validación de descansos, auditoría de la lectura de importes. |
| **Transferencias** | Ninguna prevista. |

### 3.11 Notificaciones por correo, en la aplicación y en Microsoft Teams

| Campo | Contenido |
|-------|-----------|
| **Estado** | **Previsto** (paso 1.16) |
| **Finalidad** | Avisar a las personas de cambios en su cuadrante, sus guardias y sus solicitudes. |
| **Base jurídica** | **[PVJ]** |
| **Responsable / encargado** | Apartado 2; el proveedor de correo (D-21) y Microsoft (Teams, D-33) como encargados en el escenario interno. **[PVJ]** |
| **Personas afectadas** | Destinatarios de los avisos. |
| **Datos tratados** | Por definir en el paso 1.16. Teams recibe avisos **en canales** de equipo por Workflows, sin bot ni Graph (D-33). |
| **Categorías especiales** | Ninguna: los avisos no incluyen datos de salud. |
| **Destinatarios y acceso** | Destinatarios de cada aviso; miembros del canal de Teams del equipo. |
| **Conservación** | **[PVJ]** (paso 1.18). |
| **Medidas** | **Previstas**: respeto a la desconexión digital salvo guardia (LOPDGDD art. 88); la URL de cada Workflow es un secreto cifrado, nunca se muestra entera y su cambio se audita (D-33); envío por colas (INV-012). |
| **Transferencias** | Las que impliquen Microsoft y el proveedor de correo. **[PVJ]** (CMP-OPEN-14) |

### 3.12 Feed de calendario personal (ICS)

| Campo | Contenido |
|-------|-----------|
| **Estado** | **Previsto** (paso 1.16b) |
| **Finalidad** | Permitir que cada persona suscriba sus turnos, guardias, ausencias aprobadas y festivos desde su calendario (D-25). |
| **Base jurídica** | **[PVJ]** |
| **Responsable / encargado** | Apartado 2. **[PVJ]** |
| **Personas afectadas** | La persona titular del feed. |
| **Datos tratados** | Por definir en el paso 1.16b. |
| **Categorías especiales** | Ninguna: la ausencia aparece solo como «Ausencia». |
| **Destinatarios y acceso** | Quien conozca la URL secreta del feed. |
| **Conservación** | **[PVJ]** (paso 1.18). |
| **Medidas** | **Previstas**: URL con secreto revocable y con rotación. |
| **Transferencias** | Según el cliente de calendario que elija la persona. **[PVJ]** |

### 3.13 Informes y exportación para la nómina

| Campo | Contenido |
|-------|-----------|
| **Estado** | **Previsto** (paso 1.17) |
| **Finalidad** | Informes de horas planificadas, teletrabajo, ausencias, guardias y compensaciones, y exportación para la nómina (D-11). |
| **Base jurídica** | **[PVJ]** |
| **Responsable / encargado** | Apartado 2. **[PVJ]** |
| **Personas afectadas** | Personal incluido en los informes. |
| **Datos tratados** | Por definir en el paso 1.17. |
| **Categorías especiales** | Ninguna prevista; importes retributivos con lectura auditada. |
| **Destinatarios y acceso** | **Previsto**: permiso `exportar` con ámbito. |
| **Conservación** | **[PVJ]** (paso 1.18). |
| **Medidas** | **Previstas**: auditoría de la exportación. |
| **Transferencias** | Al sistema de nómina de la empresa, fuera del producto. **[PVJ]** |

### 3.14 Derechos de las personas y retención

| Campo | Contenido |
|-------|-----------|
| **Estado** | **Previsto** (paso 1.18, módulo `PRIV`) |
| **Finalidad** | Atender los derechos de acceso, portabilidad, rectificación y supresión, y aplicar la retención. |
| **Base jurídica** | Cumplimiento de obligaciones legales (RGPD). **[PVJ]** |
| **Responsable / encargado** | Apartado 2. **[PVJ]** |
| **Personas afectadas** | Quien ejerce el derecho. |
| **Datos tratados** | Por definir en el paso 1.18. |
| **Categorías especiales** | Las que contenga la exportación de la persona, con lectura auditada. |
| **Destinatarios y acceso** | La persona interesada y el rol Auditor/DPO. |
| **Conservación** | **[PVJ]** |
| **Medidas** | **Previstas** (§7.3): la supresión respeta los plazos legales y seudonimiza en lugar de borrar cuando haya obligación de conservar; purga programada en colas. |
| **Transferencias** | Ninguna prevista. |

## 4. Encargados y terceros

Terceros que cita el plan (§7.3, D-21, D-33, D-04). Sin datos contractuales: los contratos o acuerdos de encargo son evidencia **fuera de Git** (EV-015 del [índice de evidencias](docs/cumplimiento/indice-evidencias.md)). El detalle de proveedores del ISMS vive en [`docs/security/isms/proveedores.md`](docs/security/isms/proveedores.md).

| Tercero | Qué hace | Qué datos recibe | Papel | Estado |
|---------|----------|------------------|-------|--------|
| Microsoft (Entra ID) | Identidad corporativa (OIDC) | Por definir en el paso 1.4 | Encargado en el escenario interno **[PVJ]** | Previsto (1.4) |
| Microsoft (Teams, Workflows) | Avisos a canales de equipo | Contenido de los avisos | Encargado **[PVJ]** | Previsto (1.16) |
| Correo: SMTP de la empresa o Microsoft 365 (D-21) | Envío de avisos | Dirección y contenido del aviso | Encargado si lo presta un tercero **[PVJ]** (CMP-OPEN-06) | Previsto (1.16) |
| Nager.Date | Festivos nacionales y regionales (D-07) | **Ninguno**: solo país y año | No trata datos personales | Previsto (1.10) |
| GitHub (incluido su registro de paquetes, GHCR) | Repositorio y CI; desde el paso 0.12, **registro de las imágenes de la aplicación** (API y web), que se publican por digest desde el CI con el `GITHUB_TOKEN` del job | **Ningún dato real** (D-04; `CLAUDE.md` §4): las imágenes contienen el código y sus dependencias, sin datos de personas ni secretos. Los servidores las descargan con una credencial de solo lectura de paquetes guardada fuera de Git, y el registro ve la dirección del servidor que descarga | No trata datos personales del producto | En uso (repositorio, CI y publicación de imágenes). Que los paquetes estén en privado (decisión OPEN-12-08 A) **no está verificado**; la credencial de lectura en los servidores, paso 0.13 |
| Sigstore (servicios públicos Fulcio y Rekor) | Firma «sin claves» de las imágenes: el CI obtiene un certificado efímero con su identidad OIDC de GitHub y registra la firma y la atestación del SBOM en un registro público de transparencia | **Ningún dato de personas del producto.** Recibe la **identidad del workflow** (repositorio, ruta del workflow, rama, commit y ejecución) y el resumen de la imagen; el registro público es **inmutable y visible por cualquiera**. El token OIDC de GitHub puede incluir además el usuario de GitHub que lanza el workflow (dato del mantenedor, no de la plantilla): **no se ha verificado qué campos conservan los certificados ni las entradas del registro** | No trata datos personales del producto | En uso desde el paso 0.12 (verificado en el CI de `develop`). Revisión del DPO pendiente (D-35) |
| OpenSSF Scorecard (servicio público) | Puntuación de prácticas de seguridad del repositorio; el workflow publica sus resultados | Resultados del análisis del repositorio público (sin datos de personas del producto) | No trata datos personales del producto | Workflow implementado en el paso 0.12 |

## 5. Cookies y almacenamiento en el navegador

- **Cookies previstas** (paso 1.2): una cookie de sesión y una de protección CSRF (Sanctum SPA), de finalidad técnica, `httpOnly`/`Secure`/`SameSite` (`CLAUDE.md` §6). Hoy **no existe inicio de sesión**, así que este documento no enumera nombres concretos; se añadirán cuando estén en el código.
- **Sin almacenamiento persistente de datos personales en el navegador**: ESLint prohíbe en `apps/web/src` el uso directo de `localStorage`, `sessionStorage` e `indexedDB` (también vía `window` o `globalThis`; implementado, paso 0.5), como defensa en profundidad y no como garantía: no detecta alias ni acceso dinámico. Tampoco se usa `fetch` directo: todo pasa por el cliente de la API.
- Sin cookies de analítica ni de terceros previstas en el plan.

## 6. Derechos de las personas

Acceso, portabilidad, rectificación y supresión desde la API: módulo `PRIV`, paso 1.18 (**previsto**, ficha 3.14). Hasta entonces, el producto no ofrece ninguna vía automática; con datos solo sintéticos en todos los entornos anteriores a producción (§11 del plan), no hay personas reales afectadas.

## 7. Conservación

**Todos los plazos son [PVJ]** y los fija el paso 1.18 (política de retención configurable por tipo de dato y purga programada, plan §7.3). La documentación laboral se conserva «varios años» según el plan, sin cifra validada. La única retención técnica ya implementada es la de `failed_jobs` (7 días, D-46), también pendiente de validar. Preguntas: CMP-OPEN-03 en [preguntas abiertas](docs/cumplimiento/preguntas-abiertas.md).

## 8. EIPD

La evaluación de impacto la revisa el DPO antes de producción (D-28; paso 1.20) y debe cubrir las intervenciones de guardia, las ausencias y la integración con Entra ID y Teams (plan §7.3). Su armazón vive en [`docs/security/isms/eipd.md`](docs/security/isms/eipd.md).
