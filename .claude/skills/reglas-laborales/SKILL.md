---
name: reglas-laborales
description: Normas laborales que el motor de reglas debe conocer, por país (España y Portugal), y cómo se modelan como perfiles configurables. Úsala al especificar, implementar, probar o revisar cualquier regla de jornada, descanso, guardia, compensación, vacaciones, teletrabajo o desconexión (módulos SCHED, ONCALL, TELE, ABS, CAL, NOTIF), y cuando alguien pregunte «¿esto es legal?».
---

# Reglas laborales

Fuente en el plan: §7.2 y D-31 (perfil de reglas por país). **Nada de esto es asesoramiento jurídico.** Todo valor marcado **[PVJ]** está pendiente de validación jurídica por RRHH, la asesoría laboral o el DPO, y así debe quedar en el código (comentario y documentación) hasta que se valide.

## Principios de diseño

1. **Perfil de reglas por país**, con herencia organización → branch → departamento → equipo → persona. El país lo da la **ubicación de la persona** en la fecha (D-06), no el branch.
2. **Ningún límite legal es un literal en el código.** Vive en el perfil, con su valor por defecto legal, su fuente (ley y artículo) y si está validado.
3. **El convenio puede mejorar la ley, nunca empeorarla**: el sistema impide configurar un valor por debajo del mínimo legal del país (por ejemplo, vacaciones por debajo del mínimo) y avisa si se configura uno que el convenio no prevé.
4. **El motor avisa; no decide por la empresa.** Cada regla tiene severidad configurable (`aviso` o `bloqueo`), salvo los mínimos legales de descanso, que son siempre al menos `aviso` y no se pueden desactivar.
5. Toda regla se prueba **en el límite**: justo por debajo, exactamente en el límite y justo por encima, y con los casos de la skill `tiempo-y-turnos`.

## Perfil España (ES)

| Regla | Valor por defecto | Fuente |
|-------|-------------------|--------|
| Jornada ordinaria | 40 h semanales de promedio en cómputo anual | ET art. 34.1 |
| Jornada diaria ordinaria máxima | 9 h, salvo convenio o acuerdo | ET art. 34.3 |
| **Descanso entre jornadas** | **12 h** | ET art. 34.3 |
| Pausa en jornada continuada | 15 min si supera 6 h **[PVJ]** | ET art. 34.4 |
| Descanso semanal | 1,5 días ininterrumpidos (acumulable en 14 días) **[PVJ]** | ET art. 37.1 |
| Vacaciones | 30 días naturales | ET art. 38 |
| Jornada anual, vacaciones y guardias según **XIX Convenio TIC** | **[PVJ]**: cargar del texto vigente del convenio; no suponer cifras | D-31 |
| Teletrabajo | Voluntario y con acuerdo escrito; el cupo referencia el acuerdo | Ley 10/2021 |
| Desconexión digital | Sin avisos fuera de horario salvo guardia activa | LOPDGDD art. 88 |
| Registro de jornada | Fuera del MVP (D-03, D-29) | ET art. 34.9 |

## Perfil Portugal (PT) [PVJ en bloque]

| Regla | Valor por defecto | Fuente |
|-------|-------------------|--------|
| Período normal de trabajo | 8 h diarias y 40 h semanales | Código do Trabalho art. 203 |
| Intervalo de descanso | Entre 1 h y 2 h, sin más de 5 h seguidas de trabajo | CT art. 213 |
| **Descanso diario** | **11 h seguidas** entre dos períodos de trabajo | CT art. 214 |
| Descanso semanal | Al menos 1 día | CT art. 232 |
| Vacaciones | 22 días hábiles | CT art. 238 |
| Teletrabajo | Acuerdo escrito y gastos | CT art. 165-171 |
| Desconexión | Deber del empleador de abstenerse de contactar en el descanso | CT art. 199-A |
| Festivos | Nacionales obligatorios más el municipal **[PVJ]** | CT art. 234-235 |

> Lo único que este perfil demuestra ya es por qué hace falta: **12 h en España, 11 h en Portugal**. Un valor fijo en el código habría sido ilegal en un país o excesivo en el otro.

## Guardias (ONCALL)

- **Presencial**: tiempo de trabajo, siempre (TJUE *Matzak*, C-518/15). Existe en el modelo, desactivada (D-08).
- **Localizable (pasiva)**: no es tiempo de trabajo **salvo** el tiempo de intervención. Pero si las restricciones (tiempo de respuesta, frecuencia de llamadas) limitan de forma significativa el tiempo libre, el TJUE (C-344/19, C-580/19) la considera tiempo de trabajo. Por eso:
  - El **tiempo de respuesta** exigido es un dato de la plantilla de guardia, visible para la persona.
  - Las **intervenciones** se registran (inicio, fin, motivo) y **cuentan como tiempo de trabajo** para los descansos: una intervención de 03:00 a 04:30 puede obligar a retrasar la entrada del día siguiente para respetar las 12 h (ES) u 11 h (PT). El motor lo avisa.
- **Clase**: regular, o no regular (extraordinaria, festivo local, festivo nacional), según el festivo de **la ubicación de la persona asignada** en esa fecha (D-06, D-10). Las extraordinarias exigen motivo y aprobación.
- **Compensación** (D-11): configurable por clase (importe por turno o por hora, tiempo libre, o ambos) e intervenciones; exportación CSV para nómina reproducible y auditada. Las cifras las pone la empresa: el sistema no propone importes.

## Vacaciones y ausencias (ABS)

- Saldo y devengo por perfil; no se aprueban vacaciones por debajo del mínimo anual sin aviso.
- Una baja que coincide con vacaciones o con una guardia genera el aviso `BAJA_CONFLICT`. Qué ocurre con los días (se recuperan o no) lo decide el perfil **[PVJ]**.
- El motivo de una baja es dato de salud (skill `datos-personales`).

## Validaciones del motor (heredadas de la CMDB, ampliadas)

| Código | Qué comprueba |
|--------|---------------|
| `DAILY_HOURS` / `WEEKLY_HOURS` | Jornada diaria y semanal frente al perfil |
| `REST_BETWEEN_SHIFTS` (nuevo) | Descanso entre jornadas (12 h ES / 11 h PT), con intervenciones de guardia |
| `WEEKLY_REST` (nuevo) | Descanso semanal |
| `TELEWORK_QUOTA` / `TELEWORK_QUOTA_WEEK` | Cupo de teletrabajo mensual y semanal |
| `PRESENCE_PCT` | Presencia mínima del equipo por día |
| `FLEX_RANGE` | Entrada y salida dentro de la franja flexible |
| `GUARDIA_COVERAGE` / `GUARDIA_UNIQUE` | Cobertura mínima y una sola persona por nivel y turno |
| `BAJA_CONFLICT` | Ausencia que choca con un turno, vacaciones o guardia |

Cada validación es **código puro** (sin base de datos ni reloj del sistema), recibe el perfil y devuelve avisos con código, severidad, persona, fecha y parámetros para el mensaje traducido.

## Antes de cerrar una regla

- [ ] ¿El valor sale del perfil del país de la persona, con su fuente?
- [ ] ¿Marcada [PVJ] si no está validada?
- [ ] ¿Impide configurar por debajo del mínimo legal?
- [ ] ¿Tests en el límite y con los casos de `tiempo-y-turnos`?
- [ ] ¿Revisada por `labor-reviewer`?
