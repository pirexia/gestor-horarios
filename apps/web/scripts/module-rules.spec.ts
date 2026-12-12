import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { afterEach, describe, expect, it } from 'vitest'
// @ts-expect-error script .mjs sin tipos
import { checkBoundary, checkRegistry, moduleNames } from './module-rules.mjs'

type Check = (src: string) => string[]
const boundary = checkBoundary as Check
const registry = checkRegistry as Check

const dirs: string[] = []
afterEach(() => dirs.splice(0).forEach((d) => rmSync(d, { recursive: true, force: true })))

const LANGS = `export const LANGUAGES = [\n  { code: 'es-ES', name: 'Español' },\n  { code: 'en', name: 'English' },\n]\n`
const MODULES_TS = (names: string[]) =>
  `${names.map((n) => `import { shell as ${n} } from '@/modules/${n}/shell'`).join('\n')}\nexport const moduleShells = [${names.join(', ')}]\n`

/** `src` temporal con módulos de sonda; `files` son rutas relativas a `src`. */
function probe(files: Record<string, string>): string {
  const root = mkdtempSync(join(tmpdir(), 'module-rules-'))
  dirs.push(root)
  const src = join(root, 'src')
  const all: Record<string, string> = { 'i18n/languages.ts': LANGS, 'navigation/modules.ts': MODULES_TS([]), ...files }
  for (const [p, c] of Object.entries(all)) {
    mkdirSync(dirname(join(src, p)), { recursive: true })
    writeFileSync(join(src, p), c)
  }
  return src
}

/** Un módulo completo y válido (shell, locales en los dos idiomas). */
const validModule = (name: string, extra: Record<string, string> = {}): Record<string, string> => ({
  [`modules/${name}/shell.ts`]: `export const shell = { id: '${name}', routes: [] }\n`,
  [`modules/${name}/locales/es-ES.json`]: '{}',
  [`modules/${name}/locales/en.json`]: '{}',
  [`modules/${name}/api/index.ts`]: 'export const list = 1\n',
  [`modules/${name}/types/index.ts`]: 'export type T = string\n',
  [`modules/${name}/views/Home.vue`]: '<template><p /></template>\n',
  ...extra,
})

describe('REQ-CORE-912 · frontera entre módulos de la SPA (INV-007)', () => {
  it('REQ-CORE-912 · de otro módulo se admite api/, types/ y shell, con alias o ruta relativa', () => {
    const src = probe({
      ...validModule('alfa', {
        'modules/alfa/views/Uses.vue': `<script setup lang="ts">\nimport { list } from '@/modules/beta/api'\nimport type { T } from '../../beta/types/index'\nimport { shell } from '@/modules/beta/shell'\n</script>\n<template><p /></template>\n`,
      }),
      ...validModule('beta'),
    })

    expect(moduleNames(src)).toEqual(['alfa', 'beta'])
    expect(boundary(src)).toEqual([])
  })

  it('REQ-CORE-912 · control positivo: importar views/, stores, componentes o el índice de otro módulo falla con fichero y línea', () => {
    const src = probe({
      ...validModule('alfa', {
        'modules/alfa/views/Bad.vue': `<script setup lang="ts">\nimport Home from '@/modules/beta/views/Home.vue'\nimport { x } from '../../beta/stores/x'\nconst lazy = () => import('@/modules/beta/components/C.vue')\nimport { s } from '@/modules/beta/shell/private'\nimport * as all from '@/modules/beta'\n</script>\n<template><p /></template>\n`,
      }),
      ...validModule('beta'),
    })

    const violations = boundary(src)

    expect(violations).toHaveLength(5)
    expect(violations[0]).toContain('modules/alfa/views/Bad.vue:2')
    expect(violations.join('\n')).toContain('Bad.vue:3')
    expect(violations.join('\n')).toContain('Bad.vue:4')
    expect(violations.join('\n')).toContain('Bad.vue:5')
    expect(violations.join('\n')).toContain('Bad.vue:6')
  })

  it('REQ-CORE-912 · lo propio del módulo y lo ajeno a src/modules no se restringen', () => {
    const src = probe({
      ...validModule('alfa', {
        'modules/alfa/views/Ok.vue': `<script setup lang="ts">\nimport Home from './Home.vue'\nimport { apiFetch } from '@/api'\nimport { ref } from 'vue'\nimport X from '@/modules/alfa/views/Home.vue'\n</script>\n<template><p /></template>\n`,
      }),
    })

    expect(boundary(src)).toEqual([])
  })

  it('REQ-CORE-912 · el árbol real cumple y la regla no es un verde vacío (la sonda anterior la pone en rojo)', () => {
    const real = join(dirname(fileURLToPath(import.meta.url)), '..', 'src')
    const bad = probe({ ...validModule('alfa', { 'modules/alfa/a.ts': `import { v } from '@/modules/beta/views/V.vue'\n` }), ...validModule('beta') })

    expect(boundary(real)).toEqual([])
    expect(boundary(bad)).not.toEqual([])
  })
})

describe('REQ-CORE-913 · registro de módulos de la SPA', () => {
  it('REQ-CORE-913 · un módulo con shell registrado y todos los idiomas del registro cumple', () => {
    const src = probe({ ...validModule('alfa'), 'navigation/modules.ts': MODULES_TS(['alfa']) })

    expect(registry(src)).toEqual([])
  })

  it('REQ-CORE-913 · control positivo: un módulo sin registrar en modules.ts falla', () => {
    const src = probe({ ...validModule('alfa'), ...validModule('beta'), 'navigation/modules.ts': MODULES_TS(['alfa']) })

    expect(registry(src)).toEqual(['modules/beta/shell.ts: no está registrado en navigation/modules.ts'])
  })

  it('REQ-CORE-913 · control positivo: un módulo sin un idioma del registro o sin shell.ts falla', () => {
    const src = probe({
      ...validModule('alfa'),
      'modules/gamma/locales/es-ES.json': '{}',
      'navigation/modules.ts': MODULES_TS(['alfa']),
    })
    rmSync(join(src, 'modules/alfa/locales/en.json'))

    expect(registry(src)).toEqual([
      'modules/alfa/locales/en.json: falta el idioma «en» del registro',
      'modules/gamma/shell.ts: falta el shell del módulo',
      'modules/gamma/locales/en.json: falta el idioma «en» del registro',
    ])
  })

  it('REQ-CORE-913 · el árbol real cumple (hoy sin módulos) y la regla detecta una sonda', () => {
    const real = join(dirname(fileURLToPath(import.meta.url)), '..', 'src')

    expect(registry(real)).toEqual([])
    expect(registry(probe(validModule('alfa')))).not.toEqual([])
  })
})
