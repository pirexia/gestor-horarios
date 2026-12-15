# Declaración de aplicabilidad (SoA)

> **Estado**: BORRADOR · Última revisión: 2026-12-15 (paso 0.12, entrega 7; REQ-CORE-959).
>
> **BORRADOR SIN VALOR JURÍDICO** · Pendiente de validación del DPO (D-35).
>
> Nivel producto (OPEN-11-04 A). La declaración definitiva, con la decisión final de aplicabilidad, las exclusiones y el estado de cada control en la infraestructura, vive fuera de Git (EV-021 del [índice de evidencias](../../cumplimiento/indice-evidencias.md)).

## 1. Cómo leer esta declaración

- Una fila por control del Anexo A de **ISO/IEC 27001:2022**, identificado **solo por su número**. La columna «Tema» es una **descripción propia y breve**, no el texto de la norma, que no se reproduce (R-02 de la [spec 0.11](../../specs/0.11-expediente-cumplimiento.md)).
- **Aplicabilidad propuesta**:
  - `producto`: lo cubre el código, el repositorio o el proceso de desarrollo de este servicio.
  - `producto y empresa`: el producto aporta una parte y la empresa que lo despliega, el resto.
  - `empresa`: depende del ISMS corporativo o de la infraestructura (D-20); aquí no se describe cómo se cumple.
- Ningún control se declara excluido en Git: las exclusiones son una decisión de la empresa en la versión definitiva.
- **Estado**: para los controles que cita el §7.1 del plan, la fila `CMP` de la [matriz de normas](../../cumplimiento/matriz-normas.md) dice si está implementado, parcial o pendiente; no se repite aquí. Para el resto, el mecanismo indica el paso en que llega si aún no existe.

## 2. Controles

### 2.1 Controles organizativos (A.5)

