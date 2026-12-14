# Evaluación de impacto relativa a la protección de datos (EIPD)

> **Estado**: BORRADOR DE PARTIDA · Última revisión: 2026-12-14 (paso 0.11, entrega 5; REQ-CORE-927). **Revisión del DPO en el paso 1.20**, antes de producción (D-28).
>
> **BORRADOR SIN VALOR JURÍDICO** · Pendiente de validación del DPO (D-35).
>
> Este documento es el **armazón** de la EIPD y un borrador de partida para el DPO. No contiene su valoración ni su conclusión: la EIPD revisada vive fuera de Git (EV-010 del [índice de evidencias](../../cumplimiento/indice-evidencias.md)). Casi todo lo que evalúa está **previsto**, no implementado: ninguna medida se debe leer como existente salvo que lo diga su estado.

## 1. Alcance y método

- **Por qué**: el plan exige una EIPD revisada por el DPO antes de producción (§7.3, D-28; fila CMP-036 de la [matriz de normas](../../cumplimiento/matriz-normas.md)). Si la EIPD es jurídicamente obligatoria y con qué criterio, lo determina el DPO **[PVJ]**.
- **Qué cubre como mínimo** (plan §7.3): las intervenciones de guardia, las ausencias y la integración con Entra ID y Teams. El DPO decide si se amplía a otros tratamientos del [RAT](../../../PRIVACY.md).
- **Descripción sistemática del tratamiento**: no se repite aquí. Está en las fichas del RAT que cita el apartado 2 (finalidad, datos, personas afectadas, destinatarios, conservación y medidas).
- **Método**: para cada tratamiento, necesidad y proporcionalidad (apartado 3), riesgos para los derechos y libertades de las personas y medidas (apartado 4), y conclusión del DPO (apartado 5).

## 2. Tratamientos

| Tratamiento | Ficha del RAT | Estado | Por qué entra en la EIPD |
|-------------|---------------|--------|--------------------------|
| Guardias, intervenciones y compensación | [`PRIVACY.md`](../../../PRIVACY.md) ficha 3.10 | Previsto (paso 1.15) | Lo exige el plan. Las intervenciones son tiempo de trabajo que cuenta para los descansos y alimenta la compensación (§7.2, D-11): un registro detallado de la disponibilidad y la actividad de la persona fuera de su horario, con efecto retributivo |
| Ausencias y vacaciones | [`PRIVACY.md`](../../../PRIVACY.md) ficha 3.9 | Previsto (paso 1.14) | Lo exige el plan. Incluye el tipo de ausencia de categoría especial (salud) |
| Autenticación con Microsoft Entra ID | [`PRIVACY.md`](../../../PRIVACY.md) ficha 3.6 | Previsto (paso 1.4) | Lo exige el plan. Integración con un tercero que actúa como encargado en el escenario interno; asignación de roles por grupos (D-13) |
| Avisos a Microsoft Teams | [`PRIVACY.md`](../../../PRIVACY.md) ficha 3.11 | Previsto (paso 1.16) | Lo exige el plan. El contenido de los avisos llega a canales de equipo, visibles para sus miembros (D-33) |

## 3. Necesidad y proporcionalidad

Borrador de partida, con lo que el plan ya decide. Cada fila termina en una pregunta para el DPO; la respuesta va en la versión revisada.

| Tratamiento | Necesidad (según el plan) | Minimización ya decidida | Para el DPO |
|-------------|---------------------------|--------------------------|-------------|
| Guardias e intervenciones | Organizar la cobertura de los equipos, respetar los descansos legales y compensar las guardias (§1, §7.2; D-08 a D-11) | Solo guardias localizables (D-08); el registro de intervenciones sirve a los descansos y la compensación (D-11), sin otra finalidad prevista en el plan | ¿Es proporcionado el detalle del registro de intervenciones? ¿Base jurídica? (CMP-OPEN-15) |
| Ausencias | Gestionar saldos, solicitudes y cobertura (§1) | En el cuadrante, solo «Ausencia»; tipo de categoría especial en tabla separada y cifrada, visible solo para RRHH; nunca un diagnóstico; sin adjuntos en el MVP (§7.3, INV-008, D-22) | ¿Qué excepción del tratamiento de categorías especiales aplica? (CMP-OPEN-15) ¿Plazos de conservación? (CMP-OPEN-03) |
| Entra ID | Usar la identidad corporativa existente en lugar de credenciales nuevas (§1, D-12) | Alta por emparejamiento por defecto; JIT solo para dominios permitidos y con el rol Empleado (D-12) | Papel de Microsoft (CMP-OPEN-06); transferencias internacionales (CMP-OPEN-14) |
| Teams | Avisar a los equipos de cambios en cuadrantes y guardias (D-25) | Avisos a canales, sin bot ni Graph; los avisos no incluyen datos de salud ([`PRIVACY.md`](../../../PRIVACY.md) ficha 3.11) | ¿Qué contenido mínimo puede ir a un canal compartido? Transferencias (CMP-OPEN-14) |

