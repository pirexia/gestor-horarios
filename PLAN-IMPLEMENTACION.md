# PLAN-IMPLEMENTACION.md — Gestor de Horarios, Guardias y Equipos

> **Versión 0.4.2 · BORRADOR** · 2026-12-08 (D-39 a D-51; sin preguntas abiertas)
> Estado: **en construcción con el usuario**. Ningún paso empieza hasta que las preguntas abiertas que lo bloquean (§13) estén resueltas.
> Marca de progreso: `[ ]` pendiente · `[~]` en curso · `[x]` terminado · `[?]` bloqueado por pregunta abierta.
> Proyectos de referencia: `pirexia/plataforma-educativa` (stack, proceso, configuración de Claude Code, CI) y `pirexia/cmdb-enterprise-platform` (dominio de horarios `staff-schedule`, SSO con Microsoft, expediente ISMS).

---

## 0. Decisiones ya tomadas (2026-11-29)

| ID | Decisión | Consecuencia |
|----|----------|--------------|
| D-01 | La aplicación es **interna ahora y SaaS después**. | El modelo de datos admite varias organizaciones desde el primer día, aunque en producción solo haya una. El backoffice de plataforma existe, pero es mínimo en la fase 1. |
| D-02 | **Organización = tenant (aislamiento fuerte con RLS)** y **branch = ámbito** dentro de la organización. | Personas, equipos y guardias pueden cruzar branches. Las branches no son silos: la segregación por branch la hacen los permisos con ámbito, no la RLS. |
| D-03 | **El fichaje (registro de jornada) es un módulo posterior.** Hoy lo cubre otra aplicación. | El MVP solo planifica. El modelo deja sitio para comparar lo planificado con lo real (D-29). |
| D-04 | Repositorio **público** `pirexia/gestor-horarios`. | Protección de ramas, secret scanning, Dependabot y CodeQL gratuitos. Queda **prohibido** subir datos reales, secretos o nombres de clientes o empleados (§8). |
| D-05 | **Branches**: importación CSV idempotente más edición en la UI. Atributos: código, nombre, país, región, municipio y zona horaria. | Los códigos reales nunca están en Git: se cargan por entorno. |
| D-06 | **Ubicación de la persona**: la hereda de su branch principal, con una **excepción propia** (país, región y municipio) y **vigencia**. | Los festivos se resuelven por **ubicación de la persona en esa fecha**, no por branch. Una compañía con personal en varios países lo exige. |
| D-07 | **Festivos de fuente oficial**: nacionales y regionales por **API pública** (Nager.Date, tras la interfaz propia `HolidayProvider`, a la que se pueden añadir otros proveedores) y **locales por CSV** preparado desde el boletín oficial. Todo entra como **propuesto** y un administrador lo **publica**. | Ningún festivo afecta a cuadrantes ni a guardias hasta que está publicado. Se registra el origen de cada festivo. |
| D-08 | **Guardias**: hoy **localizables («guardias pasivas»)**; las **presenciales, en el futuro** (el tipo existe en el modelo y está desactivado). | |
| D-09 | **Turnos de guardia con horario**: **varios turnos por día** (por ejemplo, 3 turnos en un festivo nacional), configurables por equipo y **asignables por día** (el lunes una persona, el martes otra…). | La guardia es una entidad propia: `oncall_shift` (equipo, inicio y fin en `TIMESTAMPTZ`, nivel y clase) más su asignación. |
| D-10 | **Clases de guardia**: **regular** (el horario negociado por equipo) y **no regular** (extraordinaria, en festivo local y en festivo nacional). Las de festivo se **clasifican solas** al cruzar el turno con el festivo de la ubicación de la persona asignada. Las extraordinarias las crea el gestor o el coordinador **con un motivo y aprobación**. | Cada clase tiene su propia regla de compensación. Si se reasigna un turno, se reclasifica (la persona nueva puede tener otro festivo). |
| D-11 | **Compensación configurable** por organización y clase (importe por guardia o por hora, horas o días libres), más **registro de intervenciones** y **exportación CSV para la nómina**. | Las intervenciones cuentan como tiempo de trabajo y alimentan la validación de descansos (§7.2). |
| D-12 | **Entra ID, alta**: configurable por organización. Por defecto **solo empareja** con una persona existente (correo verificado y `oid`). El **JIT opcional** queda limitado a los dominios permitidos y entra con el rol Empleado. | |
| D-13 | **Entra ID, grupos**: **grupos → roles con ámbito en el MVP** (claim `groups`); **grupos → equipos en la fase 2** (Graph). | |
| D-14 | **Aprobaciones configurables por tipo de solicitud** (cadena de N niveles), con delegación durante las ausencias. Nadie se aprueba a sí mismo. | |
| D-15 | **Los 8 roles de §5.2, predefinidos** (no se pueden borrar) **y clonables**, con roles propios por organización. | |
| D-16 | **Estructura**: organización → branch → **departamento (opcional)** → equipo → persona. Un equipo puede abarcar varias branches. | |
| D-17 | **MFA obligatoria para todos los usuarios locales.** Con Entra, la impone el acceso condicional de Microsoft. | |
| D-18 | **Idiomas: es-ES (por defecto), en y pt-PT**. Se pueden **añadir más sin tocar código** (registro de idiomas, test de paridad y detección de literales). | Los textos legales y de privacidad no se traducen automáticamente: los revisa una persona. |
| D-19 | **Sin Codex.** La revisión la hacen solo los agentes de Claude. | No se trae la skill `revision-con-codex` ni `.codex/`. `security-reviewer` es obligatorio en los pasos ⚠️. |
| D-20 | **Alojamiento en la infraestructura de la empresa** (staging y producción), con Podman y Quadlet. | La empresa es la responsable y no hay subencargado de alojamiento. |
| D-21 | **Correo por el SMTP de la empresa o Microsoft 365** (SMTP autenticado o Graph `sendMail` con una cuenta de servicio). Mailpit en desarrollo. | |
| D-22 | **Adjuntos: no en el MVP.** | No hace falta S3 en la fase 1 y no se almacenan justificantes de salud. |
| D-23 | **RTO 4 h y RPO 1 h**: copia completa diaria y archivado continuo de WAL (PITR). | Restauración **probada** antes de producción. |
| D-24 | **Volumen de 500 a 3.000 personas.** | Rejilla paginada y virtualizada, índices por `(organization_id, fecha)` y tablas de entradas **preparadas** para particionar por año (sin particionar al principio). Prueba de rendimiento con 3.000 personas en `REQ-SEED`. |
| D-25 | **Notificaciones del MVP: correo, in-app, Microsoft Teams y feed iCal/Outlook.** | `ICS` y Teams pasan a la fase 1 (§6). |
| D-26 | **Marcos adicionales: ISO 22301 e ISO 27701.** NIS2, ENS y SOC 2 no aplican según el usuario (2026-11-29). | Si en el futuro llega un cliente del sector público o la empresa entra en NIS2, se reabre. |
| D-27 | **Licencia propietaria** (todos los derechos reservados). | |
| D-28 | **Solo hay DPO**; no hay representación legal de los trabajadores. **Semgrep** en el CI. **plataforma-educativa y este proyecto, a la vez en la misma WSL.** **Colas con el driver `database`.** | EIPD revisada por el DPO. Prefijo `horarios-` en contenedores, red y volúmenes, con puertos propios. |
| D-29 | **Fichaje actual: Cegid Visual Time. Sin integración por ahora.** | `TIME` se queda en la fase 3 sin fecha. No se diseña nada específico para Cegid. |
| D-30 | **Nombre: «Gestor de Horarios»** (provisional). | Es una clave de configuración y de traducción (`app.name`): cambiarlo no exige tocar código. |
| D-31 | **Marco laboral: XIX Convenio TIC (España) + Código do Trabalho (Portugal).** | **Perfil de reglas por país** con los valores por defecto de cada uno, configurable por organización. Los valores concretos los extrae `spec-writer` en la 1.11 de la fuente oficial (BOE, DRE) y se marcan [PVJ]. |
| D-32 | **Entra ID en desarrollo: solo el simulador OIDC.** Sin registro real de Entra hasta staging. | **Riesgo aceptado**: los fallos reales de Entra (formato de claims, *overage* de grupos con más de 200, `tid`/`iss` multi-inquilino) se descubren en staging. **Puerta obligatoria** antes de producción: prueba E2E contra Entra real en staging, con un usuario que pertenezca a más de 200 grupos (o simulando el *overage*). El simulador reproduce el *overage* desde el principio. |
| D-33 | **Teams: avisos a canales por Workflows** (URL de flujo de Power Automate por equipo, guardada cifrada). | Sin bot, sin Graph y sin consentimiento de administrador global. Los avisos personales, si llegan, serán en la fase 2. La URL es un secreto: se cifra, nunca se muestra entera y su cambio se audita. |
| D-34 | **Monitorización neutra**: registros JSON a stdout, `/metrics` en formato Prometheus (protegido) y *healthcheck*. | Los eventos de seguridad (inicios de sesión fallidos, bloqueos, cambios de rol, accesos *break-glass*) llevan un campo `event.category` para que cualquier SIEM pueda filtrarlos. |
| D-35 | **Textos legales**: los redacta Claude **como borrador sin validar**, en es-ES, en y pt-PT. El DPO los valida. | Se marcan en el código como `legal.draft = true` y se ven así en staging. **La validación del DPO es condición para pasar a producción** (paso 1.20). |
| D-36 | **Una sola URL.** La organización se deduce de la sesión. | El modelo admite subdominios por organización en la fase 3 sin migrar datos. |
| D-37 | **Sin rol de soporte de plataforma en la fase 1.** El acceso *break-glass* del Super Admin sí existe. | |
| D-38 | **`LICENSE`**: a nombre de Andrés Matías López, con una **nota de titularidad pendiente**. | Si el software se desarrolla para la empresa dentro de la relación laboral, los derechos de explotación pueden ser del empresario (art. 97.4 LPI) [PVJ]. Hay que aclararlo **antes de la fase 3 (`SAAS`)**. |
| D-39 | **PR de trabajo a `develop` con *squash*** (2026-11-30). | Un commit por PR con el formato del proyecto; las promociones `develop` → `staging` → `main` siguen por avance rápido. |
| D-40 | **13 agentes: los 12 de PE reescritos más `labor-reviewer`** (Sonnet) (2026-11-30). | Revisión obligatoria de cumplimiento laboral en todo cambio de SCHED, ONCALL, TELE, ABS o CAL. Nunca baja a Haiku. |
| D-41 | **Skill propia `tiempo-y-turnos`** (2026-11-30). | Turnos que cruzan medianoche, cambios de hora, zonas IANA y fechas civiles, con una batería de casos de prueba obligatoria para todo cálculo de horas, descansos y festivos. |
| D-42 | **Sesión principal siempre en Sonnet; Opus solo vía `architect` y `spec-writer`** (2026-11-30, `CLAUDE.md` v0.2.1). | Sustituye a «Opus a mano con `/model opus`»: el modelo lo fija cada agente y la sesión revisa lo que devuelven. |
| D-43 | **PostgreSQL 19 en desarrollo y CI; producción se decide en el 0.12/0.13** (2026-11-30). | Sustituye a PostgreSQL 18 (GA de la 19: 2026-11-19). Aún no hay esquema ni datos, así que el coste es mínimo y el RLS de INV-001 se prueba desde el principio en la versión objetivo. Producción solo con 19.1 o posterior. Riesgo: versión x.0; se mitiga porque no hay datos reales y el CI la ejercita en cada PR. Verificado: Pest 15/15 con PostgreSQL 19.0 y `btree_gist`. |
| D-44 | **Flujo de arreglo urgente: `develop` admite *merge commit*** (2026-11-30). | `staging` y `main` mantienen historial lineal (sin PR, avance rápido). Un arreglo urgente nace en `staging`, entra con *squash* y vuelve a `develop` con un *merge commit*; así `develop` contiene el commit y el avance rápido `develop` → `staging` sigue siendo posible. Alternativa descartada: cherry-pick a `develop` (el SHA distinto rompe el avance rápido). Riesgo: `develop` pierde la barrera técnica contra *merge commits*; sigue siendo norma que todo PR de trabajo va con *squash* (D-39). |
| D-45 | **Aislamiento: RLS barrera primaria, scope secundaria; tres roles de base de datos y contexto por transacción** (2026-12-01, `ADR-002`). | `horarios_owner` (solo migraciones), `horarios_app` (API, worker y toda la suite de tests; sin superusuario ni `BYPASSRLS`) y `horarios_platform` (`BYPASSRLS`, solo comandos y tareas de plataforma, nunca HTTP); `FORCE RLS`; organización fijada con `SET LOCAL` por transacción; sin contexto, el ORM lanza error tipado y la RLS devuelve cero filas. El usuario eligió `SET LOCAL` frente a la variable de sesión que recomendaba el `architect`: riesgo de transacciones largas en jobs con SMTP o Teams (ADR-002, «Riesgos de D2»). |
| D-46 | **Colas: tablas compartidas sin RLS con privilegios recortados, contrato obligatorio de jobs y un job por organización** (2026-12-01, `ADR-002`). | Payload solo con IDs y `organization_id`; jobs de plataforma en lista cerrada vigilada por test `arch()`; `failed_jobs.exception` saneada, retención de 7 días y purga por organización; el planificador despacha un job por organización que corre con `horarios_app`. Autovacuum de `jobs` [A MEDIR]. |
| D-47 | **Login con una sola URL: función `SECURITY DEFINER` acotada que devuelve solo el ID de la organización** (2026-12-01, `ADR-002`). | Un correo solo puede estar en una organización (D-49). `--organization` de los comandos recibe el `public_id` (ULID). Los tests de aislamiento van en el job «API (Pint, Larastan, Pest)», sin cambiar los checks requeridos. El 0.7 lleva su E2E real con rutas solo del entorno `testing` (INV-015 sin excepción). |
| D-48 | **`organization_id` lleva FK a la tabla raíz con `ON DELETE RESTRICT`; el prefijo de caché se resuelve por operación** (2026-12-02, revisión del tramo 2 del paso 0.7; spec `0.7` DEC-25 y DEC-26). | `ADR-002` no se modifica (los ADR son inmutables): el ADR-003 (modelo de datos núcleo, paso 0.8) **debe formalizar** DEC-25 y citar DEC-26 como mecanismo de su §8. Hasta entonces la fuente es la especificación del 0.7. |
| D-49 | **Un correo pertenece a una sola organización: el correo normalizado de inicio de sesión es único en toda la plataforma** (usuario, 2026-12-04; spec `0.8` DEC-49, DEC-66 y DEC-67; ADR-003). | Concreta D-47: la función de inicio de sesión devuelve como mucho una organización y la interfaz nunca pide elegir. El correo vive solo en `users` y la unicidad abarca también a los usuarios desactivados. Es la **única unicidad de negocio que no incluye `organization_id`**, junto con la identidad de Entra `tid`+`oid` (DEC-68), y queda en una lista cerrada que vigila el catálogo. **Riesgo aceptado**: dar de alta en una organización un correo que ya existe en otra falla, lo que revela a quien da de alta que ese correo está en uso en la plataforma; el 1.1 lo responde con un error genérico, auditado y con límite de intentos. Poco reversible una vez haya usuarios reales. |
| D-50 | **Cuarto rol de base de datos `horarios_resolver`, de solo lectura, para traducir el `public_id` de una organización** (usuario, 2026-12-05; spec `0.8` DEC-52 y DEC-75; ADR-003). Modifica D-45 («tres roles»). | `BYPASSRLS` y solo `SELECT (id, public_id)` en `organizations`; lo usa únicamente `OrganizationResolver`, en consola, por la conexión `pgsql_resolver`, vetada en HTTP y en trabajos de organización. `horarios_platform` no se amplía para esto. Credenciales propias; en el script de roles de desarrollo y CI en el 0.8 y en Quadlet en el 0.12. |
| D-51 | **Transacción por petición en cerrado** (usuario, 2026-12-08, #96; spec `0.9` y `ADR-004`). Modifica el comportamiento de `ResolveOrganization` del 0.7. | La transacción de la petición se **revierte si hay excepción o respuesta 5xx** y **se confirma con un 4xx devuelto con `return`**. Consecuencias: lo escrito en base de datos por una petición que lanza se pierde (sesión `database`, contadores de intentos, cupo de lecturas con el driver `database`); un controlador que escribe y después responde 403 o 422 conserva lo escrito (regla de revisión: autorizar y validar antes de escribir); `recordRead` con una respuesta revertida 2xx/3xx falla en cerrado con 500. |
| D-52 | **Los requisitos puramente documentales quedan exentos del E2E real de INV-015** (usuario, 2026-12-14; spec `0.11` OPEN-11-03). Matiza INV-015 sin sustituirla. | Solo si el requisito no tiene flujo de usuario y tiene comprobación automática con control positivo y demostración en rojo en CI (REQ-CORE-930). Un requisito con cualquier comportamiento de la aplicación sigue exigiendo su E2E real. |
| D-53 | **Una incidencia de seguridad se registra primero en un *security advisory* privado de GitHub** (usuario, 2026-12-15; `security-reviewer` del paso 0.11, M-1). Matiza `CLAUDE.md` §7 para `sev:crítica` de seguridad. | El repositorio es público: un issue con `sev:*` o título descriptivo delata una vulnerabilidad sin corregir. Si hace falta seguimiento público, solo un issue neutro sin etiqueta `sev:*` ni descripción («Incidencia de seguridad, ver advisory privado»). Aplica a `RUNBOOK.md` §4 y §5 y a `docs/security/isms/respuesta-incidentes.md`. |

> **Aclaración sobre el término «tenant»:** lo que el usuario llamó «tenant = branch» queda así: el **tenant técnico** es la organización (por D-02) y la **branch** es la unidad de negocio que ve el usuario. En la interfaz se dice «delegación» o «branch», nunca «tenant».

---

## 1. Visión y alcance

Una aplicación web para empresas de IT que gestiona:

1. **La estructura**: organización → branches (delegaciones, con código propio) → departamentos o equipos → personas.
2. **Los horarios del personal**: planificación semanal o mensual por equipo, con estados de día (presencial, teletrabajo, vacaciones, festivo, ausencia, intensiva, viaje…), horario de invierno y de verano, flexibilidad de entrada y salida, y validaciones automáticas.
3. **Las guardias de los equipos**: rotaciones, cobertura mínima, intercambios, compensación y descansos obligatorios.
4. **El teletrabajo**: cupos, presencia mínima por equipo y solicitudes.
5. **Las ausencias y vacaciones**: saldos, solicitudes y aprobaciones, con minimización de datos de salud.
6. **La identidad**: usuarios locales (con MFA) y **Microsoft Entra ID** (OIDC).
7. **Todo gestionable desde la interfaz gráfica**: un backoffice de plataforma (organizaciones) y una administración dentro de cada organización (branches, equipos, roles, calendarios y reglas).

**Modularidad (requisito explícito):** cada funcionalidad es un **módulo** (bounded context) que se activa por organización. Añadir una funcionalidad nueva consiste en crear un módulo con el generador, sin tocar los existentes (§6, `INV-007`).

---

## 2. Qué se hereda de `plataforma-educativa` y qué no

Criterio: se adopta lo que ya está probado y es independiente del dominio educativo. Se recorta lo que nació de restricciones que aquí no existen (menores, cuatro idiomas obligatorios, 52 módulos).

### 2.1 Stack

| Capa | En plataforma-educativa | Aquí | Motivo |
|------|------------------------|------|--------|
| Backend | Laravel 13, PHP 8.4, API REST modular por bounded contexts (`app/Modules/*`) | **Se adopta** | Patrón de módulos con autodescubrimiento de `ServiceProvider` y tests de arquitectura ya probados (`ADR-056`). |
| Frontend | Vue 3 + TypeScript + Vite, SPA | **Se adopta** | |
| UI | Tailwind 4 + shadcn-vue (Reka UI) + TanStack Table | **Se adopta** | La planificación es una rejilla intensiva: TanStack Table y la vista de calendario propia (§6, `SCHED`). |
| BD | PostgreSQL 19, RLS, `public_id` ULID, `TIMESTAMPTZ`, `text` | **Se adopta** | RLS por `organization_id` (D-02). |
| Caché | Redis con prefijo por tenant | **Se adopta** | |
| Colas | *Driver* `database`, dos workers (Horizon elegido y no instalado) | **Se adopta** (D-28) | Notificaciones, recálculo de validaciones y sincronización con Entra van a colas (`INV-012`). |
| Almacenamiento | API S3 (Garage en desarrollo y CI) | **No en la fase 1** (D-22) | Se incorpora cuando haya adjuntos. |
| PDF | WeasyPrint tras `PdfRenderer` (elegido, no instalado) | **Se difiere** | La impresión del cuadrante se hace con CSS de impresión, como en la CMDB. PDF solo si se pide. |
| Autenticación | Cookie de sesión `httpOnly` + CSRF (Sanctum SPA), MFA TOTP, Google OAuth, SSO OIDC/SAML por tenant | **Se adapta**: local + MFA TOTP + **Entra ID OIDC**. SAML y Google, no. | Entra ID habla OIDC. SAML solo añade superficie de ataque (`ADR-043` de PE ya lo argumentó). |
| Tests | Pest (paralelo y *shards*), Vitest, Playwright, **E2E real contra la API** | **Se adopta** | |
| Contenedores | Podman, `compose.yaml`, Quadlet en producción, WSL2 en desarrollo | **Se adopta** | |
| Repositorio | Monorepo `apps/api`, `apps/web`, `infra`, `docs` | **Se adopta** | La landing (`apps/landing`) **no**: es interna (D-01). |
| i18n | es, en, de, fr obligatorios | **Se adapta** (D-18): es-ES, en y pt-PT | Registro de idiomas ampliable sin tocar código. |
| Dependencias | Renovate (propone subidas), Dependabot (solo alertas de seguridad, sin `dependabot.yml`), Trivy (dependencias e imágenes) | **Se adopta tal cual** | Pediste «dependabot»: en PE, Dependabot **solo avisa y abre PR de seguridad**; las subidas normales las hace Renovate. Repetimos ese reparto para no tener PR duplicados. |

### 2.2 Proceso y configuración de Claude Code

| Pieza de PE | Aquí | Comentario |
|-------------|------|-----------|
| `CLAUDE.md` con la regla 0 («no ser un sí máquina»), protocolo de sesión, git, incidencias, documentación, invariantes, seguridad, despliegue y definición de terminado | **Se adopta y se reescribe** para este dominio | El de PE tiene 28 KB y referencia ~90 ADR. Aquí empieza corto (objetivo: <12 KB) y crece solo con reglas estables. |
| `memory.md` + `PLAN-IMPLEMENTACION.md` + nota viva por paso | **Se adopta** | |
| Ramas `main` / `staging` / `develop`, promociones por avance rápido y gancho `block-protected-branch.sh` | **Se adopta** | Con su test `test-block-protected-branch.sh`. |
| Gancho `format-on-edit.sh` (Pint, Prettier) | **Se adopta** | |
| Agentes: `architect` (opus), `spec-writer` (opus), `implementer`, `test-writer`, `security-reviewer`, `db-reviewer`, `doc-reviewer` (sonnet), `explorer`, `verificador`, `doc-precheck`, `janitor`, `traductor` (haiku) | **Se adoptan los 12**, con los prompts reescritos, **más `labor-reviewer`** (D-40) | `traductor` traduce de es-ES a en y pt-PT (D-18). |
| Skills: `aislamiento-tenant`, `permisos-y-roles`, `migracion-segura`, `postgres-rendimiento`, `auditoria`, `datos-personales`, `colas-y-workers`, `contenedores-y-red`, `frontend-spa`, `i18n`, `modulo-nuevo`, `pr-check`, `espera-ci`, `espera-e2e`, `cierre-de-sesion`, `depuracion`, `ahorro-de-cuota`, `asignacion-de-modelos` | **Se adoptan y se adaptan** | Se sustituyen las referencias a alumnos, centros y menores por organización, branch y empleados. |
| Plugins locales `paso-activo` y `linea-estado` (línea de estado con el paso activo) | **Se adoptan** | |
| Skill `revision-con-codex` y `.codex/config.toml` | **No se adopta** (D-19) | La revisión la hacen `security-reviewer`, `db-reviewer` y `doc-reviewer`. |
| Skills nuevas | **Se crean** | `reglas-laborales` (descansos, jornada máxima, guardias, teletrabajo: §7.2), `entra-id` (OIDC, validación de `tid`/`iss`/`aud`/`nonce`, PKCE, sincronización), `planificacion` (estados de día, validaciones, publicación) y `tiempo-y-turnos` (D-41). |
| MCP: `laravel-boost` (vía `podman exec`) y `playwright` | **Se adoptan** en `.mcp.json`, con versión fijada | GitHub y Context7, si se usan, en la configuración de usuario (`docs/SETUP-CLAUDE-CODE.md`), no en el repositorio. |
| `docs/` híbrida: módulos `REQ-XXX/{funcional,datos,api,permisos,operacion}.md`, ADR numerados e inmutables, manuales por rol, expediente de cumplimiento | **Se adopta** | ADR desde `ADR-001`. Las decisiones de PE que se reutilizan se citan («sigue `PE ADR-033`»), sin copiar su numeración. |
| Documentos raíz: README, ARCHITECTURE, SYSADMIN, SECURITY, PRIVACY, RUNBOOK, CHANGELOG, CONTRIBUTING | **Se adopta** | |
| Métricas de agentes (`docs/metricas-agentes.md`) | **Se adopta** | |

### 2.3 Lo que no se trae

- El dominio educativo completo: consentimientos de menores, familias, cursos y calificaciones.
- La landing pública y su despliegue en Cloudflare.
- SAML 2.0, login con Google y simulador de SSO genérico multiproveedor (en la fase 1 solo hay un proveedor: Entra).
- La resolución del tenant por subdominio: con una sola organización no hace falta (D-36).

---

## 3. Qué se reutiliza de `cmdb-enterprise-platform`

La CMDB usa **otro stack** (Node/Express, Prisma y Next.js con React). **No se copia código**: se reutiliza el **conocimiento del dominio**, que es lo valioso, y se reescribe en Laravel y Vue.

| Pieza de la CMDB | Uso aquí |
|------------------|----------|
| `staff-schedule`: estados de día (`PRESENCIAL`, `TELETRABAJO`, `VACACIONES`, `FESTIVO`, `FESTIVO_LOCAL`, `BAJA_MEDICA`, `BAJA_PATERNIDAD`, `INTENSIVO`, `INTENSIVO_TELETRABAJO`, `VIAJE`, `AUSENTE`) | Base del **catálogo de estados**, que aquí pasa a ser **configurable por organización**. Los estados de salud se rediseñan (§7.3). |
| Configuración por departamento: horas netas diarias, semanales y del viernes, pausa, horario de invierno y de verano, ventanas de entrada y salida flexibles, cupo mensual de teletrabajo, % mínimo de presencia, horario de servicio y franja de presencia obligatoria | Pasa a **reglas de horario por equipo**, con herencia **organización → branch → equipo → persona** (la CMDB solo tenía departamento y persona). |
| Periodo de verano global, con excepción por departamento | Se adopta, con un **calendario por branch** (cada delegación puede tener fechas distintas). |
| Planificación semanal con estados `DRAFT`/`PUBLISHED`, clonado de semana, sincronización de miembros y exportación | Se adopta. |
| Motor de validación con alertas `TELEWORK_QUOTA`, `TELEWORK_QUOTA_WEEK`, `WEEKLY_HOURS`, `DAILY_HOURS`, `PRESENCE_PCT`, `FLEX_RANGE`, `GUARDIA_COVERAGE`, `GUARDIA_UNIQUE` y `BAJA_CONFLICT` (WARNING/ERROR) | Se adopta como **motor de reglas puro** (sin E/S, testeable al 100 %), con sus tests portados. La CMDB tuvo que reinterpretar `GUARDIA_COVERAGE` a nivel de semana porque la guardia era un booleano `onGuard` en la entrada del día. **Aquí la guardia es una entidad propia** (§6, `ONCALL`), y esa reinterpretación desaparece. |
| Gestores de departamento (`DepartmentManager`) como autorización por fila | Se generaliza con **permisos con ámbito** (§5). |
| SSO de Microsoft: Authorization Code + PKCE, validación de `tid`, `iss`, `aud` y `nonce`, caché de JWKS, dominio permitido y aprovisionamiento automático | Se adopta **el diseño de seguridad**, implementado sobre `laravel/socialite` + proveedor de Microsoft o sobre una librería OIDC (lo decide `ADR-00x`, §12, paso 1.4). La configuración pasa de variables de entorno a **configuración por organización cifrada** (D-01: SaaS después). |
| Expediente ISMS (`docs/security/isms`): política de seguridad, análisis de riesgos, declaración de aplicabilidad (SoA), plan de respuesta a incidentes, acuerdos con proveedores, EIPD y BCP con RTO/RPO | Se adopta **la estructura** como plantilla del expediente de cumplimiento (§7, paso 0.11). |
| Sección de cumplimiento de su `CLAUDE.md` (OWASP Top 10, ISO 27001, RGPD, NIS2, ISO 22301 como criterios de aceptación) | Se adopta en el `CLAUDE.md` nuevo, adaptada a Laravel. |
| Sistema de **plugins dinámicos** (manifiesto, `vm` sandbox, firma Ed25519, aprobación a cuatro ojos) | **No se adopta.** Su propio código lo reconoce: «`vm` no es un mecanismo de seguridad». Cargar código en tiempo de ejecución en una app con datos de personal no es defendible ante ISO 27001 (A.8.19, A.8.32). La modularidad se consigue con **módulos compilados en el monolito, activables por organización** (§6). La extensibilidad externa se ofrece por **API y webhooks** (fase 2). |
| JWT de sesión | **No se adopta.** Cookie de sesión con CSRF, como en PE. |

---

## 4. Modelo organizativo y de tenancy

```
Plataforma (backoffice propio, fuera de cualquier tenant)
└── Organización                 ← tenant: RLS por organization_id
    ├── Branch (delegación)      ← código único por organización, cargado en tabla
    │     · zona horaria, país, comunidad autónoma, municipio → calendario laboral
    ├── Departamento / Área      ← opcional (D-16)
    ├── Equipo                   ← puede pertenecer a una o a VARIAS branches (D-02)
    │     · reglas de horario, cobertura mínima, rotaciones de guardia
    └── Persona ──── Usuario (credencial: local y/o Entra ID)
          · membresías: branch principal + branches adicionales, equipos (con fechas de alta y baja)
          · ubicación de trabajo: la de la branch principal o una propia, con vigencia (D-06) → festivos
```

**Reglas:**

- **Aislamiento fuerte** (RLS, scope global de Eloquent y prefijo de caché) por `organization_id`. Patrón de `PE ADR-033`: falla en cerrado cuando no hay tenant, incluido en jobs, comandos y tareas programadas.
- **La segregación por branch y por equipo la hacen los permisos con ámbito** (§5). Un test de arquitectura exige que toda consulta de un recurso con ámbito pase por su resolutor.
- **Persona y Usuario separados** (`PE ADR-034`): puede haber personas sin acceso (personal externo planificado) y una persona con identidad local y de Entra vinculadas.
- **Las membresías tienen vigencia** (`valid_from` y `valid_to`): un traslado de branch no reescribe la historia de los cuadrantes ya publicados.
- **Tabla de branches**: `code` único por organización e inmutable una vez usado (un cambio de código se modela como alta y baja con equivalencia). Se gestiona desde la UI y se carga por **importación CSV idempotente** (D-05, patrón de PE `1.1`).
- **Festivos por persona** (D-06, D-07): el festivo aplicable a una persona en una fecha es la unión de los festivos **publicados** de su país, su región y su municipio vigentes en esa fecha. Esta resolución es **un único servicio** (`HolidayResolver`) que consumen `SCHED`, `ABS` y `ONCALL`. Ningún módulo calcula festivos por su cuenta.
- **Zona horaria por branch** desde el primer día: una guardia 24×7 que cubre branches de varias zonas horarias se calcula en UTC y se muestra en la hora local de cada uno.

---

## 5. Roles y permisos (propuesta para decidir)

Los permisos son **granulares** (`modulo.recurso.accion`) y cada concesión lleva un **ámbito** (patrón de `PE ADR-044`). Los 8 roles de §5.2 son **predefinidos y clonables**, y cada organización puede crear roles propios (D-15).

**Vocabulario de ámbitos:** `organizacion` · `branch` (las branches asignadas) · `equipo` (los equipos que gestiona) · `propio`.

### 5.1 Plataforma (backoffice separado, patrón `PE ADR-046`: sesión y guard propios; un usuario de una organización nunca lo alcanza)

| Rol | Puede |
|-----|-------|
| Super Admin de plataforma | Crear, suspender y purgar organizaciones; activar módulos; ver la salud del sistema. **No ve datos de personas** salvo acceso de soporte (*break-glass*): con motivo declarado, por tiempo limitado, auditado y avisando a la organización. |
| Soporte de plataforma (fase 2 o 3, D-37) | Solo lectura de metadatos y diagnóstico. |

### 5.2 Organización

| Rol | Ámbito típico | Puede |
|-----|---------------|-------|
| **Administrador de organización** | organización | Configuración, branches, equipos, roles, calendarios, reglas, integración con Entra ID y módulos activos. |
| **RRHH / People** | organización o branch | Saldos y tipos de ausencia, aprobación final de vacaciones, **único rol que ve el motivo de las ausencias de categoría especial** (§7.3), informes de horas y compensaciones. |
| **Administrador de branch** | branch | Equipos, personas y calendario local de su branch. |
| **Gestor de equipo** | equipo | Planifica y publica cuadrantes, aprueba teletrabajo y ausencias en primer nivel, y gestiona las rotaciones de guardia de su equipo. |
| **Coordinador de guardias** | equipo u organización | Solo guardias, también entre equipos (por ejemplo, un NOC). |
| **Empleado** | propio, más lectura de su equipo | Consulta su cuadrante y sus guardias, y solicita teletrabajo, vacaciones e intercambios de guardia. |
| **Auditor / DPO** | organización, solo lectura | Registros de auditoría, informes de cumplimiento y exportaciones RGPD. Sin escritura. |
| **Visualizador** | branch | Ve quién está en la oficina y quién está de guardia (sin motivos ni detalle). Pensado para recepción o service desk. |

**Reglas:** se deniega por defecto (`INV-002`). Una persona puede tener **varios roles con distintos ámbitos** (por ejemplo, gestora del equipo A y empleada del equipo B). Separación de funciones: nadie aprueba sus propias solicitudes; recae en el siguiente nivel de la cadena (D-14). La **MFA es obligatoria para todo usuario local**; con Entra ID, la impone el acceso condicional de Microsoft (D-17).

---

## 6. Catálogo de módulos

Cada módulo vive en `apps/api/app/Modules/<Modulo>` y `apps/web/src/modules/<modulo>`. Declara sus permisos, sus dependencias y su entrada de navegación. Se activa por organización (patrón de `PE ADR-045`). La comunicación entre módulos es por interfaces y eventos de dominio (`INV-007`).

| Código | Módulo | Fase | Contenido |
|--------|--------|------|-----------|
| `CORE` | Núcleo | 0-1 | Organización, branches (con importación de códigos), personas, usuarios, configuración, auditoría y registro de módulos. |
| `AUTH` | Identidad | 1 | Login local, política de contraseñas, bloqueo por intentos, recuperación, sesiones activas, MFA TOTP con códigos de respaldo y **Entra ID OIDC**, con vinculación de cuentas y aprovisionamiento. |
| `PERM` | Autorización | 1 | Roles, permisos y ámbitos, vista previa de permisos efectivos y editor de roles. |
| `BO` | Backoffice | 1 | Organizaciones, módulos y acceso de soporte. Mínimo en la fase 1 (D-01). |
| `ORG` | Estructura | 1 | Departamentos, equipos (también entre branches), membresías con vigencia y responsables. |
| `CAL` | Calendarios | 1 | Festivos por país, región y municipio desde fuente oficial (D-07: Nager.Date tras `HolidayProvider` y CSV de boletín, con estados «propuesto» y «publicado» y su origen). `HolidayResolver` por persona y fecha (D-06). Periodos de verano o jornada intensiva por branch y horarios tipo. |
| `SCHED` | Planificación | 1 | Cuadrante semanal o mensual por equipo, catálogo de estados configurable, borrador y publicado con versiones, plantillas y patrones recurrentes, clonado, motor de validación (§3), vista por persona, por equipo y por branch, impresión y exportación. |
| `TELE` | Teletrabajo | 1 | Cupos (mensual y semanal, con excepción por persona), presencia mínima por equipo y día, solicitudes y aprobación, y referencia al acuerdo de trabajo a distancia (Ley 10/2021). |
| `ABS` | Ausencias y vacaciones | 1 | Tipos de ausencia configurables, saldos y devengo, solicitud, aprobación en uno o dos niveles, y conflictos con la cobertura. Minimización de datos de salud (§7.3). |
| `ONCALL` | Guardias | 1 | Tipos: **pasiva o localizable** (activa) y presencial (existe en el modelo, desactivada: D-08). **Plantillas de turno por equipo**, con varios turnos por día y horario propio (por ejemplo, 3 turnos en un festivo: D-09). **Asignación por día o por turno**, con rotación automática opcional. Niveles primario, secundario y escalado. **Clase regular o no regular** (extraordinaria, festivo local, festivo nacional), clasificada sola al cruzar con el festivo de la persona asignada, y extraordinarias con motivo y aprobación (D-10). Cobertura mínima, `EXCLUDE` contra solapes, intercambios con aprobación, validación de descansos (§7.2), **intervenciones** y compensación por clase con exportación para la nómina (D-11). |
| `NOTIF` | Notificaciones | 1 | Correo (SMTP de la empresa o M365: D-21), in-app y **Microsoft Teams** (D-25: canales por Workflows, D-33), con preferencias por persona y respeto a la desconexión digital (§7.2). |
| `ICS` | Calendarios externos | 1 | **Feed iCal** personal con URL secreta y revocable (sus turnos, guardias, ausencias aprobadas y festivos), suscribible desde Outlook (D-25). Sin datos de salud: la ausencia aparece como «Ausencia». |
| `REP` | Informes | 1 | Horas planificadas, teletrabajo, ausencias, guardias y compensaciones, con exportación CSV/XLSX para nómina (D-11). |
| `PRIV` | Derechos RGPD | 1 | Acceso y portabilidad (exportación de la persona), rectificación, supresión y retención automática. |
| `SYNC` | Sincronización con Entra | 2 | Microsoft Graph: personas, grupos → equipos, responsable (*manager*) y bajas automáticas al deshabilitar la cuenta (D-13). |
| `HOOK` | API e integraciones | 2 | Tokens de API por organización, webhooks salientes («guardia de hoy» para PagerDuty, Opsgenie o una herramienta de ITSM) y escritura directa en el calendario de Outlook vía Graph. |
| `TIME` | Registro de jornada | 3 (sin fecha) | Hoy se ficha con Cegid Visual Time, sin integración (D-29). Si se retoma: comparar lo planificado con lo fichado o crear un módulo propio. |
| `DESK` | Reserva de puesto | 3 | Puestos y salas por branch en función de la presencia planificada. |
| `SAAS` | Multi-organización comercial | 3 | Alta de organizaciones en autoservicio, planes y facturación (D-01). |
| `PWA` | Móvil | 3 | PWA instalable con notificaciones *push* (consultar la guardia y aceptar intercambios). |

**Generador de módulos** (`php artisan make:module`, patrón de `PE ADR-056` y sus *stubs*): se construye **en la fase 0**, no después, porque aquí la modularidad es un requisito explícito. Los **tests de arquitectura** garantizan que ningún módulo importa código interno de otro, que toda tabla con `organization_id` tiene RLS, que toda ruta lleva su permiso, etc.

---

## 7. Requisitos no funcionales y cumplimiento

> Ninguna lectura jurídica de este documento es asesoramiento legal. Todo lo marcado **[PVJ]** está *pendiente de validación jurídica* por la empresa (asesoría laboral y DPO).

### 7.1 Seguridad de la información

| Marco | Qué implica en el producto |
|-------|----------------------------|
| **ISO/IEC 27001:2022** (Anexo A) | Control de acceso con mínimo privilegio y ámbitos (A.5.15, A.5.18, A.8.2, A.8.3); autenticación segura y MFA (A.8.5); registro de auditoría inmutable y protegido (A.8.15); sincronización horaria (A.8.17); gestión de vulnerabilidades técnicas, con Trivy, Renovate y Dependabot (A.8.8); desarrollo seguro, revisión de código y pruebas de seguridad (A.8.25 a A.8.29); separación de entornos (A.8.31); gestión de cambios (A.8.32); copias de seguridad (A.8.13); y fugas de datos (A.8.12). **Expediente ISMS** con la estructura de la CMDB: política, riesgos, SoA, incidentes, proveedores, EIPD y BCP. |
| **ISO/IEC 27701** (aplica, D-26) | Extensión de privacidad sobre 27001. Se documentan los roles de responsable y encargado (D-01: hoy la empresa es responsable; en SaaS, la plataforma sería encargada). |
| **ISO 22301** (aplica, D-26) | **RTO 4 h y RPO 1 h** (D-23), restauración **probada** y procedimiento de reversión por entrega (heredado de PE §9). Redis no guarda nada que no pueda reconstruirse. |
| NIS2, ENS y SOC 2 | **No aplican** según el usuario (D-26). Aun así, se mantienen las buenas prácticas de cadena de suministro (dependencias justificadas, SBOM y firma) por ISO 27001 A.5.19 a A.5.21. |
| **OWASP ASVS 4.0 nivel 2** y OWASP Top 10 | Lista de comprobación de `security-reviewer`. |
| **Accesibilidad**: WCAG 2.2 AA / EN 301 549 | Definición de terminado. La rejilla de planificación debe poder usarse con teclado. |

### 7.2 Normativa laboral que el motor de reglas debe conocer [PVJ]

Son **reglas configurables con valores por defecto legales**, porque los convenios colectivos las modifican. El motor **avisa**; no decide por la empresa.

| Fuente (España) | Regla en el motor |
|-----------------|-------------------|
| Estatuto de los Trabajadores, art. 34.1 y 34.3 | Jornada máxima ordinaria (40 h semanales de promedio en cómputo anual), **12 h mínimas entre el final de una jornada y el comienzo de la siguiente** y máximo de 9 h ordinarias diarias, salvo convenio. |
| ET art. 34.4 | Pausa en jornadas continuadas de más de 6 h. |
| ET art. 37.1 | Descanso semanal mínimo de día y medio ininterrumpido. |
| ET art. 38 | Vacaciones de al menos 30 días naturales al año. |
| ET art. 34.9 y reforma del registro digital de jornada | Fuera del alcance del MVP (D-03), pero lo planificado debe poder compararse con lo registrado. |
| Jurisprudencia del TJUE sobre guardias (*Matzak*, C-518/15; C-344/19; C-580/19) | La guardia **presencial** es tiempo de trabajo. La **localizable** lo es según lo que limite a la persona. **El tiempo de intervención durante una guardia localizable es tiempo de trabajo** y cuenta para los descansos. Por eso `ONCALL` registra las activaciones. |
| Ley 10/2021 de trabajo a distancia | Voluntariedad y acuerdo por escrito: el cupo de teletrabajo referencia el acuerdo, no lo sustituye. |
| LOPDGDD, art. 88 (desconexión digital) | Las notificaciones respetan el horario de la persona salvo que esté de guardia. |
| LOPDGDD, art. 87 y RGPD, art. 88 | Tratamiento de datos en el ámbito laboral: información previa a la plantilla. No hay representación legal de los trabajadores (D-28): si llegara a haberla, se le informa antes de ampliar el tratamiento. |

| Fuente (Portugal) [PVJ] | Regla en el motor |
|-------------------------|-------------------|
| Código do Trabalho, art. 203 | Período normal de 8 h diarias y 40 h semanales. |
| CT art. 213 y 214 | Intervalo de descanso de 1 a 2 h sin más de 5 h seguidas; **11 h de descanso diario** (frente a 12 h en España: por eso el perfil es por país, D-31). |
| CT art. 232 y 238 | Descanso semanal de al menos 1 día; 22 días hábiles de vacaciones. |
| CT art. 165-171 y 199-A | Teletrabajo con acuerdo escrito; deber de no contactar en el descanso. |

El XIX Convenio TIC (España) se carga en el perfil **desde su texto vigente**; ninguna cifra suya se supone [PVJ]. Detalle y validaciones: skill `reglas-laborales`.

### 7.3 Protección de datos (RGPD y LOPDGDD)

- **Minimización de los datos de salud (art. 9 RGPD).** La CMDB guardaba `BAJA_MEDICA` como estado visible y lo enmascaraba al leer. **Aquí se va un paso más allá**: en el cuadrante, toda ausencia de categoría especial aparece solo como «Ausencia». El **tipo** concreto vive en una tabla separada, cifrada, visible solo para RRHH y con **auditoría de lectura** (patrón de PE §8). **Nunca se guarda un diagnóstico.** No hay adjuntos en el MVP (D-22).
- Registro de actividades de tratamiento (RAT) en `PRIVACY.md`. **EIPD revisada por el DPO** (D-28) antes de pasar a producción, que cubra las intervenciones de guardia, las ausencias y la integración con Entra y Teams.
- Derechos de acceso, portabilidad, rectificación y supresión desde la API (`PRIV`). La supresión respeta los plazos legales de conservación (la documentación laboral se conserva varios años [PVJ]): se seudonimiza en lugar de borrar cuando haya obligación de conservar.
- Política de retención configurable por tipo de dato y purga programada (en colas).
- Los registros de aplicación no contienen datos personales: solo identificadores.
- Alojamiento en la infraestructura de la empresa (D-20). Se documentan los terceros: Microsoft (Entra ID, Teams y correo de M365) y el proveedor de festivos (Nager.Date: no recibe datos personales, solo país y año).

### 7.4 Operación

- La app es *stateless*. Migraciones **expand/contract**. Los workers procesan trabajos de la versión anterior. Reversión probada (heredado de PE §9).
- Observabilidad: registros estructurados, `GET /api/health` y métricas. Diseño neutro (D-34).
- RTO 4 h y RPO 1 h (D-23).
- Rendimiento: rejilla de 3.000 personas × 1 mes con respuesta de la API p95 < 500 ms (D-24; objetivo a confirmar en la 1.12).

---

## 8. Invariantes del producto (primera versión)

- **INV-001** Aislamiento de organización a nivel de framework (RLS más scope global), nunca solo en el controlador.
- **INV-002** Autorización con ámbito verificada en cada endpoint. Se deniega por defecto.
- **INV-003** Auditoría de toda creación, modificación y borrado, y de la **lectura** de datos de categoría especial.
- **INV-004** Borrado lógico en las entidades críticas (personas, cuadrantes publicados y guardias).
- **INV-005** **Un cuadrante publicado no se edita en silencio**: cada cambio genera una versión nueva y una notificación a los afectados.
- **INV-006** API primero: la UI es un cliente más.
- **INV-007** Un módulo no importa código interno de otro. Se comunican por interfaces o eventos.
- **INV-008** Datos de salud separados, cifrados, con permiso propio y auditoría de lectura.
- **INV-009** Ningún literal visible en el código: todo pasa por el sistema de traducción.
- **INV-010** Validación de negocio siempre en el servidor. El motor de reglas es código puro y está probado.
- **INV-011** Fechas y horas en `TIMESTAMPTZ` (UTC). Las horas civiles recurrentes, en `time` con la zona horaria de la branch (patrón de `PE ADR-065`).
- **INV-012** Tareas pesadas en colas.
- **INV-015** Ningún requisito está implementado sin un test que lo cubra y referencie su ID, más su E2E real.
- Repositorio público: **nunca** datos reales, nombres de empleados o clientes, códigos de branch reales (D-05) ni secretos. Los datos de prueba, con `@example.com`, se generan con el *seeder* `REQ-SEED`.

---

## 9. Stack definitivo (versiones del backend verificadas en el paso 0.4: Laravel 13.44, PHP 8.4, Pest 5.3, Larastan 3.15, Pint 1.32, PHPUnit 13.4; frontend verificado en el paso 0.5: Vue 3.5.46, TypeScript 6.0.3, Vite 8.4, Tailwind 4.3.5, Vitest 5.1, Playwright 1.65)

| Capa | Elección |
|------|----------|
| API | Laravel 13 · PHP 8.4 · FrankenPHP (modo clásico) en la imagen de producción |
| Web | Vue 3.5 · TypeScript · Vite · vue-router · vue-i18n · Tailwind 4 · shadcn-vue · TanStack Table · @vueuse |
| BD | PostgreSQL 19 (RLS, `btree_gist` para impedir solapes de guardias con `EXCLUDE`) |
| Caché y colas | Redis 8 · colas `database` (dos workers) · planificador de Laravel |
| Identidad | Sanctum SPA (cookie + CSRF) · `pragmarx/google2fa` + `uqr` (TOTP) · Entra ID OIDC (librería según `ADR`, paso 1.4) |
| Tests | Pest 5 (paralelo y *shards*) · Larastan nivel 6 o superior · Pint · Vitest · Playwright (simulado y E2E real) · ESLint · vue-tsc · `lint:i18n` |
| Contenedores | Podman · `compose.yaml` con perfiles · Quadlet rootless en staging y producción · Traefik |
| CI | GitHub Actions (§10) |
| Correo | SMTP de la empresa o Microsoft 365 (D-21) · Mailpit en desarrollo |
| Festivos | Nager.Date (API pública) tras `HolidayProvider` + importación CSV (D-07) |
| SAST | Larastan (nivel objetivo 8) + **Semgrep CE** (PHP/Laravel) + CodeQL (TS) |

---

## 10. GitHub: repositorio, CI/CD y cadena de suministro

**Heredado de PE** (estado tras el 0.6: `ci-api`, `ci-web`, `ci-e2e-real`, `dependency-scan` sin escaneo de imágenes, `sast` y `renovate.json` están hechos; lo que dice «en *shards*», «detección de cambios», `build-images`, `quadlet-lint`, escaneo de imágenes, SBOM, cosign y Scorecard está **aplazado al 0.12/0.13**):

- `ci-api.yml`: Pint, Larastan, Pest en *shards* y tests de concurrencia.
- `ci-web.yml`: ESLint, `lint:i18n`, vue-tsc + build, Vitest y Playwright simulado.
- `ci-e2e-real.yml`: E2E contra la API real, con detección de cambios y agregador como check requerido.
- `build-images.yml`: imágenes multietapa en GHCR, etiquetadas por SHA y versión; `quadlet-lint`; guarda «sin `proxy_pass`»; purga de imágenes antiguas.
- `dependency-scan.yml`: Trivy de `composer.lock` y `package-lock.json` (HIGH y CRITICAL), más el escaneo de imágenes.
- `renovate.json`: lunes antes de las 6:00 (Europe/Madrid), menores agrupadas y mayores una por PR, `automerge: false`, alertas de seguridad a cualquier hora.
- **Dependabot**: alertas y PR de seguridad activados en el repositorio, **sin** `dependabot.yml`.
- `.trivyignore` con caducidad (`exp:`) e issue de seguimiento.

**Propuestas nuevas** (son gratuitas en un repositorio público):

- **CodeQL** para JavaScript/TypeScript y **Semgrep CE** para PHP/Laravel (`sast.yml`, D-28), porque CodeQL no analiza PHP.
- **Secret scanning con push protection** y **private vulnerability reporting** (para `SECURITY.md`).
- **OpenSSF Scorecard** y **SBOM** (Trivy o Syft) adjunto a cada imagen. Firma de imágenes con **cosign** (*keyless*, OIDC de GitHub): evidencia directa para A.8.30 y NIS2 (cadena de suministro).
- Acciones de terceros **fijadas por SHA** (PE ya lo hace con alguna, aquí se generaliza) y `permissions:` mínimos por job.
- Protección de `develop`, `staging` y `main`: checks requeridos y sin `force push` ni borrado en las tres, historial lineal solo en `staging` y `main` (D-44); **PR obligatorio solo en `develop`** (`staging` y `main` avanzan por avance rápido, sin PR). El CODEOWNERS existe pero no se exige su revisión (un solo mantenedor). Detalle en el paso 0.6.

**Tokens y credenciales:**

- **Desarrollo local**: `gh` ya está autenticado como `pirexia` con un PAT *fine-grained*. Para crear el repositorio y configurar la protección necesita **Administration: write** sobre ese repositorio. Se comprueba en el paso 0.1, antes de crear nada.
- **CI**: solo `GITHUB_TOKEN` con permisos mínimos por job. Ningún PAT personal en *secrets* del repositorio.
- **Servidores**: PAT de **solo lectura de paquetes** (`read:packages`) para descargar de GHCR, guardado en el gestor de secretos del host, no en el repositorio.
- **Renovate**: la GitHub App, no un token.
- **Entra ID**: el registro de aplicación y su secreto (o certificado, preferible) los crea la empresa. Viven cifrados en la base de datos (configuración por organización) o como secreto de Podman; nunca en Git.

---

## 11. Entornos

| Entorno | Dónde | Datos |
|---------|-------|-------|
| Desarrollo | WSL2 + Podman (`compose.yaml`) | Solo sintéticos (`REQ-SEED`) |
| CI | GitHub Actions | Solo sintéticos |
| Staging | Infraestructura de la empresa (D-20), Quadlet rootless | Solo sintéticos |
| Producción | Infraestructura de la empresa (D-20) | Reales |

Entra ID en desarrollo: **solo el simulador OIDC** (D-32). La primera prueba con Entra real se hace en staging, y es puerta obligatoria antes de producción. Para que el E2E del CI no dependa de Microsoft, habrá un **simulador OIDC local** (patrón `_sso-simulator` de PE), solo en `local` y `testing`.

---

## 12. Fases y pasos

> Cada paso cabe en una o dos sesiones, termina con el repositorio compilable y los tests en verde, y actualiza `memory.md`. Notación: **[OPUS]** especificación y arquitectura, mediante los agentes `architect` y `spec-writer` (la sesión sigue en Sonnet) · **[SONNET]** implementación · **[HAIKU]** mecánico. ⚠️ = paso crítico (revisión de seguridad obligatoria).

### FASE 0 · Cimientos

> Objetivo: repositorio, proceso, entorno y esqueleto multi-organización funcionando y verificados por tests.

- [x] **0.1 · Repositorio en GitHub** [HAIKU, con confirmación del usuario en cada acción externa] · **completado el 2026-11-30**
  1. ✅ Token de `gh` verificado (Administration sobre el repositorio).
  2. ✅ `.gitignore`, `LICENSE` propietaria (D-27, D-38), `README.md`, `CLAUDE.md` v0, `memory.md` y este plan en el commit inicial de `main`.
  3. ✅ `pirexia/gestor-horarios` público (creado por el usuario en la web), ramas `main`, `develop` y `staging`.
  4. ✅ Dependabot alerts y security updates, secret scanning con push protection y private vulnerability reporting. **CodeQL e instalación de Renovate pasan al 0.6**: sin código, CodeQL falla por no detectar lenguajes, y Renovate sin `renovate.json` abre un PR de bienvenida con su configuración por defecto.
  5. Protección de ramas: en el 0.6, cuando existan los checks.
  6. ✅ 33 etiquetas en una lista cerrada (`sev:*`, `tipo:*`, `mod:*`, `requiere-adr` y `bloqueado`), sin las de GitHub por defecto ni etiquetas por requisito. Plantillas de issue (error y mejora; sin issues en blanco; las vulnerabilidades van a private vulnerability reporting) y de PR.
  **Salida**: repositorio público con escaneo de secretos y de dependencias, sin ningún secreto. **Pendiente del usuario**: restringir el token a los repositorios necesarios (ahora tiene acceso a todos).

- [x] **0.2 · Configuración de Claude Code** [OPUS] · **completado el 2026-11-30**
  `CLAUDE.md` v0.2.0 (12 KB, misma numeración que la v0.1), `.claude/settings.json` (permisos *allow*/*deny*/*ask* adaptados a `horarios-`, sin Codex), ganchos `block-protected-branch.sh` (105/105 casos en su test) y `format-on-edit.sh`, **13 agentes** (D-40), **22 skills** (18 adaptadas y 4 nuevas: `reglas-laborales`, `entra-id`, `planificacion` y `tiempo-y-turnos`, D-41), plugins `paso-activo` y `linea-estado` (con `staging` como rama protegida), `.mcp.json` (`laravel-boost` y `playwright` con versión fijada), `.worktreeinclude`, `docs/SETUP-CLAUDE-CODE.md`, `docs/modulos/_PLANTILLA/`, `docs/adr/README.md`, `docs/metricas-agentes.md` y `CHANGELOG.md`. Perfil laboral de Portugal añadido al §7.2 [PVJ].
  **Pendiente de comprobar en una sesión nueva** (la configuración se carga al arrancar): `/agents`, la línea de estado y el panel `/paso-activo` (lista en `docs/SETUP-CLAUDE-CODE.md` §6).

- [x] **0.3 · Entorno de desarrollo** [SONNET] · **completado el 2026-11-30**
  Alcance real: `compose.yaml` con postgres 18, redis y mailpit (api y worker pasan al 0.4 y web al 0.5, junto a su Containerfile; el simulador OIDC nace en un paso por fijar antes del 1.4; `infra/lib/container-runtime.sh` pasa al 0.12, cuando haya despliegue (se pospuso al cerrar el 0.4); puertos PE + 10 reservados en `SYSADMIN.md`). Plan original: `compose.yaml` (postgres 18, redis, api, web, mailpit, y worker en un perfil aparte), red externa propia (`horarios-net`) y prefijo `horarios-` en contenedores y volúmenes. Puertos propios que no chocan con PE, porque los dos corren a la vez (D-28), y un perfil reducido para no pasar del límite de memoria de `.wslconfig`. `SYSADMIN.md`.

- [x] **0.4 · Esqueleto de la API** [SONNET] · **completado el 2026-11-30** (PR #5, mezclado sin CI: aún no existe hasta el 0.6)
  Laravel 13 en `apps/api`, `app/Modules/` con autodescubrimiento, `GET /api/health`, OpenAPI, Pest, Larastan y Pint. Containerfile multietapa.
  Alcance real (`ADR-001`): OpenAPI **a mano** partido en `openapi/paths/*.yaml`, con `OpenApiTest` que cruza rutas y especificación; `infra/containers/api/Containerfile` con destinos `dev` y `prod`; `ModuleLoader` + `modules:cache`/`modules:clear` (enganchados a `optimize`) probados con módulos de `tests/Fixtures`; `GET /api/health` en `app/Http` (público a propósito, 503 sin detalle); `api` en el compose (8010) y `worker` en el perfil `worker`. Se quitaron del esqueleto el modelo `User` y sus migraciones (AUTH, paso 1.2), Vite, `web.php` y las guías de Boost. Pendiente de pasos posteriores: `php artisan optimize` en la imagen `prod` o su arranque (0.12 y 0.13), `infra/lib/container-runtime.sh` (se pospone a cuando haya despliegue, 0.12) y `make:module`, hecho en el 0.10 (spec `docs/specs/0.10-generador-modulos.md`).

- [x] **0.5 · Esqueleto del frontend** [SONNET] · **completado el 2026-11-30** (sin CI: aún no existe hasta el 0.6)
  Vue 3 en `apps/web`, Tailwind y shadcn-vue, router, cliente de API con errores tipados, i18n con registro de idiomas ampliable (es-ES, en y pt-PT: D-18), Vitest y Playwright. Containerfile con nginx de estáticos.
  Alcance real: versiones exactas (Vue 3.5.46, TypeScript **6.0.3** porque `typescript-eslint` 8.74 no admite la 7, Vite 8.4, Tailwind 4.3.5, Reka UI 2.12, TanStack Table 9.3.1, vue-i18n 11.4.24); **sin pinia** hasta que haya estado compartido (AUTH, fase 1). `apiFetch` + `ApiError`/`NetworkError`; ESLint prohíbe `fetch` directo y `localStorage`. `lint:i18n` propio. E2E `simulado` (3) y `real` (1, demostrado en rojo con la API parada). `Containerfile` con `dev`/`build`/`prod` y servicio `web` (5183). **Aplazado**: `@tanstack/vue-table` y `lucide-vue-next` (no se instalan hasta que algo los use: el `DataTable`, con la primera tabla real, y los iconos, con el primer componente de shadcn que los pida), `@vueuse` (§9, sin uso todavía), CSP definitiva y enrutado de `/api` en prod (0.12). Los Vitest del esqueleto no citan ID de requisito (aún no hay REQ; solo el E2E cita INV-009); desde la fase 1 cada test cita el suyo (INV-015). Riesgo registrado: 5 avisos moderados de `npm audit` en herramientas de test.

- [x] **0.6 · CI/CD** [SONNET] · **completado el 2026-11-30** (PR #9, #11 y #12; `doc-precheck` y `doc-reviewer` pasados)
  Los workflows de §10, Renovate (`renovate.json` primero, luego instalar la app: hecho) y Trivy. Activar CodeQL. Protección de ramas con checks requeridos. **Prueba de que cada check falla cuando debe** (norma de PE: un control no probado no cuenta).
  Alcance real (PR #9, `a7d82b7`): `ci-api`, `ci-web`, `ci-e2e-real`, `dependency-scan` (Trivy) y `sast` (Semgrep CE + CodeQL), `renovate.json`, `.trivyignore`, `CODEOWNERS`; acciones fijadas por SHA y permisos mínimos. **Aplazado al paso de despliegue (0.12/0.13)**: `build-images` (GHCR, SBOM, cosign), `quadlet-lint` y OpenSSF Scorecard, porque aún no hay Quadlet ni staging que probar. Sin *shards* de Pest ni detección de cambios en el E2E real: con 14 tests y ~1 min por job no compensan, y un check requerido con filtro de rutas bloquearía los PR. **Protección de ramas** (API clásica, aplicada a administradores): `develop` con PR obligatorio (0 aprobaciones: un solo mantenedor), 7 checks requeridos y **sin historial lineal obligatorio** (D-44: admite el *merge commit* de la reconciliación de un arreglo urgente); `staging` y `main` sin PR, para no impedir el avance rápido de §3, pero con los 7 checks, historial lineal, sin *force push* ni borrado (en `develop`, sin historial lineal obligatorio por D-44). «Solo squash» no se impone a nivel de repositorio (es norma de §3); el historial lineal de `staging` y `main` ya impide allí los *merge commits*. **Checks requeridos, con su nombre exacto** (renombrar un job rompe la protección sin avisar): «API (Pint, Larastan, Pest)», «Web (ESLint, i18n, vue-tsc, build, Vitest, E2E simulado)», «E2E real (SPA + API real + PostgreSQL)», «Trivy (composer.lock y package-lock.json)», «Semgrep (PHP y Laravel)», «CodeQL (JavaScript y TypeScript)» y «CodeQL» (el resultado de *code scanning*, que no es un job del workflow). **Rama por defecto del repositorio: `develop`** (cambiada en el 0.6): Renovate y los escaneos programados leen la rama por defecto, y `renovate.json` solo existía en `develop`. **Renovate**: app instalada, lee `renovate.json` (Dependency Dashboard #14); el PR de bienvenida #13 se cerró sin mezclar. Propone subidas que contradicen decisiones (TypeScript 7, PostgreSQL 19, Node 26) y avisa de «Config Migration Needed»: pendiente de reglas en `renovate.json`. **Prueba de que cada check falla**: PR desechable #10 (cerrado sin mezclar), 7 rondas con un fallo deliberado por check; fallaron Pint, Larastan, Pest, ESLint, `lint:i18n`, build (`vue-tsc`), Vitest, E2E simulado, E2E real (API rota y expectativa errónea), Trivy (lodash 4.17.15, CVE-2020-8203), Semgrep y CodeQL. **Hallazgo**: con `p/php` y `p/owasp-top-ten` (29 reglas) Semgrep no marca `eval` con argumento literal ni `$_GET` directo; sí `exec`, `unserialize` y `md5` con entrada del usuario. Cobertura a ampliar (`p/laravel`, `p/security-audit` o reglas propias). **Sin verificar en vivo**: el rechazo del push directo a `develop` y que el avance rápido a `staging`/`main` pase con los checks requeridos; se comprobará en el primer PR y en la primera promoción.

- [x] **0.7 · Núcleo multi-organización** [OPUS + SONNET] ⚠️ · **completado el 2026-12-04** (PR #32, #44, #46, #58, #60 y el PR de cierre (`chore/cierre-paso-0-7`); `security-reviewer`, `db-reviewer`, `doc-precheck` y `doc-reviewer` pasados)
  `ADR-002`: aislamiento por `organization_id` (RLS + scope + caché + jobs), siguiendo `PE ADR-033` y adaptándolo. Tests de aislamiento sobre PostgreSQL real que fallen si una organización alcanza datos de otra. **A decidir aquí (hallazgo del `db-reviewer` del 0.4, sev:media)**: las tablas `jobs`, `job_batches` y `failed_jobs` no llevan `organization_id` ni RLS y su `payload` y `exception` pueden contener datos de una organización. Decidir: jobs solo con IDs y `organization_id`, middleware de job que fije la organización, roles sin `BYPASSRLS`, poda programada (`queue:prune-failed`, `queue:prune-batches`) y la excepción en `ARCHITECTURE.md` y en el RAT.
  Alcance real: especificación `docs/specs/0.7-nucleo-multiorganizacion.md` (REQ-CORE-001 a 056, DEC-23 a 45, la 1.1 desde REQ-CORE-100 por DEC-46 de la spec 0.8; antes REQ-CORE-060). Tres roles (`horarios_owner`, `horarios_app`, `horarios_platform`; el 0.8 añade un cuarto, `horarios_resolver`, D-50), RLS con `FORCE` como barrera primaria, `OrganizationScope` y `OrganizationBuilder` como capas secundarias, caché con prefijo por organización, contrato de jobs con estampado y guardas, planificador y purga, servicio `scheduler`, E2E real de aislamiento (3 APIs con `php -S`, sabotaje visto en rojo) e imagen de producción sin `tests/`. Entregas: tramo 1 (#32), tramo 2 (#44), 3a (#46), 3b (#58), 3c (#60) y cierre. **Quedan abiertos por diseño** (issues): #28 (entornos y `sslmode`, 0.12), #29 y #66 (particiones y alcance del Builder, 0.8/ADR-003), #31 (función del login, 1.2), #34 y #40 (resolución real de `public_id`, 0.8), #35 y #41 (sesión y limitador, 1.2), #38, #39, #47 a #50, #52 a #55 y #61, #62, #63, #64 y #65 (`sev:baja`), #59 (alertas de Dependabot, rama `chore/` aparte). **El ADR-003 (0.8) debe formalizar DEC-25 y DEC-26 (D-48) y dejar escrito el alcance de la tercera capa y las FK compuestas `NO ACTION`.** La auditoría de la purga llega con el 0.9.

- [x] **0.8 · Modelo de datos núcleo** [OPUS + SONNET] · **completado el 2026-12-08** (PR #72, #76, #86, #87 y el PR de la entrega 4; `db-reviewer`, `security-reviewer`, `doc-precheck` y `doc-reviewer`)
  `ADR-003`: `organizations`, `branches` (código, zona horaria y ubicación), `people`, `users`, `user_identities` (local y Entra), `roles`, `permissions`, `role_assignments` **con ámbito**, `modules`, `module_subscriptions` y `audit_logs` (solo anexar). Convenciones de tipos de `PE ADR-029`.
  Alcance real (especificación `docs/specs/0.8-modelo-datos-nucleo.md`, APROBADA el 2026-12-05; `ADR-003` ACEPTADA; DEC-46 a DEC-91; D-49 y D-50): REQ-CORE-060 a 083, REQ-AUTH-001 a 006 y REQ-PERM-001 a 006 (36 requisitos). Además de las tablas anteriores: `role_permissions` (ámbito por permiso, sin denegaciones), plantillas de rol (`role_templates`, `role_template_permissions`), estados de organización (`activa`, `suspendida`, `archivada`, `en_purga`) con disparadores, cuarto rol `horarios_resolver` para traducir `public_id`, privilegios explícitos sin valores por defecto, `createPartitioned()` y partición anual de `audit_logs`. Entregas: 1 de 4 (cimientos de esquema, PR #76) el 2026-12-07; 2 de 4 (organización, branches y personas), 3 de 4 (usuarios, identidades, roles, permisos, catálogo de módulos y sincronización de plantillas; DEC-91) y 4 de 4 (`module_subscriptions`, `audit_logs` con particiones 2026 a 2028, E2E real sobre `branches` y `RUNBOOK.md` mínimo) el 2026-12-08. Reversión de las migraciones de la entrega 4 probada. **Quedan abiertos** (issues): #77 a #82, #84, #91 y #92 (`sev:baja`), #88 a #90 (`sev:media`, pasos 0.9, 1.1, 1.2, 1.4, 1.5 y 1.6).

- [x] **0.9 · Auditoría e i18n transversales** ⚠️ [SONNET]
  Auditoría automática en el ciclo de vida del ORM, auditoría de lectura de datos sensibles y detección de literales sin traducir.
  Completado el 2026-12-10 (spec `docs/specs/0.9-auditoria-i18n.md`, `ADR-004`, D-51; REQ-CORE-057, 058 y 084 a 099; PR #97, #98, #100, #102 y el de cierre). Entregas: 1 auditoría de escritura y transacción por petición en cerrado; 2 lectura sensible con cupo y «no encontrado» indistinguible; 3 `platform_audit_logs`, colas y sincronización de plantillas auditadas, con E2E de consola; 4 i18n (registro de idiomas, paridad, claves, literales, `lint:i18n`, E2E de idioma). Cierre: `security-reviewer` (sin críticos ni altos; 3 medios corregidos: atributos sensibles con política `oculto` y cifrado, `queue:clear` y `queue:retry-batch` vetados, `ModelNotFoundException` global y reglas contra `*OrFail`; #99), `db-reviewer` (3 bajos) y `doc-reviewer` (3 medios y 6 bajos corregidos). **#90 sigue abierto hasta los pasos 1.1 a 1.5** (cobertura por tabla en la spec §5.9); #91 se cierra con el PR de cierre y #79 sigue abierto (falta comprobar la paridad de cambios posteriores del padre). Abiertos de este paso: #103 (`validation.php`, antes del 1.1). Tarea del usuario: `apps/api/.env.example` (`APP_LOCALE=es`, `APP_FALLBACK_LOCALE=es`, `AUDIT_READ_QUOTA_PER_MINUTE=30` y `CACHE_STORE=redis`: con el driver `database` el cupo de lecturas no limita).

- [x] **0.10 · Generador de módulos y tests de arquitectura** ⚠️ [SONNET]
  `make:module` con *stubs* (*provider*, rutas, migración con RLS, test de aislamiento, test de registro e idioma) y reglas `arch()` (§6). Se adelanta respecto a PE porque la modularidad es un requisito.
  Completado el 2026-12-14 (spec `docs/specs/0.10-generador-modulos.md`, DEC-126 a 148; REQ-CORE-900 a 914; PR #110, #112, #114 y el de cierre; ⚠️ por decisión del usuario, R-01). Entregas: 1 descriptor, registro de módulos, alias provisionales `permission` y `module-enabled` que deniegan (403) y reglas de ruta, frontera, propiedad de tablas y estructura; 2 `make:module` (solo `local` y `testing`, nunca sobrescribe, `--dry-run`), *fixture* dorado `ZFIX` regenerado idéntico y test de aislamiento generado; 3 frontera y registro de módulos en la SPA (`apps/web/scripts/module-rules.mjs`) y E2E real del dorado (26/26, en rojo con la función rota). El esqueleto web de un módulo queda para el 1.7. Cierre: `security-reviewer` (sin críticos ni altos; 4 medios y 2 bajos corregidos), `db-reviewer` (1 medio y 3 bajos corregidos), `traductor` (2 claves), `doc-precheck` y `doc-reviewer`. Pest 1406 correctos y 8 omitidos, Pint y Larastan en verde. Desviaciones y límites conocidos en la spec §17. **Abiertos**: #113 (`sev:baja`, `APP_KEY` del E2E local); por abrir (`sev:baja`) B-1 (symlinks y carrera en `make:module`) y B-4 (el registro valida menos de lo que dice su docblock). Tarea del usuario: `apps/api/.env.example` (ver 0.9).

- [x] **0.11 · Expediente de cumplimiento y documentación raíz** [OPUS]
  `docs/cumplimiento/` (matriz de normas de §7, preguntas abiertas e índice de evidencias, **sin evidencias en Git**), `docs/security/isms/` (estructura de la CMDB), `ARCHITECTURE.md` (el README lo enlaza; recoge los ADR y la visión de módulos, capas y flujos), `SECURITY.md`, `PRIVACY.md` (RAT), `RUNBOOK.md`, `CONTRIBUTING.md`, `CHANGELOG.md` y plantilla `docs/modulos/_PLANTILLA/`.
  Completado el 2026-12-14 (spec `docs/specs/0.11-expediente-cumplimiento.md`, DEC-149 a 162, D-52 y D-53; REQ-CORE-915 a 930; PR #127 a #131 y el de cierre). Alcance completo por decisión del usuario; OPEN-11-01 a 10 con la opción recomendada. Entregas: 1 `lint:docs` (D1 a D12) en el job requerido de la web y plantilla de módulo; 2 `ARCHITECTURE.md`, `CONTRIBUTING.md` y README; 3 `SECURITY.md`, `RUNBOOK.md` y `SYSADMIN.md`; 4 `PRIVACY.md` (RAT) y `docs/cumplimiento/`; 5 `docs/security/isms/` de nivel producto. Cierre: `security-reviewer` (sin críticos ni altos; 3 medios y 6 bajos corregidos), `labor-reviewer` (sin críticos ni altos; 3 medios y 3 bajos corregidos), `doc-precheck` y `doc-reviewer`; rojo de `lint:docs` demostrado en CI en la rama de cierre (PR #132): sabotaje `aca1a10` (quita el aviso de borrador de `PRIVACY.md`, regla D8), job web en rojo en el paso `lint:docs` (run 49395853381), revertido en `ae433ac`. Todo el expediente es borrador sin valor jurídico hasta el DPO (D-35). **Abiertos**: CMP-OPEN-01 a 17 (DPO y asesoría laboral), #123 y #124 (`sev:baja`).

- [ ] **0.12 · Imágenes, Quadlet y secretos** [SONNET]
  Imágenes en GHCR, unidades Quadlet (`PE ADR-037`/`ADR-028`: red externa, `Wants=`+`After=` y ninguna IP escrita a mano), SBOM y firma. Tarea: revisar la tabla de controles de `SECURITY.md` §5 antes de exponer una instancia.
  **En cierre (2026-12-15)**: spec `docs/specs/0.12-imagenes-quadlet-secretos.md` aprobada con OPEN-12-01 a 18 en la opción recomendada (REQ-CORE-931 a 960, DEC-163 a 180); entregas #134 (API lista para desplegar), #136 (web de producción: CSP y cabeceras), #137 y #138 (`build-images`: GHCR, SBOM, firma cosign sin claves, promoción por digest, bases por digest), #139 (Quadlet, matriz de secretos, `quadlet-lint`), #140 (humo de despliegue con Podman: E2E real del paso), #141 (Scorecard) y #142 (ADR-005 en PROPUESTA, RUNBOOK §8, SYSADMIN, SECURITY §5). Decisión del usuario: las órdenes `queue:*` entran en la lista de consola de la guarda. **Verificado en CI real**: humo con Podman 5.7.0 (migraciones, RLS, guardas, reinicios, rotación de `horarios_app`, reversión), publicación, firma y verificación de API y web, `quadlet-lint`. **Pendiente de cierre**: demostraciones en rojo en CI (REQ-CORE-960), checks requeridos (OPEN-12-09, requiere confirmación del usuario), aprobación del ADR-005, promoción a `staging`/`main` y escaneo semanal sin verificar. **Abiertos**: #135 (guarda con `APP_ENV=local`, M-3 sin decidir), #143 (humo e imagen publicada son construcciones distintas), #144 (consola sin E2E).

- [ ] **0.13 · Infraestructura de la empresa** ⚠️ *bloqueante antes de cualquier dato real*
  Con el equipo de sistemas: VM de staging y de producción (D-20), DNS y certificados internos, cuenta de servicio SMTP o M365 (D-21), copias con PITR (D-23) y una copia fuera del host (inmutable), monitorización (D-34) acceso de despliegue desde GHCR y alarma de partición anual de auditoría (RUNBOOK §1.5).

**Salida de la fase 0**: aislamiento verificado por tests, pipeline en verde y falla cuando debe, y generador de módulos operativo.

### FASE 1 · MVP: planificación, teletrabajo, ausencias y guardias

> Objetivo: una organización real gestiona un trimestre completo de cuadrantes y guardias sin hoja de cálculo paralela.

**Bloque A · Identidad y acceso**
- [ ] **1.1 · `CORE`: organización, branches y personas** [OPUS + SONNET]. Configuración, CRUD de branches con importación CSV de códigos, personas y usuarios, invitaciones y consulta de la auditoría.
- [ ] **1.2 · `AUTH`: autenticación local y sesiones** [SONNET] ⚠️. Cookie + CSRF, política de contraseñas, bloqueo por intentos, recuperación, inactividad, sesiones activas y cierre remoto.
- [ ] **1.3 · `AUTH`: MFA TOTP** [SONNET] ⚠️. Códigos de respaldo, obligatoriedad por rol y restablecimiento por un administrador.
- [ ] **1.4 · `AUTH`: Microsoft Entra ID (OIDC)** [OPUS + SONNET] ⚠️. Configuración por organización desde la UI, que cifra el secreto o certificado (D-01). Validación de `tid`, `iss`, `aud` y `nonce`, PKCE y dominios permitidos. Por defecto, solo emparejamiento; JIT opcional por organización (D-12). Mapeo de grupos de Entra a roles con ámbito (D-13). Simulador OIDC para los tests. Coexistencia con usuarios locales (por ejemplo, personal externo sin cuenta corporativa).
- [ ] **1.5 · `PERM`: roles, permisos y ámbitos** [OPUS + SONNET] ⚠️. Resolutores de ámbito por branch, equipo y propio. Editor de roles y vista previa de permisos efectivos. Separación de funciones.
- [ ] **1.6 · `BO`: backoffice de plataforma mínimo** [SONNET] ⚠️. Superficie y sesión propias, organizaciones, módulos y acceso de soporte auditado.

**Bloque B · Interfaz base**
- [ ] **1.7 · Design system, *shell* y navegación** [SONNET]. Tema y modo oscuro, navegación por módulos activos y permisos, selector de branch y equipo, y panel de inicio por rol («hoy»: quién está en la oficina, quién teletrabaja y quién está de guardia).
- [ ] **1.8 · Tablas de datos y exportación** [SONNET]. `DataTable` con TanStack (patrón de `PE ADR-054`).

**Bloque C · Dominio**
- [ ] **1.9 · `ORG`: departamentos, equipos y membresías** [OPUS + SONNET]. Equipos entre branches, vigencias y responsables.
- [ ] **1.10 · `CAL`: festivos, calendarios y periodos** [OPUS + SONNET]. `HolidayProvider` (Nager.Date) e importación CSV, flujo de propuesto a publicado, ubicación de la persona con vigencia y `HolidayResolver` (D-06, D-07). Verano e intensiva por branch, horarios tipo y herencia de reglas (organización → branch → departamento → equipo → persona).
- [ ] **1.11 · `SCHED`: motor de reglas** [OPUS + SONNET]. Port del `validationEngine` de la CMDB como código puro con sus casos de prueba, más las reglas de §7.2.
- [ ] **1.12 · `SCHED`: cuadrante** [OPUS + SONNET] (probablemente en dos o tres sub-pasos). Rejilla semanal y mensual, edición masiva, plantillas y patrones, borrador, validación, publicación y versiones (`INV-005`), clonado, vistas por persona, equipo y branch, impresión y exportación.
- [ ] **1.13 · `TELE`: teletrabajo** [SONNET]. Cupos, presencia mínima, solicitudes y aprobación.
- [ ] **1.13b · Motor de aprobaciones** [OPUS + SONNET]. Cadenas configurables por tipo de solicitud, delegación y regla de no aprobarse a sí mismo (D-14). Lo consumen `TELE`, `ABS` y `ONCALL` por interfaz. **Debe existir antes que la 1.13**: se reordena al especificar.
- [ ] **1.14 · `ABS`: ausencias y vacaciones** [OPUS + SONNET] ⚠️ *(datos de salud)*. Tipos, saldos, devengo, solicitudes por el motor de aprobaciones, minimización (§7.3) e impacto en el cuadrante y en la cobertura.
- [ ] **1.15 · `ONCALL`: guardias** [OPUS + SONNET] (tres sub-pasos). **a)** Tipos (pasiva y presencial desactivada), plantillas de turno por equipo con varios turnos por día, asignación por día o turno, rotación, niveles, cobertura y `EXCLUDE`. **b)** Clasificación regular o no regular automática por festivo de la persona, extraordinarias con aprobación e intercambios. **c)** Intervenciones, validación de descansos, reglas de compensación por clase y exportación para la nómina (D-08 a D-11).
- [ ] **1.16 · `NOTIF`: notificaciones** [SONNET]. Correo (D-21), in-app, Microsoft Teams por Workflows de canal (D-33), preferencias y desconexión digital.
- [ ] **1.16b · `ICS`: feed iCal personal** [SONNET] ⚠️ *(URL con secreto)*. Token revocable y con rotación, y sin datos de salud.
- [ ] **1.17 · `REP`: informes y exportación para nómina** [SONNET].
- [ ] **1.18 · `PRIV`: derechos RGPD y retención** [SONNET] ⚠️.
- [ ] **1.19 · `REQ-SEED`: datos sintéticos realistas** [SONNET]. Organización ficticia con branches en España y Portugal, personal en remoto en otro país, equipos entre branches, un equipo de guardias 24×7 con 3 turnos en festivos y un año de cuadrantes. **Variante de carga con 3.000 personas** (D-24). Base de los E2E y de las demostraciones. *(Se adelanta una versión mínima a la fase 0 para los tests de aislamiento.)*
- [ ] **1.20 · Cierre de la fase 1** [OPUS]. Revisión completa de la documentación, pentest interno (ASVS L2), EIPD revisada por el DPO, **textos legales validados por el DPO (D-35)**, **E2E contra Entra real en staging, con overage de grupos (D-32)**, prueba de restauración con RTO y RPO medidos, prueba de carga con 3.000 personas y manual por rol (es-ES, en y pt-PT). Tarea: revisar la tabla de controles de `SECURITY.md` §5 antes de exponer una instancia.

### FASE 2 · Integraciones
- [ ] **2.1 · `SYNC`**: sincronización con Entra vía Graph (personas, grupos → equipos y bajas: D-13).
- [ ] **2.2 · Escritura en el calendario de Outlook** vía Graph (además del feed iCal de la fase 1).
- [ ] **2.3 · `HOOK`**: API pública con tokens, webhooks salientes y Slack.
- [ ] **2.5 · Intercambios y mercado de guardias avanzado**, más solicitudes de turno.

### FASE 3 · Ampliación
- [ ] **3.1 · `SAAS`**: multi-organización comercial (resolución por subdominio, autoservicio y facturación).
- [ ] **3.2 · `DESK`**: reserva de puesto.
- [ ] **3.3 · `PWA`**: móvil con *push*.
- [ ] **3.4 · `TIME`**: registro de jornada (integración con Cegid Visual Time o módulo propio), solo si el usuario lo decide (D-29).

---

## 13. Preguntas abiertas

**Ninguna a 2026-11-29.** Todas las OPEN-01 a OPEN-33 están resueltas en §0 (D-01 a D-37).

Las preguntas que surjan al especificar cada módulo (`spec-writer`) se numeran por módulo (`OPEN-<MOD>-NN`) en su `docs/modulos/<MOD>/funcional.md` y se resuelven con el usuario antes de implementar.
