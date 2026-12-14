# Expediente de cumplimiento

> **Estado**: BORRADOR · Última revisión: 2026-12-14 (paso 0.11, entrega 4; REQ-CORE-921, 924 a 926).
>
> **BORRADOR SIN VALOR JURÍDICO** · Pendiente de validación del DPO (D-35).
>
> Ninguna lectura jurídica de este expediente es asesoramiento legal. Todo lo marcado **[PVJ]** está *pendiente de validación jurídica* por la empresa (asesoría laboral y DPO), como en el §7 de [`PLAN-IMPLEMENTACION.md`](../../PLAN-IMPLEMENTACION.md).

## 1. Qué es

El expediente traduce el §7 del plan (requisitos no funcionales y cumplimiento) a una cadena **trazable**: norma → obligación → mecanismo en el producto → verificación → evidencia. Lo forman tres documentos:

| Documento | Contenido |
|-----------|-----------|
| [`matriz-normas.md`](matriz-normas.md) | Una fila `CMP-NNN` por obligación del §7 del plan (cada fila de las tablas de §7.1 y §7.2 y cada viñeta de §7.3 y §7.4), con su mecanismo, su paso, su verificación y su estado |
| [`preguntas-abiertas.md`](preguntas-abiertas.md) | Preguntas **jurídicas** `CMP-OPEN-NN` para el DPO, la asesoría laboral o la dirección. No se resuelven en el repositorio: se registran |
| [`indice-evidencias.md`](indice-evidencias.md) | Una fila `EV-NNN` por evidencia: qué demuestra, de qué tipo es y **dónde está**, sin el fichero de la evidencia |

`CMP-NNN`, `CMP-OPEN-NN` y `EV-NNN` son identificadores **de estos documentos**, no requisitos. Los requisitos siguen siendo `REQ-<MOD>-NNN`.

## 2. Relación con otros documentos

Cada hecho vive en un solo sitio y los demás enlazan (DEC-152):

| Documento | Qué dice | Qué no dice |
|-----------|----------|-------------|
| Este expediente (`docs/cumplimiento/`) | **Qué** normas aplican y **cómo** las cumple el producto | El detalle del tratamiento de datos ni los procedimientos |
| [`PRIVACY.md`](../../PRIVACY.md) | Registro de actividades de tratamiento (RAT) | Qué norma exige cada medida (eso está en la matriz) |
| [`SECURITY.md`](../../SECURITY.md) | Política pública de notificación de vulnerabilidades y resumen de controles | Riesgos, SoA ni infraestructura |
| [`docs/security/isms/`](../security/isms/README.md) | Documentos de gestión del ISMS: política, riesgos, SoA, incidentes, proveedores, EIPD y continuidad (ISO/IEC 27001, 27701 y 22301; D-26) | La matriz de normas |
| [`RUNBOOK.md`](../../RUNBOOK.md) | Procedimientos técnicos de operación e incidentes | Obligaciones legales |
| [`ARCHITECTURE.md`](../../ARCHITECTURE.md) | Cómo está construido el producto (capas, aislamiento, auditoría, módulos) | Su encaje normativo |

## 3. Evidencias: ninguna en Git

Regla de DEC-155:

- En `docs/cumplimiento/` y `docs/security/` **solo hay ficheros `.md`**. Ninguna captura, acta, informe, exportación ni PDF; tampoco en una carpeta local ignorada. Lo comprueba `npm run lint:docs` (regla D9).
- Una evidencia se **referencia**, nunca se copia:
  - si es un artefacto público de GitHub, por **número de PR, SHA de commit o nombre de workflow más SHA**, nunca por la URL de una ejecución, que caduca (R-05 de la spec 0.11);
  - si no lo es, como «**repositorio documental de la empresa, fuera de Git**», **sin URL, ruta ni nombre de sistema**.
- Ningún dato real (empresa, personas, tenant, servidores) entra en el expediente (`CLAUDE.md` §4). Un documento rellenado con datos de la empresa vive fuera de Git y aquí solo se cita como evidencia.

## 4. Mantenimiento

| Cuándo | Quién (rol) | Qué |
|--------|-------------|-----|
| Al cerrar cada paso que implemente o verifique una fila `CMP` | Quien cierra el paso (sesión de trabajo) | Actualiza en la matriz las columnas `Estado`, `Verificación` y `Evidencias`; si hay evidencia nueva, la añade al índice. El apartado «Cumplimiento» de la plantilla de módulo (`docs/modulos/_PLANTILLA/funcional.md`) lista las filas que cada módulo implementa |
| Cuando cambia el §7 del plan o una D-xx que lo afecte | Quien cambia el plan | Añade o ajusta la fila `CMP` en el mismo PR. `lint:docs` (regla D11) falla si una fuente de las tablas de §7.1 o §7.2 queda sin fila, o si una fila de §7.2 pierde su `[PVJ]` |
| Cuando surge una duda jurídica, una norma que el §7 no cita o una cifra de una skill que el plan no da | Quien la detecta | La registra como `CMP-OPEN-NN`; **no** la añade a la matriz hasta que una D-xx nueva la incorpore al plan (OPEN-11-06 A, DEC-156) |
| Cuando el DPO o la asesoría laboral validan algo | DPO o asesoría laboral; registra el mantenedor | La validación se guarda fuera de Git como `EV-NNN`; la fila pasa a «validado por el DPO, AAAA-MM-DD» (con el rol, nunca un nombre); el aviso de borrador se retira solo del documento validado |
| Revisión completa | Mantenedor y DPO | Al cierre de cada fase y, como mínimo, en el paso 1.20 (cierre de la fase 1, antes de producción) |

Comprobación automática: `npm run lint:docs` (spec 0.11 §7; reglas D8, D9, D11 y D12 sobre este expediente).
