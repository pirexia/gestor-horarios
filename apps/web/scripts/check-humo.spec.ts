// REQ-CORE-936 (CSP y cabeceras de la SPA: parte E2E), REQ-CORE-952 (humo de despliegue), REQ-CORE-953 (reversión probada),
// REQ-CORE-954 (creación y rotación de secretos) y REQ-CORE-956 (runtime de los guiones); spec 0.12 §6.5, §6.10, §9 y §11; INV-015.
// Pruebas de CONTENIDO y de COMPORTAMIENTO DEL SHELL del humo de despliegue (infra/smoke/humo-despliegue.sh, infra/lib/container-runtime.sh,
// .github/workflows/humo-despliegue.yml y el spec de Playwright): cada regla tiene su sabotaje que la deja en rojo con un mensaje concreto.
//
// QUEDA PARA EL CI DEL PR (job «Humo de despliegue (Podman, E2E real)»), que estas pruebas NO sustituyen: no hay Podman ni navegador aquí.
//   - Que las imágenes arranquen con los parámetros de las unidades (NET_BIND_SERVICE y no-new-privileges de la API, PostgreSQL con
//     TLS y capacidades mínimas, Traefik sin privilegios), que Playwright cargue la SPA sin violaciones de CSP y que las cabeceras de §6.7
//     lleguen por el punto de entrada (REQ-CORE-936, 935, 937).
//   - Los reinicios de la API y de PostgreSQL, las guardas con una configuración insegura, la rotación de horarios_app y la reversión
//     a la imagen anterior de GHCR (REQ-CORE-952, 953, 954).
//   - La demostración en rojo de cada control de §9 con la función rota, una vez en CI.
import { spawnSync } from 'node:child_process'
import { chmodSync, cpSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { afterEach, describe, expect, it, vi } from 'vitest'
// @ts-expect-error script .mjs sin tipos
import { JOB_NAME, checkLibrary, checkPlaywright, checkRepository, checkScript, checkWorkflow } from './check-humo.mjs'
// @ts-expect-error script .mjs sin tipos
import { parseYaml } from './mini-yaml.mjs'

const REPO = join(dirname(fileURLToPath(import.meta.url)), '..', '..', '..')
const read = (...p: string[]) => readFileSync(join(REPO, ...p), 'utf8')
const SCRIPT_PATH = join(REPO, 'infra', 'smoke', 'humo-despliegue.sh')
const LIB_PATH = join(REPO, 'infra', 'lib', 'container-runtime.sh')
const QUADLET = join(REPO, 'infra', 'quadlet')
const SCRIPT = read('infra', 'smoke', 'humo-despliegue.sh')
const LIBRARY = read('infra', 'lib', 'container-runtime.sh')
const WORKFLOW = read('.github', 'workflows', 'humo-despliegue.yml')
const SPEC = read('apps', 'web', 'e2e', 'humo-despliegue.humo.spec.ts')
const CONFIG = read('apps', 'web', 'playwright.config.ts')

vi.setConfig({ testTimeout: 60_000 })

const dirs: string[] = []
afterEach(() => {
  for (const d of dirs.splice(0)) rmSync(d, { recursive: true, force: true })
})
const tmp = (): string => {
  const d = mkdtempSync(join(tmpdir(), 'humo-'))
  dirs.push(d)
  return d
}

/** Sustituye `from` por `to` y comprueba que el sabotaje cambió algo (un sabotaje que no cambia nada no prueba nada). */
function sabotage(text: string, from: string | RegExp, to: string): string {
  const out = text.replace(from, to)
  expect(out, `el sabotaje no cambió nada: ${String(from)}`).not.toBe(text)
  return out
}
const expectRed = (errors: string[], fragment: string) => {
  expect(errors.some((e) => e.includes(fragment)), `se esperaba «${fragment}» en:\n${errors.join('\n') || '(sin errores)'}`).toBe(true)
}
const script = (text: string): string[] => checkScript(text)
const workflow = (raw: string): string[] => checkWorkflow(parseYaml(raw), raw)

describe('el estado real del repositorio cumple (REQ-CORE-952 a 954 y 956)', () => {
  it('REQ-CORE-952 · guion, librería, workflow, spec de Playwright y proyecto cumplen todas las reglas', () => {
    expect(checkRepository()).toEqual([])
  })

  it('REQ-CORE-956 · los guiones tienen sintaxis POSIX válida (sh -n)', () => {
    for (const file of [SCRIPT_PATH, LIB_PATH]) {
      const r = spawnSync('sh', ['-n', file], { encoding: 'utf8' })
      expect(r.status, r.stderr).toBe(0)
    }
  })

  it('REQ-CORE-952 · el job del humo tiene un nombre nuevo y ningún check existente se renombró (DEC-180)', () => {
    expect(JOB_NAME).toBe('Humo de despliegue (Podman, E2E real)')
    const names: Record<string, string[]> = {
      'ci-api.yml': ['API (Pint, Larastan, Pest)', 'Imagen de producción sin tests/'],
      'ci-e2e-real.yml': ['E2E real (SPA + API real + PostgreSQL)'],
      'ci-web.yml': ['Web (ESLint, i18n, vue-tsc, build, Vitest, E2E simulado)'],
    }
    for (const [file, expected] of Object.entries(names)) {
      const text = read('.github', 'workflows', file)
      for (const name of expected) expect(text, `${file}: ${name}`).toContain(`name: ${name}`)
    }
  })
})

describe('REQ-CORE-952/954 · sabotajes del guion (cada control, en rojo)', () => {
  it('base: sin «set -eu», sin shebang POSIX', () => {
    expectRed(script(sabotage(SCRIPT, /^set -eu$/m, 'set -u')), 'set -eu')
    expectRed(script(sabotage(SCRIPT, '#!/bin/sh', '#!/bin/bash')), '#!/bin/sh')
  })

  it('REQ-CORE-954 · un secreto en la línea de órdenes (secret create sin entrada estándar) se detecta', () => {
    expectRed(script(sabotage(SCRIPT, `printf '%s' "$2" | ctr secret create "$ms_name" -`, 'ctr secret create "$ms_name" "$2"')), 'sin entrada estándar')
  })

  it('REQ-CORE-954 · un valor de secreto en un --env o en PGPASSWORD se detecta', () => {
    expectRed(script(sabotage(SCRIPT, '--env PGUSER=horarios', '--env DB_PASSWORD=$fr_new')), 'secreto en la línea de órdenes')
    expectRed(script(sabotage(SCRIPT, 'export PGPASSWORD;', 'export PGPASSWORD; PGPASSWORD=$fr_old;')), 'contraseña en la línea de órdenes')
  })

  it('REQ-CORE-954 · el acceso a GHCR sin --password-stdin se detecta', () => {
    expectRed(script(sabotage(SCRIPT, '--password-stdin', '--password "$HUMO_GHCR_TOKEN"')), 'contraseña en la línea de órdenes')
  })

  it('REQ-CORE-954 · sin enmascarado, o con el enmascarado en la tubería vigilada, se detecta', () => {
    expectRed(script(sabotage(SCRIPT, /::add-mask::/g, '::debug::')), 'enmascarado')
    expectRed(script(sabotage(SCRIPT, `printf '::add-mask::%s\\n' "$1" >&3`, `printf '::add-mask::%s\\n' "$1"`)), 'fd 3')
  })

  it('REQ-CORE-954 · sin la comprobación final del registro, o sin llamarla, se detecta', () => {
    expectRed(script(sabotage(SCRIPT, 'grep -Fq -f "$1" "$2"', 'true')), 'grep -F -f')
    expectRed(script(sabotage(SCRIPT, 'verify_log_clean "$sr_work/patrones" "$sr_log"', 'true')), 'no comprueba el registro')
  })

  it('REQ-CORE-954 · secretos de menos de 16 caracteres o mal generados se detectan', () => {
    expectRed(script(sabotage(SCRIPT, '[ "${#1}" -ge 16 ]', '[ "${#1}" -ge 8 ]')), '16 o más caracteres')
    expectRed(script(sabotage(SCRIPT, 'openssl rand -hex 16', 'openssl rand -hex 4')), 'openssl rand -hex 16')
    expectRed(script(sabotage(SCRIPT, '    mask_value "$2"\n', '')), 'make_secret debe enmascarar')
    expectRed(script(sabotage(SCRIPT, '    mask_value "$fr_new"\n', '')), 'enmascarar y registrar el valor nuevo')
  })

  it('REQ-CORE-952 · escritura fuera de recursos horarios-smoke-: todo borrado pasa por smoke_destroy_* y require_smoke', () => {
    expectRed(script(sabotage(SCRIPT, '    fase_guardas\n', '    ctr rm --force horarios-api\n    fase_guardas\n')), 'borrado fuera de smoke_destroy_')
    expectRed(script(sabotage(SCRIPT, '    fase_guardas\n', '    ctr volume rm horarios-postgres-data\n    fase_guardas\n')), 'borrado fuera de smoke_destroy_')
    expectRed(script(sabotage(SCRIPT, '    fase_guardas\n', '    ctr network rm horarios-net\n    fase_guardas\n')), 'borrado fuera de smoke_destroy_')
    expectRed(script(sabotage(SCRIPT, /(smoke_destroy_container\(\) \{\n[\s\S]*?)        require_smoke "\$sdc_name"\n/, '$1')), 'smoke_destroy_container no llama a require_smoke')
    expectRed(script(sabotage(SCRIPT, 'horarios-smoke-?*) ;;\n        *) die "se niega', 'horarios-?*) ;;\n        *) die "se niega')), 'require_smoke debe exigir el prefijo')
    expectRed(script(sabotage(SCRIPT, "NET='horarios-smoke-net'", "NET='horarios-net'")), 'sin prefijo horarios-smoke-')
  })

  it('REQ-CORE-952 · «compose down», borrados masivos y «rm -rf» ajenos están prohibidos', () => {
    const add = (line: string) => sabotage(SCRIPT, '    fase_guardas\n', `    ${line}\n    fase_guardas\n`)
    expectRed(script(add('podman compose down')), 'compose down')
    expectRed(script(add('ctr system prune --all --force')), 'borrado masivo')
    expectRed(script(add('ctr volume prune --force')), 'borrado masivo')
    expectRed(script(add('ctr rm --all --force')), 'prohibido')
    expectRed(script(add('ctr stop -a')), 'prohibido')
    expectRed(script(add('rm -rf /tmp/humo-ajeno')), 'rm recursivo fuera del directorio temporal')
    expectRed(script(add('ctr rm --force $(ctr ps -aq)')), 'prohibido')
  })

  it('REQ-CORE-956 · un «podman» a mano, o no cargar container-runtime.sh, se detecta (primer consumidor)', () => {
    expectRed(script(sabotage(SCRIPT, '    fase_guardas\n', '    podman ps\n    fase_guardas\n')), 'a mano en vez de ctr')
    expectRed(script(sabotage(SCRIPT, '. "$repo/infra/lib/container-runtime.sh"', ':')), 'container-runtime.sh')
  })

  it('REQ-CORE-952 · las unidades se leen: una clave sin traducción debe romper, y cada clave crítica debe traducirse', () => {
    expectRed(script(sabotage(SCRIPT, 'clave sin traducción', 'clave ignorada')), 'clave de la unidad que no sabe traducir')
    for (const key of ['Secret', 'Tmpfs', 'AddCapability', 'DropCapability', 'NoNewPrivileges', 'Environment', 'Volume']) {
      expectRed(script(sabotage(SCRIPT, new RegExp(`^            ${key}\\)`, 'm'), `            ${key}Desactivada)`)), `no traduce ${key}`)
    }
  })

  it('REQ-CORE-952 · el fichero de entorno debe salir de la plantilla y una variable sin valor de humo lo rompe', () => {
    expectRed(script(sabotage(SCRIPT, /sin valor de humo/g, 'sin más')), 'fichero de entorno debe salir de la plantilla')
  })

  it('REQ-CORE-952/953/954 · quitar una fase del humo se detecta', () => {
    for (const phase of ['fase_reinicio_api', 'fase_reinicio_postgres', 'fase_guardas', 'fase_rotacion', 'fase_reversion', 'fase_version_postgres', 'fase_secretos_y_capacidades']) {
      expectRed(script(sabotage(SCRIPT, new RegExp(`^    ${phase}$`, 'm'), '    true')), `no ejecuta ${phase}`)
    }
    expectRed(script(sabotage(SCRIPT, /^    run_playwright .*$/gm, '    true')), 'Playwright debe ejecutarse')
  })

  it('REQ-CORE-931/932 · sin una de las guardas de §9 (DB_OWNER, APP_DEBUG, sslmode, caché, conexión vacía) se detecta', () => {
    for (const needle of ['DB_OWNER_PASSWORD', 'DB_PLATFORM_PASSWORD', 'APP_DEBUG=true', 'DB_CONNECTION=', 'DB_SSLMODE=prefer', 'CACHE_STORE=database']) {
      const guards = SCRIPT.slice(SCRIPT.indexOf('fase_guardas() {'), SCRIPT.indexOf('# Contraseña de horarios_app'))
      const broken = SCRIPT.replace(guards, guards.split(needle).join('NADA'))
      expectRed(script(broken), `fase_guardas no prueba ${needle}`)
    }
  })

  it('REQ-CORE-933 · sin exigir deployment.postgres_version_too_low en la fase de versión se detecta', () => {
    expectRed(script(sabotage(SCRIPT, /grep -q 'postgres_version_too_low'/, "grep -q 'x'")), 'postgres_version_too_low')
  })

  it('REQ-CORE-952 · la resiliencia debe comprobar la web durante el reinicio de la API y la reconexión sin reinicio', () => {
    expectRed(script(sabotage(SCRIPT, 'while kill -0 "$fra_pid"', 'while false')), 'la web sigue sirviendo')
    expectRed(script(sabotage(SCRIPT, /"\$fra_code" != 200/, '"$fra_code" != 0')), 'la web sigue sirviendo')
    expectRed(script(sabotage(SCRIPT, /\{\{\.State\.StartedAt\}\}/g, '{{.Id}}')), 'SIN reiniciarse')
  })

  it('REQ-CORE-954 · la rotación debe reafirmar los roles, comprobar que la antigua no autentica y no tocar lo demás', () => {
    expectRed(script(sabotage(SCRIPT, 'password authentication failed', 'denegado')), 'password authentication failed')
    expectRed(script(sabotage(SCRIPT, 'reinició unidades que no la reciben', 'reinició otras')), 'reinició unidades que no la reciben')
    expectRed(script(sabotage(SCRIPT, '    start_unit worker\n    start_unit scheduler\n    for fr_c', '    for fr_c')), 'start_unit worker')
    expectRed(script(sabotage(SCRIPT, 'read -r HORARIOS_APP_PASSWORD', 'read -r OTRA')), 'entrada estándar')
  })

  it('REQ-CORE-953 · la reversión falla en cerrado: sin imagen previa solo se omite con HUMO_PRIMERA_VERSION=1 y lo dice', () => {
    expectRed(script(sabotage(SCRIPT, 'die "REQ-CORE-953: no hay imagen API previa', 'say "REQ-CORE-953: no hay imagen API previa')), 'fallar en cerrado')
    expectRed(script(sabotage(SCRIPT, '[ "${HUMO_PRIMERA_VERSION:-}" = 1 ]', 'true')), 'HUMO_PRIMERA_VERSION=1 explícita')
    expectRed(script(sabotage(SCRIPT, /SIN VERIFICAR/g, 'omitida')), 'SIN VERIFICAR')
    expectRed(script(sabotage(SCRIPT, "    REVERSION='VERIFICADA'\n", '')), 'darse por verificada')
    expectRed(script(sabotage(SCRIPT, '    wait_healthy "$API" 180 || die "la imagen API anterior', '    true || die "la imagen API anterior')), 'darse por verificada')
  })

  it('DEC-177 · una dirección IP escrita a mano (salvo el bucle local del puerto publicado) se detecta', () => {
    expectRed(script(sabotage(SCRIPT, '    fase_guardas\n', '    ctr run --add-host x:10.89.20.5 imagen\n    fase_guardas\n')), 'dirección IP escrita a mano')
  })
})

describe('REQ-CORE-956 · la librería container-runtime.sh', () => {
  it('sabotajes de contenido', () => {
    expectRed(checkLibrary(sabotage(LIBRARY, ':-podman}', ':-docker}')), 'podman')
    expectRed(checkLibrary(sabotage(LIBRARY, '"$CONTAINER_RUNTIME" "$@"', 'podman "$@"')), 'ctr()')
    expectRed(checkLibrary(sabotage(LIBRARY, "'' | *[!A-Za-z0-9_./+-]*)", "'')")), 'validarse')
    expectRed(checkLibrary(sabotage(LIBRARY, 'container_runtime_require()', 'otra()')), 'container_runtime_require')
  })
})

describe('REQ-CORE-952 · sabotajes del workflow humo-despliegue.yml', () => {
  it('disparadores, permisos y acciones', () => {
    expectRed(workflow(sabotage(WORKFLOW, /^on:\n {2}pull_request:\n/m, 'on:\n  workflow_dispatch:\n')), 'pull_request')
    expectRed(workflow(sabotage(WORKFLOW, 'on:\n  pull_request:', 'on:\n  pull_request_target:\n  pull_request:')), 'pull_request_target')
    expectRed(workflow(sabotage(WORKFLOW, '      packages: read', '      packages: write')), 'permisos del job')
    expectRed(workflow(sabotage(WORKFLOW, '      packages: read', '      packages: read\n      id-token: write')), 'permisos del job')
    expectRed(workflow(sabotage(WORKFLOW, /^permissions:\n {2}contents: read\nconcurrency/m, 'permissions:\n  contents: write\nconcurrency')), 'permissions del workflow')
    expectRed(workflow(sabotage(WORKFLOW, /actions\/setup-node@[0-9a-f]{40}/, 'actions/setup-node@v7')), 'sin SHA de 40 hex')
    expectRed(workflow(sabotage(WORKFLOW, 'actions/setup-node@', 'docker/login-action@')), 'fuera de la lista admitida')
    expectRed(workflow(sabotage(WORKFLOW, /(uses: actions\/checkout@[0-9a-f]{40}) # v7\.0\.1/, '$1')), 'sin comentario con su versión')
  })

  it('timeout, continue-on-error y nombre', () => {
    expectRed(workflow(sabotage(WORKFLOW, '    timeout-minutes: 45\n', '')), 'timeout-minutes')
    expectRed(workflow(sabotage(WORKFLOW, '    timeout-minutes: 45\n', '    timeout-minutes: 360\n')), 'timeout-minutes')
    expectRed(workflow(sabotage(WORKFLOW, '    runs-on: ubuntu-latest\n', '    runs-on: ubuntu-latest\n    continue-on-error: true\n')), 'continue-on-error')
    expectRed(workflow(sabotage(WORKFLOW, JOB_NAME, 'Imágenes (build, contenido y Trivy)')), 'nombre del job')
  })

  it('Podman, imágenes, limpieza y secretos', () => {
    expectRed(workflow(sabotage(WORKFLOW, '          podman --version\n', '')), 'versión de Podman')
    expectRed(workflow(sabotage(WORKFLOW, 'podman build --target prod -f infra/containers/web', 'docker build --target prod -f infra/containers/web')), 'imagen prod de web')
    expectRed(workflow(sabotage(WORKFLOW, '        run: sh infra/smoke/humo-despliegue.sh run', '        run: sh infra/smoke/humo-despliegue.sh run\n        if: github.event_name == \'pull_request\'')), 'condicional')
    expectRed(workflow(sabotage(WORKFLOW, /        if: always\(\)\n/, '')), 'if: always()')
    expectRed(workflow(sabotage(WORKFLOW, '        run: sh infra/smoke/humo-despliegue.sh limpiar', '        run: sh infra/smoke/humo-despliegue.sh run')), 'limpieza final')
    expectRed(workflow(sabotage(WORKFLOW, '          npx playwright install --with-deps chromium', '          npx playwright install --with-deps chromium\n          echo ${{ secrets.GITHUB_TOKEN }}')), 'interpolado')
    expectRed(workflow(sabotage(WORKFLOW, 'HUMO_GHCR_TOKEN: ${{ secrets.GITHUB_TOKEN }}', 'HUMO_GHCR_TOKEN: ${{ secrets.PAT_DE_PRUEBA }}')), 'GITHUB_TOKEN')
    expectRed(workflow(sabotage(WORKFLOW, '          npx playwright install --with-deps chromium', '          npx playwright install --with-deps chromium\n          podman push localhost/horarios-smoke-api:humo')), 'no publica')
  })

  it('REQ-CORE-953 · la reversión: base del historial y bandera de primer arranque', () => {
    expectRed(workflow(sabotage(WORKFLOW, '          fetch-depth: 0\n', '')), 'fetch-depth')
    expectRed(workflow(sabotage(WORKFLOW, 'persist-credentials: false', 'persist-credentials: true')), 'persist-credentials')
    expectRed(workflow(sabotage(WORKFLOW, 'HUMO_PRIMERA_VERSION: ${{ vars.HUMO_PRIMERA_VERSION }}', "HUMO_PRIMERA_VERSION: '1'")), 'HUMO_PRIMERA_VERSION')
    expectRed(workflow(sabotage(WORKFLOW, /          HUMO_COMMIT_BASE: .*\n/, '')), 'HUMO_COMMIT_BASE')
  })
})

describe('REQ-CORE-936 · sabotajes del spec de Playwright y de su proyecto', () => {
  it('el E2E debe fallar ante cualquier violación de CSP y citar sus requisitos', () => {
    expect(checkPlaywright(SPEC, CONFIG)).toEqual([])
    expectRed(checkPlaywright(sabotage(SPEC, /securitypolicyviolation/g, 'otro'), CONFIG), 'securitypolicyviolation')
    expectRed(checkPlaywright(sabotage(SPEC, /expect\(violations[^\n]*\)\.toEqual\(\[\]\)/, 'expect(violations).toBeDefined()'), CONFIG), 'cualquier violación')
    expectRed(checkPlaywright(sabotage(SPEC, 'EvalError', 'Otro'), CONFIG), 'eval bloqueado')
    expectRed(checkPlaywright(sabotage(SPEC, /await selector\.selectOption\(code\)/, 'void code'), CONFIG), 'cambiar de idioma')
    expectRed(checkPlaywright(sabotage(SPEC, 'REQ-CORE-937', 'REQ-X'), CONFIG), 'REQ-CORE-937')
    expectRed(checkPlaywright(sabotage(SPEC, "default-src 'self'; script-src 'self'", 'CSP'), CONFIG), 'CSP esperada')
    expectRed(checkPlaywright(SPEC, sabotage(CONFIG, "name: 'humo'", "name: 'otro'")), 'proyecto humo')
  })

  it('REQ-CORE-936 · el spec de humo no lo recoge el proyecto real (usa la pila de desarrollo)', () => {
    const real = CONFIG.match(/name: 'real',\n\s+testMatch: (\/[^,]+\/)/)?.[1]
    expect(real).toBe('/.*\\.real\\.spec\\.ts/')
    expect(/humo-despliegue\.humo\.spec\.ts/.test('humo-despliegue.humo.spec.ts') && new RegExp('.*\\.real\\.spec\\.ts').test('humo-despliegue.humo.spec.ts')).toBe(false)
  })
})

// ---------------------------------------------------------------------------------------------------------------------------------
// Comportamiento del shell con un Podman de mentira (registra los argumentos y la entrada estándar; no ejecuta nada).
// ---------------------------------------------------------------------------------------------------------------------------------
interface Stub {
  bin: string
  log: string
  stdin: string
  work: string
}

function makeStub(name = 'podman'): Stub {
  const root = tmp()
  const bin = join(root, 'bin')
  mkdirSync(bin)
  const log = join(root, 'stub.log')
  const stdin = join(root, 'stub.stdin')
  const work = join(root, 'work')
  mkdirSync(work)
  writeFileSync(join(work, 'patrones'), '')
  writeFileSync(log, '')
  writeFileSync(
    join(bin, name),
    `#!/bin/sh
printf '%s\\n' "$*" >> "${log}"
case "$1 $2" in
  "secret create") cat > "${stdin}" ;;
  "ps --all") printf '%s' "\${STUB_PS:-}" ;;
  "secret ls") printf '%s' "\${STUB_SECRETS:-}" ;;
  "volume ls") printf '%s' "\${STUB_VOLUMES:-}" ;;
esac
exit 0
`,
  )
  chmodSync(join(bin, name), 0o755)
  return { bin, log, stdin, work }
}

/** Ejecuta código de shell con el guion cargado (sin ejecutar el humo) y un runtime de mentira en el PATH. */
function inScript(stub: Stub, code: string, env: Record<string, string> = {}) {
  return spawnSync('sh', ['-c', `. "${SCRIPT_PATH}"\n${code}`], {
    encoding: 'utf8',
    env: { PATH: `${stub.bin}:/usr/bin:/bin`, HUMO_SOURCE_ONLY: '1', HUMO_WORK: stub.work, HOME: stub.work, ...env },
  })
}

const loggedCommands = (stub: Stub): string[] => readFileSync(stub.log, 'utf8').split('\n').filter(Boolean)

describe('REQ-CORE-954 · secretos sintéticos: por entrada estándar, enmascarados y vigilados', () => {
  const VALUE = 'abcdef0123456789abcdef0123456789'

  it('el valor llega al runtime por entrada estándar y jamás por la línea de órdenes ni por la salida', () => {
    const stub = makeStub()
    const r = inScript(stub, 'make_secret app-key "$VALOR"', { VALOR: VALUE })
    expect(r.status, r.stderr).toBe(0)
    expect(readFileSync(stub.stdin, 'utf8')).toBe(VALUE)
    const commands = loggedCommands(stub)
    expect(commands.some((c) => c.startsWith('secret create horarios-smoke-app-key -'))).toBe(true)
    expect(commands.join('\n')).not.toContain(VALUE)
    expect(r.stdout + r.stderr).not.toContain(VALUE)
    expect(readFileSync(join(stub.work, 'patrones'), 'utf8')).toContain(VALUE)
  })

  it('en GitHub Actions el valor se enmascara por el fd 3 (la salida original), no por la salida vigilada', () => {
    const stub = makeStub()
    const fd3 = join(stub.work, 'fd3')
    const r = inScript(stub, `exec 3>"${fd3}"\nmake_secret app-key "$VALOR"`, { VALOR: VALUE, GITHUB_ACTIONS: 'true' })
    expect(r.status, r.stderr).toBe(0)
    expect(readFileSync(fd3, 'utf8')).toBe(`::add-mask::${VALUE}\n`)
    expect(r.stdout).not.toContain(VALUE)
    // Sin fd 3 (ejecución directa) no se imprime nada con el valor.
    const direct = inScript(stub, 'make_secret app-key "$VALOR"', { VALOR: VALUE, GITHUB_ACTIONS: 'true' })
    expect(direct.stdout + direct.stderr).not.toContain(VALUE)
  })

  it('un valor de menos de 16 caracteres se rechaza antes de crear nada', () => {
    const stub = makeStub()
    const r = inScript(stub, 'make_secret app-key corto')
    expect(r.status).toBe(1)
    expect(r.stderr).toContain('menos de 16 caracteres')
    expect(loggedCommands(stub).some((c) => c.startsWith('secret create'))).toBe(false)
  })

  it('los valores generados son aleatorios, de 16 o más caracteres, y la clave de la aplicación lleva el prefijo base64:', () => {
    const stub = makeStub()
    const r = inScript(stub, 'a="$(gen_hex)"; b="$(gen_hex)"; k="$(gen_app_key)"; printf "%s %s %s" "${#a}" "$([ "$a" != "$b" ] && echo distintos)" "$k"')
    expect(r.status, r.stderr).toBe(0)
    const [length, distinct, key] = r.stdout.split(' ')
    expect(Number(length)).toBeGreaterThanOrEqual(16)
    expect(distinct).toBe('distintos')
    expect(key).toMatch(/^base64:[A-Za-z0-9+/]{43}=$/)
  })

  it('la comprobación del registro detecta una fuga sin imprimir el valor, y falla en cerrado sin valores registrados', () => {
    const stub = makeStub()
    const patterns = join(stub.work, 'patrones')
    writeFileSync(patterns, `${VALUE}\n`)
    const log = join(stub.work, 'humo.log')
    writeFileSync(log, 'todo normal\nconexión ok\n')
    expect(inScript(stub, `verify_log_clean "${patterns}" "${log}"`).status).toBe(0)
    writeFileSync(log, `todo normal\nfallo con la contraseña ${VALUE} en la salida\n`)
    const leaked = inScript(stub, `verify_log_clean "${patterns}" "${log}"`)
    expect(leaked.status).toBe(1)
    expect(leaked.stdout + leaked.stderr).not.toContain(VALUE)
    writeFileSync(patterns, '')
    expect(inScript(stub, `verify_log_clean "${patterns}" "${log}"`).status).toBe(2)
  })
})

describe('REQ-CORE-952 · solo recursos horarios-smoke-: el borrado se niega a tocar lo ajeno', () => {
  it('smoke_destroy_* rechaza nombres fuera del prefijo sin llamar al runtime', () => {
    for (const fn of ['smoke_destroy_container', 'smoke_destroy_secret', 'smoke_destroy_volume', 'smoke_destroy_network']) {
      const stub = makeStub()
      for (const name of ['horarios-api', 'horarios-net', 'plataforma-educativa-db', 'horarios-smoke-', '']) {
        const r = inScript(stub, `${fn} "${name}"`)
        expect(r.status, `${fn} ${name}`).toBe(1)
        expect(r.stderr).toContain('solo gestiona recursos con prefijo horarios-smoke-')
      }
      expect(loggedCommands(stub)).toEqual([])
    }
  })

  it('smoke_destroy_* acepta los recursos del humo', () => {
    const stub = makeStub()
    const r = inScript(stub, 'smoke_destroy_container horarios-smoke-api\nsmoke_destroy_secret horarios-smoke-db-app\nsmoke_destroy_volume horarios-smoke-postgres-data\nsmoke_destroy_network horarios-smoke-net')
    expect(r.status, r.stderr).toBe(0)
    const commands = loggedCommands(stub)
    expect(commands).toContain('rm --force --ignore --time 10 horarios-smoke-api')
    expect(commands).toContain('secret rm horarios-smoke-db-app')
    expect(commands).toContain('volume rm --force horarios-smoke-postgres-data')
    expect(commands).toContain('network rm --force horarios-smoke-net')
  })

  it('smoke_cleanup solo borra lo prefijado aunque el runtime liste recursos ajenos, y nunca poda', () => {
    const stub = makeStub()
    const r = inScript(stub, 'smoke_cleanup', {
      STUB_PS: 'horarios-api\nhorarios-smoke-api\nplataforma-educativa-db\nhorarios-smoke-redis\n',
      STUB_SECRETS: 'horarios-db-app\nhorarios-smoke-app-key\n',
      STUB_VOLUMES: 'horarios-postgres-data\nhorarios-smoke-postgres-data\n',
    })
    expect(r.status, r.stderr).toBe(0)
    const removals = loggedCommands(stub).filter((c) => /^(rm|secret rm|volume rm|network rm) /.test(c))
    expect(removals.length).toBeGreaterThanOrEqual(5)
    for (const c of removals) expect(c.split(' ').pop(), c).toMatch(/^horarios-smoke-/)
    const all = loggedCommands(stub).join('\n')
    expect(all).not.toMatch(/prune|system reset/)
    for (const foreign of ['horarios-api', 'plataforma-educativa-db', 'horarios-db-app', 'horarios-postgres-data']) {
      expect(removals.some((c) => c.endsWith(` ${foreign}`)), foreign).toBe(false)
    }
  })

  it('smoke_name solo traduce nombres horarios-… y no duplica el prefijo', () => {
    const stub = makeStub()
    expect(inScript(stub, 'smoke_name horarios-api').stdout).toBe('horarios-smoke-api')
    expect(inScript(stub, 'smoke_name horarios-smoke-api').stdout).toBe('horarios-smoke-api')
    expect(inScript(stub, 'smoke_name otra-cosa').status).toBe(1)
  })
})

describe('REQ-CORE-956 · infra/lib/container-runtime.sh y su primer consumidor', () => {
  const useLib = (stub: Stub, code: string, env: Record<string, string> = {}) =>
    spawnSync('sh', ['-c', `. "${LIB_PATH}"\n${code}`], { encoding: 'utf8', env: { PATH: `${stub.bin}:/usr/bin:/bin`, ...env } })

  it('por omisión usa podman; CONTAINER_RUNTIME lo sustituye', () => {
    const stub = makeStub('podman')
    expect(useLib(stub, 'ctr version').status).toBe(0)
    expect(loggedCommands(stub)).toEqual(['version'])
    const other = makeStub('otro-runtime')
    const r = useLib(other, 'ctr ps --all', { CONTAINER_RUNTIME: 'otro-runtime' })
    expect(r.status, r.stderr).toBe(0)
    expect(loggedCommands(other)).toEqual(['ps --all'])
  })

  it('rechaza un CONTAINER_RUNTIME que no es un nombre de orden (se ejecuta como orden)', () => {
    const stub = makeStub()
    for (const bad of ['podman; echo pwned', '$(echo x)', 'a b', '']) {
      const r = spawnSync('sh', ['-c', `CONTAINER_RUNTIME='${bad}'; export CONTAINER_RUNTIME; . "${LIB_PATH}" || exit 1; ctr version; echo seguido`], {
        encoding: 'utf8',
        env: { PATH: `${stub.bin}:/usr/bin:/bin` },
      })
      if (bad === '') {
        // Vacío equivale a no fijarlo: usa podman.
        expect(r.status).toBe(0)
      } else {
        expect(r.status, bad).toBe(1)
        expect(r.stdout, bad).not.toContain('pwned')
        expect(r.stderr).toContain('no es un nombre de orden válido')
      }
    }
  })

  it('container_runtime_require falla con un mensaje claro si el runtime no está instalado', () => {
    const stub = makeStub('otro-runtime')
    const r = useLib(stub, 'container_runtime_require', { CONTAINER_RUNTIME: 'runtime-que-no-existe' })
    expect(r.status).toBe(1)
    expect(r.stderr).toContain('no se encuentra el runtime')
  })

  it('el guion del humo usa el runtime de CONTAINER_RUNTIME y no escribe «podman» a mano (sin podman en el PATH)', () => {
    const stub = makeStub('otro-runtime')
    const r = spawnSync('sh', ['-c', `. "${SCRIPT_PATH}"\nsmoke_destroy_container horarios-smoke-api\nsmoke_destroy_network horarios-smoke-net`], {
      encoding: 'utf8',
      env: { PATH: `${stub.bin}:/usr/bin:/bin`, HUMO_SOURCE_ONLY: '1', HOME: stub.work, CONTAINER_RUNTIME: 'otro-runtime' },
    })
    expect(r.status, r.stderr).toBe(0)
    expect(loggedCommands(stub)).toEqual(['rm --force --ignore --time 10 horarios-smoke-api', 'network rm --force horarios-smoke-net'])
  })

  it('«limpiar» sin runtime instalado falla con un mensaje claro', () => {
    const r = spawnSync('sh', [SCRIPT_PATH, 'limpiar'], { encoding: 'utf8', env: { PATH: '/usr/bin:/bin', CONTAINER_RUNTIME: 'runtime-que-no-existe' } })
    expect(r.status).toBe(1)
    expect(r.stderr).toContain('sin runtime de contenedores')
  })
})

// ---------------------------------------------------------------------------------------------------------------------------------
// Traducción de las unidades Quadlet: el humo sale de ellas, no de una copia (REQ-CORE-952; spec §6.3 y §6.4)
// ---------------------------------------------------------------------------------------------------------------------------------
const UNITS = ['api', 'worker', 'scheduler', 'web', 'entrada', 'migrate', 'roles-sync', 'postgres', 'redis'] as const
const unitPath = (name: string, dir = QUADLET) => join(dir, `horarios-${name}.container`)

/** argv de `podman run` que el humo saca de la unidad (sin ejecutar nada). */
function translate(unit: string, extra: string[] = [], env: Record<string, string> = {}): { status: number | null; stderr: string; argv: string[] } {
  const r = spawnSync(
    'sh',
    ['-c', 'line="$(sh "$SCRIPT" args "$@")" || exit 9\neval "set -- $line"\nfor a; do printf "%s\\n" "$a"; done', '_', unit, ...extra],
    { encoding: 'utf8', env: { PATH: '/usr/bin:/bin', SCRIPT: SCRIPT_PATH, ...env } },
  )
  return { status: r.status, stderr: r.stderr, argv: r.stdout.split('\n').filter((l, i, all) => l !== '' || i < all.length - 1) }
}
const flagValues = (argv: string[], flag: string): string[] => argv.flatMap((a, i) => (a === flag ? [argv[i + 1] ?? ''] : []))
const unitLines = (file: string, key: string): string[] => {
  const section = read(...file.slice(REPO.length + 1).split('/'))
    .split('\n')
    .filter((l) => !/^\s*(#|$)/.test(l))
  const start = section.indexOf('[Container]')
  const end = section.findIndex((l, i) => i > start && l.startsWith('['))
  return section.slice(start + 1, end === -1 ? undefined : end).filter((l) => l.startsWith(`${key}=`)).map((l) => l.slice(key.length + 1))
}

/** Matriz de secretos de la spec §6.4 (nombre corto tras horarios-smoke-). */
const MATRIX: Record<(typeof UNITS)[number], string[]> = {
  api: ['app-key', 'db-app', 'redis'],
  worker: ['app-key', 'db-app', 'redis'],
  scheduler: ['app-key', 'db-app', 'db-platform', 'redis'],
  web: [],
  entrada: [],
  migrate: ['app-key', 'db-owner'],
  'roles-sync': ['app-key', 'db-owner', 'db-platform'],
  postgres: ['db-superusuario', 'db-owner', 'db-app', 'db-platform', 'db-resolver'],
  redis: ['redis'],
}

describe('REQ-CORE-952/947 · el humo traduce las unidades Quadlet reales', () => {
  for (const unit of UNITS) {
    it(`${unit}: variables, secretos, capacidades, tmpfs y salud salen de la unidad; todo con prefijo horarios-smoke-`, () => {
      const file = unitPath(unit)
      const t = translate(file)
      expect(t.status, t.stderr).toBe(0)
      const { argv } = t
      const image = argv.find((a) => /^(localhost\/|docker\.io\/)/.test(a)) ?? ''
      expect(image).not.toBe('')
      // Nombre, red y alias.
      expect(flagValues(argv, '--name')[0]).toMatch(/^horarios-smoke-/)
      expect(flagValues(argv, '--network')).toEqual(['horarios-smoke-net'])
      expect(flagValues(argv, '--network-alias')).toEqual([unitLines(file, 'ContainerName')[0]])
      // Lo declarado en la unidad aparece, idéntico.
      expect(flagValues(argv, '--env')).toEqual(unitLines(file, 'Environment'))
      expect(flagValues(argv, '--tmpfs')).toEqual(unitLines(file, 'Tmpfs'))
      expect(flagValues(argv, '--cap-add')).toEqual(unitLines(file, 'AddCapability').flatMap((l) => l.split(' ')))
      expect(flagValues(argv, '--cap-drop')).toEqual(unitLines(file, 'DropCapability'))
      expect(flagValues(argv, '--cap-drop')).toEqual(['ALL'])
      expect(flagValues(argv, '--security-opt')).toEqual(['no-new-privileges'])
      expect(flagValues(argv, '--health-cmd')).toEqual(unitLines(file, 'HealthCmd'))
      expect(flagValues(argv, '--user')).toEqual(unitLines(file, 'User'))
      // Secretos: exactamente los de la matriz, con prefijo, y los de la unidad (nada de más ni de menos).
      const secrets = flagValues(argv, '--secret').map((s) => s.split(',')[0]?.replace('horarios-smoke-', ''))
      expect(secrets).toEqual(MATRIX[unit])
      expect(flagValues(argv, '--secret')).toHaveLength(unitLines(file, 'Secret').length)
      for (const s of flagValues(argv, '--secret')) expect(s).toMatch(/^horarios-smoke-/)
      // Volúmenes con nombre con prefijo; las rutas, absolutas del repositorio.
      for (const v of flagValues(argv, '--volume')) {
        const source = v.split(':')[0] ?? ''
        expect(source.startsWith('horarios-smoke-') || source.startsWith(REPO), v).toBe(true)
      }
      // Imágenes de la aplicación: las construidas en el job; el resto, por digest de la unidad.
      if (unit === 'api' || unit === 'worker' || unit === 'scheduler' || unit === 'migrate' || unit === 'roles-sync') expect(image).toBe('localhost/horarios-smoke-api:humo')
      if (unit === 'web') expect(image).toBe('localhost/horarios-smoke-web:humo')
      if (image.startsWith('docker.io/')) expect(image).toMatch(/@sha256:[0-9a-f]{64}$/)
      // Orden de «podman run»: la imagen, y detrás solo la orden de la unidad.
      const exec = unitLines(file, 'Exec')[0]
      const afterImage = argv.slice(argv.indexOf(image) + 1)
      expect(afterImage).toEqual(exec === undefined ? [] : exec.split(' '))
    })
  }

  it('REQ-CORE-947 · «nunca»: la API y el worker no reciben owner, platform ni resolver; el planificador solo platform; owner solo en migrate y roles-sync', () => {
    for (const unit of UNITS) {
      const names = MATRIX[unit]
      const privileged = ['db-owner', 'db-platform', 'db-resolver']
      if (unit === 'api' || unit === 'worker') expect(names.some((n) => privileged.includes(n))).toBe(false)
      if (unit === 'scheduler') expect(names.filter((n) => privileged.includes(n))).toEqual(['db-platform'])
    }
    // Y lo que dice la traducción real (no la constante de arriba).
    for (const unit of ['api', 'worker'] as const) {
      const joined = translate(unitPath(unit)).argv.join(' ')
      for (const forbidden of ['db-owner', 'db-platform', 'db-resolver']) expect(joined).not.toContain(`horarios-smoke-${forbidden}`)
    }
  })

  it('las opciones extra (p. ej. el puerto del punto de entrada o una guarda en rojo) van antes de la imagen', () => {
    const t = translate(unitPath('entrada'), ['-p', '127.0.0.1:18080:8080'])
    expect(t.status, t.stderr).toBe(0)
    const image = t.argv.findIndex((a) => a.startsWith('docker.io/library/traefik'))
    expect(t.argv.indexOf('-p')).toBeGreaterThan(-1)
    expect(t.argv.indexOf('-p')).toBeLessThan(image)
    expect(t.argv[t.argv.indexOf('-p') + 1]).toBe('127.0.0.1:18080:8080')
  })

  it('con sufijo (instancia de una guarda en rojo) la copia no usa el alias de red de la real', () => {
    const stub = makeStub()
    const r = inScript(stub, `UNIT_NAME_SUFFIX=-sabotaje\nunit_args "${unitPath('api')}"`)
    expect(r.status, r.stderr).toBe(0)
    expect(r.stdout).toContain("--name 'horarios-smoke-api-sabotaje'")
    expect(r.stdout).not.toContain('--network-alias')
  })

  it('el humo SIGUE a la unidad: una capacidad, un secreto o un tmpfs añadidos a la unidad aparecen en «podman run» sin tocar el guion', () => {
    const dir = tmp()
    cpSync(QUADLET, dir, { recursive: true, filter: (src) => !src.includes(join(QUADLET, 'lint')) })
    const worker = unitPath('worker', dir)
    writeFileSync(
      worker,
      readFileSync(worker, 'utf8').replace(
        /^NoNewPrivileges=true$/m,
        'NoNewPrivileges=true\nAddCapability=SYS_ADMIN\nSecret=horarios-db-owner,type=env,target=DB_OWNER_PASSWORD\nTmpfs=/tmp:rw',
      ),
    )
    const t = translate(worker)
    expect(t.status, t.stderr).toBe(0)
    expect(flagValues(t.argv, '--cap-add')).toEqual(['SYS_ADMIN'])
    expect(flagValues(t.argv, '--secret')).toContain('horarios-smoke-db-owner,type=env,target=DB_OWNER_PASSWORD')
    expect(flagValues(t.argv, '--tmpfs')).toContain('/tmp:rw')
  })

  it('una clave de la unidad que el humo no sabe traducir lo rompe en cerrado (no se ignora en silencio)', () => {
    const dir = tmp()
    cpSync(QUADLET, dir, { recursive: true, filter: (src) => !src.includes(join(QUADLET, 'lint')) })
    const api = unitPath('api', dir)
    writeFileSync(api, readFileSync(api, 'utf8').replace(/^Notify=healthy$/m, 'Notify=healthy\nPidsLimit=100'))
    const t = translate(api)
    expect(t.status).toBe(9)
    expect(t.stderr).toContain('clave sin traducción')
    expect(t.stderr).toContain('PidsLimit')
  })

  it('sabotajes de la unidad que el humo rechaza: imagen sin digest, digest real en la imagen de la aplicación, red ajena, nombres sin prefijo, volúmenes con rutas del host, Exec con comillas', () => {
    const cases: Array<[string, string, RegExp, string]> = [
      ['redis', 'imagen sin digest', /^Image=.*$/m, 'Image=docker.io/library/redis:8-alpine'],
      ['api', 'digest real en la imagen de la aplicación', /@sha256:0{64}/, `@sha256:${'a'.repeat(64)}`],
      ['api', 'red ajena', /^Network=horarios-net$/m, 'Network=host'],
      ['api', 'ContainerName sin prefijo', /^ContainerName=horarios-api$/m, 'ContainerName=otra-api'],
      ['api', 'secreto sin prefijo', /^Secret=horarios-redis,/m, 'Secret=redis-ajeno,'],
      ['entrada', 'volumen con ruta del host', /^Volume=.*$/m, 'Volume=/run/podman/podman.sock:/var/run/docker.sock:Z'],
      ['postgres', 'volumen con nombre sin prefijo', /^Volume=horarios-postgres-data:/m, 'Volume=datos-ajenos:'],
      ['worker', 'Exec con comillas', /^Exec=.*$/m, 'Exec=sh -c "echo hola"'],
      ['api', 'EnvironmentFile ajeno', /^EnvironmentFile=.*$/m, 'EnvironmentFile=/etc/passwd'],
    ]
    for (const [unit, label, from, to] of cases) {
      const dir = tmp()
      cpSync(QUADLET, dir, { recursive: true, filter: (src) => !src.includes(join(QUADLET, 'lint')) })
      const file = unitPath(unit, dir)
      writeFileSync(file, sabotage(readFileSync(file, 'utf8'), from, to))
      const t = translate(file)
      expect(t.status, `${label}: debía fallar`).toBe(9)
      expect(t.stderr, label).toContain('humo-despliegue:')
    }
  })
})

describe('REQ-CORE-952 · el fichero de entorno del humo sale de la plantilla', () => {
  const makeEnv = (stub: Stub, quadletDir?: string) =>
    inScript(stub, `HUMO_ENV_FILE="${join(stub.work, 'aplicacion.env')}"\nmake_env_file`, quadletDir ? { HUMO_QUADLET_DIR: quadletDir } : {})

  it('contiene exactamente las variables de la plantilla, con APP_ENV=staging, y ninguna credencial', () => {
    const stub = makeStub()
    const r = makeEnv(stub)
    expect(r.status, r.stderr).toBe(0)
    const generated = readFileSync(join(stub.work, 'aplicacion.env'), 'utf8')
    const templateKeys = read('infra', 'quadlet', 'entorno', 'aplicacion.env.example')
      .split('\n')
      .flatMap((l) => l.match(/^([A-Z][A-Z0-9_]*)=/)?.[1] ?? [])
    expect(generated.split('\n').filter(Boolean).map((l) => l.split('=')[0])).toEqual(templateKeys)
    expect(generated).toContain('APP_ENV=staging')
    expect(generated).not.toMatch(/PASSWORD|DB_OWNER|DB_PLATFORM|DB_RESOLVER|DB_URL|APP_KEY/)
    expect(generated).toContain('example.com')
  })

  it('una variable nueva en la plantilla sin valor de humo lo rompe (divergencia)', () => {
    const dir = tmp()
    cpSync(QUADLET, dir, { recursive: true, filter: (src) => !src.includes(join(QUADLET, 'lint')) })
    const template = join(dir, 'entorno', 'aplicacion.env.example')
    writeFileSync(template, `${readFileSync(template, 'utf8')}NUEVA_VARIABLE=<valor>\n`)
    const r = makeEnv(makeStub(), dir)
    expect(r.status).toBe(1)
    expect(r.stderr).toContain('NUEVA_VARIABLE')
  })

  it('una credencial de rol en la plantilla (DB_OWNER_*) hace que se niegue a generar el entorno', () => {
    const dir = tmp()
    cpSync(QUADLET, dir, { recursive: true, filter: (src) => !src.includes(join(QUADLET, 'lint')) })
    const template = join(dir, 'entorno', 'aplicacion.env.example')
    writeFileSync(template, `${readFileSync(template, 'utf8')}DB_OWNER_PASSWORD=x\n`)
    const r = makeEnv(makeStub(), dir)
    expect(r.status).toBe(1)
  })
})

// ---------------------------------------------------------------------------------------------------------------------------------
// Flujo completo con un runtime de mentira: ejercita el control de flujo del guion (fases, esperas, variables, estados de salida, la
// comprobación final del registro) sin Podman. NO prueba que las imágenes arranquen: eso es el CI del PR. El runtime de mentira
// responde lo que el guion espera de un despliegue sano y registra cada orden; cada sabotaje cambia UNA respuesta.
// ---------------------------------------------------------------------------------------------------------------------------------
const FAKE_RUNTIME = String.raw`#!/bin/sh
state="\${FAKE_STATE:?}"
printf '%s\n' "$*" >> "$state/log"
cmd="\${1:-}"
[ "$#" -gt 0 ] && shift
case "$cmd" in
    --version) echo "podman version 5.0.0" ;;
    info) echo netavark ;;
    login) cat > /dev/null ;;
    logs)
        echo "linea de registro del contenedor"
        if [ -n "\${FAKE_LEAK:-}" ]; then cat "$state/secret.horarios-smoke-db-app"; echo; fi
        ;;
    secret)
        sub="\${1:-}"
        [ "$#" -gt 0 ] && shift
        case "$sub" in create) cat > "$state/secret.$1" ;; esac
        ;;
    inspect)
        case "$*" in
            *State.Status*)
                case "$*" in
                    *sabotaje*) if [ -n "\${FAKE_GUARD_RUNNING:-}" ]; then echo running; else echo exited; fi ;;
                    *) echo running ;;
                esac
                ;;
            *State.ExitCode*) echo 1 ;;
            *) echo "idfijo 2026-01-01T00:00:00Z" ;;
        esac
        ;;
    run)
        name=''
        prev=''
        : > "$state/env.tmp"
        for a in "$@"; do
            case "$prev" in
                --name) name="$a" ;;
                --env) printf '%s\n' "\${a%%=*}" >> "$state/env.tmp" ;;
                --env-file) sed -n 's/=.*//p' "$a" >> "$state/env.tmp" ;;
                --secret)
                    case "$a" in *type=env*) t="\${a#*target=}"; printf '%s\n' "\${t%%,*}" >> "$state/env.tmp" ;; esac
                    ;;
            esac
            prev="$a"
        done
        [ -z "$name" ] || cp "$state/env.tmp" "$state/env.$name"
        case "$*" in
            *APP_ENV=production*)
                echo '{"event":"deployment.postgres_version_too_low"}' >&2
                exit 1
                ;;
        esac
        echo "arrancado $name"
        ;;
    exec)
        interactive=''
        while [ "$#" -gt 0 ]; do
            case "$1" in
                -i) interactive=1; shift ;;
                --env) shift 2 ;;
                *) break ;;
            esac
        done
        name="$1"
        prog="$2"
        shift 2
        case "$prog" in
            pg_isready) exit 0 ;;
            psql)
                [ -z "$interactive" ] || cat > /dev/null
                sql=''
                while [ "$#" -gt 0 ]; do
                    if [ "$1" = -c ]; then sql="$2"; fi
                    shift
                done
                case "$sql" in
                    *pg_roles*) echo 4 ;;
                    *pg_database*) echo 0 ;;
                    *log_statement*) echo none ;;
                    *"from migrations"*) echo 7 ;;
                    *server_version_num*) echo "\${FAKE_VERSION:-190000}" ;;
                    *set_config*) echo 101; echo 1 ;;
                    *"from organizations"*) echo 0 ;;
                esac
                ;;
            sh)
                script="$2"
                case "$script" in
                    *environ*) cat "$state/env.$name" ;;
                    *CapBnd*) if [ "$name" = horarios-smoke-api ]; then printf 'CapBnd:\t0000000000000400\n'; else printf 'CapBnd:\t0000000000000000\n'; fi ;;
                    *NoNewPrivs*) printf 'NoNewPrivs:\t1\n' ;;
                    *mounts*) exit 0 ;;
                    *PGPASSWORD*)
                        read -r given
                        current="$(cat "$state/secret.horarios-smoke-db-app")"
                        if [ "$given" = "$current" ] || [ -n "\${FAKE_OLD_PASSWORD_WORKS:-}" ]; then echo 1; else echo 'psql: error: FATAL:  password authentication failed for user "horarios_app"'; fi
                        ;;
                    *HORARIOS_OWNER_PASSWORD*) cat > /dev/null ;;
                esac
                ;;
        esac
        ;;
    *) ;;
esac
exit 0
`.replace(/\\\$/g, '$')

interface Fake {
  bin: string
  state: string
}

function makeFake(): Fake {
  const root = tmp()
  const bin = join(root, 'bin')
  const state = join(root, 'state')
  mkdirSync(bin)
  mkdirSync(state)
  writeFileSync(join(state, 'log'), '')
  const files: Record<string, string> = {
    podman: FAKE_RUNTIME,
    curl: `#!/bin/sh\ncase "$*" in *'%{http_code}'*) printf 200 ;; esac\nexit 0\n`,
    sleep: '#!/bin/sh\nexit 0\n',
    npx: `#!/bin/sh\nprintf 'npx %s\\n' "$*" >> "${join(state, 'log')}"\nexit 0\n`,
  }
  for (const [name, body] of Object.entries(files)) {
    writeFileSync(join(bin, name), body)
    chmodSync(join(bin, name), 0o755)
  }
  return { bin, state }
}

function runSmoke(fake: Fake, env: Record<string, string> = {}) {
  return spawnSync('sh', [SCRIPT_PATH, 'run'], {
    encoding: 'utf8',
    timeout: 120_000,
    env: {
      PATH: `${fake.bin}:/usr/bin:/bin`,
      HOME: fake.state,
      FAKE_STATE: fake.state,
      GITHUB_REPOSITORY_OWNER: 'Propietario-Ejemplo',
      HUMO_GHCR_TOKEN: 'token-sintetico-de-prueba-0123456789',
      HUMO_COMMIT_BASE: 'HEAD',
      HUMO_PORT: '18099',
      ...env,
    },
  })
}
const fakeLog = (fake: Fake): string => readFileSync(join(fake.state, 'log'), 'utf8')

describe('REQ-CORE-952/953/954 · flujo completo del humo con un runtime de mentira', () => {
  it('con un despliegue sano termina en 0, recorre todas las fases en orden y comprueba que ningún valor aparece en el registro', () => {
    const fake = makeFake()
    const r = runSmoke(fake)
    expect(r.status, r.stdout + r.stderr).toBe(0)
    expect(r.stdout).toContain('Humo de despliegue completo. Reversión: VERIFICADA.')
    expect(r.stdout).toContain('Comprobación del registro: ningún valor de secreto aparece en la salida del humo.')
    expect(r.stdout).toContain('rotación verificada')
    const log = fakeLog(fake)
    const order = [
      'network create horarios-smoke-net',
      'run --detach --replace --name horarios-smoke-postgres',
      'run --replace --name horarios-smoke-migrate',
      'run --replace --name horarios-smoke-roles-sync',
      'run --detach --replace --name horarios-smoke-api ',
      'run --detach --replace --name horarios-smoke-entrada',
      'run --detach --replace --name horarios-smoke-api-sabotaje',
      'secret create horarios-smoke-db-app -',
      'pull --quiet ghcr.io/propietario-ejemplo/gestor-horarios-api:sha-',
    ]
    let from = 0
    for (const fragment of order) {
      const at = log.indexOf(fragment, from)
      expect(at, `«${fragment}» debía aparecer, en este orden`).toBeGreaterThanOrEqual(from)
      from = at
    }
    // Playwright: base, tras reiniciar la API, tras reiniciar PostgreSQL, tras rotar y tras la reversión (5 veces).
    expect((log.match(/^npx --no-install playwright test --project=humo$/gm) ?? []).length).toBe(5)
    // La rotación solo reinicia api, worker y planificador: el postgres de la rotación no se recrea después del reinicio de PostgreSQL.
    expect(log).toContain('run --detach --replace --name horarios-smoke-scheduler')
    // Todo borrado apunta a recursos horarios-smoke-; nunca una orden masiva ni «compose».
    for (const line of log.split('\n').filter((l) => /^(rm|secret rm|volume rm|network rm) /.test(l))) expect(line.split(' ').pop()).toMatch(/^horarios-smoke-/)
    expect(log).not.toMatch(/compose|prune|system reset/)
    // Ningún valor de secreto en las órdenes: los valores solo existen en los ficheros que el runtime de mentira recibió por entrada estándar.
    for (const name of ['horarios-smoke-app-key', 'horarios-smoke-db-app', 'horarios-smoke-db-owner', 'horarios-smoke-redis']) {
      const value = readFileSync(join(fake.state, `secret.${name}`), 'utf8')
      expect(value.length).toBeGreaterThanOrEqual(16)
      expect(log, name).not.toContain(value)
      expect(r.stdout + r.stderr, name).not.toContain(value)
    }
  })

  it('REQ-CORE-947 · el entorno de cada proceso es el de la unidad: la API no recibe DB_OWNER_*; el planificador, solo platform', () => {
    const fake = makeFake()
    expect(runSmoke(fake).status).toBe(0)
    const env = (name: string) => readFileSync(join(fake.state, `env.horarios-smoke-${name}`), 'utf8').split('\n').filter(Boolean)
    for (const forbidden of ['DB_OWNER_PASSWORD', 'DB_PLATFORM_PASSWORD', 'DB_RESOLVER_PASSWORD']) {
      expect(env('api')).not.toContain(forbidden)
      expect(env('worker')).not.toContain(forbidden)
    }
    expect(env('scheduler')).toContain('DB_PLATFORM_PASSWORD')
    expect(env('scheduler')).not.toContain('DB_OWNER_PASSWORD')
    expect(env('api')).toEqual(expect.arrayContaining(['APP_KEY', 'DB_PASSWORD', 'REDIS_PASSWORD']))
  })

  it('REQ-CORE-947 · una unidad de la API con un secreto de más pone el humo en rojo (la comprobación «nunca» no es vacía)', () => {
    const dir = tmp()
    cpSync(QUADLET, dir, { recursive: true, filter: (src) => !src.includes(join(QUADLET, 'lint')) })
    const api = unitPath('api', dir)
    writeFileSync(api, sabotage(readFileSync(api, 'utf8'), /^Secret=horarios-redis,.*$/m, '$&\nSecret=horarios-db-owner,type=env,target=DB_OWNER_PASSWORD'))
    const fake = makeFake()
    const r = runSmoke(fake, { HUMO_QUADLET_DIR: dir })
    expect(r.status).toBe(1)
    expect(r.stdout + r.stderr).toContain('NO debe recibir DB_OWNER_PASSWORD')
  })

  it('REQ-CORE-953 · sin imagen API previa (sin token) falla en cerrado, y solo HUMO_PRIMERA_VERSION=1 lo admite diciendo SIN VERIFICAR', () => {
    const closed = runSmoke(makeFake(), { HUMO_GHCR_TOKEN: '' })
    expect(closed.status).toBe(1)
    expect(closed.stdout + closed.stderr).toContain('REQ-CORE-953')
    expect(closed.stdout + closed.stderr).toContain('falla en cerrado')
    const open = runSmoke(makeFake(), { HUMO_GHCR_TOKEN: '', HUMO_PRIMERA_VERSION: '1' })
    expect(open.status, open.stdout + open.stderr).toBe(0)
    expect(open.stdout).toContain('SIN VERIFICAR')
    expect(open.stdout).toContain('Reversión: SIN VERIFICAR')
    // Cualquier otro valor de la variable no cuenta como «explícito».
    const other = runSmoke(makeFake(), { HUMO_GHCR_TOKEN: '', HUMO_PRIMERA_VERSION: 'true' })
    expect(other.status).toBe(1)
  })

  it('REQ-CORE-954 · un valor de secreto que aparece en el registro (fuga) hace fallar el humo sin imprimirlo', () => {
    const fake = makeFake()
    const r = runSmoke(fake, { FAKE_LEAK: '1' })
    expect(r.status).toBe(1)
    expect(r.stdout + r.stderr).toContain('FUGA')
    const leaked = readFileSync(join(fake.state, 'secret.horarios-smoke-db-app'), 'utf8')
    // El único lugar donde aparece es la fuga que el sabotaje provocó (la salida del contenedor); el mensaje del guion no lo repite.
    expect(r.stderr).not.toContain(leaked)
  })

  it('REQ-CORE-931/932 · si el contenedor con configuración insegura no se detiene, el humo falla', () => {
    const r = runSmoke(makeFake(), { FAKE_GUARD_RUNNING: '1' })
    expect(r.status).toBe(1)
    expect(r.stdout + r.stderr).toContain('siguió en marcha con una configuración insegura')
  })

  it('REQ-CORE-954 · si la contraseña antigua sigue autenticando tras rotar, el humo falla', () => {
    const r = runSmoke(makeFake(), { FAKE_OLD_PASSWORD_WORKS: '1' })
    expect(r.status).toBe(1)
    expect(r.stdout + r.stderr).toContain('contraseña antigua')
  })

  it('REQ-CORE-933 · con PostgreSQL 19.1 o posterior, migrate en production debe pasar; con 19.0 debe fallar por la versión', () => {
    // El runtime de mentira hace fallar siempre migrate en production: con 19.1 el humo lo detecta como incoherencia.
    const r = runSmoke(makeFake(), { FAKE_VERSION: '190001' })
    expect(r.status).toBe(1)
    expect(r.stdout + r.stderr).toContain('APP_ENV=production sobre PostgreSQL >= 19.1 falló')
  })

  it('REQ-CORE-952 · sin imágenes o con un runtime sin red netavark, el humo se niega antes de crear nada', () => {
    const fake = makeFake()
    writeFileSync(join(fake.bin, 'podman'), FAKE_RUNTIME.replace('echo netavark', 'echo cni'))
    const r = runSmoke(fake)
    expect(r.status).toBe(1)
    expect(r.stdout + r.stderr).toContain('netavark')
    expect(fakeLog(fake)).not.toContain('network create')
  })
})
