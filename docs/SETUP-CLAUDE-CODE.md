# SETUP-CLAUDE-CODE.md

> **Versión 0.1.0** · 2026-11-30 · Paso 0.2 de `PLAN-IMPLEMENTACION.md`.
> Los comandos de Claude Code evolucionan: compruébalos con `/agents`, `/mcp` y `/plugin` antes de dar nada por hecho.

## 1. Qué hay en el repositorio

```
CLAUDE.md                normas permanentes (<12 KB)
memory.md                estado entre sesiones
.mcp.json                servidores MCP del proyecto (sin secretos)
.worktreeinclude         ficheros ignorados que se copian a los worktrees de los subagentes
.claude/
├── settings.json        modelo, permisos allow/deny/ask y ganchos
├── hooks/               block-protected-branch.sh (+ su test), format-on-edit.sh
├── agents/              13 subagentes con modelo asignado (D-40)
└── skills/              22 skills + 2 plugins locales (paso-activo, linea-estado)
docs/modulos/_PLANTILLA/ plantilla de especificación de módulo
docs/metricas-agentes.md gasto de los subagentes
```

Todo se versiona **salvo** `.claude/settings.local.json` (personal) y `.claude/worktrees/`. El repositorio es **público**: nada de lo anterior contiene ni puede contener secretos.

## 2. Ganchos

| Gancho | Cuándo | Qué hace |
|--------|--------|----------|
| `block-protected-branch.sh` | Antes de cada orden `Bash` | Bloquea commit y push en `main`, `staging` y `develop`, los push forzados y todo destino protegido que no sea una promoción `<sha>:refs/heads/<rama>`. Es la segunda barrera: GitHub protege las ramas desde el paso 0.6. |
| `format-on-edit.sh` | Tras cada `Edit`/`Write` | Pint en `horarios-api` para PHP y `eslint --fix` para la web. Sin contenedor o sin `node_modules` no hace nada (hasta los pasos 0.4 y 0.5). |

Prueba del primero: `.claude/hooks/test-block-protected-branch.sh` (debe terminar con todos los casos correctos). Requiere `jq`.

## 3. Servidores MCP

**Presupuesto**: pocos servidores; cada uno consume contexto y es superficie de cadena de suministro.

| MCP | Dónde | Estado |
|-----|-------|--------|
| **Laravel Boost** | `.mcp.json` (`podman exec horarios-api php artisan boost:mcp`) | Aparece como fallido hasta el paso 0.4 (no existe el contenedor). Instalación: `composer require laravel/boost --dev` y `php artisan boost:install`; si el instalador escribe el comando con `wsl.exe`, corrígelo: Claude Code ya corre dentro de WSL2. |
| **Playwright** | `.mcp.json`, **versión fijada** (Renovate la sube) | Útil desde el paso 0.5 para depuración visual; los tests se ejecutan por consola. |
| **GitHub** | Configuración de usuario, no del repositorio | Opcional: `gh` ya cubre issues, PR y Actions. |
| **Context7** | Configuración de usuario | Opcional: documentación versionada de Laravel, Vue, Pest. Recibe solo consultas de documentación, nunca código ni datos. |
| **PostgreSQL** | Aplazado al paso 0.8 | Solo lectura y solo contra desarrollo. Nunca producción. |

**Descartados**: Filesystem (Claude Code ya lee y escribe ficheros), MCP de terceros no verificados de Laravel, Figma (shadcn-vue con tokens propios), Sentry (las trazas pueden llevar datos personales: sería un encargado de tratamiento).

Un MCP nuevo en `.mcp.json` no se activa en una sesión abierta: reconecta (`/mcp`) o abre otra sesión, aceptando el aviso de confianza del proyecto.

## 4. Plugins

- **Locales** (`.claude/skills/paso-activo` y `linea-estado`): panel lateral con el paso activo leído de `memory.md` y línea de estado con rama (aviso en ramas protegidas), PR y CI, contexto y cuota.
- **Laravel oficial** (`/plugin marketplace add laravel/agent-skills`, `/plugin install laravel@laravel`): recomendado a partir del paso 0.4; lo mantiene el equipo del framework.
- **Sin Codex** (D-19).
- **Comunidad**: un plugin son instrucciones que el modelo sigue y puede llevar ganchos que ejecutan código en tu máquina. Lee su contenido antes de instalarlo, prefiere fuentes identificables e **instala poco**.

## 5. Subagentes

Asignación y motivo: skill `asignacion-de-modelos`. Cuándo lanzar cada revisor: skill `ahorro-de-cuota`, punto 3. Al terminar cada subagente, una fila en `docs/metricas-agentes.md`.

## 6. Comprobación de que funciona

- [ ] `/agents` lista los 13 subagentes con su modelo (2 Opus, 6 Sonnet, 5 Haiku).
- [ ] `.claude/hooks/test-block-protected-branch.sh` en verde.
- [ ] Un `git commit` en `develop` lo bloquea el gancho.
- [ ] La línea de estado muestra la rama y avisa en `main`, `staging` y `develop`.
- [ ] `/paso-activo` abre el panel con el estado de `memory.md`.
- [ ] La skill `tiempo-y-turnos` se activa al pedir el cálculo de la duración de una guardia nocturna.
- [ ] `.claude/settings.local.json` está en `.gitignore` y no se ha subido.
