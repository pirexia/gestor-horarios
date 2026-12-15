// Comprobaciones de contenido de la web de producción (spec 0.12 §6.7 y §8; REQ-CORE-936, 937 y 938).
// Se ejecutan como prueba de Vitest (check-web-image.spec.ts, con control positivo) y como CLI:
//   node scripts/check-web-image.mjs            comprueba nginx.conf, security-headers.conf y .dockerignore
// El contenido de la imagen construida lo comprueba infra/containers/web/check-prod-image.sh.
import { existsSync, readFileSync } from 'node:fs'
import { basename, dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

/** CSP de partida (DEC-176): exacta; relajarla exige evidencia del E2E y aprobación. */
export const CSP =
  "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self'; font-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'"

/** Cabeceras que lleva TODA respuesta de la SPA (§6.7). `Permissions-Policy` se valida por forma, no por valor. */
export const REQUIRED_HEADERS = {
  'Content-Security-Policy': CSP,
  'X-Content-Type-Options': 'nosniff',
  'Referrer-Policy': 'same-origin',
  'X-Frame-Options': 'DENY',
  'Permissions-Policy': null,
}

/** Entradas mínimas de .dockerignore (H-03): lo que no puede entrar en el contexto de construcción. */
export const REQUIRED_IGNORES = ['node_modules', 'dist', '.env', '.env.*', '*.map', '.git', 'e2e']

/** Ficheros que la imagen copia desde el contexto y que .dockerignore no puede excluir. */
export const CONTEXT_FILES = ['package.json', 'package-lock.json', 'nginx.conf', 'security-headers.conf', 'index.html', 'src']

const stripComments = (text) =>
  text
    .split('\n')
    .map((l) => l.replace(/^\s*#.*$/, '').replace(/\s#.*$/, ''))
    .join('\n')

/** Divide un fichero nginx en bloques `{ kind, name, directives[], children[] }` (sin dependencias). */
export function parseNginx(text) {
  const src = stripComments(text)
  let i = 0
  const parseBlock = (kind, name) => {
    const block = { kind, name, directives: [], children: [] }
    let buf = ''
    let quote = null
    while (i < src.length) {
      const c = src[i++]
      if (quote) {
        buf += c
        if (c === quote) quote = null
        continue
      }
      if (c === '"' || c === "'") {
        quote = c
        buf += c
      } else if (c === ';') {
        if (buf.trim()) block.directives.push(buf.trim())
        buf = ''
      } else if (c === '{') {
        const [k, ...rest] = buf.trim().split(/\s+/)
        block.children.push(parseBlock(k, rest.join(' ')))
        buf = ''
      } else if (c === '}') {
        return block
      } else buf += c
    }
    return block
  }
  return parseBlock('root', '')
}

/** Mapa cabecera → valor de las `add_header` de un bloque (directas y vía `include`); `always` anotado. */
function declaredHeaders(block, resolveInclude, seen = new Set()) {
  const out = []
  for (const d of block.directives) {
    const m = d.match(/^add_header\s+(\S+)\s+("(?:[^"]*)"|'(?:[^']*)'|\S+)(?:\s+(always))?$/s)
    if (m) out.push({ name: m[1], value: m[2].replace(/^(["'])(.*)\1$/s, '$2'), always: m[3] === 'always' })
    const inc = d.match(/^include\s+(\S+)$/)
    if (inc && !seen.has(inc[1])) {
      seen.add(inc[1])
      const text = resolveInclude(inc[1])
      if (text === null) out.push({ name: `__include_sin_resolver__${inc[1]}`, value: '', always: false })
      else out.push(...declaredHeaders(parseNginx(text), resolveInclude, seen))
    }
  }
  return out
}

/**
 * Cabeceras efectivas de un bloque con la regla de herencia de nginx (H-01): un bloque que declara algún
 * `add_header` (directo o por include) NO hereda los del nivel superior; si no declara ninguno, hereda.
 */
export function effectiveHeaders(block, parentEffective, resolveInclude) {
  const own = declaredHeaders(block, resolveInclude)
  return own.length > 0 ? own : parentEffective
}

/** Errores de `nginx.conf` frente a §6.7 y DEC-175. `resolveInclude(ruta)` devuelve el texto del snippet o null. */
export function checkNginx(conf, resolveInclude) {
  const errors = []
  const root = parseNginx(conf)
  const servers = root.children.filter((b) => b.kind === 'server')
  if (servers.length === 0) errors.push('nginx.conf no tiene ningún bloque server')

  const flat = (b) => [...b.directives.map((d) => [b.kind, d]), ...b.children.flatMap(flat)]
  for (const [, d] of flat(root)) {
    if (/^proxy_pass\b/.test(d)) errors.push('nginx.conf contiene proxy_pass (REQ-CORE-937, DEC-175)')
  }
  const anyBlock = (b) => [b, ...b.children.flatMap(anyBlock)]
  for (const b of anyBlock(root)) {
    if (b.kind === 'upstream') errors.push('nginx.conf contiene upstream (REQ-CORE-937, DEC-175)')
  }

  const verify = (label, headers) => {
    for (const [name, expected] of Object.entries(REQUIRED_HEADERS)) {
      const h = headers.filter((x) => x.name.toLowerCase() === name.toLowerCase())
      if (h.length === 0) {
        errors.push(`${label}: falta la cabecera ${name} (REQ-CORE-936, H-01)`)
        continue
      }
      for (const x of h) {
        if (!x.always) errors.push(`${label}: ${name} sin "always" (no llegaría a los 4xx/5xx)`)
        if (expected !== null && x.value !== expected) errors.push(`${label}: ${name} tiene un valor distinto del de §6.7`)
        if (expected === null && !/\w+=\(\)/.test(x.value)) errors.push(`${label}: ${name} no es restrictiva`)
      }
    }
    for (const x of headers) {
      if (x.name.startsWith('__include_sin_resolver__')) errors.push(`${label}: include sin resolver ${x.name.slice(24)}`)
      if (/unsafe-(inline|eval)/.test(x.value)) errors.push(`${label}: ${x.name} contiene unsafe-inline o unsafe-eval (DEC-176)`)
    }
  }

  for (const server of servers) {
    const serverHeaders = effectiveHeaders(server, [], resolveInclude)
    verify('server', serverHeaders)
    const locations = server.children.filter((b) => b.kind === 'location')
    if (locations.length === 0) errors.push('el server no tiene ninguna location')
    for (const loc of locations) {
      // Se exige que cada location las declare ella misma (include o repetición), no que dependa de la herencia:
      // basta un add_header futuro (p. ej. Cache-Control) para perderlas sin que nadie lo note.
      const own = declaredHeaders(loc, resolveInclude).map((h) => h.name.toLowerCase())
      if (Object.keys(REQUIRED_HEADERS).some((n) => !own.includes(n.toLowerCase()))) {
        errors.push(`location ${loc.name}: no declara las cabeceras de seguridad (depende de la herencia, H-01)`)
      }
      verify(`location ${loc.name}`, effectiveHeaders(loc, serverHeaders, resolveInclude))
    }
  }
  return errors
}

/** Errores de `.dockerignore`: existe, excluye lo necesario y no excluye lo que la imagen copia. */
export function checkDockerignore(text, containerignore = null) {
  const errors = []
  if (text === null) return ['no existe apps/web/.dockerignore (REQ-CORE-938, H-03)']
  const entries = text
    .split('\n')
    .map((l) => l.trim())
    .filter((l) => l && !l.startsWith('#'))
  const ignored = new Set(entries.map((e) => e.replace(/^\*\*\//, '').replace(/\/$/, '')))
  for (const needed of REQUIRED_IGNORES) {
    if (!ignored.has(needed)) errors.push(`.dockerignore no excluye ${needed} (REQ-CORE-938, H-03)`)
  }
  for (const file of CONTEXT_FILES) {
    if (ignored.has(file)) errors.push(`.dockerignore excluye ${file}, que la imagen necesita`)
  }
  if (entries.some((e) => e.startsWith('!'))) errors.push('.dockerignore usa negaciones: no se pueden razonar con esta comprobación')
  if (containerignore !== null && containerignore !== text) {
    errors.push('.containerignore existe y difiere de .dockerignore: Podman lo prefiere y anularía las exclusiones (H-03)')
  }
  return errors
}

/** Comprueba los ficheros reales de `apps/web`. */
export function checkWebFiles(webDir) {
  const read = (p) => (existsSync(p) ? readFileSync(p, 'utf8') : null)
  const resolveInclude = (path) => read(join(webDir, basename(path)))
  const conf = read(join(webDir, 'nginx.conf'))
  const errors = conf === null ? ['no existe apps/web/nginx.conf'] : checkNginx(conf, resolveInclude)
  errors.push(...checkDockerignore(read(join(webDir, '.dockerignore')), read(join(webDir, '.containerignore'))))
  return errors
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
  const errors = checkWebFiles(join(dirname(fileURLToPath(import.meta.url)), '..'))
  if (errors.length > 0) {
    for (const e of errors) console.error(`check-web-image: ${e}`)
    process.exit(1)
  }
  console.log('check-web-image: nginx.conf (cabeceras, sin proxy_pass/upstream) y .dockerignore correctos')
}
