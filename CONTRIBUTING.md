# CONTRIBUTING — Cómo se trabaja en este repositorio

> **Estado**: VIGENTE · Última revisión: 2026-12-14 (paso 0.11, entrega 3; REQ-CORE-917, 918, 919 y 922).
> Este documento **resume y enlaza**. Las reglas viven en [`CLAUDE.md`](CLAUDE.md) (normas de trabajo), [`PLAN-IMPLEMENTACION.md`](PLAN-IMPLEMENTACION.md) (decisiones, invariantes y pasos) y [`SYSADMIN.md`](SYSADMIN.md) (entorno). Si algo aquí las contradice, mandan ellas y el fallo es de este documento.

## 1. Quién contribuye

Este repositorio es **público** pero el software es **propietario** (todos los derechos reservados, D-27; ver [`LICENSE`](LICENSE)). Esta guía es para **el equipo interno y sus agentes** de Claude Code.

- **No se aceptan pull requests ni issues de terceros.** La titularidad del software está pendiente de aclarar (D-38) y no hay acuerdo de cesión de derechos.
- Quien encuentre una **vulnerabilidad** no abre un issue: la notifica por *Private vulnerability reporting* de GitHub (pestaña *Security* del repositorio). La política completa está en [`SECURITY.md`](SECURITY.md).

## 2. Antes de empezar

1. Lee [`memory.md`](memory.md) (estado y siguiente paso concreto) y el paso activo de [`PLAN-IMPLEMENTACION.md`](PLAN-IMPLEMENTACION.md) §12.
2. Comprueba la rama y el trabajo sin commitear.
3. **Nada de una fase posterior** ni resolver por tu cuenta una decisión abierta: pregunta. Las decisiones se plantean **de una en una**, con opciones y la recomendada marcada.
4. Si una petición contradice el plan, una D-xx, un ADR o una invariante, se dice **antes** de ejecutarla (`CLAUDE.md` §0). Si la especificación es ambigua, se para y se pregunta.
5. Mientras la especificación del paso no esté aprobada, no hay código.

## 3. Entorno

El entorno local (WSL2 y Podman), los servicios, los puertos, los roles de base de datos y los comandos están en [`SYSADMIN.md`](SYSADMIN.md); no se duplican aquí. Dos recordatorios:

- **El host no ejecuta PHP ni PostgreSQL**: todo va en contenedores. La suite de la API y las migraciones corren en el contenedor `tools`, que es el único con las credenciales de `horarios_owner` y `horarios_platform`.
- **`compose down` está prohibido en servidores** y se evita también en desarrollo.

## 4. Ramas y commits

Resumen de [`CLAUDE.md`](CLAUDE.md) §3 (allí está el detalle):

```mermaid
flowchart LR
    F[feature, fix, chore o docs] -->|PR con squash, D-39| D[develop]
    D -->|avance rápido| S[staging]
    S -->|avance rápido, solo a petición| M[main]
```

- **Ramas permanentes**: `main` (producción), `staging` y `develop` (integración). Nunca se commitea directamente en ellas: lo bloquea un gancho local (`.claude/hooks/block-protected-branch.sh`) y la protección de ramas.
- **Trabajo**: `feature/<MOD>-descripcion`, `fix/<MOD>-descripcion`, `chore/descripcion` o `docs/descripcion`, siempre desde `develop`, con PR a `develop` mezclado con ***squash*** (D-39) y rama borrada.
- **Arreglo urgente** (D-44): `fix/<MOD>-descripcion` desde `staging`, PR a `staging` con *squash* a mano, y después PR `staging` → `develop` con *merge commit*, para que `develop` contenga el arreglo.
- **Promociones** (`staging` y `main`): solo por **avance rápido** de un commit que ya está en la rama anterior. Sin *squash*, sin `--force` y sin el botón de mezclar; `main`, solo cuando se pide, con etiqueta semver.
- **Commits**: `tipo(ámbito): descripción [REQ-<MOD>-NNN | #issue | paso X.Y]`. Ejemplo: `feat(oncall): clasificación por festivo de la persona [REQ-ONCALL-004]`. Commits pequeños y frecuentes. El último de un lote dice qué se verificó, con la cifra real: `Verificado: X/X Pest en verde tras este commit (suite completa)` o `(ficheros afectados: …)`.
- **Etiquetas**: solo la lista cerrada del repositorio (`sev:*`, `tipo:*`, `mod:*`, `requiere-adr` y `bloqueado`). El ID `REQ-xxx` va en el título, nunca como etiqueta.
- Está prohibido reescribir historia compartida (`reset`, `rebase`, `push --force`) y borrar ramas que no sean la propia ya mezclada.