| Control | Tema (descripción propia) | Aplicabilidad propuesta | Justificación y mecanismo |
|---------|---------------------------|-------------------------|---------------------------|
| A.5.1 | Política de seguridad aprobada y difundida | producto y empresa | [Política del servicio](politica-seguridad.md); aprobación por la dirección (EV-019) |
| A.5.2 | Quién es responsable de qué en seguridad | producto y empresa | Responsabilidades por rol en la [política](politica-seguridad.md) §3 |
| A.5.3 | Separar funciones incompatibles | producto y empresa | Nadie aprueba su propia solicitud (D-14, previsto con cada módulo de solicitudes); permisos con ámbito (INV-002); en el desarrollo, checks requeridos y revisores obligatorios (`CLAUDE.md` §8) |
| A.5.4 | Compromiso de la dirección con la seguridad | empresa | Aprobación de la política y aceptación de riesgos (EV-019, EV-020) |
| A.5.5 | Relación con las autoridades | empresa | Notificación de violaciones de datos personales, decidida por el DPO; plazos [PVJ] (CMP-OPEN-12); [respuesta a incidentes](respuesta-incidentes.md) |
| A.5.6 | Relación con grupos y fuentes especializadas | producto y empresa | Avisos de seguridad del ecosistema por Dependabot y Renovate (CMP-005) |
| A.5.7 | Información sobre amenazas | producto y empresa | Alertas de dependencias, Trivy y CodeQL sobre el código (CMP-005, CMP-006); amenazas de la infraestructura, empresa |
| A.5.8 | Seguridad dentro de los proyectos | producto | Cada paso y cada módulo se clasifica como crítico u ordinario y fija sus revisores (plantilla de módulo; `CLAUDE.md` §8) |
| A.5.9 | Inventario de información y activos | producto y empresa | Producto: catálogo de módulos ([`ARCHITECTURE.md`](../../../ARCHITECTURE.md)), tablas con su cobertura de auditoría ([ADR-004](../../adr/ADR-004-auditoria-transversal.md)) y tratamientos ([`PRIVACY.md`](../../../PRIVACY.md)); activos de infraestructura, empresa |
| A.5.10 | Normas de uso aceptable | empresa | Normas internas de la empresa |
| A.5.11 | Devolución de activos al terminar la relación | empresa | Gestión de personal de la empresa; en el producto, la pérdida de acceso se trata en A.6.5 |
| A.5.12 | Clasificación de la información | producto | Datos ordinarios, sensibles (salud y retribución) y secretos se distinguen en el modelo: INV-008, política de auditoría `valor`/`oculto` y atributos sensibles cifrados ([ADR-004](../../adr/ADR-004-auditoria-transversal.md)) |
| A.5.13 | Marcado de la información | producto | Aviso de borrador en los documentos (DEC-154); textos legales marcados como borrador (D-35); el cuadrante muestra solo «Ausencia» (INV-008) |
| A.5.14 | Transferencia de información | producto y empresa | Exportación con permiso propio y auditada (previsto, paso 1.17); avisos a Teams con URL cifrada (D-33); feed de calendario con secreto revocable (previsto, paso 1.16b); transporte cifrado en el despliegue: PostgreSQL con `ssl=on` y `sslmode` mínimo `require` impuesto por la guarda de arranque (paso 0.12, validado en CI); TLS del punto de entrada, paso 0.13 |
| A.5.15 | Control de acceso | producto | Plan §7.1: CMP-001 |
| A.5.16 | Gestión de identidades | producto | Persona y usuario separados; identidad local o de Entra ID vinculada por `oid` + `tid` ([ADR-003](../../adr/ADR-003-modelo-de-datos-nucleo.md)); alta por emparejamiento o JIT limitado (D-12); pasos 1.1 a 1.4 |
| A.5.17 | Información de autenticación | producto | MFA local (D-17); secretos de Entra cifrados por organización; sin JWT en el navegador (`CLAUDE.md` §6); CMP-002 |
| A.5.18 | Derechos de acceso | producto | Plan §7.1: CMP-001; grupos de Entra → roles con revocación al salir del grupo (D-13) |
| A.5.19 | Seguridad en la relación con proveedores | producto y empresa | Plan §7.1: CMP-017; [proveedores](proveedores.md) |
| A.5.20 | Seguridad en los acuerdos con proveedores | empresa | Plan §7.1: CMP-017; contratos fuera de Git (EV-015); requisitos en [proveedores](proveedores.md) §3 |
| A.5.21 | Cadena de suministro de TIC | producto | Plan §7.1: CMP-017 |
| A.5.22 | Seguimiento de los servicios de proveedores | empresa | Revisión periódica de [proveedores](proveedores.md) §4 |
| A.5.23 | Uso de servicios en la nube | producto y empresa | Alojamiento propio (D-20); servicios de Microsoft y GitHub descritos en [proveedores](proveedores.md) |
| A.5.24 | Preparación de la gestión de incidentes | producto y empresa | [Respuesta a incidentes](respuesta-incidentes.md) |
| A.5.25 | Evaluación de eventos de seguridad | producto y empresa | Clasificación por severidad (`CLAUDE.md` §7) en la [respuesta a incidentes](respuesta-incidentes.md) §1 |
| A.5.26 | Respuesta a incidentes | producto y empresa | Fases de la [respuesta a incidentes](respuesta-incidentes.md); procedimientos técnicos en [`RUNBOOK.md`](../../../RUNBOOK.md) |
| A.5.27 | Aprender de los incidentes | producto y empresa | Fase de lecciones aprendidas; test que reproduce el fallo (INV-015); registro fuera de Git (EV-024) |
| A.5.28 | Recogida de evidencias | producto y empresa | Preservación antes de actuar ([`RUNBOOK.md`](../../../RUNBOOK.md) §4); rastro en `audit_logs` y `platform_audit_logs`; [índice de evidencias](../../cumplimiento/indice-evidencias.md) |
| A.5.29 | Seguridad durante una interrupción | producto y empresa | [Plan de continuidad](continuidad-bcp.md) |
| A.5.30 | Preparación de las TIC para la continuidad | producto y empresa | RTO y RPO (D-23): CMP-013, CMP-044 |
| A.5.31 | Requisitos legales, reglamentarios y contractuales | producto y empresa | [Matriz de normas](../../cumplimiento/matriz-normas.md) y [preguntas jurídicas abiertas](../../cumplimiento/preguntas-abiertas.md) |
| A.5.32 | Propiedad intelectual | producto y empresa | Licencia propietaria (D-27); titularidad pendiente (D-38, CMP-OPEN-05); licencia compatible exigida a cada dependencia (`CLAUDE.md` §1) |
| A.5.33 | Protección de los registros | producto | Auditoría inmutable para la aplicación (CMP-003); conservación [PVJ] (CMP-OPEN-03) |
| A.5.34 | Privacidad y protección de datos personales | producto y empresa | [`PRIVACY.md`](../../../PRIVACY.md) y [EIPD](eipd.md); CMP-012 y CMP-034 a CMP-041 |
| A.5.35 | Revisión independiente de la seguridad | empresa | Pentest interno con ASVS nivel 2 (EV-012); validación del DPO (EV-009, EV-010); la independencia la valora la empresa |
| A.5.36 | Cumplimiento de políticas y normas internas | producto y empresa | Checks requeridos del CI, `npm run lint:docs` y revisiones obligatorias (`CLAUDE.md` §8) |
| A.5.37 | Procedimientos de operación documentados | producto y empresa | [`RUNBOOK.md`](../../../RUNBOOK.md) y [`SYSADMIN.md`](../../../SYSADMIN.md); despliegue, reversión, rotación y fallo de la guarda en [`RUNBOOK.md`](../../../RUNBOOK.md) §8 (paso 0.12, verificados en CI y no en un servidor); copias y restauración, pendientes del paso 0.13 |

