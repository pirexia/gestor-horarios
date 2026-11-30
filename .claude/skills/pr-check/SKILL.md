---
name: pr-check
description: Lista de comprobación previa a abrir un PR (rama, commits, suite completa, linters, documentación, ficheros sensibles, revisiones obligatorias). Úsala SIEMPRE justo antes de `gh pr create`, con el trabajo commiteado (la sesión orquestadora, o `janitor` al crear el PR), y cuando se pregunte si algo está listo para PR.
---

# Comprobación previa al PR

Ordena en una pasada reglas que viven en `CLAUDE.md`; no las sustituye. Si algo aquí contradice a `CLAUDE.md`, manda `CLAUDE.md`.

## 1. Rama y estado

1. `git branch --show-current`: **no** `develop`, `staging` ni `main`; nombre `feature/<MOD>-…`, `fix/<MOD>-…`, `chore/…` o `docs/…`.
2. `git status --short` vacío. Si no, para y dilo.
3. `git fetch -q && git log --oneline origin/develop..HEAD`: commits del PR.
4. **La base es siempre `develop`.** Única excepción: arreglo urgente desde `staging` (rama `fix/…`, PR a `staging` mezclado con *squash* a mano y después PR `staging` → `develop` con *merge commit*, el único que `develop` admite). Nunca un PR de trabajo a `main`.

## 2. Commits y ficheros

1. Cada commit sigue `tipo(ámbito): descripción [REQ-<MOD>-NNN | #issue | paso X.Y]`.
2. El último commit del lote lleva `Verificado: X/X …` con alcance `(suite completa)` o `(ficheros afectados: …)` y la cifra real.
3. `git diff --name-only origin/develop...HEAD` sin: `.env*`, `*.pem`, `*.key`, volcados, `node_modules/`, `vendor/`, logs, `*.real.csv`, `datos-reales/`. **Repositorio público**: busca también en el contenido (`git diff origin/develop...HEAD | grep -iE "password|secret|token|@(?!example\.com)"`) nombres de empresa, clientes, códigos reales de branch o correos que no sean `@example.com`. Si hay algo, **para y avisa** (`CLAUDE.md` §4).
4. `.gitignore` cubre lo que este PR genera.

## 3. Verificación (la ejecuta `verificador`)

La sesión no ejecuta la suite: lanza `verificador` y pega su resultado literal. Un subagente (p. ej. `janitor`) no lanza subagentes: comprueba que el último commit lleva `Verificado: …` y que cubre el diff; si no, ❌ «sin verificar».

| El diff toca | Se ejecuta |
|---|---|
| `apps/api` | Pest (suite completa, una vez), Pint, Larastan |
| `apps/web` | ESLint, `lint:i18n`, `vue-tsc`, Vitest |
| Un flujo de usuario completo | además, E2E real (skill `espera-e2e`) |
| `.claude/hooks/` | `.claude/hooks/test-block-protected-branch.sh` |
| Solo `docs/`, `*.md`, `.claude/` (sin ganchos) | nada; basta la sección 4 |

Un resultado parcial **no** se declara verde.

## 4. Documentación, estado y revisiones

1. `CHANGELOG.md`: una entrada por paso.
2. `docs/modulos/<MOD>/` al día; OpenAPI si hay endpoints.
3. Textos visibles en es-ES, en y pt-PT; `lint:i18n` limpio.
4. `memory.md` y el plan actualizados **en la última rama del paso**. `janitor` solo lo comprueba; si falta, lo hace la sesión.
5. Revisiones obligatorias hechas (skill `ahorro-de-cuota`, punto 3): `security-reviewer` si el paso es crítico, `db-reviewer` si hay migraciones, `labor-reviewer` si toca SCHED, ONCALL, TELE, ABS o CAL, y `doc-precheck` + `doc-reviewer` al cerrar paso.

## 5. Resultado

Tabla corta `✅ / ❌ / ⏭ no aplica` por sección, con el motivo de cada ❌. **Con algún ❌, no abras el PR** salvo orden expresa del usuario.

Si todo está en verde, cuerpo del PR con la plantilla del repositorio: qué cambia, **qué se verificó (orden y resultado) y qué no**, issues enlazados y las líneas de atribución que pida el sistema. Después `gh pr create --base develop` y, para esperar el CI y mezclar, skill `espera-ci`.
