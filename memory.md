# memory.md — Estado del proyecto

> Se actualiza tras cada hito y al cerrar cada sesión (`CLAUDE.md §2`).

## Estado actual (2026-11-29)

- **Fase 0, paso 0.1 en curso** (repositorio en GitHub).
- `PLAN-IMPLEMENTACION.md` v0.3: decisiones D-01 a D-38 tomadas con el usuario, sin preguntas abiertas.
- Commit inicial en `main` con `.gitignore`, `README.md`, `CLAUDE.md` v0.1.0, `memory.md`, `LICENSE` y el plan.

## Trabajo en curso

- **Paso 0.1** — repositorio `pirexia/gestor-horarios` creado (público); token con permiso Administration. Falta: ramas `develop`/`staging` y ajustes de seguridad.

## Siguiente paso concreto

1. Crear las ramas `develop` y `staging` y activar Dependabot alerts, secret scanning con push protection, private vulnerability reporting y CodeQL.

## Decisiones recientes

Ver `PLAN-IMPLEMENTACION.md §0`.

## Problemas abiertos

- El token *fine-grained* tiene acceso a **todos** los repositorios: conviene restringirlo a los necesarios (mínimo privilegio, ISO 27001 A.8.2).
