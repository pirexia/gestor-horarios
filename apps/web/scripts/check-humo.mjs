// Reglas de contenido del humo de despliegue (spec 0.12 §6.5, §6.6, §6.10, §9 y §11; REQ-CORE-936 (parte E2E), 952, 953, 954 y 956).
// Se ejecutan como prueba de Vitest (check-humo.spec.ts, con sabotaje por regla) y como CLI:
//   node scripts/check-humo.mjs      comprueba infra/smoke/humo-despliegue.sh, infra/lib/container-runtime.sh,
//                                    .github/workflows/humo-despliegue.yml, el spec de Playwright y su proyecto
// Analizan los ficheros; NO demuestran que el humo funcione con Podman (eso lo ve el CI del PR, job «Humo de despliegue»).
import { existsSync, readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { parseYaml } from './mini-yaml.mjs'

export const REQ = {
  csp: 'REQ-CORE-936',
  humo: 'REQ-CORE-952',
  rollback: 'REQ-CORE-953',
  rotation: 'REQ-CORE-954',
  runtime: 'REQ-CORE-956',
}

export const JOB_NAME = 'Humo de despliegue (Podman, E2E real)'
const SHA_RE = /^[0-9a-f]{40}$/
const ALLOWED_ACTIONS = new Set(['actions/checkout', 'actions/setup-node'])

/** Líneas de código del guion: sin comentarios de línea completa. */
const codeLines = (text) => text.split('\n').filter((l) => !/^\s*#/.test(l))

/** Cuerpo de la función `name() {` hasta su `}` de columna 0 (cadena vacía si no existe). */
export function functionBody(text, name) {
  const lines = text.split('\n')
  const start = lines.findIndex((l) => l.startsWith(`${name}() {`))
  if (start === -1) return ''
  const end = lines.findIndex((l, i) => i > start && l === '}')
  return lines.slice(start + 1, end === -1 ? undefined : end).join('\n')
}

/** Nombre de la función de columna 0 que contiene la línea `index`, o null. */
function enclosingFunction(lines, index) {
  for (let i = index; i >= 0; i -= 1) {
    if (lines[i] === '}') return null
    const m = lines[i].match(/^([A-Za-z_][A-Za-z0-9_]*)\(\) \{/)
    if (m) return m[1]
  }
  return null
}

const PHASES = [
  'fase_base_de_datos',
  'fase_migraciones',
  'fase_version_postgres',
  'fase_organizacion',
  'fase_servicios',
  'fase_secretos_y_capacidades',
  'fase_reinicio_api',
  'fase_reinicio_postgres',
  'fase_guardas',
  'fase_rotacion',
  'fase_reversion',
]

/** Reglas del guion `infra/smoke/humo-despliegue.sh`. */
export function checkScript(text) {
  const e = []
  const lines = text.split('\n')
  const code = codeLines(text)

  if (lines[0] !== '#!/bin/sh') e.push(`el guion debe empezar por #!/bin/sh (POSIX) (${REQ.humo})`)
  if (!/^set -eu$/m.test(text)) e.push(`falta «set -eu» (${REQ.humo})`)

  // --- Nada destructivo fuera de los recursos horarios-smoke- (D-28, CLAUDE.md §10) -------------------------------------------
  for (const line of code) {
    if (/compose\s+(down|rm)\b/.test(line)) e.push(`«compose down|rm» prohibido: ${line.trim()} (${REQ.humo}, contenedores-y-red)`)
    if (/\b(system|volume|network|container|image|pod)\s+prune\b|\bsystem\s+reset\b/.test(line)) e.push(`borrado masivo prohibido: ${line.trim()} (${REQ.humo})`)
    if (/\b(ctr|podman)\s+(rm|stop|kill|restart)\b[^\n]*(\s-a\b|\s--all\b)/.test(line)) e.push(`rm|stop|kill -a prohibido: ${line.trim()} (${REQ.humo})`)
    if (/\b(rm|rmi)\b[^\n]*\$\(\s*(ctr|podman)\b/.test(line)) e.push(`borrado con sustitución de la salida de ps/ls prohibido: ${line.trim()} (${REQ.humo})`)
  }
  const destructive = /\bctr\s+(rm|stop|kill|restart|pause|volume\s+rm|network\s+rm|secret\s+rm|pod\s+rm|image\s+rm|rmi)\b/
  lines.forEach((line, i) => {
    if (/^\s*#/.test(line) || !destructive.test(line)) return
    const owner = enclosingFunction(lines, i)
    if (owner === null || !owner.startsWith('smoke_destroy_')) {
      e.push(`borrado fuera de smoke_destroy_*: «${line.trim()}» (${REQ.humo}: todo borrado exige el prefijo horarios-smoke-)`)
    }
  })
  const destroyers = [...text.matchAll(/^(smoke_destroy_[a-z_]+)\(\) \{/gm)].map((m) => m[1])
  if (destroyers.length < 4) e.push(`faltan funciones smoke_destroy_* (contenedor, secreto, volumen, red) (${REQ.humo})`)
  for (const name of destroyers) {
    if (!functionBody(text, name).includes('require_smoke "$')) e.push(`${name} no llama a require_smoke (${REQ.humo})`)
  }
  if (!/horarios-smoke-\?\*\) ;;/.test(functionBody(text, 'require_smoke'))) e.push(`require_smoke debe exigir el prefijo horarios-smoke- (${REQ.humo})`)
  for (const m of text.matchAll(/\brm\s+(-[A-Za-z]*r[A-Za-z]*)\s+(\S+)/g)) {
    if (m[2] !== '"$sr_work"') e.push(`rm recursivo fuera del directorio temporal del propio guion: «${m[0]}» (${REQ.humo})`)
  }
  for (const m of text.matchAll(/^(?:[A-Z_]+)='(horarios-[^']*)'/gm)) {
    if (!m[1].startsWith('horarios-smoke-')) e.push(`nombre de recurso sin prefijo horarios-smoke-: ${m[1]} (${REQ.humo})`)
  }

  // --- Runtime: primer consumidor de container-runtime.sh (REQ-CORE-956) ----------------------------------------------------
  if (!/^\. "\$repo\/infra\/lib\/container-runtime\.sh"$/m.test(text)) e.push(`el guion debe cargar infra/lib/container-runtime.sh (${REQ.runtime}, OPEN-12-14 A)`)
  for (const line of code) {
    if (/(^|[\s;&|(`])podman\s/.test(line) && !/^\s*(echo|printf|die|say)\b/.test(line)) {
      e.push(`«podman» a mano en vez de ctr (CONTAINER_RUNTIME): ${line.trim()} (${REQ.runtime})`)
    }
  }

  // --- Secretos: por entrada estándar, enmascarados, vigilados, de 16 o más caracteres (REQ-CORE-954) -------------------------
  for (const line of code) {
    if (/secret\s+create\b/.test(line) && !/\|\s*ctr secret create\s+\S+\s+-(\s|$)/.test(line)) {
      e.push(`«secret create» sin entrada estándar (el valor iría en la línea de órdenes): ${line.trim()} (${REQ.rotation}, spec §6.5)`)
    }
    if (/(--env|--env-file|-e)\s+\S*(PASSWORD|APP_KEY|TOKEN|SECRET)\w*=\S/.test(line)) {
      e.push(`un secreto en la línea de órdenes (--env …=valor): ${line.trim()} (${REQ.rotation})`)
    }
    if (/--password(\s|=)/.test(line) || /PGPASSWORD=\S/.test(line) || (/\bctr login\b/.test(line) && !/--password-stdin/.test(line))) {
      e.push(`contraseña en la línea de órdenes: ${line.trim()} (${REQ.rotation})`)
    }
  }
  if (!text.includes('::add-mask::')) e.push(`falta el enmascarado de los valores (::add-mask::) (${REQ.rotation})`)
  if (!/::add-mask::%s\\n' "\$1" >&3/.test(text)) e.push(`el enmascarado debe ir al fd 3 (la salida original), no a la tubería vigilada (${REQ.rotation})`)
  if (!/grep -Fq -f "\$1" "\$2"/.test(functionBody(text, 'verify_log_clean'))) e.push(`falta la comprobación con grep -F -f de que ningún valor aparece en el registro (${REQ.rotation})`)
  if (!/verify_log_clean "\$sr_work\/patrones" "\$sr_log"/.test(functionBody(text, 'smoke_run'))) e.push(`smoke_run no comprueba el registro al terminar (${REQ.rotation})`)
  if (!/\[ "\$\{#1\}" -ge 16 \]/.test(functionBody(text, 'secret_value_ok'))) e.push(`falta exigir 16 o más caracteres a cada secreto (spec §6.5; init-roles.sh) (${REQ.rotation})`)
  if (!/openssl rand -hex 16/.test(functionBody(text, 'gen_hex'))) e.push(`los secretos deben generarse con openssl rand -hex 16 o más (${REQ.rotation})`)
  if (!/mask_value "\$2"/.test(functionBody(text, 'make_secret'))) e.push(`make_secret debe enmascarar y registrar el valor (${REQ.rotation})`)
  if (!/mask_value "\$fr_new"/.test(functionBody(text, 'fase_rotacion'))) e.push(`la rotación debe enmascarar y registrar el valor nuevo (${REQ.rotation})`)
  if (!/read -r HORARIOS_APP_PASSWORD/.test(functionBody(text, 'fase_rotacion'))) e.push(`la rotación pasa las contraseñas a init-roles.sh por entrada estándar (${REQ.rotation})`)

  // --- Las unidades se leen; lo desconocido rompe en cerrado -----------------------------------------------------------------
  const unitArgs = functionBody(text, 'unit_args')
  if (!/\*\)\n\s+echo "humo-despliegue: clave sin traducción[\s\S]*?exit 1/.test(unitArgs)) e.push(`unit_args debe fallar ante una clave de la unidad que no sabe traducir (sin duplicar en silencio) (${REQ.humo})`)
  for (const key of ['Secret', 'Environment', 'Tmpfs', 'AddCapability', 'DropCapability', 'NoNewPrivileges', 'Volume', 'HealthCmd', 'EnvironmentFile', 'Exec']) {
    if (!new RegExp(`^\\s+${key}\\)`, 'm').test(unitArgs)) e.push(`unit_args no traduce ${key} de las unidades (${REQ.humo})`)
  }
  const envFile = functionBody(text, 'make_env_file')
  if (!/aplicacion\.env\.example/.test(envFile) || !/sin valor de humo/.test(envFile)) e.push(`el fichero de entorno debe salir de la plantilla y fallar con una variable sin valor de humo (${REQ.humo})`)

  // --- Fases (REQ-CORE-952, 953, 954) ----------------------------------------------------------------------------------------
  const inner = functionBody(text, 'smoke_run_inner')
  for (const phase of PHASES) {
    if (!new RegExp(`^\\s+${phase}$`, 'm').test(inner)) e.push(`smoke_run_inner no ejecuta ${phase} (${REQ.humo})`)
    if (!functionBody(text, phase)) e.push(`falta la función ${phase} (${REQ.humo})`)
  }
  if ((inner.match(/^\s+run_playwright /gm) ?? []).length < 4) e.push(`Playwright debe ejecutarse al menos 4 veces (base y tras cada reinicio o rotación) (${REQ.humo})`)
  const guards = functionBody(text, 'fase_guardas')
  for (const needle of ['DB_OWNER_PASSWORD', 'DB_PLATFORM_PASSWORD', 'APP_DEBUG=true', 'DB_CONNECTION=', 'DB_SSLMODE=prefer', 'CACHE_STORE=database']) {
    if (!guards.includes(needle)) e.push(`fase_guardas no prueba ${needle} (spec §9, REQ-CORE-931/932)`)
  }
  if (!/grep -q 'postgres_version_too_low'/.test(functionBody(text, 'fase_version_postgres'))) e.push(`la fase de versión debe exigir deployment.postgres_version_too_low (REQ-CORE-933)`)
  const api = functionBody(text, 'fase_reinicio_api')
  if (!/kill -0/.test(api) || !/http_code/.test(api) || !/!= 200/.test(api)) e.push(`el reinicio de la API debe comprobar que la web sigue sirviendo durante el reinicio (${REQ.humo})`)
  const pg = functionBody(text, 'fase_reinicio_postgres')
  if (!/recreate_unit postgres/.test(pg) || !/StartedAt/.test(pg)) e.push(`el reinicio de PostgreSQL debe comprobar que la API reconecta SIN reiniciarse (${REQ.humo})`)
  const rot = functionBody(text, 'fase_rotacion')
  for (const needle of ['init-roles.sh', 'password authentication failed', 'reinició unidades que no la reciben', 'start_unit api', 'start_unit worker', 'start_unit scheduler']) {
    if (!rot.includes(needle)) e.push(`fase_rotacion: falta «${needle}» (${REQ.rotation})`)
  }
  // Reversión: cerrada por defecto (decisión: sin imagen previa se falla salvo HUMO_PRIMERA_VERSION=1 explícita).
  const rb = functionBody(text, 'fase_reversion')
  if (!/\[ "\$\{HUMO_PRIMERA_VERSION:-\}" = 1 \]/.test(rb)) e.push(`la reversión solo puede omitirse con HUMO_PRIMERA_VERSION=1 explícita (${REQ.rollback})`)
  if (!/SIN VERIFICAR/.test(rb)) e.push(`la reversión omitida debe decir «SIN VERIFICAR» (${REQ.rollback})`)
  if (!/die "REQ-CORE-953: no hay imagen API previa/.test(rb)) e.push(`sin imagen previa la reversión debe fallar en cerrado (${REQ.rollback})`)
  if (!/HUMO_IMAGE_API="\$frv_previous"[\s\S]*start_unit api[\s\S]*wait_healthy "\$API"[\s\S]*wait_http[\s\S]*REVERSION='VERIFICADA'/.test(rb)) {
    e.push(`la reversión debe arrancar la imagen previa, esperar su salud y /api/health y solo entonces darse por verificada (${REQ.rollback})`)
  }
  if (!/--password-stdin/.test(rb)) e.push(`el acceso a GHCR debe usar --password-stdin (${REQ.rollback})`)

  // --- Sin direcciones IP escritas a mano (Q2, DEC-177): solo el bucle local del puerto publicado --------------------------------
  for (const line of code) {
    for (const m of line.matchAll(/\b(\d{1,3}(?:\.\d{1,3}){3})\b/g)) {
      if (m[1] !== '127.0.0.1') e.push(`dirección IP escrita a mano: ${m[1]} en «${line.trim()}» (DEC-177)`)
    }
  }
  return e
}

/** Reglas de la librería `infra/lib/container-runtime.sh`. */
export function checkLibrary(text) {
  const e = []
  if (!/CONTAINER_RUNTIME="\$\{CONTAINER_RUNTIME:-podman\}"/.test(text)) e.push(`el runtime por omisión debe ser podman (${REQ.runtime})`)
  if (!/ctr\(\) \{\s+"\$CONTAINER_RUNTIME" "\$@"\s+\}/.test(text)) e.push(`falta ctr(), que invoca "$CONTAINER_RUNTIME" (${REQ.runtime})`)
  if (!/\*\[!A-Za-z0-9_\.\/\+-\]\*/.test(text)) e.push(`CONTAINER_RUNTIME debe validarse (se ejecuta como orden) (${REQ.runtime})`)
  if (!/container_runtime_require\(\)/.test(text)) e.push(`falta container_runtime_require (${REQ.runtime})`)
  return e
}

const stepsOf = (job) => job?.steps ?? []
const runOf = (step) => (typeof step.run === 'string' ? step.run : '')

/** Reglas del workflow `humo-despliegue.yml`. `raw` es el texto; `wf`, el árbol de `parseYaml`. */
export function checkWorkflow(wf, raw) {
  const e = []
  const jobs = wf?.jobs ?? {}
  const on = wf?.on ?? {}
  const job = jobs.humo

  if (!('pull_request' in on)) e.push(`falta el disparador pull_request (${REQ.humo})`)
  if ('pull_request_target' in on) e.push('pull_request_target prohibido: ejecutaría código de un PR con permisos de escritura')
  if (JSON.stringify(wf?.permissions) !== JSON.stringify({ contents: 'read' })) e.push('permissions del workflow debe ser solo {contents: read}')
  if (Object.keys(jobs).join(',') !== 'humo') e.push('el workflow debe tener un único job, «humo»')
  if (!job) return [...e, 'falta el job «humo»']
  if (job.name !== JOB_NAME) e.push(`el nombre del job debe ser «${JOB_NAME}» (nuevo, no requerido; DEC-180)`)
  const perm = job.permissions
  if (!perm || perm.contents !== 'read' || perm.packages !== 'read' || Object.keys(perm).length !== 2) {
    e.push('permisos del job: solo contents: read y packages: read (lee la imagen anterior de GHCR)')
  }
  const timeout = Number(job['timeout-minutes'])
  if (!Number.isFinite(timeout) || timeout < 1 || timeout > 60) e.push('timeout-minutes obligatorio y de 60 o menos')
  if (/continue-on-error/.test(raw)) e.push('continue-on-error prohibido: un humo en rojo debe verse en rojo')

  for (const step of stepsOf(job)) {
    if (typeof step.uses !== 'string') continue
    const [name, ref = ''] = step.uses.split('@')
    if (!SHA_RE.test(ref)) e.push(`acción ${step.uses} sin SHA de 40 hex`)
    if (!ALLOWED_ACTIONS.has(name)) e.push(`acción ${name} fuera de la lista admitida (checkout y setup-node)`)
  }
  for (const line of raw.split('\n')) {
    const m = line.match(/uses:\s*(\S+)@([0-9a-f]{40})(.*)$/)
    if (m && !/#\s*v?\d+(\.\d+)*/.test(m[3])) e.push(`acción ${m[1]} sin comentario con su versión legible`)
  }
  const checkout = stepsOf(job).find((s) => typeof s.uses === 'string' && s.uses.startsWith('actions/checkout@'))
  if (!checkout || checkout.with?.['persist-credentials'] !== false || String(checkout.with?.['fetch-depth']) !== '0') {
    e.push('checkout con persist-credentials: false y fetch-depth: 0 (la reversión recorre el historial)')
  }

  const runs = stepsOf(job).map(runOf).join('\n')
  if (!/podman --version/.test(runs)) e.push(`el job debe comprobar y mostrar la versión de Podman del runner (${REQ.humo})`)
  for (const [dir, tag] of [['api', 'horarios-smoke-api'], ['web', 'horarios-smoke-web']]) {
    if (!new RegExp(`podman build --target prod -f infra/containers/${dir}/Containerfile -t localhost/${tag}:humo apps/${dir}`).test(runs)) {
      e.push(`falta construir la imagen prod de ${dir} con Podman y la etiqueta ${tag}:humo (${REQ.humo})`)
    }
  }
  if (/\b(podman|docker) push\b/.test(runs) || /\bcosign\b/.test(runs)) e.push('el humo no publica ni firma nada')
  if (/\$\{\{\s*secrets\./.test(runs)) e.push('un secreto interpolado en el texto de un run (va por env)')
  const smokeStep = stepsOf(job).find((s) => /infra\/smoke\/humo-despliegue\.sh run$/m.test(runOf(s)))
  if (!smokeStep) e.push(`falta el paso que ejecuta sh infra/smoke/humo-despliegue.sh run (${REQ.humo})`)
  else {
    if (smokeStep.if !== undefined) e.push('el paso del humo no puede ser condicional')
    const env = smokeStep.env ?? {}
    if (env.HUMO_GHCR_TOKEN !== '${{ secrets.GITHUB_TOKEN }}') e.push('HUMO_GHCR_TOKEN debe ser el GITHUB_TOKEN del job (sin PAT)')
    if (!/github\.event\.pull_request\.base\.sha/.test(String(env.HUMO_COMMIT_BASE ?? ''))) e.push(`falta HUMO_COMMIT_BASE (commit del que se busca la imagen previa) (${REQ.rollback})`)
    if (env.HUMO_PRIMERA_VERSION !== '${{ vars.HUMO_PRIMERA_VERSION }}') e.push(`HUMO_PRIMERA_VERSION solo puede venir de la variable de repositorio, nunca fija (${REQ.rollback})`)
  }
  const cleanup = stepsOf(job).find((s) => /infra\/smoke\/humo-despliegue\.sh limpiar$/m.test(runOf(s)))
  if (!cleanup || cleanup.if !== 'always()') e.push('falta la limpieza final con if: always() (solo recursos horarios-smoke-)')
  const secretsUsed = [...raw.matchAll(/secrets\.([A-Za-z0-9_]+)/g)].map((m) => m[1])
  if (secretsUsed.some((s) => s !== 'GITHUB_TOKEN')) e.push('solo se admite secrets.GITHUB_TOKEN')
  return e
}

/** Reglas del spec de Playwright del humo y de su proyecto. */
export function checkPlaywright(specText, configText) {
  const e = []
  if (!/securitypolicyviolation/.test(specText)) e.push(`el spec debe escuchar securitypolicyviolation (${REQ.csp})`)
  if (!/pageerror/.test(specText) || !/EvalError/.test(specText)) e.push(`el spec debe vigilar los errores de página por eval bloqueado (${REQ.csp})`)
  if (!/expect\(violations[^\n]*\)\.toEqual\(\[\]\)/.test(specText)) e.push(`el spec debe fallar ante cualquier violación (${REQ.csp})`)
  if (!/selectOption/.test(specText)) e.push(`el spec debe cambiar de idioma (compilación de mensajes sin eval) (${REQ.csp})`)
  for (const id of ['REQ-CORE-935', 'REQ-CORE-936', 'REQ-CORE-937']) {
    if (!specText.includes(id)) e.push(`el spec debe citar ${id} (INV-015)`)
  }
  if (!/default-src 'self'; script-src 'self'/.test(specText)) e.push('el spec debe escribir la CSP esperada (no importarla)')
  if (!/default-src 'none'; frame-ancestors 'none'/.test(specText)) e.push('el spec debe escribir la CSP de la API')
  if (!/name: 'humo'[\s\S]*testMatch: \/\.\*\\\.humo\\\.spec\\\.ts\//.test(configText)) e.push('playwright.config.ts: falta el proyecto humo (*.humo.spec.ts)')
  if (/testMatch: \/\.\*\\\.real\\\.spec\\\.ts\/[\s\S]{0,200}humo/.test(configText.split("name: 'humo'")[0] ?? '')) e.push('el proyecto real no debe recoger el humo')
  return e
}

const here = dirname(fileURLToPath(import.meta.url))
const root = join(here, '..', '..', '..')
const read = (...p) => readFileSync(join(root, ...p), 'utf8')

/** Comprueba los ficheros reales del repositorio. */
export function checkRepository() {
  const e = []
  const files = {
    script: ['infra', 'smoke', 'humo-despliegue.sh'],
    library: ['infra', 'lib', 'container-runtime.sh'],
    workflow: ['.github', 'workflows', 'humo-despliegue.yml'],
    spec: ['apps', 'web', 'e2e', 'humo-despliegue.humo.spec.ts'],
    config: ['apps', 'web', 'playwright.config.ts'],
  }
  for (const [k, p] of Object.entries(files)) if (!existsSync(join(root, ...p))) e.push(`falta ${p.join('/')} (${k})`)
  if (e.length > 0) return e
  e.push(...checkScript(read(...files.script)).map((m) => `humo-despliegue.sh: ${m}`))
  e.push(...checkLibrary(read(...files.library)).map((m) => `container-runtime.sh: ${m}`))
  const rawWorkflow = read(...files.workflow)
  e.push(...checkWorkflow(parseYaml(rawWorkflow), rawWorkflow).map((m) => `humo-despliegue.yml: ${m}`))
  e.push(...checkPlaywright(read(...files.spec), read(...files.config)).map((m) => `playwright: ${m}`))
  return e
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
  const errors = checkRepository()
  if (errors.length > 0) {
    console.error(errors.join('\n'))
    process.exit(1)
  }
  console.log('humo de despliegue: reglas de contenido en verde.')
}
