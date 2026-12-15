# Análisis de riesgos del servicio

> **Estado**: BORRADOR · Última revisión: 2026-12-15 (paso 0.12, entrega 7; REQ-CORE-959).
>
> **BORRADOR SIN VALOR JURÍDICO** · Pendiente de validación del DPO (D-35).
>
> Nivel producto (OPEN-11-04 A): este documento contiene la metodología y los riesgos **del producto** enlazados a sus controles. Las escalas, la valoración, los riesgos de la infraestructura concreta y los **riesgos residuales** con su aceptación viven fuera de Git (EV-020 del [índice de evidencias](../../cumplimiento/indice-evidencias.md)).

## 1. Metodología

### 1.1 Proceso

1. **Identificar**: activo o tratamiento afectado, amenaza y escenario.
2. **Relacionar** cada riesgo con sus controles del producto (invariantes, ADR, decisiones D-xx y requisitos `REQ-…`) y con la fila de la [matriz de normas](../../cumplimiento/matriz-normas.md) que dice su estado.
3. **Valorar** probabilidad e impacto con las escalas de la empresa (apartado 1.2).
4. **Tratar**: mitigar, evitar, transferir o aceptar. Aceptar un riesgo es una decisión de la dirección.
5. **Revisar**: con el ciclo del [`README.md`](README.md) de esta carpeta y tras cada incidente que lo materialice.

Un riesgo nuevo del producto (por ejemplo, el que introduce un módulo) se añade aquí en el mismo PR que lo crea. Un riesgo que solo afecta a la infraestructura se registra únicamente en la versión de la empresa.

### 1.2 Campos que rellena la empresa (fuera de Git)

| Campo | Qué debe definir | Valor |
|-------|------------------|-------|
| Escala de probabilidad | Niveles y criterio de cada uno | A rellenar por la empresa |
| Escala de impacto | Niveles para confidencialidad, integridad, disponibilidad, privacidad y cumplimiento legal | A rellenar por la empresa |
| Matriz de nivel de riesgo | Cómo se combinan probabilidad e impacto | A rellenar por la empresa |
| Criterios de aceptación | Qué nivel puede aceptarse y quién lo acepta | A rellenar por la empresa (dirección) |
| Periodicidad de revisión | Mínimo exigido | A rellenar por la empresa |

Este documento **no fija cifras** para ninguno de esos campos.

### 1.3 Relación con la severidad de las incidencias

La severidad de una incidencia (`sev:crítica`, `sev:alta`, `sev:media`, `sev:baja`; `CLAUDE.md` §7) mide un hecho ocurrido; el nivel de riesgo mide uno posible. Una incidencia que materializa un riesgo de este registro obliga a revisarlo.

## 2. Riesgos del producto

Identificadores `RSK-NN`: propios de este documento, no son requisitos. La columna «Controles» enlaza los mecanismos; su estado (implementado, parcial o pendiente) está en la fila `CMP` indicada y no se repite aquí. **Valoración y riesgo residual**: siempre fuera de Git.