### 2.2 Controles de personas (A.6)

| Control | Tema (descripción propia) | Aplicabilidad propuesta | Justificación y mecanismo |
|---------|---------------------------|-------------------------|---------------------------|
| A.6.1 | Comprobaciones previas a la incorporación | empresa | Gestión de personal de la empresa |
| A.6.2 | Condiciones de la relación laboral | empresa | Gestión de personal de la empresa |
| A.6.3 | Concienciación y formación | producto y empresa | En el desarrollo: normas de `CLAUDE.md`, [`CONTRIBUTING.md`](../../../CONTRIBUTING.md) y las skills del proyecto; formación del personal, empresa |
| A.6.4 | Régimen disciplinario | empresa | Gestión de personal de la empresa |
| A.6.5 | Obligaciones tras la baja o el cambio de puesto | producto y empresa | En el producto: desactivación de usuarios y pérdida del rol al salir del grupo de Entra (D-13, pasos 1.1 a 1.5); el resto, empresa |
| A.6.6 | Acuerdos de confidencialidad | empresa | Gestión de personal y de proveedores de la empresa |
| A.6.7 | Seguridad en el trabajo a distancia | empresa | Normas de la empresa. No confundir con el módulo `TELE`, que planifica el teletrabajo y no es un control de seguridad |
| A.6.8 | Notificación de eventos de seguridad | producto y empresa | Canal privado de [`SECURITY.md`](../../../SECURITY.md); issues con severidad y sin detalles explotables; canal interno de la empresa para el personal |

### 2.3 Controles físicos (A.7)

El servicio no tiene instalaciones propias: se aloja en la infraestructura de la empresa (D-20). Todos los controles físicos son `empresa` y no se describen aquí.

