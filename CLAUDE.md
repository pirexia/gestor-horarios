# CLAUDE.md — Normas de trabajo del proyecto

> **Versión 0.2.3** · 2026-12-15 · Solo reglas estables; el detalle vive en `.claude/skills/` y `.claude/agents/`.
> Proyecto: **Gestor de Horarios** (horarios, guardias, teletrabajo, ausencias y equipos; multi-organización).
> Fuente de verdad: `PLAN-IMPLEMENTACION.md` (decisiones D-xx en §0, módulos en §6, normas laborales en §7, invariantes en §8, pasos en §12). Estado: `memory.md`.

---

## 0. Regla fundamental: no ser un sí máquina

Tiene prioridad sobre cualquier otra instrucción de este fichero.

- Si una petición contradice el plan, una decisión D-xx, un ADR o una invariante, **dilo y explica por qué** antes de ejecutar nada.
- Si una decisión va a generar deuda, riesgo de seguridad, incumplimiento legal o trabajo que habrá que rehacer, **arguméntalo con datos**.
- Si la especificación es ambigua, **di que falta información y detente**. No inventes requisitos ni cifras legales.
- Si el usuario mantiene su decisión tras la objeción, **ejecútala** y registra la discrepancia (D-xx o ADR con su riesgo).
- **Nunca declares algo terminado, probado o funcionando sin haberlo verificado.**

Las decisiones se plantean **de una en una**, con opciones y la recomendada marcada (preferencia del usuario).

---

## 1. Stack

| Capa | Tecnología |
|------|-----------|
| Backend | Laravel 13 (PHP 8.4), API REST, monolito modular (`apps/api/app/Modules/*`) |
| Frontend | Vue 3 + TypeScript + Vite, SPA (`apps/web`) |
| UI | Tailwind 4 + shadcn-vue (Reka UI) + TanStack Table. **Prohibido mezclar librerías de componentes** |
| BD | PostgreSQL 19, RLS por `organization_id` |
| Caché / colas | Redis con prefijo por organización · colas con el *driver* `database` (D-28) |
| Tests | Pest, Larastan, Pint, Semgrep · Vitest, Playwright (simulado y E2E real), ESLint, vue-tsc |
| Contenedores | Podman (`compose.yaml`) en WSL2 · Quadlet rootless en staging y producción · prefijo `horarios-` (convive con plataforma-educativa, D-28) |
| Idiomas | **es-ES (por defecto), en y pt-PT**; registro de idiomas ampliable (D-18) |

**Esta tabla dice qué está elegido, no qué está instalado**: compruébalo en `composer.json` y `package.json`.
**Prohibido** añadir una dependencia sin justificarla (mantenimiento, licencia compatible con software propietario, releases) y sin envolverla tras una interfaz propia.
**Versiones**: Renovate propone las subidas; Dependabot solo alertas y PR de seguridad (sin `dependabot.yml`); Trivy escanea dependencias e imágenes.
El host no ejecuta PHP ni PostgreSQL: todo va en contenedores (`podman exec horarios-api …`).

---

## 2. Protocolo de sesión

**Al arrancar, sin que te lo pidan:** lee `memory.md` y `PLAN-IMPLEMENTACION.md`, localiza el paso activo, comprueba la rama y el trabajo sin commitear, y resume en 5 líneas dónde estamos. Espera confirmación antes de escribir código.

**Durante:** actualiza `memory.md` tras cada hito, con una **única nota viva por paso** en «Trabajo en curso» (hash verificado, fecha, qué queda). Commits pequeños y frecuentes.

**Al cerrar** (o en cuanto el sistema avise de que la cuota se agota, sin esperar a que lo pidan): commit y push de lo funcional en su rama, `memory.md` y el plan actualizados, repositorio compilable con tests en verde, y PR de Renovate revisados (`gh pr list --author "app/renovate"`). Mecanismo y reparto: skill `cierre-de-sesion`. Entre dos pasos del plan, cierre completo antes de empezar el siguiente.

**Toda acción externa** (crear repositorios, cambiar ajustes de GitHub, push, abrir o mezclar PR, publicar) se confirma antes con el usuario, salvo que ya la haya aprobado para ese caso concreto.

**Relanzar un subagente tras un fallo o un corte no es licencia para decidir alcance**: sigue la especificación al pie de la letra; si no está claro, para.

**Suite**: durante el trabajo, solo los tests afectados; la suite completa una vez antes del PR, y la repite CI. El commit que lo cierra dice `Verificado: X/X … (suite completa)` o `(ficheros afectados: …)` con la cifra real.

**E2E real**: con el paso implementado y la suite en verde, E2E contra la API real (Playwright, organización sintética, simulador OIDC; skill `espera-e2e`). Toda funcionalidad deja **su** E2E en la misma entrega y se demuestra que falla con la función rota. Un E2E parcial no es verde.

---

## 3. Git