## 5. Pull requests

1. Antes de abrir el PR, la lista de comprobación de la skill `pr-check` (`.claude/skills/pr-check/SKILL.md`): rama y estado, commits y ficheros sensibles, verificación, documentación y revisiones.
2. La plantilla del PR (`.github/PULL_REQUEST_TEMPLATE.md`) pide qué se verificó, y qué no.
3. **Checks de CI**: los trabajos de `.github/workflows` (`ci-api`, `ci-web`, `ci-e2e-real`, `dependency-scan` y `sast`). La protección de ramas se apoya en el **nombre exacto** de cada trabajo (campo `name:`): **renombrar un trabajo rompe la protección**; si hay que hacerlo, se actualiza la protección en la misma entrega, con la confirmación del usuario.
4. Después de abrirlo se espera el CI (skill `espera-ci`). Un PR no se mezcla con un check en rojo; mezclarlo exige la orden expresa del usuario.
5. **Revisiones obligatorias**, una vez al final del paso y sobre el diff: `security-reviewer` en pasos críticos, `db-reviewer` si hay migraciones, `labor-reviewer` en SCHED, ONCALL, TELE, ABS o CAL, y `doc-precheck` más `doc-reviewer` al cerrar un paso.
6. Toda acción externa (crear repositorios, cambiar ajustes de GitHub, publicar) se confirma antes con el usuario.

## 6. Tests

- **Todo requisito tiene un test que cita su ID** (`INV-015`): el nombre o el comentario lleva `REQ-<MOD>-NNN`. Toda funcionalidad deja también su **E2E real** (Playwright contra la API real, con una organización sintética) y se demuestra que **falla con la función rota**. Un E2E parcial no cuenta como verde. Los requisitos puramente documentales están exentos del E2E real con las condiciones de D-52.
- **Durante el trabajo**, solo los tests afectados; **la suite completa, una vez antes del PR** (y la repite el CI).
- **API**: Pest, Larastan y Pint, en el contenedor `tools` (`podman compose --profile tools run --no-deps --rm tools vendor/bin/pest`; sin `--no-deps` el comando tumba contenedores).
- **Web**, desde `apps/web`: `npm run lint` (ESLint), `npm run lint:i18n`, `npm run lint:docs`, `npm run typecheck` (vue-tsc), `npm test` (Vitest) y `npm run test:e2e` (API simulada); el E2E real es `npm run test:e2e:real`, con la API real levantada ([`SYSADMIN.md`](SYSADMIN.md)).
- **Tiempo**: todo código que calcule horas, descansos, turnos, festivos o recordatorios se prueba con la batería de casos de la skill `tiempo-y-turnos` (`INV-011`).
- Tests de aislamiento entre organizaciones y de ámbito en todo módulo (`INV-001`, `INV-002`; skill `aislamiento-organizacion`).
- Nunca se declara algo «terminado» sin haberlo ejecutado: se anota qué se ejecutó y con qué resultado.

## 7. Crear un módulo

Un módulo nuevo del catálogo del plan §6 se crea así (spec [`0.10-generador-modulos.md`](docs/specs/0.10-generador-modulos.md) §5.1 a §5.5 y §16; skill `modulo-nuevo`, que tiene la lista de comprobación de alta).

1. **Especificación aprobada** en `docs/modulos/<MOD>/`, copiando los cinco ficheros de [`docs/modulos/_PLANTILLA`](docs/modulos/_PLANTILLA/funcional.md) (`funcional`, `datos`, `api`, `permisos`, `operacion`). El generador **no** crea documentación.
2. **Generar la parte de API** en el contenedor `tools`, solo con `APP_ENV` `local` o `testing`:

   ```bash
   podman compose --profile tools run --no-deps --rm tools php artisan make:module <CÓDIGO> --name="<nombre es-ES>" --phase=<n> [--depends-on=<CÓDIGO>,…] [--essential] [--entity=<Nombre> --table=<tabla> --alias=<alias>] [--dry-run]
   ```

   | Opción | Significado |
   |--------|-------------|
   | `<CÓDIGO>` | De 2 a 8 letras mayúsculas (`^[A-Z]{2,8}$`); de él salen el directorio y el espacio de nombres (`ONCALL` pasa a `Oncall`), el fichero de idioma y el prefijo de claves y permisos (`oncall`) |
   | `--name` | Nombre del módulo en es-ES (obligatorio) |
   | `--phase` | Fase del plan en que nace (obligatorio, entero) |
   | `--depends-on` | Códigos de los que depende, separados por comas; deben existir y no formar ciclo |
   | `--essential` | Módulo esencial (no se desactiva por organización); no puede depender de uno no esencial |
   | `--entity`, `--table`, `--alias` | Entidad inicial, su tabla y su alias de auditoría (`^[a-z][a-z0-9_]*$`); van juntos |
   | `--dry-run` | Lista lo que crearía, sin escribir |
   | `--timestamp` y `--path`, `--namespace`, `--lang-path`, `--tests-path` | **Solo para el *fixture* dorado** `ZFIX`; un módulo real usa los valores por defecto |

   Valida todo **antes** de escribir, **nunca sobrescribe** y, si algo falla, termina con código distinto de cero sin escribir ningún fichero. Si existe la caché de módulos, avisa de que hace falta `php artisan modules:clear` (el módulo no se descubrirá hasta entonces).
