# memory.md — Estado del proyecto

> Se actualiza tras cada hito y al cerrar cada sesión (`CLAUDE.md §2`).

## Estado actual (2026-11-30)

- **Paso 0.1 completado** (repositorio, ramas, escaneos de seguridad, etiquetas, plantillas).
- **Paso 0.2 completado** en la rama `chore/configuracion-claude-code`, pendiente de PR a `develop`: CLAUDE.md v0.2.0, settings, ganchos, 13 agentes, 22 skills, plugins, MCP, plantillas de módulo y documentación de apoyo.

## Trabajo en curso

**Paso 0.2** — rama `chore/configuracion-claude-code`. Verificado: test del gancho 105/105, JSON válidos, frontmatter de agentes y skills correcto, sin secretos. Falta: PR a `develop` (squash) y la comprobación en sesión nueva de `docs/SETUP-CLAUDE-CODE.md` §6.

## Siguiente paso concreto

1. **Abrir una sesión nueva** (para que carguen settings, ganchos, agentes y plugins) y repasar la lista de `docs/SETUP-CLAUDE-CODE.md` §6.
2. **Paso 0.3**: entorno de desarrollo (`compose.yaml` con postgres 18, redis, api, web, mailpit, simulador OIDC y worker; red `horarios-net`; puertos que no choquen con plataforma-educativa; `SYSADMIN.md`), con las preguntas de una en una.

## Decisiones recientes

Ver `PLAN-IMPLEMENTACION.md §0`.

## Problemas abiertos

- Hasta el paso 0.6 no hay protección de ramas en GitHub: el gancho `block-protected-branch.sh` es la única barrera, y solo en local.
- Valores del XIX Convenio TIC y del perfil de Portugal pendientes de validación jurídica [PVJ].
- El token *fine-grained* tiene acceso a **todos** los repositorios: conviene restringirlo a los necesarios (mínimo privilegio, ISO 27001 A.8.2).
