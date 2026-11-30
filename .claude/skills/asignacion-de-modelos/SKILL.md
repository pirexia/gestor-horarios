---
name: asignacion-de-modelos
description: Qué modelo (Opus, Sonnet, Haiku) y qué agente usar para cada tarea del proyecto. Úsala siempre que vayas a delegar en un subagente, elegir o cambiar el modelo de un agente, crear un agente nuevo, o decidir si una tarea puede pasar a un modelo más barato.
---

# Asignación de modelos y agentes

Esta skill es la fuente de la asignación; `.claude/agents/*.md` es la fuente de lo que cada agente hace y no puede hacer. Si se contradicen, es un fallo de documentación: se corrige en el mismo PR.

## Reglas fijas

1. Sesión principal **siempre en Sonnet** (`.claude/settings.json`); no se cambia con `/model`. Opus entra solo a través de `architect` y `spec-writer`, lanzados por la sesión (que no decide por ellos: revisa lo que devuelven y lo somete al usuario).
2. Los agentes declaran el modelo con alias (`haiku`, `sonnet`, `opus`), **nunca con un ID de versión**.
3. `security-reviewer`, `db-reviewer`, `labor-reviewer` y `doc-reviewer` **nunca** bajan a Haiku.
4. Un subagente no lanza subagentes: la cadena `implementer` → `traductor` → `verificador` → revisores la orquesta la sesión.
5. Sin Codex (D-19).

## Agente → modelo

| Agente | Modelo | Para qué |
|--------|--------|----------|
| `architect`, `spec-writer` | Opus | ADR y especificación |
| `implementer`, `test-writer` | Sonnet | Código y tests (`implementer` escribe los specs de E2E, no lanza la pasada final) |
| `security-reviewer`, `db-reviewer`, `labor-reviewer`, `doc-reviewer` | Sonnet | Revisiones obligatorias |
| `explorer` | Haiku | Búsquedas, inventarios, historial de Git y GitHub, briefing de tramo |
| `verificador` | Haiku | Ejecuta suite, linters y E2E y copia el resultado |
| `traductor` | Haiku | en y pt-PT a partir de es-ES; nunca textos legales |
| `doc-precheck` | Haiku | Pasada mecánica previa a `doc-reviewer` |
| `janitor` | Haiku | `.gitignore`, commits rutinarios, issues ya clasificados, PR, ramas, `CHANGELOG.md` |

## Cómo decidir una tarea nueva

- **Haiku** solo si el resultado se **verifica mecánicamente o se copia literal** y no exige juzgar código. Si su error pasaría desapercibido hasta producción, no es Haiku.
- **Sonnet** si hay que juzgar o escribir código, tests, revisiones o diagnosticar.
- **Opus** si la decisión es cara de revertir (modelo de datos núcleo, dependencia, ADR, partición de entregas). Separa la **recopilación** (Haiku/Sonnet) de la **decisión** (Opus).
- **Nunca Haiku**: código de negocio, tests de red de seguridad (`INV-015`), aislamiento, permisos, auditoría, migraciones, normas laborales y textos legales.
- `fork`, `general-purpose` y `Plan` heredan el modelo de la sesión: para buscar usa `explorer`; para tests, `verificador`.
- Un subagente cuesta decenas de miles de tokens solo de arranque: no partas un trabajo pequeño en varios agentes.
- Para cambiar el modelo de un agente: su frontmatter **y** esta skill en el mismo commit, con lo que se espera ahorrar en `docs/metricas-agentes.md`.
