---
name: datos-personales
description: Reglas de protección de datos aplicadas al código (RGPD, LOPDGDD, Lei 58/2019 en Portugal, ISO 27701). Úsala al modelar cualquier dato de personas, ausencias o bajas, ubicación, al exportar, al borrar, al integrar un servicio externo (Entra ID, SMTP, Teams, Nager.Date) y al añadir una notificación o un feed ICS.
---

# Datos personales del personal

Los datos de este sistema son de **trabajadores**: horarios, ubicación, ausencias, bajas y guardias. La relación laboral desequilibra el consentimiento (casi nunca es base legal válida aquí) y la vigilancia del trabajador tiene límites propios (LOPDGDD art. 87-91). Estas reglas son legales, no técnicas: no se deducen leyendo el código.

## Categorías y tratamiento

| Categoría | Ejemplos | Tratamiento |
|-----------|----------|-------------|
| Identificativos y organizativos | nombre, correo corporativo, equipo, branch, rol | Estándar, según ámbito |
| Planificación | cuadrante, turnos, guardias, teletrabajo | Visible según ámbito; el compañero ve el turno, no el motivo |
| Ubicación | ciudad o región de trabajo (para festivos) | Solo la necesaria: **nunca geolocalización** ni domicilio |
| **Salud** (art. 9 RGPD) | motivo de baja, tipo de baja médica | **Tabla separada, cifrado de campo, solo RRHH, auditoría de lectura** (`INV-008`). El resto ve «Ausencia» |
| Retributivos | compensación de guardias, exportación de nómina | Permiso propio, auditado |

Nunca guardes el motivo de una baja, un parte médico o un diagnóstico «por comodidad» en la tabla de ausencias general. Sin adjuntos en el MVP (D-22): justificantes médicos fuera del sistema.

## Bases legales habituales

- Planificación, guardias, vacaciones: **ejecución del contrato** y **obligación legal** (art. 6.1.b y c RGPD; ET art. 34 y 38).
- Teletrabajo: acuerdo de teletrabajo (Ley 10/2021).
- Salud: art. 9.2.b RGPD (obligaciones en el ámbito laboral), solo lo imprescindible.
- **No uses el consentimiento** como base legal para datos laborales salvo que el DPO lo indique.

Toda entidad declara su plazo de retención y su base legal, y aparece en el registro de actividades (`PRIVACY.md`, ISO 27701).

## Derecho a la desconexión digital (LOPDGDD art. 88)

- Las notificaciones respetan el horario de la persona: lo no urgente se agrupa y se entrega en su horario laboral.
- Solo los avisos de guardia activa pueden salir fuera de horario, y solo a quien está de guardia.

## Borrado y retención

| Nivel | Cuándo | Reversible |
|-------|--------|-----------|
| Borrado lógico | Operación normal | Sí |
| Anonimización | Baja de la persona, conservando lo que la ley obliga (registros de jornada, compensaciones ya pagadas) | No |
| Purga física | Vencido el plazo legal | No |

La obligación de conservar (ET art. 34.9: registros de jornada, 4 años **[PVJ]**; datos de nómina) prevalece sobre la supresión. Al restaurar una copia, los datos ya suprimidos **no pueden reaparecer**.

## Exportaciones e ICS

- Permiso `exportar` con ámbito y auditoría de **qué** se exportó.
- En cola, con enlace caducable; nunca acceso público.
- **Feed ICS**: token aleatorio y revocable; solo los turnos propios, sin motivos de ausencia ni datos de compañeros más allá de lo imprescindible.
- Desarrollo y pruebas: **solo datos sintéticos**. Nunca copia de producción. Repositorio público (`CLAUDE.md` §4).

## Servicios externos

Todo tercero que trate datos (Entra ID, SMTP de M365, Teams, alojamiento, copias) es **encargado de tratamiento**: contrato, alojamiento en la UE o garantías adecuadas y entrada en el registro de actividades. Antes de integrar un servicio nuevo, pregunta si recibirá datos personales: si sí, es una decisión que requiere contrato, no solo técnica. **Nager.Date no recibe datos personales** (solo país y año).

## Errores característicos

- Volcar el objeto completo de la persona o de la ausencia en un log o una traza.
- El motivo de una ausencia en el asunto de un correo, en un mensaje de Teams o en el ICS.
- Enviar al canal de Teams de un equipo datos de una persona de otro.
- Usar datos reales en tests, *seeds* o capturas.
- Identificadores secuenciales que permitan enumerar personas (`public_id` ULID).
