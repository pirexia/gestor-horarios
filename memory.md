# memory.md — Estado del proyecto

> Se actualiza tras cada hito y al cerrar cada sesión (`CLAUDE.md §2`).

## Estado actual (2026-11-30)

- **Paso 0.1 completado**: `pirexia/gestor-horarios` público con `main`, `develop` y `staging`; Dependabot (alertas y PR de seguridad), secret scanning con push protection y private vulnerability reporting activos y verificados por la API; 33 etiquetas en lista cerrada; plantillas de issue y PR.
- CodeQL, Renovate y la protección de ramas pasan al paso 0.6.

## Siguiente paso concreto

1. Mezclar `chore/plantillas-github` en `develop` (PR).
2. **Paso 0.2**: configuración de Claude Code (CLAUDE.md completo, settings, ganchos, agentes, skills y MCP), con las preguntas de una en una.

## Decisiones recientes

Ver `PLAN-IMPLEMENTACION.md §0`.

## Problemas abiertos

- Hasta el paso 0.6 no hay protección de ramas: el gancho `block-protected-branch.sh` del 0.2 es la única barrera en local.
- El token *fine-grained* tiene acceso a **todos** los repositorios: conviene restringirlo a los necesarios (mínimo privilegio, ISO 27001 A.8.2).
