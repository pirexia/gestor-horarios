# Registro de decisiones de arquitectura (ADR)

Las decisiones **de producto** viven en `PLAN-IMPLEMENTACION.md` §0 (D-xx). Aquí van las **estructurales**: modelo de datos núcleo, dependencias nuevas, patrones transversales.

- Un fichero por ADR: `ADR-NNN-titulo-corto.md`, desde `ADR-001`.
- Estructura: estado (`PROPUESTA` hasta que el usuario la apruebe, luego `ACEPTADA`; `SUSTITUIDA POR ADR-NNN` si se reemplaza), contexto, decisión, motivo, consecuencias y alternativas descartadas.
- **Inmutables**: una decisión se cambia con un ADR nuevo que sustituye al anterior.
- Las decisiones de plataforma-educativa que se reutilizan se **citan** («sigue el patrón de PE ADR-033»), no se copian ni se hereda su numeración.
- Los escribe el agente `architect`.

## Índice

| ADR | Título | Estado |
|-----|--------|--------|
| [ADR-001](ADR-001-estructura-de-la-api.md) | Estructura de la API: OpenAPI a mano, imagen multietapa y autodescubrimiento de módulos | ACEPTADA |
| [ADR-002](ADR-002-aislamiento-por-organizacion.md) | Aislamiento por organización: RLS, scope, contexto, caché y colas | ACEPTADA |

Reservado por el plan: ADR-003 (modelo de datos núcleo, paso 0.8).
