// Reglas de arquitectura de los módulos de la SPA (spec 0.10, DEC-127; REQ-CORE-912 y 913). Sin dependencias nuevas: texto y `node:fs`.
//   912 · frontera (INV-007): un fichero de src/modules/<a> solo importa de src/modules/<b> su `api/`, `types/` o `shell`.
//   913 · registro: todo src/modules/<m> tiene `shell.ts` registrado en src/navigation/modules.ts y `locales/<idioma>.json`
//         en cada idioma del registro de la web (src/i18n/languages.ts).
// Cada función recibe la raíz `src` y devuelve la lista de violaciones («fichero:línea: motivo»); vacía = cumple.
// Se prueban con módulos de sonda en un directorio temporal (scripts/module-rules.spec.ts): ninguna regla es un verde vacío.
import { existsSync, readdirSync, readFileSync } from 'node:fs'
import { dirname, join, relative, resolve, sep } from 'node:path'

const ALLOWED = new Set(['api', 'types', 'shell'])
const CODE_FILE = /\.(ts|tsx|mts|js|mjs|vue)$/
// import … from 'x' · export … from 'x' · import 'x' · import('x')
// LÍMITE CONOCIDO: solo se detectan estos especificadores literales, resueltos con `@/` o rutas relativas. No se ven
// `import.meta.glob`, `require`, ni alias de importación distintos de `@/` (p. ej. uno nuevo en tsconfig o en Vite).
const SPECIFIER = /(?:\bfrom\s*|\bimport\s*\(\s*|\bimport\s+)(['"])([^'"\n]+)\1/g

const lineOf = (text, index) => text.slice(0, index).split('\n').length

function walk(dir) {
  if (!existsSync(dir)) return []
  return readdirSync(dir, { withFileTypes: true }).flatMap((e) =>
    e.isDirectory() ? walk(join(dir, e.name)) : CODE_FILE.test(e.name) ? [join(dir, e.name)] : [],
  )
}

/** Directorios de módulo (hijos directos de src/modules), por nombre. */
export function moduleNames(src) {
  const root = join(src, 'modules')
  if (!existsSync(root)) return []
  return readdirSync(root, { withFileTypes: true }).filter((e) => e.isDirectory()).map((e) => e.name).sort()
}

/** Módulo y ruta interior a la que apunta un especificador, o null si no apunta a src/modules. */
function targetOf(src, file, specifier) {
  let absolute
  if (specifier.startsWith('@/')) absolute = join(src, specifier.slice(2))
  else if (specifier.startsWith('.')) absolute = resolve(dirname(file), specifier)
  else return null
  const rel = relative(join(src, 'modules'), absolute)
  if (rel.startsWith('..') || rel === '') return null
  const [module, ...rest] = rel.split(sep)
  return { module, inner: rest.join('/') }
}

/** REQ-CORE-912 · INV-007: importaciones entre módulos que no son `api/`, `types/` o `shell`. */
export function checkBoundary(src) {
  const violations = []
  for (const module of moduleNames(src)) {
    for (const file of walk(join(src, 'modules', module))) {
      const text = readFileSync(file, 'utf8')
      for (const match of text.matchAll(SPECIFIER)) {
        const target = targetOf(src, file, match[2])
        if (!target || target.module === module) continue
        const first = target.inner.split('/')[0].replace(/\.(ts|js|vue)$/, '')
        if (target.inner !== '' && ALLOWED.has(first) && (first !== 'shell' || target.inner.split('/').length === 1)) continue
        violations.push(
          `${relative(src, file)}:${lineOf(text, match.index)}: importa «${match[2]}» del módulo «${target.module}»; solo se admite su api/, types/ o shell (INV-007)`,
        )
      }
    }
  }
  return violations
}

/** Códigos del registro de idiomas de la web. */
export function webLanguages(src) {
  const text = readFileSync(join(src, 'i18n', 'languages.ts'), 'utf8')
  return [...text.matchAll(/code:\s*'([^']+)'/g)].map((m) => m[1])
}

/** REQ-CORE-913: módulos sin `shell.ts`, sin registrar en `modules.ts` o sin `locales/<idioma>.json`. */
export function checkRegistry(src) {
  const violations = []
  const registry = join(src, 'navigation', 'modules.ts')
  const registryText = existsSync(registry) ? readFileSync(registry, 'utf8') : ''
  const registered = new Set()
  for (const match of registryText.matchAll(SPECIFIER)) {
    const target = targetOf(src, registry, match[2])
    if (target && /^shell(\.ts)?$/.test(target.inner)) registered.add(target.module)
  }
  const languages = webLanguages(src)
  for (const module of moduleNames(src)) {
    const base = join('modules', module)
    if (!existsSync(join(src, base, 'shell.ts'))) violations.push(`${base}/shell.ts: falta el shell del módulo`)
    else if (!registered.has(module)) violations.push(`${base}/shell.ts: no está registrado en navigation/modules.ts`)
    for (const code of languages) {
      if (!existsSync(join(src, base, 'locales', `${code}.json`))) violations.push(`${base}/locales/${code}.json: falta el idioma «${code}» del registro`)
    }
  }
  return violations
}
