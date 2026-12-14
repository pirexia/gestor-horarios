# Expediente ISMS del servicio

> **Estado**: BORRADOR · Última revisión: 2026-12-14 (paso 0.11, entrega 5; REQ-CORE-927).
>
> **BORRADOR SIN VALOR JURÍDICO** · Pendiente de validación del DPO (D-35).
>
> Ninguna lectura jurídica de este expediente es asesoramiento legal. Todo lo marcado **[PVJ]** está *pendiente de validación jurídica* (plan §7).

## 1. Qué es

Armazón del sistema de gestión de seguridad de la información (ISMS) del producto Gestor de Horarios, con la estructura de documentos que fija el plan (§3 y §7.1 de [`PLAN-IMPLEMENTACION.md`](../../../PLAN-IMPLEMENTACION.md)): política, riesgos, declaración de aplicabilidad, respuesta a incidentes, proveedores, EIPD y continuidad.

Este repositorio es **público** (D-04). Por eso aquí solo hay documentos **de nivel producto y plantillas** (OPEN-11-04 A de la [spec 0.11](../../specs/0.11-expediente-cumplimiento.md)): lo que el código público ya muestra, lo que el plan decide y los campos que la empresa debe rellenar. La versión rellenada vive fuera de Git (apartado 4).

## 2. Alcance

- **Dentro**: el **servicio** Gestor de Horarios: su código (API, web, migraciones, configuración de contenedores), su proceso de desarrollo y cambio (repositorio, CI, revisiones) y los datos que trata (descritos en [`PRIVACY.md`](../../../PRIVACY.md)).
- **Fuera**: el ISMS corporativo de la empresa que lo despliega y la infraestructura concreta en la que se aloja (D-20). Este expediente se **integra** en el de la empresa: los controles que dependen de ella (personal, instalaciones, red, servidores) se señalan como tales en la [declaración de aplicabilidad](declaracion-aplicabilidad.md), sin describirlos.

## 3. Marcos

| Marco | Aplica | Dónde se trata |
|-------|--------|----------------|
| ISO/IEC 27001:2022 (Anexo A) | Sí | Toda esta carpeta; controles en la [declaración de aplicabilidad](declaracion-aplicabilidad.md) |
| ISO/IEC 27701 | Sí (D-26) | [`PRIVACY.md`](../../../PRIVACY.md) (roles y tratamientos) y la [EIPD](eipd.md) |
| ISO 22301 | Sí (D-26) | [Plan de continuidad](continuidad-bcp.md) |
| NIS2, ENS y SOC 2 | No, según D-26; se reabre si llega un cliente del sector público o la empresa entra en NIS2 | Fila CMP-016 de la [matriz de normas](../../cumplimiento/matriz-normas.md) |

Qué obligación concreta exige cada marco y cómo la cumple el producto está en la [matriz de normas](../../cumplimiento/matriz-normas.md), no aquí (DEC-152).

## 4. Qué vive aquí y qué fuera de Git

| Documento | En Git (nivel producto) | Fuera de Git (versión de la empresa) | Evidencia |
|-----------|-------------------------|--------------------------------------|-----------|
| [Política de seguridad](politica-seguridad.md) | Objetivos, principios decididos, responsabilidades por rol | Aprobación por la dirección y difusión | EV-019 |
| [Análisis de riesgos](analisis-riesgos.md) | Metodología y riesgos de producto por categoría, enlazados a sus controles | Escalas, criterios de aceptación, valoración, riesgos residuales y su aceptación | EV-020 |
| [Declaración de aplicabilidad](declaracion-aplicabilidad.md) | Un control por fila, con aplicabilidad propuesta y justificación genérica | Decisión final de aplicabilidad y exclusiones, con su estado en la infraestructura | EV-021 |
| [Respuesta a incidentes](respuesta-incidentes.md) | Clasificación, fases y roles | Contactos, cadena de escalado y registro de incidentes | EV-022, EV-024 |
| [Proveedores](proveedores.md) | Terceros que cita el plan y qué se les exige | Contratos y acuerdos de encargo | EV-015 |
| [EIPD](eipd.md) | Armazón y borrador de partida | EIPD revisada por el DPO | EV-010 |
| [Continuidad (BCP)](continuidad-bcp.md) | RTO y RPO, estrategia y componentes | Infraestructura, ubicaciones de copia, contactos y resultados de las pruebas | EV-011, EV-023 |

Reglas (DEC-155 y `CLAUDE.md` §4):

- En `docs/security/` solo hay ficheros `.md`: ninguna captura, acta, informe ni exportación (lo comprueba `npm run lint:docs`, regla D9).
- Ningún dato real: ni nombres de la empresa ni de personas, ni hosts, direcciones, versiones desplegadas, contactos, vulnerabilidades abiertas ni riesgos residuales concretos.
- La versión rellenada se cita **solo** por su identificador `EV-NNN` del [índice de evidencias](../../cumplimiento/indice-evidencias.md), como «repositorio documental de la empresa, fuera de Git», sin URL, ruta ni nombre de sistema.

## 5. Relación con otros documentos

Cada hecho vive en un solo sitio (DEC-152):

| Documento | Qué aporta al ISMS |
|-----------|--------------------|
| [`docs/cumplimiento/`](../../cumplimiento/README.md) | Matriz norma → mecanismo → verificación → evidencia, preguntas jurídicas abiertas e índice de evidencias |
| [`PRIVACY.md`](../../../PRIVACY.md) | Registro de actividades de tratamiento (RAT), roles de responsable y encargado, terceros desde el punto de vista de la privacidad |
| [`SECURITY.md`](../../../SECURITY.md) | Canal público de notificación de vulnerabilidades y resumen de controles |
| [`RUNBOOK.md`](../../../RUNBOOK.md) | Procedimientos técnicos (incidentes, secretos, colas, restauración, reversión) |
| [`ARCHITECTURE.md`](../../../ARCHITECTURE.md) | Cómo está construido el producto (aislamiento, auditoría, módulos) |

## 6. Ciclo de revisión

| Cuándo | Quién (rol) | Qué |
|--------|-------------|-----|
| Al cerrar cada paso que añada un control, un tercero o un tratamiento | Quien cierra el paso | Actualiza el documento afectado de esta carpeta y la fila de la matriz |
| Al cierre de cada fase y, como mínimo, en el paso 1.20 (antes de producción) | Mantenedor del proyecto, DPO y dirección | Revisión completa del expediente y de su versión fuera de Git |
| Tras un incidente `sev:crítica` o `sev:alta` | Mantenedor del proyecto y DPO | Revisión de riesgos y controles afectados (fase de lecciones aprendidas de la [respuesta a incidentes](respuesta-incidentes.md)) |
| Cuando el DPO valide un documento | DPO; registra el mantenedor | Se guarda la validación como evidencia y se retira el aviso de borrador **solo** de ese documento |
