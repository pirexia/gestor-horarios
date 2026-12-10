// INV-009 · REQ-CORE-095, 096, 097 y 099 (parte web). Sin dependencias nuevas: usa `vue/compiler-sfc` (DEC-106).
//   a) paridad de claves, valores no vacíos y mismos parámetros en src/locales y src/modules/*/locales;
//   b) toda clave literal de t('…'), $t('…') o i18n.global.t('…') existe en es-ES;
//   c) literales visibles en cualquier <template> y en document.title / alert / confirm / prompt;
//   d) coherencia del registro de idiomas de la web con el de la API (DEC-108).
import { existsSync, readdirSync, readFileSync } from 'node:fs'
import { join, relative } from 'node:path'
import { fileURLToPath, pathToFileURL } from 'node:url'
import { parse } from 'vue/compiler-sfc'

const VISIBLE_ATTRS = new Set([
  'aria-label',
  'aria-description',
  'aria-placeholder',
  'aria-roledescription',
  'title',
  'placeholder',
  'alt',
  'label',
])
const HAS_LETTER = /\p{L}/u

function flatten(obj, prefix = '') {
  return Object.entries(obj).flatMap(([k, v]) =>
    typeof v === 'object' && v !== null ? flatten(v, `${prefix}${k}.`) : [[`${prefix}${k}`, v]],
  )
}

const params = (value) => [...new Set([...String(value).matchAll(/\{(\w+)\}/g)].map((m) => m[1]))].sort().join(',')
const lineOf = (text, index) => text.slice(0, index).split('\n').length

function walk(dir, exts) {
  if (!existsSync(dir)) return []
  return readdirSync(dir, { withFileTypes: true }).flatMap((e) =>
    e.isDirectory() ? walk(join(dir, e.name), exts) : exts.some((x) => e.name.endsWith(x)) ? [join(dir, e.name)] : [],
  )
}

/** Directorios con ficheros de idioma: src/locales y src/modules/<m>/locales. */
function localeDirs(src) {
  const dirs = [join(src, 'locales')]
  const modules = join(src, 'modules')
  if (existsSync(modules)) {
    for (const e of readdirSync(modules, { withFileTypes: true })) {
      if (e.isDirectory() && existsSync(join(modules, e.name, 'locales'))) dirs.push(join(modules, e.name, 'locales'))
    }
  }
  return dirs
}

function checkLocaleDir(dir, rel, errors, esKeys) {
  const locales = Object.fromEntries(
    readdirSync(dir)
      .filter((f) => f.endsWith('.json'))
      .map((f) => [f.replace('.json', ''), new Map(flatten(JSON.parse(readFileSync(join(dir, f), 'utf8'))))]),
  )
  const base = locales['es-ES']
  if (!base) {
    errors.push(`${rel(dir)}: falta es-ES.json`)
    return 0
  }
  for (const [code, map] of Object.entries(locales)) {
    for (const key of base.keys()) if (!map.has(key)) errors.push(`${rel(dir)}/${code}.json: falta la clave ${key}`)
    for (const key of map.keys()) if (!base.has(key)) errors.push(`${rel(dir)}/${code}.json: clave sobrante ${key}`)
    for (const [key, value] of map) {
      if (typeof value !== 'string' || value.trim() === '') errors.push(`${rel(dir)}/${code}.json: valor vacío en ${key}`)
      else if (base.has(key) && params(value) !== params(base.get(key))) {
        errors.push(
          `${rel(dir)}/${code}.json: parámetros distintos en ${key} (es-ES: {${params(base.get(key))}}, ${code}: {${params(value)}})`,
        )
      }
    }
  }
  for (const key of base.keys()) esKeys.add(key)
  return base.size
}

