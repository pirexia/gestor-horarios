# Plan de respuesta a incidentes de seguridad

> **Estado**: BORRADOR · Última revisión: 2026-12-14 (paso 0.11, entrega 5; REQ-CORE-927).
>
> **BORRADOR SIN VALOR JURÍDICO** · Pendiente de validación del DPO (D-35).
>
> Nivel producto (OPEN-11-04 A): clasificación, fases y roles. Los contactos, la cadena de escalado y el registro de incidentes viven fuera de Git (EV-022 y EV-024 del [índice de evidencias](../../cumplimiento/indice-evidencias.md)). Este documento no contiene teléfonos, nombres ni direcciones.

## 1. Clasificación

La severidad es la de `CLAUDE.md` §7 (`sev:crítica`, `sev:alta`, `sev:media`, `sev:baja`), con sus ejemplos y su acción sobre el trabajo; no se redefine aquí. Este plan añade lo que cada severidad implica en el ISMS:

| Severidad | Gestión como incidente de seguridad | A quién se avisa (rol) | ¿Puede ser una violación de datos personales? |
|-----------|-------------------------------------|------------------------|-----------------------------------------------|
| `sev:crítica` | Siempre. Se aplican todas las fases del apartado 2 | Mantenedor del proyecto, DPO y dirección; responsable de sistemas si afecta a un entorno desplegado | Sí, por definición si hay datos personales o de salud expuestos o una fuga entre organizaciones: la evalúa el DPO (fase 5) |
| `sev:alta` | Sí, si afecta a la confidencialidad, la integridad o la disponibilidad de datos (p. ej. un permiso o un ámbito mal aplicado, o un cálculo de compensación erróneo ya publicado) | Mantenedor del proyecto; DPO si hay datos personales afectados | Posible: el DPO decide |
| `sev:media` | Normalmente no: se trata como incidencia de desarrollo | Mantenedor del proyecto | No, salvo que la revisión descubra exposición; entonces se reclasifica |
| `sev:baja` | No | — | No |

Reglas:

- **En la duda, la severidad mayor**. Reclasificar a la baja exige dejar escrito el motivo en el registro.
- Un **evento** (alerta, aviso, sospecha) no es aún un incidente: se evalúa en la fase 2 y, si se descarta, se registra igualmente con su motivo.
- Con datos solo sintéticos (todo entorno anterior a producción, plan §11) no hay personas reales afectadas, pero el procedimiento se sigue igual: un fallo de aislamiento en desarrollo es un fallo del producto.

## 2. Fases

| Fase | Qué se hace | Responsable (rol) | Procedimiento técnico |
|------|-------------|-------------------|-----------------------|
| 1. Detección y registro | Se recibe el evento y se registra (qué, dónde, cuándo, quién lo detectó), **sin copiar datos personales ni secretos** | Quien lo detecta; registra el mantenedor del proyecto | Canales del apartado 4 |
| 2. Evaluación y clasificación | Se confirma si es un incidente y se le asigna severidad (apartado 1). Se registra en un *security advisory* privado de GitHub con la severidad y el detalle (D-53); si hace falta seguimiento público, solo un issue neutro sin etiqueta `sev:*` ni descripción. **Si hay datos personales posiblemente afectados, se avisa ya al DPO**: el plazo legal de notificación corre desde el conocimiento de la violación ([PVJ], sin cifra en este documento) y no espera a la fase 5 | Mantenedor del proyecto | [`RUNBOOK.md`](../../../RUNBOOK.md) §4 (diagnóstico) |
| 3. Contención | Se limita la exposición con la medida más pequeña que sirva y se **preserva la evidencia** antes de cambiar nada | Mantenedor del proyecto; responsable de sistemas en entornos desplegados | [`RUNBOOK.md`](../../../RUNBOOK.md) §4 (fuga o datos de salud expuestos) y §5 (secreto expuesto: revocar y rotar primero) |
| 4. Erradicación y recuperación | Se corrige la causa con un test que reproduce el fallo y pasa con la corrección (INV-015); se restaura el servicio o los datos si hace falta | Mantenedor del proyecto; responsable de sistemas | Arreglo urgente (D-44, `CLAUDE.md` §3); restauración en [`RUNBOOK.md`](../../../RUNBOOK.md) §7 (pendiente del paso 0.13) y [plan de continuidad](continuidad-bcp.md) |
| 5. Notificación | El DPO evalúa si hay una violación de seguridad de datos personales y decide si se notifica a la autoridad de control y a las personas afectadas. Si hay organizaciones cliente (fase 3), se informa a cada responsable afectado | DPO; dirección para la comunicación | Plazos, destinatarios y contenido: **[PVJ]** (CMP-OPEN-12 de las [preguntas abiertas](../../cumplimiento/preguntas-abiertas.md)). Este documento no fija ninguna cifra |
| 6. Cierre y lecciones aprendidas | Se documenta la causa, el impacto y las medidas; se revisan los riesgos ([análisis de riesgos](analisis-riesgos.md)) y los controles afectados; si cambia una regla, se registra como D-xx o ADR | Mantenedor del proyecto y DPO | Registro de incidentes fuera de Git (EV-024) |

Las fases 3 y 5 pueden solaparse: la notificación no espera a que termine la erradicación si el DPO así lo decide.

## 3. Roles

| Rol | Papel en un incidente |
|-----|-----------------------|
| Mantenedor del proyecto | Coordina la respuesta técnica, mantiene el registro y el advisory privado, y decide la contención en el código y en el entorno local |
| Responsable de sistemas (desde los pasos 0.12 y 0.13) | Contención y recuperación en staging y producción; preservación de registros y copias |
| DPO | Evalúa la afectación de datos personales, decide y realiza la notificación, y valida el cierre cuando hay datos personales |
| Dirección | Decide sobre la comunicación externa y sobre las medidas con impacto en el negocio; acepta el riesgo residual |
| Revisores (`security-reviewer` y, si toca cálculo laboral, `labor-reviewer`) | Revisan la corrección antes de mezclarla |

Quién ocupa cada rol, sus suplentes y cómo se les localiza: fuera de Git (EV-022).

## 4. Canales de entrada

| Origen | Canal |
|--------|-------|
| Personas externas (investigadores, usuarios de otras organizaciones) | *Private vulnerability reporting* de GitHub, según [`SECURITY.md`](../../../SECURITY.md). Nunca un issue público |
| Personal y equipo de desarrollo | *Security advisory* privado de GitHub con severidad y detalle (D-53); como mucho, un issue público neutro sin `sev:*`. Canal interno de la empresa: fuera de Git |
| Alertas automáticas | *Secret scanning*, alertas de dependencias, CodeQL, Semgrep, Trivy y `npm run lint:docs` |
| Monitorización (desde el paso 0.13) | Eventos de seguridad con `event.category` (D-34) |

## 5. Registro y evidencias

- El registro de incidentes, con su cronología, decisiones y notificaciones, se guarda **fuera de Git** (EV-024). En el repositorio solo queda el advisory privado y, si lo hubo, el issue neutro.
- El rastro técnico está en `audit_logs` y `platform_audit_logs` ([ADR-004](../../adr/ADR-004-auditoria-transversal.md)); no se borra ni se purga mientras el incidente esté abierto ([`RUNBOOK.md`](../../../RUNBOOK.md) §4).
- Los plazos de conservación del registro de incidentes son **[PVJ]** (CMP-OPEN-03).

## 6. Pruebas del plan

El plan no se ha probado todavía. La empresa fija en su versión la periodicidad de los simulacros; el primero, antes de producción (paso 1.20).
