// INV-009: los tres idiomas deben tener exactamente las mismas claves, y ningún valor vacío.
// Además, los .vue no pueden llevar texto literal entre etiquetas ni atributos visibles sin traducir.
import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'

const root = new URL('../src/', import.meta.url).pathname
const localesDir = join(root, 'locales')
const errors = []

function flatten(obj, prefix = '') {
  return Object.entries(obj).flatMap(([k, v]) =>
    typeof v === 'object' && v !== null ? flatten(v, `${prefix}${k}.`) : [[`${prefix}${k}`, v]],
  )
}

const locales = Object.fromEntries(
  readdirSync(localesDir)
    .filter((f) => f.endsWith('.json'))
    .map((f) => [f.replace('.json', ''), new Map(flatten(JSON.parse(readFileSync(join(localesDir, f), 'utf8'))))]),
)
const base = locales['es-ES']
if (!base) errors.push('Falta src/locales/es-ES.json')
else {
  for (const [code, map] of Object.entries(locales)) {
    for (const key of base.keys()) if (!map.has(key)) errors.push(`${code}: falta la clave ${key}`)
    for (const key of map.keys()) if (!base.has(key)) errors.push(`${code}: clave sobrante ${key}`)
    for (const [key, value] of map) if (typeof value !== 'string' || value.trim() === '') errors.push(`${code}: valor vacío en ${key}`)
  }
}

function walk(dir) {
  return readdirSync(dir, { withFileTypes: true }).flatMap((e) =>
    e.isDirectory() ? walk(join(dir, e.name)) : e.name.endsWith('.vue') ? [join(dir, e.name)] : [],
  )
}
const VISIBLE_ATTR = /\s(?:aria-label|title|placeholder|alt)="([^"{][^"]*)"/g
for (const file of walk(root)) {
  const src = readFileSync(file, 'utf8')
  const template = src.match(/<template>([\s\S]*)<\/template>/)?.[1] ?? ''
  const text = template.replace(/\{\{[\s\S]*?\}\}/g, '').replace(/<[^>]*>/g, '\n')
  for (const line of text.split('\n')) {
    if (/\p{L}/u.test(line)) errors.push(`${file}: texto literal «${line.trim()}»`)
  }
  for (const m of template.matchAll(VISIBLE_ATTR)) errors.push(`${file}: atributo visible sin traducir «${m[1]}»`)
}

if (errors.length) {
  console.error(errors.join('\n'))
  process.exit(1)
}
console.log(`lint:i18n correcto (${Object.keys(locales).length} idiomas, ${base.size} claves)`)