| Control | Tema (descripción propia) | Aplicabilidad propuesta | Justificación y mecanismo |
|---------|---------------------------|-------------------------|---------------------------|
| A.7.1 | Perímetros de seguridad física | empresa | Infraestructura de la empresa (D-20) |
| A.7.2 | Control de entrada física | empresa | Infraestructura de la empresa (D-20) |
| A.7.3 | Protección de oficinas, salas e instalaciones | empresa | Infraestructura de la empresa (D-20) |
| A.7.4 | Vigilancia física | empresa | Infraestructura de la empresa (D-20) |
| A.7.5 | Protección frente a amenazas físicas y ambientales | empresa | Infraestructura de la empresa (D-20) |
| A.7.6 | Trabajo en zonas seguras | empresa | Infraestructura de la empresa (D-20) |
| A.7.7 | Mesa y pantalla despejadas | empresa | Normas de la empresa |
| A.7.8 | Ubicación y protección de los equipos | empresa | Infraestructura de la empresa (D-20) |
| A.7.9 | Activos fuera de las instalaciones | empresa | Normas de la empresa |
| A.7.10 | Soportes de almacenamiento | empresa | Infraestructura de la empresa, incluidos los soportes de las copias (D-23) |
| A.7.11 | Suministros de apoyo | empresa | Infraestructura de la empresa (D-20) |
| A.7.12 | Seguridad del cableado | empresa | Infraestructura de la empresa (D-20) |
| A.7.13 | Mantenimiento de los equipos | empresa | Infraestructura de la empresa (D-20) |
| A.7.14 | Eliminación o reutilización segura de equipos | empresa | Infraestructura de la empresa (D-20) |

### 2.4 Controles tecnológicos (A.8)

