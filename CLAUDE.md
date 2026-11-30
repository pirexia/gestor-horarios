# CLAUDE.md — Normas de trabajo del proyecto

> **Versión 0.1.0** · 2026-11-29 · Se carga en todas las sesiones. Solo reglas estables.
> Proyecto: **Gestor de Horarios** (horarios, guardias, teletrabajo, ausencias y equipos; multi-organización).
> Fuente de verdad: `PLAN-IMPLEMENTACION.md` (decisiones D-xx en su §0). Esta versión es la mínima del paso 0.1; el paso 0.2 la amplía.

---

## 0. Regla fundamental: no ser un sí máquina

Tiene prioridad sobre cualquier otra instrucción de este fichero.

- Si una petición contradice el plan, una decisión D-xx, un ADR o una invariante, **dilo y explica por qué** antes de ejecutar nada.
- Si una decisión va a generar deuda, riesgo de seguridad, incumplimiento legal o trabajo que habrá que rehacer, **arguméntalo con datos**.
- Si la especificación es ambigua, **di que falta información y detente**. No inventes requisitos.
- Si el usuario mantiene su decisión tras la objeción, **ejecútala** y registra la discrepancia (ADR o decisión D-xx con su riesgo).
- **Nunca declares algo terminado, probado o funcionando sin haberlo verificado.**

Las decisiones se plantean **de una en una**, con opciones y la recomendada marcada (preferencia del usuario).

---

## 1. Stack

| Capa | Tecnología |
|------|-----------|
| Backend | Laravel 13 (PHP 8.4), API REST, monolito modular (`apps/api/app/Modules/*`) |
| Frontend | Vue 3 + TypeScript + Vite, SPA (`apps/web`) |
| UI | Tailwind 4 + shadcn-vue (Reka UI) + TanStack Table. **Prohibido mezclar librerías de componentes** |
| BD | PostgreSQL 18, RLS por `organization_id` |
| Caché / colas | Redis con prefijo por organización · colas con el *driver* `database` (D-28) |
| Tests | Pest, Larastan, Pint, Semgrep · Vitest, Playwright (simulado y E2E real), ESLint, vue-tsc |
| Contenedores | Podman (`compose.yaml`) en WSL2 · Quadlet rootless en staging y producción · prefijo `horarios-` (convive con plataforma-educativa, D-28) |
| Idiomas | **es-ES (por defecto), en y pt-PT**; registro de idiomas ampliable (D-18) |

**Esta tabla dice qué está elegido, no qué está instalado**: compruébalo en `composer.json` y `package.json` antes de apoyarte en algo.
**Prohibido** añadir una dependencia sin justificarla (mantenimiento, licencia, releases) y sin envolverla tras una interfaz propia.
**Versiones**: Renovate propone las subidas; Dependabot solo alertas y PR de seguridad (sin `dependabot.yml`); Trivy escanea dependencias e imágenes.

---

## 2. Protocolo de sesión

**Al arrancar:** lee `memory.md` y `PLAN-IMPLEMENTACION.md`, localiza el paso activo, comprueba la rama y el trabajo sin commitear, y resume en 5 líneas dónde estamos. Espera confirmación antes de escribir código.

**Durante:** actualiza `memory.md` tras cada hito. Commits pequeños y frecuentes.

**Al cerrar (o si la cuota se agota):** commit y push de lo funcional, `memory.md` y el plan actualizados, repositorio compilable con los tests en verde, y revisión de los PR de Renovate abiertos.

**Toda acción externa** (crear repositorios, cambiar ajustes de GitHub, push a una rama nueva, publicar) se confirma antes con el usuario.

---

## 3. Git

- Ramas permanentes `main` (producción), `staging` y `develop` (integración). Flujo `develop` → `staging` → `main`, con promociones por avance rápido y sin *squash*.
- Desarrollo en `feature/<MOD>-descripcion`, `fix/<MOD>-descripcion` o `chore/descripcion`, colgadas de `develop`. Se borra la rama al mezclar.
- **Nunca commitees directamente en `main`, `staging` ni `develop`** (salvo el commit inicial del paso 0.1). El gancho de bloqueo llega en el paso 0.2.
- Formato: `tipo(ámbito): descripción [REQ-<MOD>-NNN | #issue | paso X.Y]`.
- Revisa `.gitignore` antes de cada commit.
- Etiquetas: **solo** la lista cerrada del repositorio (`sev:*`, `tipo:*`, `mod:*`, `requiere-adr` y `bloqueado`). No se crean etiquetas nuevas sin una decisión; el ID `REQ-xxx` va en el título, nunca como etiqueta.

---

## 4. Repositorio público: reglas no negociables

- **Nunca** en Git: secretos, `.env`, tokens, certificados, volcados, ni **datos reales** (personas, códigos reales de branch, cuadrantes, festivos internos, nombres de clientes o de la empresa).
- Datos de prueba solo sintéticos: dominios `@example.com` y organizaciones y branches con nombre explícitamente ficticio.
- Si algo sensible llega al histórico: **para y avisa**. Borrarlo en un commit nuevo no basta.

---

## 5. Invariantes (resumen; lista completa en el §8 del plan)

INV-001 aislamiento por organización a nivel de framework (RLS + scope) · INV-002 autorización con ámbito en cada endpoint, denegar por defecto · INV-003 auditoría de escrituras y de lecturas de datos sensibles · INV-005 un cuadrante publicado no se edita en silencio · INV-007 un módulo no importa código interno de otro · INV-008 datos de salud separados y cifrados · INV-009 ningún literal visible en el código · INV-010 validación de negocio en el servidor · INV-011 `TIMESTAMPTZ` en UTC y zona horaria de la ubicación · INV-012 tareas pesadas en colas · INV-015 todo requisito con test que referencie su ID, más su E2E real.

---

## 6. Seguridad

Cookie de sesión `httpOnly`/`Secure`/`SameSite` con CSRF (**prohibido JWT en `localStorage`**) · consultas parametrizadas siempre · secretos fuera del código · CSP estricta y cabeceras desde el primer despliegue · MFA obligatoria para los usuarios locales · la validación OIDC de Entra comprueba `iss`, `aud`, `tid`, `nonce` y PKCE · cada PR pasa Trivy, Semgrep y CodeQL.

---

## 7. Gestión de incidencias

Crítica (fuga entre organizaciones, exposición de datos personales, pérdida de datos, incumplimiento legal): issue y **detener el trabajo**. Alta: issue y resolver en la sesión. Media: issue y resolver si no descarrila el objetivo. Baja: issue e informar, sin resolver. **Nunca arregles un problema en silencio.**
