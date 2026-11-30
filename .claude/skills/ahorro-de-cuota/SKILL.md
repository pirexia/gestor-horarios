---
name: ahorro-de-cuota
description: Normas de ahorro de cuota, de tokens y de caché de prompt del proyecto. Úsala al planificar un paso, dimensionar una entrega, lanzar un implementer o un revisor, anotar métricas de agentes, programar una espera o decidir entre fork y un subagente nuevo.
---

# Ahorro de cuota y caché de prompt

El gasto de tokens es una restricción de diseño del proceso. Heredado de plataforma-educativa, donde se midió. Si esta skill y `CLAUDE.md` se contradicen, prevalece `CLAUDE.md` y es un fallo de documentación que se corrige en el mismo PR.

## Reglas

1. **Tramos de `implementer` secuenciales, nunca en paralelo**: el contenedor monta el checkout principal y el E2E comparte la pila de desarrollo. Lo que solo escribe documentos (`architect`, `spec-writer`) puede ir en un worktree propio. Cortes naturales: datos y permisos / servicios y endpoints / UI / E2E. Cada tramo, ~60-100 llamadas o menos de 1 h, y cierra con un commit `Verificado: …`.
2. **Prompt mínimo por tramo**: solo las secciones de la especificación que el tramo necesita y las decisiones ya aprobadas para que no se reabran. Antes de cada tramo de código, `explorer` entrega un briefing (ficheros a imitar, puntos de contacto, lo que no existe).
3. **Revisiones acotadas**: los revisores se lanzan **una vez**, al final del paso, sobre el diff y con las decisiones aprobadas en el prompt.
   - Paso **crítico** (lo clasifica `spec-writer`; la sesión lo comprueba con el diff; la duda es crítico): `security-reviewer`.
   - Migraciones: `db-reviewer`, siempre.
   - SCHED, ONCALL, TELE, ABS o CAL: `labor-reviewer`, siempre.
   - Cierre de paso: `doc-precheck` y después `doc-reviewer`.
   - Segunda ronda solo si la primera trajo `sev:crítica`, `sev:alta` o `sev:media`; los `sev:baja` se corrigen directamente. Las correcciones se reúnen en **una sola reanudación** tras **todos** los informes.
4. **Métricas**: al terminar cada subagente, una fila en `docs/metricas-agentes.md` (`subagent_tokens`, `tool_uses`, `duration_ms`). Al cerrar cada paso se recalculan por tipo de agente. Con menos de 5 observaciones son orientativas.
5. **Contexto principal pequeño**: lectura, búsqueda y ejecución en subagentes cuando el resultado sea grande. Reinicia la sesión por encima de ~50 % de contexto o antes de una pausa larga, tras el cierre de `CLAUDE.md` §2.
6. **Salidas cortas**: tests y linters con salida resumida (`tail`, `grep`); ficheros grandes con `offset`/`limit` tras localizar con `grep`.
7. **Tamaño de entrega**: cada entrega cabe en **≤3 tramos de `implementer`**. Si no cabe, se parte con sufijo de letra (`1.15a`, `1.15b`).
8. **Traducciones pequeñas**: hasta ~15 claves no legales, la sesión directamente; con más, `traductor`.

## Caché de prompt

- Al esperar, evita ~300 s: menos de 270 s para mantener la caché o 1200-1800 s si la espera es larga.
- Si la tarea necesita el contexto acumulado y el modelo de la sesión es el adecuado, `fork` (comparte caché) mejor que un subagente nuevo.
- No cargues herramientas a mitad de sesión más de lo necesario: invalidan el prefijo cacheado.
- El cierre de sesión prima sobre el ahorro de caché.
