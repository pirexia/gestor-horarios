---
name: tiempo-y-turnos
description: Reglas de tiempo civil, zonas horarias, cambios de hora y turnos que cruzan medianoche (INV-011). Úsala SIEMPRE al modelar, calcular, almacenar, serializar, mostrar o probar fechas, horas, turnos, guardias, duraciones, descansos, festivos, vacaciones o tareas programadas, y al revisar código que use Carbon, DateTime, `now()`, `time`, `date`, `timestamptz` o `tstzrange`.
---

# Tiempo y turnos

La fuente de errores más probable de este sistema. Un error aquí se traduce en horas mal pagadas, descansos legales mal calculados o un festivo en el día equivocado, y los tests normales no lo ven porque solo fallan dos noches al año o con personas de otro país.

## Tres tipos de dato, nunca mezclados

| Concepto | Ejemplo | Tipo en BD | En la API | Regla |
|----------|---------|-----------|-----------|-------|
| **Fecha civil** | día del cuadrante, festivo, día de vacaciones | `date` | `"2026-12-25"` | **No tiene zona.** Nunca se convierte. Nunca se guarda como medianoche UTC |
| **Instante** | inicio real de un turno, intervención, auditoría | `timestamptz` (UTC) | ISO 8601 con desplazamiento: `"2026-03-29T00:00:00+00:00"` | Se calcula con la zona de la ubicación |
| **Hora de pared plantilla** | «turno de 22:00 a 08:00» | `time` + zona IANA de la ubicación | `"22:00"` | Es una receta, no un momento: se convierte en instante **al asignar** a una fecha |

Zona horaria siempre como **nombre IANA** (`Europe/Madrid`, `Europe/Lisbon`, `Atlantic/Canary`, `Atlantic/Madeira`, `Atlantic/Azores`), nunca como desplazamiento fijo (`+01:00`): el desplazamiento cambia con el horario de verano.

## La zona que manda

- La de la **ubicación del turno** (o de la persona, si el turno no tiene ubicación propia), en la fecha del turno (la ubicación tiene vigencia, D-06).
- **Nunca** la del servidor (el contenedor corre en UTC y la lógica no debe depender de ello), ni la del navegador, ni la de quien planifica.
- Un gestor en Madrid que planifica a una persona en Lisboa ve el turno en hora de Lisboa, con la zona indicada.

## Turnos que cruzan medianoche

- Un turno pertenece a la **fecha civil en la que empieza** (convención del sistema; documentada en la especificación de SCHED y ONCALL).
- Fin ≤ inicio en la plantilla significa «al día siguiente».
- Rangos **semiabiertos** `[inicio, fin)`: un turno que acaba a las 08:00 y otro que empieza a las 08:00 no se solapan.
- El instante final se calcula sumando a la **fecha civil siguiente** la hora de fin, en la zona: nunca `inicio + (fin - inicio)` en hora local.

## Cambios de hora (UE: último domingo de marzo y de octubre, a las 01:00 UTC)

| Noche | Guardia 22:00 → 08:00 en `Europe/Madrid` | Duración real |
|-------|------------------------------------------|---------------|
| Normal, en invierno | 21:00Z → 07:00Z | 10 h |
| Último domingo de marzo | 21:00Z → 06:00Z | **9 h** |
| Último domingo de octubre | 20:00Z → 07:00Z | **11 h** |

- **Duración = fin − inicio en instantes UTC**, en minutos enteros. Nunca restando horas de pared.
- **Hora inexistente** (02:30 del último domingo de marzo en Madrid): una plantilla que empiece ahí se desplaza a la siguiente hora válida y se avisa.
- **Hora ambigua** (02:30 del último domingo de octubre ocurre dos veces): se toma la primera ocurrencia y se documenta.
- Portugal continental y Canarias cambian **a la misma hora UTC** que la península, pero van una hora por detrás en hora local. Azores van dos horas por detrás de Madrid.

## Descansos y cómputos

- El descanso entre jornadas (12 h ES / 11 h PT) se mide **entre instantes**, incluidas las intervenciones de guardia (skill `reglas-laborales`).
- La «semana» para la jornada semanal es de lunes a domingo **en la zona de la persona**.
- Los totales de horas para la nómina, en minutos enteros; el redondeo, solo al presentar o según el perfil.

## Festivos

- Un festivo es una **fecha civil** de una ubicación (país, región, municipio). Se resuelve con `HolidayResolver` para la persona y la fecha; ningún módulo lo calcula por su cuenta.
- Una guardia nocturna que empieza el 24 a las 22:00 y acaba el 25 a las 08:00 pertenece al día 24 (convención), pero **la parte que cae en festivo** puede compensarse distinto: lo decide la especificación de ONCALL, y debe decirlo explícitamente.

## Código

- PHP: `CarbonImmutable` siempre (nunca `Carbon` mutable). Ninguna llamada a `now()` en código de dominio: el reloj se inyecta (`Clock`), y los tests lo fijan.
- Laravel: `timestampsTz()`, nunca `timestamps()`. `config('app.timezone')` es `UTC`.
- Frontend: `Intl.DateTimeFormat` con `timeZone` explícito. Las fechas civiles se manejan como cadenas `YYYY-MM-DD`, **nunca** con `new Date('2026-12-25')` (lo interpreta como medianoche UTC y en Canarias o Lisboa en invierno no cambia, pero en zonas al oeste de UTC sí).
- Tareas programadas «a las 08:00 de cada persona»: se agrupan por zona, no se lanzan a las 08:00 UTC.

## Casos de prueba obligatorios

Todo lo que calcule horas, descansos, turnos, festivos o recordatorios se prueba con:

1. Turno que cruza medianoche en un día normal.
2. Noche del último domingo de marzo (9 h) y de octubre (11 h) en `Europe/Madrid`.
3. La misma plantilla en `Europe/Lisbon` y en `Atlantic/Canary`.
4. Persona cuya ubicación cambia de vigencia a mitad del periodo.
5. Festivo local que lo es para la persona y no para el branch.
6. Dos turnos contiguos (`[a,b)` y `[b,c)`): no se solapan.
7. Plantilla que empieza en una hora inexistente.
