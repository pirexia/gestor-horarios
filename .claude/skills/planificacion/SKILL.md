---
name: planificacion
description: Modelo de planificación del producto — estados de día, cuadrantes en borrador y publicados con versiones, plantillas y patrones, motor de validación y relación entre SCHED, TELE, ABS, ONCALL y CAL. Úsala al especificar, implementar, probar o revisar cualquier cosa de cuadrantes, asignaciones diarias, guardias, publicación o validación.
---

# Planificación

Conocimiento portado de la CMDB (staff-schedule), no su código (la CMDB es Node/Prisma; este proyecto es Laravel). Plan: §3 (qué se reutiliza), §6 (`SCHED`, `ONCALL`, `TELE`, `ABS`, `CAL`).

## Estados de día (catálogo configurable)

Catálogo de partida, heredado de la CMDB; la organización puede añadir estados, pero no quitar los de sistema:

| Estado | Cuenta como trabajo | Notas |
|--------|---------------------|-------|
| `PRESENCIAL` | Sí | |
| `TELETRABAJO` | Sí | Cuenta para el cupo de TELE |
| `INTENSIVO` / `INTENSIVO_TELETRABAJO` | Sí, jornada reducida | Periodo de verano por branch (CAL) |
| `VIAJE` | Sí | |
| `VACACIONES` | No | Viene de ABS aprobada |
| `FESTIVO` / `FESTIVO_LOCAL` | No | Viene de `HolidayResolver` (CAL), por persona |
| `AUSENTE` | No | **Único estado visible** para cualquier ausencia de categoría especial |
| `BAJA_MEDICA` / `BAJA_PATERNIDAD` | No | **Nunca se muestran**: se guardan en la tabla cifrada de ABS y el cuadrante pinta `AUSENTE` (`INV-008`). Es una diferencia deliberada con la CMDB |

Cada estado tiene color **y** etiqueta o icono (accesibilidad).

## Flujo de un cuadrante

```
BORRADOR ──publicar──► PUBLICADO (v1) ──cambio──► PUBLICADO (v2) …
   ▲                        │
   └──── nueva versión ◄────┘ (borrador sobre la versión publicada)
```

- **Publicar** valida, guarda una versión inmutable y notifica a las personas afectadas.
- **Un cuadrante publicado no se edita en silencio** (`INV-005`): todo cambio crea versión, guarda quién, cuándo y por qué, y notifica a la persona con la antelación del perfil (skill `reglas-laborales`).
- Lo que viene de otro módulo (vacaciones aprobadas, festivos, bajas) **se refleja** en el cuadrante por evento; el gestor no lo pinta a mano.

## Plantillas y patrones

- **Horario tipo** (CAL): franja y horas por día de la semana, con versión de invierno y de verano.
- **Patrón recurrente** (SCHED): ciclo de N semanas que se aplica a un periodo (p. ej. «L-X presencial, J-V teletrabajo»).
- **Plantilla de guardia** (ONCALL): por equipo, varios turnos por día con su horario (p. ej. 3 turnos en festivo nacional, D-09), niveles primario, secundario y escalado, y tiempo de respuesta.
- Aplicar una plantilla **genera asignaciones en borrador**; nunca publica.

## Asignación de guardias

- Por día o por turno, a una persona (D-09: «el lunes uno, el martes otro»), manual o con rotación automática opcional.
- La **clase** (regular / no regular) se calcula sola al cruzar la fecha con el festivo de **la persona asignada** (D-10); si cambia la persona, se recalcula.
- Intercambios entre personas con aprobación (D-14); quien solicita no aprueba.
- Solapes imposibles en base de datos (`EXCLUDE` sobre `tstzrange`).

## Motor de validación

- **Código puro**: recibe asignaciones, perfil de reglas, festivos resueltos y reloj; devuelve avisos. Sin consultas ni `now()` dentro. Así se prueba con tablas de casos, como en la CMDB.
- Se ejecuta en servidor al guardar, al publicar y bajo demanda; para un branch o un periodo largo, **en cola** (`INV-012`).
- Cada aviso: código (lista en skill `reglas-laborales`), severidad (`aviso`/`bloqueo`), persona (`public_id`), fecha o rango y parámetros para el mensaje traducido. Nunca un texto montado en el servidor.
- `bloqueo` impide publicar; `aviso` permite publicar con confirmación explícita, que queda auditada.

## Relación entre módulos (`INV-007`)

| Productor | Evento o interfaz | Consumidor |
|-----------|-------------------|------------|
| CAL | `HolidayResolver` (interfaz) | SCHED, ONCALL, ABS |
| ABS | `AbsenceApproved`, `AbsenceCancelled` | SCHED (marca días), ONCALL (conflicto) |
| TELE | `TeleworkRequestApproved` | SCHED |
| SCHED | `SchedulePublished`, `ScheduleChanged` | NOTIF, ICS |
| ONCALL | `OnCallAssigned`, `OnCallSwapped`, `InterventionRecorded` | NOTIF, ICS, REP |

## Rendimiento

Rejilla de 3000 personas × 1 mes con p95 < 500 ms en la API (§7.4). Consultas por `(organization_id, team_id, day)`; la UI pagina por equipo, nunca pide la organización entera.

## Antes de cerrar algo de planificación

- [ ] ¿Ningún dato de salud visible en el cuadrante?
- [ ] ¿Cambios sobre publicado versionados, auditados y notificados?
- [ ] ¿Motor puro, con tabla de casos y los casos de `tiempo-y-turnos`?
- [ ] ¿Clase de guardia por festivo de la persona?
- [ ] ¿Revisado por `labor-reviewer`?