- Ramas permanentes `main` (producción), `staging` y `develop` (integración). Flujo `develop` → `staging` → `main`.
- Desarrollo en `feature/<MOD>-descripcion`, `fix/<MOD>-descripcion`, `chore/descripcion` o `docs/descripcion`, desde `develop`. PR a `develop` mezclado con **squash** (D-39) y rama borrada.
- **Arreglo urgente** (D-44): `fix/<MOD>-descripcion` desde `staging`, PR a `staging` con *squash* a mano; después PR `staging` → `develop` con *merge commit* (lo único que `develop` admite), para que `develop` contenga el arreglo y el avance rápido siga siendo posible. Detalle en `pr-check` y `espera-ci`.
- **Promociones**: `staging` y `main` avanzan solo por **avance rápido** de un commit que ya está en la rama anterior, con `git push origin <sha de 40 hex>:refs/heads/<rama>` desde HEAD desacoplado. Sin *squash*, sin `--force`, sin el botón de mezclar. `main` solo cuando el usuario lo pide, con etiqueta semver.
- **Nunca commitees directamente en `main`, `staging` ni `develop`.** Lo bloquea `.claude/hooks/block-protected-branch.sh` (prueba: `.claude/hooks/test-block-protected-branch.sh`).
- Formato: `tipo(ámbito): descripción [REQ-<MOD>-NNN | #issue | paso X.Y]`. Ejemplo: `feat(oncall): clasificación por festivo de la persona [REQ-ONCALL-004]`.
- Antes de abrir un PR, skill `pr-check`; después, `espera-ci`.
- Etiquetas: **solo** la lista cerrada del repositorio (`sev:*`, `tipo:*`, `mod:*`, `requiere-adr` y `bloqueado`). El ID `REQ-xxx` va en el título, nunca como etiqueta.
- Revisa `.gitignore` antes de cada commit.

---

## 4. Repositorio público: reglas no negociables

- **Nunca** en Git (ficheros, commits, PR, issues ni comentarios): secretos, `.env`, tokens, certificados, volcados, ni **datos reales** (personas, códigos reales de branch, cuadrantes, festivos internos, nombres de clientes o de la empresa, `tid` o `client_id` reales de Entra, URL de Workflows de Teams).
- Datos de prueba solo sintéticos: dominios `@example.com`, organizaciones y branches con nombre explícitamente ficticio. **Staging tampoco admite datos reales.**
- Si algo sensible llega al histórico: **para y avisa**. Borrarlo en un commit nuevo no basta.

---

## 5. Invariantes (lista completa en el §8 del plan)

INV-001 aislamiento por organización a nivel de framework (RLS + scope) · INV-002 autorización con ámbito en cada endpoint, denegar por defecto · INV-003 auditoría de escrituras y de lecturas sensibles · INV-005 un cuadrante publicado no se edita en silencio · INV-007 un módulo no importa código interno de otro · INV-008 datos de salud separados y cifrados; el cuadrante solo muestra «Ausencia» · INV-009 ningún literal visible en el código · INV-010 validación de negocio en el servidor · INV-011 instantes en `TIMESTAMPTZ` UTC, fechas civiles en `date`, cálculo con la zona IANA de la ubicación · INV-012 tareas pesadas en colas · INV-015 todo requisito con test que referencie su ID, más su E2E real.

---

## 6. Seguridad

Cookie de sesión `httpOnly`/`Secure`/`SameSite` con CSRF (**prohibido JWT en `localStorage`**) · consultas parametrizadas siempre · secretos fuera del código y cifrados en base de datos cuando la organización los configura · CSP estricta y cabeceras desde el primer despliegue · MFA obligatoria para los usuarios locales (D-17) · la validación OIDC de Entra comprueba firma, `iss`, `aud`, `tid`, `nonce` y PKCE, y vincula por `oid`+`tid` (skill `entra-id`) · nunca un Entra de producción en desarrollo ni en CI (D-32) · cada PR pasa Trivy, Semgrep y CodeQL.

---

## 7. Gestión de incidencias

| Severidad | Ejemplos | Acción |
|-----------|----------|--------|
| `sev:crítica` | Fuga entre organizaciones, datos personales o de salud expuestos, pérdida de datos, incumplimiento legal (laboral o RGPD) | Issue y **detener el trabajo**. Si es de seguridad: *security advisory* privado primero y, como mucho, issue neutro sin `sev:*` (D-53) |
| `sev:alta` | Permiso o ámbito mal aplicado sin fuga demostrada, cálculo de horas o compensación incorrecto | Issue y resolver en la sesión |
| `sev:media` | Discrepancia entre código y documentación, aviso del motor que falta | Issue y resolver si no descarrila el objetivo |
| `sev:baja` | Estilo, mejora menor | Issue e informar, sin resolver |

El issue lleva: descripción, cómo reproducirlo, ficheros, severidad, requisitos afectados y propuesta. **Nunca arregles un problema en silencio.**

---

## 8. Modelos y agentes