## 4. Riesgos para los derechos y libertades

Riesgos **para las personas** (no para la empresa: esos están en el [análisis de riesgos](analisis-riesgos.md)). La columna «Valoración» la rellena el DPO en la versión revisada; aquí no se valora.

| ID | Tratamiento | Riesgo para la persona | Medidas decididas | Estado de la medida | Valoración |
|----|-------------|------------------------|-------------------|---------------------|------------|
| EIPD-R01 | Ausencias | Que compañeros o gestores conozcan una situación de salud | INV-008; minimización en el cuadrante, el feed de calendario y las notificaciones; permiso propio; lectura auditada con cupo | Mecanismo de lectura auditada y cifrado: implementado (paso 0.9). Datos de ausencias: previsto (paso 1.14). Ver CMP-034 | DPO |
| EIPD-R02 | Ausencias | Conservación excesiva de datos de salud | Retención configurable y purga programada; seudonimización cuando haya obligación de conservar (§7.3) | Previsto (paso 1.18). Plazos [PVJ] (CMP-OPEN-03) | DPO |
| EIPD-R03 | Guardias e intervenciones | Uso del registro de intervenciones para vigilar o evaluar a la persona más allá de su finalidad | Permisos con ámbito (INV-002); acceso auditado; finalidad limitada a descansos y compensación (D-11) | Previsto (paso 1.15) | DPO |
| EIPD-R04 | Guardias e intervenciones | Perjuicio económico o en el descanso por un cálculo erróneo (cambio de hora, medianoche, festivo de la persona) | INV-010 e INV-011; motor de reglas probado con los casos de `tiempo-y-turnos`; festivos por ubicación de la persona (D-06); revisión de `labor-reviewer` | Previsto (pasos 1.11 y 1.15) | DPO |
| EIPD-R05 | Guardias e intervenciones | Contacto fuera del horario sin estar de guardia | Las notificaciones respetan la desconexión digital salvo guardia (§7.2; CMP-027) | Previsto (paso 1.16) | DPO |
| EIPD-R06 | Entra ID | Acceso indebido por una identidad mal vinculada o un rol concedido por error a través de un grupo | Vinculación por `oid` + `tid` con validación OIDC completa; ningún rol de ámbito `organizacion` por grupo sin confirmación de un Admin de organización; pérdida del rol al salir del grupo (D-13); E2E contra Entra real en staging (D-32) | Previsto (pasos 1.4 y 1.5) | DPO |
| EIPD-R07 | Entra ID y Teams | Tratamiento por un tercero fuera del control directo de la empresa, incluidas posibles transferencias internacionales | Acuerdos de encargo (EV-015); terceros documentados en [proveedores](proveedores.md) | Pendiente (CMP-OPEN-06, CMP-OPEN-14) | DPO |
| EIPD-R08 | Teams | Que un aviso revele a todo el canal información personal que solo debía ver la persona | Avisos a canales de equipo sin datos de salud; URL del Workflow cifrada, nunca mostrada entera y con cambio auditado (D-33) | Previsto (paso 1.16) | DPO |
| EIPD-R09 | Todos | Acceso de otra organización a los datos de la persona | INV-001 (RLS, *scope* y caché) | Implementado (paso 0.7). Ver CMP-001 y CMP-010 | DPO |

## 5. Conclusión y decisión del DPO

| Campo | Contenido |
|-------|-----------|
| Riesgo residual por tratamiento | A rellenar por el DPO (fuera de Git) |
| Medidas adicionales exigidas | A rellenar por el DPO; cada una se registra como requisito del módulo que la implemente |
| ¿Procede consultar a la autoridad de control? | A decidir por el DPO **[PVJ]** |
| Decisión y fecha | Registrada como EV-010, fuera de Git |

Cuando el DPO valide la EIPD, se retira el aviso de borrador **solo** de este documento y la fila CMP-036 pasa a «validado por el DPO, AAAA-MM-DD».

## 6. Revisión

Se revisa antes de producción (paso 1.20), cada vez que un paso cambie un tratamiento cubierto o añada uno con riesgo, y con el ciclo del [`README.md`](README.md) de esta carpeta.