3. **Qué genera**: proveedor autodescubrible, descriptor (con `declaredPermissions()` **vacío**), `Http/routes.php` sin rutas, un fichero de idioma por cada idioma del registro (`apps/api/config/locales.php`) y el test de registro e idioma. Con `--entity`, además: migración con RLS (`OrganizationSchema`), modelo auditable `final` con su alias y su cobertura, y su test de aislamiento (a nivel de modelo y de RLS).
4. **Qué NO genera** y hay que hacer a mano:
   - Permisos (`declaredPermissions()`), rutas con `permission:` y `module-enabled:`, y su OpenAPI.
   - `UPDATE` por columna, `DELETE` y `deleted_at`: la tabla generada solo tiene `SELECT` e `INSERT`.
   - La política de auditoría de cada columna nueva (`valor` u `oculto`) y, si hay datos sensibles, `sensitiveAttributes()` con cifrado.
   - Las traducciones en y pt-PT (quedan con el texto es-ES, pendientes de traducir).
   - `docs/modulos/<MOD>/`.
   - Todo `apps/web`: el esqueleto web del módulo llega con el paso 1.7.
   - Ampliar el test de aislamiento a endpoints (listado, detalle, edición, exportación y acciones masivas) y el test de ámbito. El generado **no sustituye** al test obligatorio de dos organizaciones.
5. **Si cambias un *stub* del generador**, regenera el *fixture* dorado `ZFIX` (`apps/api/tests/Fixtures/Modules/Zfix`) con los mismos argumentos que fija `apps/api/tests/Feature/Core/Modules/GoldenModuleTest.php` y revisa su diff en el PR: el test exige que salga idéntico byte a byte.
6. **Reglas de frontera** (`INV-007`): un módulo solo usa de otro su `Domain` público, nunca `Domain\Models`; no usa `App\Http`, `App\Providers` ni `Tests\`; las tablas son de un solo módulo; toda ruta lleva `permission:`. Detalle, requisitos `REQ-CORE-907` a `913` y ubicación de sus tests: [`ARCHITECTURE.md`](ARCHITECTURE.md), apartado «Reglas de frontera y registro de módulos». **Las listas de excepciones de esos tests son cerradas y solo se amplían con la aprobación del usuario.**
7. **Hasta los pasos 1.1 y 1.5**, los alias `permission` y `module-enabled` deniegan siempre (403): una ruta de módulo no puede autorizarse antes; el paso que necesite una ruta trae su autorización mínima o espera.
8. **Alta**: la lista de comprobación de la skill `modulo-nuevo` (descriptor, dependencias, permisos con ámbito, comportamiento con el módulo desactivado, traducciones, tests de aislamiento y de ámbito, tests de arquitectura y revisores).

## 8. Idiomas

Idiomas: **es-ES (por defecto), en y pt-PT** (D-18). Ningún literal visible en el código (`INV-009`): todo va por clave. Toda clave nueva se escribe en los tres idiomas **en el mismo commit**, aunque sea con el texto es-ES pendiente de traducir (lo completa el agente `traductor`). Los textos legales, de privacidad y de salud no se traducen automáticamente y son borradores hasta la validación del DPO (D-35). Se comprueba con `npm run lint:i18n` (skill `i18n`).

## 9. Documentación

| Si cambias… | Actualiza… |
|-------------|------------|
| Un módulo | `docs/modulos/<MOD>/` (los cinco ficheros) y la OpenAPI si hay endpoints |
| Una decisión estructural (dependencia, patrón transversal, aislamiento) | Un **ADR nuevo** en `docs/adr/` y su fila en `docs/adr/README.md` y en [`ARCHITECTURE.md`](ARCHITECTURE.md) |
| Una decisión de producto | Una **D-xx** en `PLAN-IMPLEMENTACION.md` §0 |
| El entorno local | [`SYSADMIN.md`](SYSADMIN.md) |
| Un procedimiento de operación | [`RUNBOOK.md`](RUNBOOK.md) |
| El cierre de un paso | `CHANGELOG.md` (una entrada por paso), `memory.md` y el plan |

- Los **ADR son inmutables**: se cambian con otro ADR que los sustituye. No se cambia una D-xx ni un ADR sin una decisión nueva que lo sustituya.
- Cada hecho vive en **un solo documento**; los demás lo enlazan.
- **Comprobación automática** de la documentación: `npm run lint:docs`, desde `apps/web` (también la ejecuta el CI en el trabajo de la web). Comprueba, entre otras cosas, que los documentos raíz existen y están enlazados, que no hay enlaces relativos rotos, que `ARCHITECTURE.md` cita todos los ADR y todos los módulos del plan y solo rutas que existen, y que no hay datos reales ni patrones de secretos conocidos.
- **Lista privada de términos** (`DOCS_TERMINOS_PRIVADOS`): `lint:docs` detecta patrones genéricos (correos fuera de los dominios reservados, identificadores con forma de GUID, URL de Workflows, formatos de documento de identidad, IBAN y teléfono, claves privadas y patrones de secretos conocidos: lista no exhaustiva, el control principal es *secret scanning*), pero **no puede saber qué nombres de empresa, cliente o persona son reales**. Para eso admite una lista privada, **fuera del repositorio**:
  1. Crea un fichero de texto en tu equipo, **fuera de cualquier carpeta versionada**, con un término por línea (mínimo tres caracteres; las líneas que empiezan por `#` son comentarios; se compara sin distinguir mayúsculas).
  2. Apunta a él con la variable de entorno: `DOCS_TERMINOS_PRIVADOS=<ruta al fichero> npm run lint:docs`.
  3. Si la variable no existe o el fichero no se encuentra, la comprobación se **omite** y lo dice. El CI **no** la usa (no se sube ningún término a un tercero): la lista es una barrera local, también para `doc-precheck`.
  4. La salida da fichero y línea, **nunca el término**. La lista **jamás** se commitea, se pega en un issue ni se cita en un PR.
