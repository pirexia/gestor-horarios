# Preguntas jurídicas abiertas del expediente

> **Estado**: BORRADOR · Última revisión: 2026-12-14 (paso 0.11, entrega 4; REQ-CORE-925).
>
> **BORRADOR SIN VALOR JURÍDICO** · Pendiente de validación del DPO (D-35).

## Qué se registra aquí

Preguntas **jurídicas** que el proyecto no puede resolver por su cuenta y que corresponden al DPO, a la asesoría laboral o a la dirección. Se identifican como `CMP-OPEN-NN` y **no se resuelven en el repositorio**: se cierran solo con una decisión registrada (una D-xx nueva en `PLAN-IMPLEMENTACION.md` §0 o una validación guardada como evidencia `EV-NNN` fuera de Git).

- Se refiere a quien decide **por su rol**, nunca por su nombre.
- Las preguntas de producto o de diseño para el usuario (`OPEN-<MOD>-NN`) no van aquí: viven en la especificación de cada módulo o paso.
- Una norma que el §7 del plan no cita, o una cifra de una skill que el plan no da, entra aquí y **no** en la [matriz](matriz-normas.md) (OPEN-11-06 A, DEC-156).
- Estados: `abierta`, `en consulta` (enviada a quien corresponde) y `cerrada (decisión, fecha)`.

## Preguntas

| ID | Pregunta | Corresponde a | Paso que bloquea | Estado | Origen |
|----|----------|---------------|------------------|--------|--------|
| CMP-OPEN-01 | ¿Qué valores del XIX Convenio TIC (España), en su texto vigente, se cargan como valores por defecto del perfil laboral de España (jornada, descansos, pausas, vacaciones, guardias)? Ninguna cifra del convenio se supone | Asesoría laboral | 1.11 | abierta | Plan §7.2 y D-31 |
| CMP-OPEN-02 | ¿Son correctos los artículos y valores del perfil de Portugal que cita el plan (Código do Trabalho, art. 203, 213 y 214, 232 y 238, 165-171 y 199-A), y falta alguno para guardias y teletrabajo? | Asesoría laboral (Portugal) | 1.11 | abierta | Plan §7.2 (tabla de Portugal marcada [PVJ]) y D-31 |
| CMP-OPEN-03 | ¿Cuáles son los plazos de conservación por tipo de dato: documentación laboral (el plan dice «varios años» sin cifra), cuadrantes, ausencias, guardias y compensaciones, registro de auditoría, rastro de operaciones de plataforma, registros de aplicación y trabajos fallidos (hoy 7 días por decisión técnica, D-46)? ¿Cuándo procede seudonimizar en lugar de borrar? | DPO y asesoría laboral | 1.18 | abierta | Plan §7.3; spec 0.9 (plazos [PVJ]); [`PRIVACY.md`](../../PRIVACY.md) §7 |
| CMP-OPEN-04 | ¿Cuál es la base jurídica del registro de auditoría (`audit_logs`) y del rastro de operaciones de plataforma (`platform_audit_logs`)? El borrador propone interés legítimo y obligaciones de documentación laboral | DPO | 1.20 (antes de producción) | abierta | Spec 0.9 (texto del RAT); [`PRIVACY.md`](../../PRIVACY.md) fichas 3.1 y 3.2 |
| CMP-OPEN-05 | ¿A quién corresponde la titularidad de los derechos de explotación del software si se desarrolla dentro de una relación laboral (art. 97.4 LPI, según D-38)? Debe aclararse antes de comercializarlo | Dirección y asesoría jurídica | Antes de la fase 3 (3.1, `SAAS`) | abierta | D-38 |
| CMP-OPEN-06 | ¿Se validan los dos escenarios de responsable y encargado de [`PRIVACY.md`](../../PRIVACY.md) §2? En particular: (a) si el SMTP lo opera la propia empresa, ¿deja de ser encargado?; (b) papel de Microsoft (Entra ID, Teams, M365) en el escenario interno; (c) en el SaaS, papel de la plataforma respecto de los datos de sus propios operadores (rastro de plataforma) | DPO | 1.20; revisión antes de 3.1 | abierta | H-03 y OPEN-11-05 A de la spec 0.11; D-01, D-20, D-21 |
| CMP-OPEN-07 | La skill `datos-personales` cita la Lei 58/2019 (Portugal), que el §7 del plan no recoge. Con personal en Portugal, ¿debe incorporarse al expediente? Si se incorpora: D-xx nueva que amplíe el §7.3 y fila en la matriz | DPO | 1.20 (antes de tratar datos reales de personal en Portugal) | abierta | OPEN-11-06 A de la spec 0.11 |
| CMP-OPEN-08 | La skill `reglas-laborales` da una duración concreta para la pausa del ET art. 34.4 («15 min») que el plan no da (el plan solo dice «pausa en jornadas continuadas de más de 6 h»). ¿Se valida esa cifra y se lleva al plan, o se marca la skill [PVJ]? | Asesoría laboral; decide el usuario | 1.11 | abierta | H-04 de la spec 0.11 |
| CMP-OPEN-09 | La skill `reglas-laborales` dice que el descanso semanal del ET art. 37.1 es «acumulable en 14 días»; el plan no lo recoge. ¿Se valida y se lleva al plan, o se marca la skill [PVJ]? | Asesoría laboral; decide el usuario | 1.11 | abierta | H-04 de la spec 0.11 |
| CMP-OPEN-10 | La skill `reglas-laborales` cita artículos del Código do Trabalho sobre festivos (art. 234 y 235) que el plan no recoge. ¿Se validan y se incorporan al §7.2? | Asesoría laboral (Portugal); decide el usuario | 1.10 | abierta | H-04 de la spec 0.11 |
| CMP-OPEN-11 | La skill `datos-personales` fija un plazo de conservación de los registros de jornada («ET art. 34.9: 4 años») que el plan no da (el plan dice «varios años [PVJ]»). ¿Se valida y se lleva al plan, o se marca la skill [PVJ]? | Asesoría laboral y DPO; decide el usuario | 1.18 | abierta | H-04 de la spec 0.11 |
| CMP-OPEN-12 | ¿Qué plazos y destinatarios de notificación de una violación de seguridad de datos personales aplican (autoridad de control y personas afectadas), en España y en Portugal? El plan de respuesta a incidentes los deja sin cifra | DPO | 1.20 | abierta | Spec 0.11 §5.2 (`respuesta-incidentes.md`) |
| CMP-OPEN-13 | ¿Qué contenido, forma y momento debe tener la información previa a la plantilla (LOPDGDD art. 87 y RGPD art. 88, según el plan), y cómo se acredita su entrega? | DPO | 1.20 (antes de producción) | abierta | Plan §7.2 y D-28 |
| CMP-OPEN-14 | ¿Hay transferencias internacionales de datos por el uso de Microsoft (Entra ID, Teams y correo de M365) y, si las hay, con qué garantías? El borrador del RAT las deja pendientes | DPO | 1.4 y 1.16 | abierta | [`PRIVACY.md`](../../PRIVACY.md) fichas 3.6 y 3.11 |
| CMP-OPEN-15 | ¿Cuál es la base jurídica de cada tratamiento previsto del RAT (estructura y personas, autenticación, planificación, teletrabajo, guardias y compensación, notificaciones, feed de calendario, informes y nómina) y, para el tipo de ausencia de categoría especial, qué excepción del art. 9 RGPD aplica? | DPO | Cada paso que implemente el tratamiento; como tarde, 1.20 | abierta | [`PRIVACY.md`](../../PRIVACY.md) §3 |