| ID | Categoría | Escenario (genérico) | Controles del producto | Estado del control |
|----|-----------|----------------------|------------------------|--------------------|
| RSK-01 | Fuga entre organizaciones | Una consulta, un trabajo en cola, un comando o la caché devuelven datos de otra organización | INV-001; RLS como barrera primaria, *scope* y prefijo de caché ([ADR-002](../../adr/ADR-002-aislamiento-por-organizacion.md)); contexto por transacción y fallo en cerrado; roles de base de datos sin `BYPASSRLS` para la aplicación ([ADR-003](../../adr/ADR-003-modelo-de-datos-nucleo.md)); tests de aislamiento sobre PostgreSQL real (spec 0.7) | CMP-001, CMP-010 |
| RSK-02 | Escalada de ámbito dentro de la organización | Una persona ve o modifica datos de un equipo, una branch o una persona fuera de su ámbito (acceso directo a un recurso por su identificador, exportación, acción masiva, aprobación propia) | INV-002; permiso × acción × ámbito con denegación por defecto (plan §5); toda ruta de módulo exige permiso (REQ-CORE-907); búsqueda por `public_id` con resolutor; nadie aprueba su propia solicitud (D-14); nadie concede lo que no tiene | CMP-001 |
| RSK-03 | Exposición de datos de salud | El tipo de una ausencia de categoría especial llega a quien no es RRHH (cuadrante, notificación, feed de calendario, exportación, registro o auditoría) | INV-008; minimización en el cuadrante, tabla separada y cifrada, permiso propio y lectura auditada con cupo (plan §7.3, [ADR-004](../../adr/ADR-004-auditoria-transversal.md)); sin diagnósticos ni adjuntos (D-22); valores ocultos en la auditoría | CMP-034 |
| RSK-04 | Cadena de suministro | Una dependencia, una imagen base o una acción de CI comprometida o vulnerable introduce código malicioso o una vulnerabilidad conocida | Dependencias justificadas y envueltas (`CLAUDE.md` §1); Trivy, Renovate y alertas de Dependabot; acciones fijadas por SHA y permisos mínimos; SAST (Semgrep, CodeQL, Larastan); imágenes por digest con escaneo, SBOM y firma verificada con identidad y commit (paso 0.12, verificadas en CI; la promoción y la verificación en el servidor, no); sin código cargado en tiempo de ejecución (plan §3) | CMP-005, CMP-006, CMP-017 |
| RSK-05 | Pérdida o corrupción de datos | Borrado accidental, fallo de almacenamiento, migración destructiva o corrupción lógica | Copia diaria y archivo continuo de WAL con restauración probada (D-23); migraciones *expand/contract* y reversión probada; borrado lógico de entidades críticas (INV-004); auditoría de cambios ([plan de continuidad](continuidad-bcp.md)) | CMP-009, CMP-013, CMP-014, CMP-042 |
| RSK-06 | Indisponibilidad | El servicio o una dependencia externa (Entra ID, correo, Teams) no responde cuando hace falta consultar un cuadrante o una guardia | RTO 4 h y RPO 1 h (D-23); aplicación sin estado y Redis reconstruible; tareas pesadas en colas (INV-012); monitorización neutra (D-34); degradación ante terceros caídos pendiente de los pasos 1.4 y 1.16 ([`RUNBOOK.md`](../../../RUNBOOK.md) §9) | CMP-013, CMP-015, CMP-043, CMP-044 |
| RSK-07 | Datos reales o secretos en el repositorio público | Un secreto, un dato de una persona o un identificador real de la empresa llega a un commit, un PR, un issue o un registro de CI | `CLAUDE.md` §4; *secret scanning* con *push protection*; `npm run lint:docs` (regla D10); solo datos sintéticos fuera de producción; procedimiento de secreto expuesto ([`RUNBOOK.md`](../../../RUNBOOK.md) §5) | CMP-007, CMP-010 |
| RSK-08 | Suplantación o acceso indebido | Robo de credenciales, sesión secuestrada, configuración errónea de Entra ID o vinculación incorrecta de una identidad | MFA local (D-17); validación OIDC completa y vinculación por `oid` + `tid`; cookie de sesión protegida con CSRF; pérdida del rol al salir del grupo de Entra (D-13); E2E contra Entra real en staging (D-32) | CMP-002 |
| RSK-09 | Manipulación o pérdida del rastro de auditoría | Una operación no deja rastro, o el rastro se altera, y no se puede reconstruir quién hizo qué | INV-003; auditoría de solo anexar en la misma transacción y en cerrado, cobertura por tabla y vías de escritura masiva prohibidas; rastro de plataforma previo a cada operación ([ADR-004](../../adr/ADR-004-auditoria-transversal.md)); partición anual vigilada ([`RUNBOOK.md`](../../../RUNBOOK.md) §1) | CMP-003 |
| RSK-10 | Cálculo laboral o retributivo incorrecto | Horas, descansos, clasificación de guardias o compensaciones mal calculadas (cambio de hora, medianoche, zona de la persona, festivo local) que afectan a la nómina o a un derecho laboral | INV-010 e INV-011; motor de reglas puro y probado; casos obligatorios de la skill `tiempo-y-turnos`; festivos por ubicación de la persona (D-06); revisión de `labor-reviewer`; perfiles laborales validados por la asesoría | CMP-020 a CMP-033 |

## 3. Fuera de este documento

- **Riesgos de la infraestructura** (red, servidores, puestos, instalaciones, personal) y **vulnerabilidades abiertas**: solo en la versión de la empresa (EV-020) y, si se notifican, por el canal privado de [`SECURITY.md`](../../../SECURITY.md).
- **Riesgos para los derechos de las personas** (privacidad): en la [EIPD](eipd.md).
- **Riesgos de las especificaciones** (`R-NN` de cada spec): son riesgos del proyecto; si uno afecta a la seguridad del servicio, se traslada aquí como `RSK-NN`.