- **Límites de `lint:docs`**: no detecta un nombre real sin la lista privada; no revisa el histórico de Git ni los issues; no revisa ficheros fuera de la raíz y de `docs/` (`.claude/`, `apps/`), que cubren *secret scanning* y la revisión humana.

## 10. Datos y secretos

El repositorio es público: **nunca** en Git (ficheros, commits, PR, issues ni comentarios) hay secretos, `.env`, tokens, certificados, volcados ni **datos reales** (personas, códigos reales de branch, cuadrantes, festivos internos, nombres de clientes o de la empresa, `tid` o `client_id` reales de Entra, URL de Workflows de Teams).

- Datos de prueba **solo sintéticos**: dominios `@example.com` (u otros reservados), organizaciones y branches con nombre explícitamente ficticio. **Staging tampoco admite datos reales.**
- Revisa `.gitignore` antes de cada commit; `.env` y los ficheros con secretos están ignorados.
- Si algo sensible llega al histórico: **para y avisa al mantenedor**. Borrarlo en un commit nuevo **no basta** (sigue en el historial): hay que revocar y rotar el secreto y decidir cómo limpiar el historial. El procedimiento de operación (secreto expuesto) lo recoge [`RUNBOOK.md`](RUNBOOK.md) §5.
- No se escriben datos personales de nadie (documento de identidad, dirección) en ningún fichero, commit, PR ni issue.

## 11. Seguridad

- Las vulnerabilidades **nunca** van en un issue, PR o comentario públicos: se notifican por *Private vulnerability reporting* (pestaña *Security* del repositorio). La política está en [`SECURITY.md`](SECURITY.md).
- Reglas de seguridad de desarrollo en [`CLAUDE.md`](CLAUDE.md) §6: cookie de sesión `httpOnly`/`Secure`/`SameSite` con CSRF (**prohibido JWT en `localStorage`**), consultas parametrizadas, secretos fuera del código, MFA obligatoria para usuarios locales y validación completa del OIDC de Entra.
- **Una dependencia nueva** necesita justificación (mantenimiento, licencia compatible con software propietario, releases) y se envuelve tras una interfaz propia. Nunca un Entra de producción en desarrollo ni en CI (D-32).
- Cada PR pasa Trivy, Semgrep y CodeQL.
