// El control positivo completo (`quadlet-lint.sh control`, ~150 sabotajes, ~2,5 min) corre en el job «Quadlet (validación)» de
// quadlet-lint.yml; aquí van los sabotajes por regla, de forma independiente, para que el job requerido de la web los vea.
// REQ-CORE-945 (inventario de unidades), REQ-CORE-946 (red y dependencias), REQ-CORE-947 (secretos por unidad), REQ-CORE-948
// (unidades de un solo uso), REQ-CORE-949 (consola de plataforma), REQ-CORE-950 (PostgreSQL y Redis) y REQ-CORE-951 (`quadlet-lint`
// en CI); spec 0.12 §6.3, §6.4 y §9; INV-015. Ejecutan el guion POSIX `infra/quadlet/lint/quadlet-lint.sh` sobre las unidades
// reales y sobre copias saboteadas: cada regla tiene su sabotaje que la pone en rojo con su identificador.
//
// QUEDA PARA CI Y PARA EL PRIMER PUNTO CON PODMAN, que estas pruebas NO sustituyen:
//   - REQ-CORE-951 / Q10: que el generador de Quadlet de Podman acepte las unidades y rechace una clave desconocida
//     (`quadlet-lint.sh generate` y `generator-control`, job «Quadlet (validación)» de quadlet-lint.yml). Aquí solo se prueba la
//     tubería con un generador sustituto.
//   - REQ-CORE-948/949: que la unidad de un solo uso migre de verdad y que la consola ejecute su lista (humo, entrega 5).
import { spawnSync } from 'node:child_process'
import { chmodSync, cpSync, existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { afterEach, describe, expect, it, vi } from 'vitest'
// @ts-expect-error script .mjs sin tipos
import { parseYaml } from './mini-yaml.mjs'

const REPO = join(dirname(fileURLToPath(import.meta.url)), '..', '..', '..')
const QUADLET = join(REPO, 'infra', 'quadlet')
const LINT = join(QUADLET, 'lint', 'quadlet-lint.sh')
const ZERO = '0'.repeat(64)

// Cada comprobación del guion tarda ~1 s y varias pruebas encadenan sabotajes: el límite por defecto (5 s) no basta.
vi.setConfig({ testTimeout: 180_000 })

const dirs: string[] = []
afterEach(() => {
  for (const d of dirs.splice(0)) rmSync(d, { recursive: true, force: true })
})

const run = (args: string[], env: Record<string, string> = {}) =>
  spawnSync('sh', [LINT, ...args], { encoding: 'utf8', env: { ...process.env, ...env }, timeout: 120_000 })

/** Copia de las unidades reales (sin el propio guion) para sabotearla. */
function copy(): string {
  const dir = mkdtempSync(join(tmpdir(), 'quadlet-'))
  dirs.push(dir)
  cpSync(QUADLET, dir, { recursive: true, filter: (src) => !src.includes(`${join(QUADLET, 'lint')}`) })
  return dir
}

function edit(dir: string, file: string, fn: (text: string) => string) {
  const path = join(dir, file)
  const before = readFileSync(path, 'utf8')
  const after = fn(before)
  expect(after, `el sabotaje de ${file} no cambió nada`).not.toBe(before)
  writeFileSync(path, after)
}

const addAfter = (re: RegExp, line: string) => (text: string) => text.replace(re, (m) => `${m}\n${line}`)
const redOn = (dir: string, rule: string, args: string[] = ['check', dir]) => {
  const r = run(args)
  expect(r.status, r.stdout + r.stderr).toBe(1)
  expect(r.stderr).toContain(`[${rule}]`)
}

describe('el estado real de infra/quadlet cumple (REQ-CORE-945 a 951)', () => {
  it('REQ-CORE-945 · check sobre las unidades reales pasa y existe cada unidad del inventario', () => {
    const r = run(['check'])
    expect(r.status, r.stderr).toBe(0)
    for (const unit of ['postgres', 'redis', 'api', 'worker', 'scheduler', 'web', 'migrate', 'roles-sync', 'entrada']) {
      expect(existsSync(join(QUADLET, `horarios-${unit}.container`)), unit).toBe(true)
    }
  })

  it('REQ-CORE-946 · con --release el marcador de digest y <propietario> se rechazan (el repositorio los lleva a propósito)', () => {
    const r = run(['check', '--release'])
    expect(r.status).toBe(1)
    expect(r.stderr).toContain('[Q6]')
    expect(r.stderr).toContain('marcador de digest')
  })

  it('REQ-CORE-945 · una unidad ausente pone el inventario en rojo', () => {
    const dir = copy()
    rmSync(join(dir, 'horarios-worker.container'))
    redOn(dir, 'INV')
  })
})

describe('Q1 a Q9 · un sabotaje por regla (REQ-CORE-946 y 947)', () => {
  it('REQ-CORE-946 · Q1: Requires= o BindsTo= hacia otro servicio, o faltar After=/Wants=', () => {
    let dir = copy()
    edit(dir, 'horarios-api.container', addAfter(/^Wants=.*$/m, 'Requires=horarios-postgres.service'))
    redOn(dir, 'Q1')
    dir = copy()
    edit(dir, 'horarios-worker.container', addAfter(/^Wants=.*$/m, 'BindsTo=horarios-redis.service'))
    redOn(dir, 'Q1')
    dir = copy()
    edit(dir, 'horarios-api.container', (t) => t.replace(/^After=.*\n/m, ''))
    redOn(dir, 'Q1')
  })

  it('REQ-CORE-946 · Q2: ninguna IP literal (IPv4 ni IPv6) en unidades, plantillas ni Traefik', () => {
    let dir = copy()
    edit(dir, 'horarios-api.container', addAfter(/^Image=.*$/m, 'Environment=EXTRA=10.89.20.5'))
    redOn(dir, 'Q2')
    dir = copy()
    edit(dir, 'horarios-api.container', addAfter(/^Image=.*$/m, 'Environment=EXTRA=127.0.0.1'))
    redOn(dir, 'Q2')
    dir = copy()
    edit(dir, 'entorno/aplicacion.env.example', (t) => `${t}APP_EXTRA=<fe80::1>\n`)
    redOn(dir, 'Q2')
    dir = copy()
    edit(dir, 'traefik/dinamico.yml', (t) => t.replace('http://horarios-api:8000', 'http://[fe80::1]:8000'))
    redOn(dir, 'Q2')
  })

  it('REQ-CORE-946 · Q3: la red va por nombre; ninguna unidad la crea', () => {
    let dir = copy()
    edit(dir, 'horarios-api.container', (t) => t.replace('Network=horarios-net', 'Network=horarios-net.network'))
    redOn(dir, 'Q3')
    dir = copy()
    writeFileSync(join(dir, 'horarios-net.network'), '[Network]\n')
    redOn(dir, 'Q3')
  })

  it('REQ-CORE-946 · Q4: un servicio de larga vida sin chequeo de salud', () => {
    const dir = copy()
    edit(dir, 'horarios-web.container', (t) => t.replace(/^HealthCmd=.*\n/m, ''))
    redOn(dir, 'Q4')
  })

  it('REQ-CORE-946 · Q5: volumen sin :Z, socket de Podman, modo privilegiado y Traefik con proveedor de socket', () => {
    let dir = copy()
    edit(dir, 'horarios-postgres.container', (t) => t.replace('/var/lib/postgresql:Z', '/var/lib/postgresql'))
    redOn(dir, 'Q5')
    dir = copy()
    edit(dir, 'horarios-entrada.container', addAfter(/^Volume=.*$/m, 'Volume=/run/podman/podman.sock:/var/run/docker.sock:Z'))
    redOn(dir, 'Q5')
    dir = copy()
    edit(dir, 'horarios-worker.container', addAfter(/^Image=.*$/m, 'Privileged=true'))
    redOn(dir, 'Q5')
    dir = copy()
    edit(dir, 'traefik/traefik.yml', addAfter(/^providers:$/m, '  docker: {}'))
    redOn(dir, 'T1')
    dir = copy()
    edit(dir, 'traefik/traefik.yml', addAfter(/^providers:$/m, '  endpoint: unix:///run/podman/podman.sock'))
    redOn(dir, 'T1')
  })

  it('REQ-CORE-939 · Q6: imagen sin digest, :latest, marcador en un servicio y AutoUpdate=', () => {
    let dir = copy()
    edit(dir, 'horarios-redis.container', (t) => t.replace(/@sha256:[0-9a-f]{64}$/m, ''))
    redOn(dir, 'Q6')
    dir = copy()
    edit(dir, 'horarios-postgres.container', (t) => t.replace('postgres:19.0@', 'postgres:latest@'))
    redOn(dir, 'Q6')
    dir = copy()
    edit(dir, 'horarios-postgres.container', (t) => t.replace(/@sha256:[0-9a-f]{64}$/m, `@sha256:${ZERO}`))
    redOn(dir, 'Q6')
    dir = copy()
    edit(dir, 'horarios-api.container', addAfter(/^Image=.*$/m, 'AutoUpdate=registry'))
    redOn(dir, 'Q6')
  })

  it('REQ-CORE-947 · Q7: la API no recibe owner, el worker no recibe platform, el planificador no recibe resolver, ni un secreto de más', () => {
    const cases: [string, RegExp, string][] = [
      ['horarios-api.container', /^Secret=horarios-app-key.*$/m, 'Secret=horarios-db-owner,type=env,target=DB_OWNER_PASSWORD'],
      ['horarios-worker.container', /^Secret=horarios-app-key.*$/m, 'Secret=horarios-db-platform,type=env,target=DB_PLATFORM_PASSWORD'],
      ['horarios-scheduler.container', /^Secret=horarios-app-key.*$/m, 'Secret=horarios-db-resolver,type=env,target=DB_RESOLVER_PASSWORD'],
      ['horarios-migrate.container', /^Secret=horarios-app-key.*$/m, 'Secret=horarios-db-app,type=env,target=DB_PASSWORD'],
    ]
    for (const [file, re, line] of cases) {
      const dir = copy()
      edit(dir, file, addAfter(re, line))
      redOn(dir, 'Q7')
    }
  })

  it('REQ-CORE-947 · Q7: un secreto que falta, con destino cambiado, el usuario privilegiado en el entorno o DB_URL', () => {
    let dir = copy()
    edit(dir, 'horarios-api.container', (t) => t.replace(/^Secret=horarios-redis.*\n/m, ''))
    redOn(dir, 'Q7')
    dir = copy()
    edit(dir, 'horarios-api.container', (t) => t.replace('target=DB_PASSWORD', 'target=DB_OWNER_PASSWORD'))
    redOn(dir, 'Q7')
    dir = copy()
    edit(dir, 'horarios-worker.container', addAfter(/^Image=.*$/m, 'Environment=DB_PLATFORM_USERNAME=horarios_platform'))
    redOn(dir, 'Q7')
    dir = copy()
    edit(dir, 'horarios-api.container', addAfter(/^Image=.*$/m, 'Environment=DB_URL=sintetico'))
    redOn(dir, 'Q7')
    dir = copy()
    writeFileSync(join(dir, 'horarios-extra.container'), readFileSync(join(dir, 'horarios-web.container'), 'utf8'))
    redOn(dir, 'Q7')
  })

  it('REQ-CORE-947 · Q8: ningún valor secreto en una unidad ni en una plantilla (solo marcadores)', () => {
    let dir = copy()
    edit(dir, 'horarios-api.container', addAfter(/^Image=.*$/m, 'Environment=DB_PASSWORD=sintetico-no-real'))
    redOn(dir, 'Q8')
    dir = copy()
    edit(dir, 'entorno/aplicacion.env.example', (t) => `${t}APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=\n`)
    redOn(dir, 'Q8')
    dir = copy()
    edit(dir, 'entorno/aplicacion.env.example', (t) => t.replace(/^APP_NAME=.*$/m, 'APP_NAME=Nombre real'))
    redOn(dir, 'Q8')
  })

  it('REQ-CORE-946 · Q9: «compose down» en un guion', () => {
    const dir = copy()
    edit(dir, 'horarios-consola.sh', addAfter(/^set -eu$/m, 'podman compose down'))
    redOn(dir, 'Q9')
  })
})

describe('endurecimiento, PostgreSQL, Redis y cachés (OPEN-12-15 A; REQ-CORE-934 y 950; issue #28)', () => {
  it('H1 · sin no-new-privileges, sin capacidades retiradas o con una capacidad de más', () => {
    let dir = copy()
    edit(dir, 'horarios-web.container', (t) => t.replace(/^NoNewPrivileges=.*\n/m, ''))
    redOn(dir, 'H1')
    dir = copy()
    edit(dir, 'horarios-worker.container', (t) => t.replace(/^DropCapability=.*\n/m, ''))
    redOn(dir, 'H1')
    dir = copy()
    edit(dir, 'horarios-worker.container', addAfter(/^DropCapability=.*$/m, 'AddCapability=SYS_ADMIN'))
    redOn(dir, 'H1')
  })

  it('REQ-CORE-931 · S1: sslmode prefer, APP_DEBUG verdadero y caché en base de datos en una unidad de la API', () => {
    let dir = copy()
    edit(dir, 'horarios-worker.container', (t) => t.replace('DB_SSLMODE=require', 'DB_SSLMODE=prefer'))
    redOn(dir, 'S1')
    dir = copy()
    edit(dir, 'horarios-api.container', (t) => t.replace('APP_DEBUG=false', 'APP_DEBUG=true'))
    redOn(dir, 'S1')
    dir = copy()
    edit(dir, 'horarios-scheduler.container', (t) => t.replace('CACHE_STORE=redis', 'CACHE_STORE=database'))
    redOn(dir, 'S1')
  })

  it('REQ-CORE-950 · P1: sin HORARIOS_DATABASES, con horarios_test, con log_statement=all, sin TLS, o PostgreSQL y Redis publicados', () => {
    const cases: [string, (t: string) => string][] = [
      ['horarios-postgres.container', (t) => t.replace(/^Environment=HORARIOS_DATABASES=.*\n/m, '')],
      ['horarios-postgres.container', (t) => t.replace('HORARIOS_DATABASES=horarios', 'HORARIOS_DATABASES=horarios horarios_test')],
      ['horarios-postgres.container', (t) => t.replace('-c log_statement=none', '-c log_statement=all')],
      ['horarios-postgres.container', (t) => t.replace(' -c ssl=on', '')],
      ['horarios-postgres.container', addAfter(/^Image=.*$/m, 'PublishPort=5432:5432')],
      ['horarios-redis.container', addAfter(/^Image=.*$/m, 'PublishPort=6379:6379')],
      ['redis/horarios-redis.sh', (t) => t.replace(/^requirepass .*$/m, 'protected-mode no')],
    ]
    for (const [file, fn] of cases) {
      const dir = copy()
      edit(dir, file, fn)
      redOn(dir, 'P1')
    }
  })

  it('REQ-CORE-934 · C1: las cachés de optimize no son persistentes (sin tmpfs o con volumen)', () => {
    let dir = copy()
    edit(dir, 'horarios-migrate.container', (t) => t.replace(/^Tmpfs=.*\n/m, ''))
    redOn(dir, 'C1')
    dir = copy()
    edit(dir, 'horarios-api.container', addAfter(/^Image=.*$/m, 'Volume=horarios-cache:/var/www/html/bootstrap/cache:Z'))
    redOn(dir, 'C1')
  })

  it('REQ-CORE-937 · T1 y W1: Traefik enruta /api por nombre y la web no conoce la API', () => {
    let dir = copy()
    edit(dir, 'traefik/dinamico.yml', (t) => t.replace('PathPrefix(`/api/`)', 'PathPrefix(`/otra/`)'))
    redOn(dir, 'T1')
    dir = copy()
    edit(dir, 'horarios-web.container', addAfter(/^Description=.*$/m, 'Wants=horarios-api.service'))
    redOn(dir, 'W1')
  })

  it('REQ-CORE-948 · las unidades de un solo uso no reinician y la orden no lleva shell (la guarda clasifica por la orden)', () => {
    for (const file of ['horarios-migrate.container', 'horarios-roles-sync.container']) {
      const text = readFileSync(join(QUADLET, file), 'utf8')
      expect(text, file).toMatch(/^Type=oneshot$/m)
      expect(text, file).not.toMatch(/^Restart=/m)
      expect(text, file).toMatch(/^Exec=php artisan /m)
      expect(text, file).not.toMatch(/^Exec=.*(sh -c|&&|;)/m)
    }
    expect(readFileSync(join(QUADLET, 'horarios-migrate.container'), 'utf8')).toContain('Exec=php artisan migrate --database=pgsql_owner --force')
    expect(readFileSync(join(QUADLET, 'horarios-roles-sync.container'), 'utf8')).toContain('Exec=php artisan roles:sync-templates')
  })
})

describe('revisión de seguridad: volúmenes, consola, entorno y PostgreSQL (REQ-CORE-947, 949 y 950; INV-008)', () => {
  const sub = (from: string | RegExp, to: string) => (t: string) => t.replace(from, to)
  /** Sustituye solo dentro de la línea Exec= (los comentarios de las unidades repiten esas cadenas). */
  const inExec = (from: string, to: string) => (t: string) => t.replace(/^Exec=.*$/m, (line) => line.replace(from, to))
  const each = (cases: [string, (t: string) => string][], rule: string) => {
    for (const [file, fn] of cases) {
      const dir = copy()
      edit(dir, file, fn)
      redOn(dir, rule)
    }
  }

  it('REQ-CORE-946 · M1 Q5: solo volúmenes «horarios-*» y rutas «./…»; nada que empiece por «/» o «%»', () => {
    const volumes = ['/run:/r:Z', '/var/run:/r:Z', '%t/podman:/p:Z', '/:/h:Z', './../x:/x:Z', 'otro-volumen:/x:Z']
    each(volumes.map((v): [string, (t: string) => string] => ['horarios-web.container', addAfter(/^Image=.*$/m, `Volume=${v}`)]), 'Q5')
  })

  it('REQ-CORE-949 · M2 Q5/H1: la consola solo admite las opciones de podman run que usa (lista blanca)', () => {
    const consoleFile = 'horarios-consola.sh'
    each(
      [
        [consoleFile, sub('--cap-drop ALL', '--cap-drop ALL --cap-add ALL')],
        [consoleFile, addAfter(/--network horarios-net/, '    --pid=host \\')],
        [consoleFile, addAfter(/--network horarios-net/, '    --ipc=host \\')],
        [consoleFile, addAfter(/--network horarios-net/, '    --device /dev/kmsg \\')],
        [consoleFile, addAfter(/--network horarios-net/, '    --user 0 \\')],
        [consoleFile, addAfter(/--network horarios-net/, '    -v/run:/r \\')],
        [consoleFile, sub('php artisan "$command" "$@"', 'sh -c "$command"')],
      ],
      'Q5',
    )
    each([[consoleFile, sub('--security-opt no-new-privileges', '--security-opt no-new-privileges --security-opt seccomp=unconfined')]], 'H1')
    each([[consoleFile, sub('--network horarios-net', '--network=host')]], 'Q3')
  })

  it('REQ-CORE-949 · M2 Q7: --secret con «=», dos en una línea, tipo o destino cambiados', () => {
    const consoleFile = 'horarios-consola.sh'
    each(
      [
        [consoleFile, addAfter(/--secret horarios-app-key.*$/m, '    --secret=horarios-db-owner,type=env,target=FOO \\')],
        [consoleFile, sub('--secret horarios-app-key,type=env,target=APP_KEY', '--secret horarios-app-key,type=env,target=APP_KEY --secret=horarios-db-owner,type=env,target=DB_OWNER_PASSWORD')],
        [consoleFile, sub('horarios-db-resolver,type=env,', 'horarios-db-resolver,type=mount,')],
        [consoleFile, sub('target=DB_PLATFORM_PASSWORD', 'target=DB_PASSWORD')],
      ],
      'Q7',
    )
  })

  it('REQ-CORE-949 · M3 S1: la consola exige una sola aparición de cada valor fijo y un solo --env-file', () => {
    each(
      [
        ['horarios-consola.sh', sub('-e APP_DEBUG=false', '-e APP_DEBUG=false -e APP_DEBUG=true')],
        ['horarios-consola.sh', sub('--env-file "$env_file"', '--env-file "$env_file" --env-file /tmp/otro.env')],
      ],
      'S1',
    )
  })

  it('REQ-CORE-947 · M3: una sola aparición de cada valor fijo, un solo EnvironmentFile y varios pares por línea', () => {
    each(
      [
        ['horarios-api.container', addAfter(/^Environment=APP_DEBUG=false$/m, 'Environment=APP_DEBUG=true')],
        ['horarios-worker.container', sub(/^Environment=APP_DEBUG=false$/m, 'Environment=APP_DEBUG=false OTRA=1 APP_DEBUG=true')],
        ['horarios-scheduler.container', addAfter(/^Environment=DB_SSLMODE=require$/m, 'Environment=DB_SSLMODE=prefer')],
      ],
      'S1',
    )
    each(
      [
        ['horarios-api.container', addAfter(/^EnvironmentFile=.*$/m, 'EnvironmentFile=entorno/otro.env')],
        ['horarios-worker.container', sub(/^Environment=APP_DEBUG=false$/m, 'Environment=APP_DEBUG=false DB_PASSWORD=sintetico-no-real')],
      ],
      'Q8',
    )
  })

  it('REQ-CORE-947 · M4: la plantilla del entorno no puede traer credenciales de rol, DB_URL, PG* ni POSTGRES_*', () => {
    for (const key of ['DB_OWNER_PASSWORD', 'DB_PLATFORM_USERNAME', 'DB_RESOLVER_PASSWORD', 'DB_URL', 'PGPASSWORD', 'POSTGRES_PASSWORD']) {
      const dir = copy()
      edit(dir, 'entorno/aplicacion.env.example', (t) => `${t}${key}=<valor>\n`)
      redOn(dir, 'Q7')
    }
  })

  it('REQ-CORE-949 · M4: quitar la barrera del fichero de entorno de la consola, o dejarla sin salida, pone Q7 en rojo', () => {
    each([['horarios-consola.sh', sub('DB_UR[L]', 'DB_X')]], 'Q7')
    each([['horarios-consola.sh', sub(/^ {4}exit 1\n(?=fi\nimage=)/m, '    true\n')]], 'Q7')
  })

  it('REQ-CORE-950 · M5 P1 (INV-008): log_error_verbosity=terse, log_min_error_statement=panic y sin duración, ssl=off ni log_statement posterior', () => {
    const f = 'horarios-postgres.container'
    each(
      [
        [f, inExec(' -c log_error_verbosity=terse', '')],
        [f, inExec('-c log_min_error_statement=panic', '-c log_min_error_statement=panic -c log_error_verbosity=verbose')],
        [f, inExec(' -c log_min_error_statement=panic', '')],
        [f, inExec('log_min_error_statement=panic', 'log_min_error_statement=error')],
        [f, inExec('-c log_statement=none', '-c log_statement=none -c log_min_duration_statement=0')],
        [f, inExec('-c log_statement=none', '-c log_statement=none -c log_duration=on')],
        [f, inExec('-c log_statement=none', '-c log_statement=none -c ssl=off')],
        [f, inExec('-c log_statement=none', '-c log_statement=none -c log_statement=all')],
      ],
      'P1',
    )
  })

  it('REQ-CORE-946 · claves vetadas ampliadas, User= y Exec= fijos por unidad, secretos type=env', () => {
    each(
      [
        ['horarios-web.container', addAfter(/^Image=.*$/m, 'GlobalArgs=--log-level=debug')],
        ['horarios-web.container', addAfter(/^Image=.*$/m, 'SeccompProfile=unconfined')],
        ['horarios-web.container', addAfter(/^Image=.*$/m, 'Sysctl=net.ipv4.ip_forward=1')],
        ['horarios-web.container', addAfter(/^Image=.*$/m, 'Unmask=ALL')],
        ['horarios-web.container', addAfter(/^Image=.*$/m, 'ExecStartPre=/bin/true')],
        ['horarios-api.container', addAfter(/^Image=.*$/m, 'User=0')],
        ['horarios-redis.container', sub(/^User=redis$/m, 'User=root')],
        ['horarios-worker.container', inExec('queue:work', 'tinker')],
        ['horarios-scheduler.container', inExec('schedule:work', 'queue:work')],
        ['horarios-redis.container', inExec('horarios-redis.sh serve', 'horarios-redis.sh health')],
      ],
      'Q5',
    )
    each([['horarios-worker.container', sub('Secret=horarios-db-app,type=env', 'Secret=horarios-db-app,type=mount')]], 'Q7')
  })

  it('B · .gitignore ignora los ficheros de entorno instalados y no las plantillas', () => {
    const ignored = (path: string) => spawnSync('git', ['check-ignore', '-q', path], { cwd: REPO }).status
    expect(ignored('infra/quadlet/entorno/aplicacion.env')).toBe(0)
    expect(ignored('infra/quadlet/otro/dir/x.env')).toBe(0)
    expect(ignored('infra/quadlet/entorno/aplicacion.env.example')).toBe(1)
  })
})

describe('Q10 · el generador de Quadlet (REQ-CORE-951)', () => {
  const stub = (body: string) => {
    const dir = mkdtempSync(join(tmpdir(), 'gen-'))
    dirs.push(dir)
    const path = join(dir, 'generador.sh')
    writeFileSync(path, `#!/bin/sh\n${body}\n`)
    chmodSync(path, 0o755)
    return path
  }

  it('REQ-CORE-951 · con un generador sustituto que acepta pasa; con uno que rechaza se pone en rojo [Q10]', () => {
    const units = ['postgres', 'redis', 'api', 'worker', 'scheduler', 'web', 'migrate', 'roles-sync', 'entrada']
    const ok = stub(units.map((u) => `echo "---horarios-${u}.service---"`).join('\n'))
    expect(run(['generate'], { QUADLET_GENERATOR: ok }).status).toBe(0)
    const rojo = stub('echo "unsupported key" >&2; exit 1')
    const r = run(['generate'], { QUADLET_GENERATOR: rojo })
    expect(r.status).toBe(1)
    expect(r.stderr).toContain('[Q10]')
  })

  it('REQ-CORE-951 · un generador que acepta pero no produce una unidad también se pone en rojo', () => {
    const incompleto = stub('echo "---horarios-api.service---"')
    const r = run(['generate'], { QUADLET_GENERATOR: incompleto })
    expect(r.status).toBe(1)
    expect(r.stderr).toContain('[Q10]')
  })
})

describe('consola de plataforma (REQ-CORE-949; OPEN-12-11 A)', () => {
  /** Directorio de unidades sintético y un `podman` sustituto que registra sus argumentos. */
  function setup(digest = 'a'.repeat(64)) {
    const dir = mkdtempSync(join(tmpdir(), 'consola-'))
    dirs.push(dir)
    mkdirSync(join(dir, 'units', 'entorno'), { recursive: true })
    mkdirSync(join(dir, 'bin'))
    writeFileSync(join(dir, 'units', 'horarios-api.container'), `[Container]\nImage=ghcr.io/propietario-ejemplo/gestor-horarios-api@sha256:${digest}\n`)
    writeFileSync(join(dir, 'units', 'entorno', 'aplicacion.env'), 'APP_ENV=staging\n')
    writeFileSync(join(dir, 'bin', 'podman'), `#!/bin/sh\nprintf '%s\\n' "$@" > "${dir}/podman.args"\n`)
    chmodSync(join(dir, 'bin', 'podman'), 0o755)
    return dir
  }
  const consola = (dir: string, args: string[]) =>
    spawnSync('sh', [join(QUADLET, 'horarios-consola.sh'), ...args], {
      encoding: 'utf8',
      env: { ...process.env, PATH: `${join(dir, 'bin')}:${process.env.PATH}`, HORARIOS_QUADLET_DIR: join(dir, 'units') },
    })

  it('REQ-CORE-949 · una orden de la lista cerrada lanza la imagen por digest con platform y resolver, nunca owner', () => {
    const dir = setup()
    const r = consola(dir, ['organizations:purge-queue', '--organization=01ARZ3NDEKTSV4RRFFQ69G5FAV', '--force'])
    expect(r.status, r.stderr).toBe(0)
    const args = readFileSync(join(dir, 'podman.args'), 'utf8')
    expect(args).toContain(`ghcr.io/propietario-ejemplo/gestor-horarios-api@sha256:${'a'.repeat(64)}`)
    expect(args).toContain('horarios-db-platform,type=env,target=DB_PLATFORM_PASSWORD')
    expect(args).toContain('horarios-db-resolver,type=env,target=DB_RESOLVER_PASSWORD')
    expect(args).not.toContain('horarios-db-owner')
    expect(args).not.toContain('horarios-db-app')
    expect(args).toContain('no-new-privileges')
    expect(args).toContain('horarios-net')
    expect(args).toContain('organizations:purge-queue')
  })

  it('REQ-CORE-949 · cada orden de la lista cerrada se acepta y cualquier otra se rechaza sin lanzar nada', () => {
    for (const command of ['queue:failed', 'queue:retry', 'queue:forget', 'queue:flush', 'organizations:purge-queue', 'roles:sync-templates']) {
      const dir = setup()
      expect(consola(dir, [command]).status, command).toBe(0)
    }
    for (const command of ['migrate', 'tinker', 'queue:work', 'db:wipe', 'deployment:guard', '']) {
      const dir = setup()
      const r = consola(dir, command === '' ? [] : [command])
      expect(r.status, command).toBe(64)
      expect(existsSync(join(dir, 'podman.args')), command).toBe(false)
    }
  })

  it('REQ-CORE-949 · no admite cambiar el entorno ni la conexión con opciones', () => {
    for (const option of ['--env=local', '--env', '--database=pgsql_owner', '--connection=pgsql_owner']) {
      const dir = setup()
      const r = consola(dir, ['queue:failed', option])
      expect(r.status, option).toBe(64)
      expect(existsSync(join(dir, 'podman.args')), option).toBe(false)
    }
  })

  it('REQ-CORE-949 · con el marcador de digest o sin digest se niega a lanzar nada', () => {
    const dir = setup(ZERO)
    expect(consola(dir, ['queue:failed']).status).toBe(1)
    expect(existsSync(join(dir, 'podman.args'))).toBe(false)
    writeFileSync(join(dir, 'units', 'horarios-api.container'), '[Container]\nImage=ghcr.io/propietario-ejemplo/gestor-horarios-api:latest\n')
    expect(consola(dir, ['queue:failed']).status).toBe(1)
  })

  it('REQ-CORE-949 · M4: un fichero de entorno con credenciales de rol, DB_URL, PG* o POSTGRES_* se rechaza antes de lanzar nada', () => {
    for (const line of ['DB_OWNER_PASSWORD=x', 'DB_OWNER_USERNAME=horarios_owner', 'DB_PLATFORM_PASSWORD=x', 'DB_RESOLVER_PASSWORD=x', 'DB_URL=pgsql://x', 'PGPASSWORD=x', 'POSTGRES_PASSWORD=x', '  export DB_OWNER_PASSWORD=x']) {
      const dir = setup()
      writeFileSync(join(dir, 'units', 'entorno', 'aplicacion.env'), `APP_ENV=staging\n${line}\n`)
      const r = consola(dir, ['queue:failed'])
      expect(r.status, line).toBe(1)
      expect(existsSync(join(dir, 'podman.args')), line).toBe(false)
    }
  })

  it('REQ-CORE-949 · M4 (control positivo): un fichero limpio, con comentarios que nombran esas variables, sí lanza', () => {
    const dir = setup()
    writeFileSync(join(dir, 'units', 'entorno', 'aplicacion.env'), 'APP_ENV=staging\n# DB_OWNER_PASSWORD llega como secreto\nAPP_NAME=Ejemplo\n')
    expect(consola(dir, ['queue:failed']).status).toBe(0)
    expect(existsSync(join(dir, 'podman.args'))).toBe(true)
  })

  it('REQ-CORE-949 · sabotaje: dar owner a la consola pone Q7 en rojo', () => {
    const dir = copy()
    edit(dir, 'horarios-consola.sh', (t) => t.replace('--secret horarios-db-resolver,', '--secret horarios-db-owner,type=env,target=DB_OWNER_PASSWORD \\\n    --secret horarios-db-resolver,'))
    redOn(dir, 'Q7')
  })
})

describe('el workflow quadlet-lint.yml (REQ-CORE-951; DEC-166)', () => {
  const raw = readFileSync(join(REPO, '.github', 'workflows', 'quadlet-lint.yml'), 'utf8')
  const wf = parseYaml(raw)

  it('REQ-CORE-951 · permisos de solo lectura, sin pull_request_target y con el nombre de check de la spec', () => {
    expect(wf.permissions).toEqual({ contents: 'read' })
    expect('pull_request_target' in wf.on).toBe(false)
    expect('pull_request' in wf.on).toBe(true)
    const job = wf.jobs['quadlet-lint']
    expect(job.name).toBe('Quadlet (validación)')
    expect(job.permissions).toEqual({ contents: 'read' })
  })

  it('REQ-CORE-951 · solo acciones fijadas por SHA de 40 hex (actions/checkout) y ejecuta control, comprobación, generador y control del generador', () => {
    const steps = wf.jobs['quadlet-lint'].steps as { uses?: string; run?: string }[]
    for (const step of steps.filter((s) => s.uses)) {
      expect(step.uses).toMatch(/^actions\/checkout@[0-9a-f]{40}$/)
    }
    const runs = steps.map((s) => s.run ?? '').join('\n')
    for (const mode of ['control', 'check', 'generate', 'generator-control']) {
      expect(runs, mode).toMatch(new RegExp(`quadlet-lint\\.sh ${mode}\\b`))
    }
    expect(raw).not.toMatch(/secrets\./)
  })

  it('REQ-CORE-939 · renovate.json mantiene el par etiqueta y digest de Image= de las unidades', () => {
    const renovate = JSON.parse(readFileSync(join(REPO, 'renovate.json'), 'utf8'))
    const manager = renovate.customManagers?.find((m: { managerFilePatterns?: string[] }) => m.managerFilePatterns?.some((p) => p.includes('infra/quadlet')))
    expect(manager?.datasourceTemplate).toBe('docker')
    const re = new RegExp(String(manager.matchStrings[0]).replace(/\(\?<(\w+)>/g, '(?<$1>'), 'm')
    const unit = readFileSync(join(QUADLET, 'horarios-postgres.container'), 'utf8')
    expect(unit.match(re)?.groups?.currentDigest).toMatch(/^sha256:[0-9a-f]{64}$/)
  })
})