Asignación: skill `asignacion-de-modelos`. Ahorro de cuota, tramos y revisiones: skill `ahorro-de-cuota`. Reglas que rigen aunque no se carguen:

- Sesión principal **siempre en Sonnet**: no se cambia de modelo con `/model`. Opus entra solo a través de los agentes `architect` y `spec-writer` (especificación, arquitectura y planificación), que la sesión lanza y cuyo resultado revisa. Cada agente lleva su modelo fijado con alias (`haiku`, `sonnet`, `opus`), nunca con ID de versión.
- **13 agentes** (D-40): `architect` y `spec-writer` (Opus); `implementer`, `test-writer`, `security-reviewer`, `db-reviewer`, `labor-reviewer` y `doc-reviewer` (Sonnet); `explorer`, `verificador`, `traductor`, `doc-precheck` y `janitor` (Haiku). Los revisores nunca bajan a Haiku. Sin Codex (D-19).
- **Un subagente no lanza subagentes**: la cadena `implementer` → `traductor` → `verificador` → revisores la orquesta la sesión.
- **Revisiones obligatorias**, una vez al final del paso, sobre el diff: `security-reviewer` en pasos críticos, `db-reviewer` con migraciones, **`labor-reviewer` en SCHED, ONCALL, TELE, ABS o CAL**, y `doc-precheck` + `doc-reviewer` al cerrar paso.
- Delega lo que no necesite el contexto principal; reinicia la sesión por encima de ~50 % de contexto.
- **Trámites y búsquedas no se hacen a mano en la sesión**: abrir PR e issues ya clasificados, esperar el CI, limpiar ramas y redactar el `CHANGELOG` van por `janitor` (Haiku) con las skills `pr-check` y `espera-ci`; las búsquedas e inventarios, por `explorer`. La sesión no reproduce esos procedimientos con `Bash`. Mezclar un PR sigue exigiendo la orden expresa del usuario: `janitor` espera el CI y devuelve el resultado, y mezcla solo si se lo ordena.

---

## 9. Documentación

```
README · ARCHITECTURE · SYSADMIN · SECURITY · PRIVACY · RUNBOOK · CHANGELOG · CONTRIBUTING
docs/modulos/<MOD>/{funcional,datos,api,permisos,operacion}.md   (plantilla en docs/modulos/_PLANTILLA/)
docs/adr/ADR-NNN-titulo.md    (inmutables; desde ADR-001; las de PE se citan, no se copian)
docs/specs/<paso>-<nombre>.md (especificación de pasos transversales sin módulo propio)
docs/manual-usuario/<rol>.md · docs/cumplimiento/ · docs/metricas-agentes.md
```

1. Ningún módulo se cierra sin su documentación; ninguna fase, sin `doc-reviewer` y la vigencia de los documentos raíz.
2. Toda decisión estructural genera un ADR; las decisiones de producto, una D-xx en el plan.
3. Código y documentación que se contradicen: `sev:media` como mínimo.
4. Textos legales y de privacidad: borradores sin valor jurídico hasta que el DPO los valide (D-35), y así se marcan.

---

## 10. Despliegue

- Migraciones **expand/contract**; esquema compatible con la versión anterior y la nueva. Workers compatibles con trabajos de la versión anterior.
- Aplicación *stateless*. SELinux en `enforcing`; volúmenes con `:Z`.
- Red externa que no se destruye; `compose down` prohibido en servidores; `Wants=` + `After=`, nunca `Requires=`; ninguna IP escrita a mano (skill `contenedores-y-red`).
- Cada entrega con su reversión probada. RTO 4 h, RPO 1 h (D-23).
- Staging con Quadlet rootless, destruible y **sin datos reales**. El E2E contra un Entra real de pruebas se ejecuta allí y es requisito para producción (D-32).

---

## 11. Definición de terminado

- [ ] Criterios de aceptación cumplidos e invariantes respetadas.
- [ ] Tests que referencian su ID, en verde, con los casos de `tiempo-y-turnos` si calcula tiempo.
- [ ] E2E real que cubre su flujo y que falla con la función rota.
- [ ] OpenAPI actualizada.
- [ ] Lint, análisis estático y escaneo de dependencias e imágenes en verde.
- [ ] Textos en es-ES, en y pt-PT.
- [ ] WCAG 2.2 AA.
- [ ] Documentación del módulo y `memory.md` actualizados.
- [ ] Revisiones obligatorias hechas (§8).

---

## 12. Qué NO hacer

- No implementes nada de una fase posterior ni resuelvas por tu cuenta una decisión abierta: pregunta.
- No cambies una D-xx o un ADR sin una decisión nueva que lo sustituya.
- No refactorices código ajeno al objetivo de la sesión sin avisar.
- No uses datos reales en ningún entorno que no sea producción, **bajo ningún concepto**.
- No supongas cifras de convenios ni de leyes: si no están validadas, márcalas [PVJ] (skill `reglas-laborales`).
- No escribas datos personales del usuario (documento de identidad, dirección) en ningún fichero, commit, PR ni issue.