function literalOf(exp) {
  const m = /^\s*(['"`])((?:(?!\1)[^\\$])*)\1\s*$/.exec(exp ?? '')
  return m ? m[2] : null
}

/** Recorre el AST del <template> de un SFC y devuelve los literales visibles con su línea. */
function templateLiterals(ast, found) {
  for (const node of ast.children ?? []) {
    if (node.type === 2) {
      const m = HAS_LETTER.exec(node.content)
      if (m) found.push([node.loc.start.line + node.content.slice(0, m.index).split('\n').length - 1, `texto literal «${node.content.trim()}»`])
    } else if (node.type === 1) {
      for (const p of node.props) {
        if (p.type === 6 && VISIBLE_ATTRS.has(p.name) && p.value && HAS_LETTER.test(p.value.content)) {
          found.push([p.loc.start.line, `atributo visible ${p.name} sin traducir «${p.value.content}»`])
        } else if (p.type === 7 && p.name === 'bind' && p.arg?.isStatic && VISIBLE_ATTRS.has(p.arg.content)) {
          const lit = literalOf(p.exp?.loc.source)
          if (lit !== null && HAS_LETTER.test(lit)) found.push([p.loc.start.line, `atributo visible ${p.arg.content} enlazado a un literal «${lit}»`])
        }
      }
      templateLiterals(node, found)
    }
  }
}

const KEY_CALL = /(?<![\w$.])(?:\$t|t|i18n\.global\.t)\(\s*/g
const SCRIPT_LITERALS = [
  [/\bdocument\.title\s*=\s*(['"`])((?:(?!\1)[^\\$])*)\1/g, 'document.title'],
  [/(?<![\w$.])(?:window\.)?(alert|confirm|prompt)\(\s*(['"`])((?:(?!\2)[^\\$])*)\2/g, null],
]

function scanCode(text, file, rel, ctx, { checkLiterals }) {
  for (const m of text.matchAll(KEY_CALL)) {
    const rest = text.slice(m.index + m[0].length)
    const lit = /^(['"`])([^'"`$\\]+)\1/.exec(rest)
    if (lit) ctx.refs.push([file, lineOf(text, m.index), lit[2]])
    else ctx.dynamic++
  }
  if (!checkLiterals) return
  for (const [re, name] of SCRIPT_LITERALS) {
    for (const m of text.matchAll(re)) {
      const value = name ? m[2] : m[3]
      if (HAS_LETTER.test(value)) {
        ctx.errors.push(`${rel(file)}:${lineOf(text, m.index)}: literal visible en ${name ?? m[1]}() «${value}»`)
      }
    }
  }
}

function checkRegistries(src, apiRegistryPath, ci, errors, warnings, info) {
  const webText = readFileSync(join(src, 'i18n', 'languages.ts'), 'utf8')
  const webCodes = [...webText.matchAll(/code:\s*'([^']+)'/g)].map((m) => m[1])
  const webDefault = /DEFAULT_LOCALE\s*=\s*'([^']+)'/.exec(webText)?.[1]
  if (!existsSync(apiRegistryPath)) {
    const msg = 'cruce de registros NO comprobado: apps/api/config/locales.php no es visible desde aquí'
    if (ci) errors.push(`${msg} (CI=true exige el repositorio completo)`)
    else warnings.push(`AVISO ${msg}`)
    return
  }
  const apiText = readFileSync(apiRegistryPath, 'utf8')
  const block = /'languages'\s*=>\s*\[([\s\S]*?)\]/.exec(apiText)?.[1] ?? ''
  const apiCodes = [...block.matchAll(/'([^']+)'\s*=>\s*'([^']+)'/g)].map((m) => m[1])
  const apiDefault = /'default'\s*=>\s*'([^']+)'/.exec(apiText)?.[1]
  for (const c of webCodes) if (!apiCodes.includes(c)) errors.push(`registros: el idioma ${c} está en la web y no en la API`)
  for (const c of apiCodes) if (!webCodes.includes(c)) errors.push(`registros: el idioma ${c} está en la API y no en la web`)
  if (webDefault !== apiDefault) errors.push(`registros: idioma por defecto distinto (web ${webDefault}, API ${apiDefault})`)
  info.push(`registros coherentes con la API (${apiCodes.length} idiomas)`)
}

/**
 * @param {{ webRoot: string, apiRegistryPath?: string, ci?: boolean }} options
 * @returns {{ errors: string[], warnings: string[], info: string[] }}
 */
export function lint({ webRoot, apiRegistryPath, ci = false }) {
  const errors = []
  const warnings = []
  const info = []
  const src = join(webRoot, 'src')
  const rel = (p) => relative(webRoot, p)
  const esKeys = new Set()

  let total = 0
  for (const dir of localeDirs(src)) total += checkLocaleDir(dir, rel, errors, esKeys)

  const ctx = { errors, refs: [], dynamic: 0 }
  const files = walk(src, ['.vue', '.ts']).filter((f) => !/\.(spec|test)\.ts$/.test(f) && !f.endsWith('.d.ts'))
  for (const file of files) {
    const text = readFileSync(file, 'utf8')
    if (file.endsWith('.ts')) {
      scanCode(text, file, rel, ctx, { checkLiterals: true })
      continue
    }
    const { descriptor, errors: parseErrors } = parse(text, { filename: file })
    for (const e of parseErrors) errors.push(`${rel(file)}: no se pudo analizar (${e.message})`)
    const tpl = descriptor.template
    if (tpl) {
      if (tpl.lang && tpl.lang !== 'html') errors.push(`${rel(file)}: plantilla lang="${tpl.lang}" no revisable`)
      else if (tpl.ast) {
        const found = []
        templateLiterals(tpl.ast, found)
        for (const [line, msg] of found) errors.push(`${rel(file)}:${line}: ${msg}`)
      }
    }
    scanCode(text, file, rel, ctx, { checkLiterals: true })
  }
  for (const [file, line, key] of ctx.refs) {
    if (!esKeys.has(key)) errors.push(`${rel(file)}:${line}: la clave «${key}» no existe en es-ES`)
  }
  info.push(`${ctx.refs.length} claves literales referenciadas, ${ctx.dynamic} dinámicas (solo las cubre el manejador de clave ausente)`)

  checkRegistries(src, apiRegistryPath ?? join(webRoot, '..', 'api', 'config', 'locales.php'), ci, errors, warnings, info)
  info.unshift(`${total} claves en es-ES`)
  return { errors, warnings, info }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  const webRoot = fileURLToPath(new URL('..', import.meta.url))
  const { errors, warnings, info } = lint({ webRoot, ci: Boolean(process.env.CI) && process.env.CI !== 'false' })
  for (const w of warnings) console.warn(w)
  if (errors.length) {
    console.error(errors.join('\n'))
    process.exit(1)
  }
  console.log(`lint:i18n correcto (${info.join('; ')})`)
}