| Control | Tema (descripción propia) | Aplicabilidad propuesta | Justificación y mecanismo |
|---------|---------------------------|-------------------------|---------------------------|
| A.8.1 | Dispositivos de las personas usuarias | producto y empresa | El frontend no guarda datos personales de forma persistente en el navegador ([`PRIVACY.md`](../../../PRIVACY.md) §5); gestión de los dispositivos, empresa |
| A.8.2 | Derechos de acceso privilegiado | producto | Plan §7.1: CMP-001; roles de base de datos separados ([ADR-002](../../adr/ADR-002-aislamiento-por-organizacion.md), [ADR-003](../../adr/ADR-003-modelo-de-datos-nucleo.md)); *break-glass* auditado del Super Admin (previsto, paso 1.6) |
| A.8.3 | Restricción del acceso a la información | producto | Plan §7.1: CMP-001; INV-001 e INV-002 |
| A.8.4 | Acceso al código fuente | producto | Repositorio público de lectura abierta y escritura controlada por protección de ramas (CMP-008); sin secretos en Git (`CLAUDE.md` §4) |
| A.8.5 | Autenticación segura | producto | Plan §7.1: CMP-002 |
| A.8.6 | Gestión de la capacidad | producto y empresa | Volumen de 500 a 3.000 personas (D-24): CMP-045; capacidad de los servidores, empresa |
| A.8.7 | Protección frente a código malicioso | producto y empresa | Sin adjuntos en el MVP (D-22) y sin carga de código en tiempo de ejecución (plan §3); escaneo de dependencias (CMP-005); servidores y puestos, empresa |
| A.8.8 | Gestión de vulnerabilidades técnicas | producto | Plan §7.1: CMP-005 |
| A.8.9 | Gestión de la configuración | producto y empresa | Configuración como código en el repositorio (contenedores en desarrollo; unidades Quadlet de staging y producción desde el paso 0.12, validadas por `quadlet-lint` y el humo de despliegue en CI), imágenes y bases por digest, valores de seguridad fijados en las unidades y cambios por PR; configuración de los servidores, empresa |
| A.8.10 | Eliminación de información | producto | Supresión, seudonimización y retención con purga programada (módulo `PRIV`, paso 1.18): CMP-037, CMP-038 |
| A.8.11 | Enmascaramiento de datos | producto | «Ausencia» en el cuadrante (INV-008); valores `oculto` en la auditoría ([ADR-004](../../adr/ADR-004-auditoria-transversal.md)); la URL de un Workflow nunca se muestra entera (D-33) |
| A.8.12 | Prevención de fugas de datos | producto | Plan §7.1: CMP-010 |
| A.8.13 | Copias de seguridad | producto y empresa | Plan §7.1: CMP-009; [plan de continuidad](continuidad-bcp.md) |
| A.8.14 | Redundancia de los medios de tratamiento | empresa | Infraestructura de la empresa; la aplicación sin estado (plan §7.4) permite redundarla |
| A.8.15 | Registros de actividad | producto | Plan §7.1: CMP-003 |
| A.8.16 | Supervisión de la actividad | producto y empresa | Monitorización neutra con eventos de seguridad clasificados (D-34; paso 0.13): CMP-043 |
| A.8.17 | Sincronización de relojes | producto y empresa | Plan §7.1: CMP-004 |
| A.8.18 | Uso de utilidades con privilegios | producto | Comandos de plataforma con rastro previo obligatorio y comandos peligrosos vetados ([ADR-004](../../adr/ADR-004-auditoria-transversal.md); [`RUNBOOK.md`](../../../RUNBOOK.md) §2) |
| A.8.19 | Instalación de software en sistemas en producción | producto y empresa | Imágenes construidas, escaneadas, firmadas y publicadas por el CI y desplegadas por digest, sin módulos cargados en tiempo de ejecución (plan §3); verificación de firma antes de desplegar ([`RUNBOOK.md`](../../../RUNBOOK.md) §8.4), verificada en CI y no en un servidor (paso 0.13) |
| A.8.20 | Seguridad de las redes | empresa | Infraestructura de la empresa. El producto aporta una red interna por nombre, sin puertos publicados ni acceso al *socket* de Podman; la red real y el puerto de entrada, paso 0.13 |
| A.8.21 | Seguridad de los servicios de red | empresa | Infraestructura de la empresa. El producto aporta un punto de entrada con enrutado por fichero y cabeceras de seguridad en la SPA y la API (paso 0.12, validado en CI); TLS y servicios reales, paso 0.13 |
| A.8.22 | Segmentación de redes | producto y empresa | Red de contenedores propia del servicio (D-28); segmentación de los servidores, empresa |
| A.8.23 | Filtrado de navegación web | empresa | Normas de la empresa |
| A.8.24 | Uso de la criptografía | producto | Secretos de organización cifrados en la base de datos; atributos sensibles y datos de salud cifrados (INV-008); cifrado en tránsito: PostgreSQL con `ssl=on` y `sslmode` mínimo `require` (paso 0.12, validado en CI); TLS y HSTS del punto de entrada, paso 0.13 |
| A.8.25 | Ciclo de vida de desarrollo seguro | producto | Plan §7.1: CMP-006 |
| A.8.26 | Requisitos de seguridad de las aplicaciones | producto | Plan §7.1: CMP-006; especificación aprobada con criterios `REQ-…` y clasificación del paso antes de implementar |
| A.8.27 | Arquitectura y principios de ingeniería seguros | producto | Plan §7.1: CMP-006; [`ARCHITECTURE.md`](../../../ARCHITECTURE.md) y ADR |
| A.8.28 | Codificación segura | producto | Plan §7.1: CMP-006; consultas parametrizadas (`CLAUDE.md` §6); análisis estático |
| A.8.29 | Pruebas de seguridad en desarrollo y aceptación | producto | Plan §7.1: CMP-006; tests de aislamiento y de permisos, E2E real y pentest (EV-012) |
| A.8.30 | Desarrollo externalizado | producto y empresa | El desarrollo lo hacen el equipo interno y sus agentes bajo las mismas reglas; no se aceptan contribuciones de terceros ([`CONTRIBUTING.md`](../../../CONTRIBUTING.md)); firma de imágenes sin claves y verificación de su identidad y commit (paso 0.12, verificada en CI) |
| A.8.31 | Separación de entornos | producto | Plan §7.1: CMP-007 |
| A.8.32 | Gestión de cambios | producto | Plan §7.1: CMP-008 |
| A.8.33 | Datos de prueba | producto | Solo datos sintéticos fuera de producción (plan §11; `CLAUDE.md` §4) |
| A.8.34 | Protección de los sistemas durante las auditorías técnicas | producto y empresa | Alcance y momento del pentest acordados con la empresa (paso 1.20, EV-012) |
