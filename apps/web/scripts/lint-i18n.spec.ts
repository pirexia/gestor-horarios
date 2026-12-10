import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { afterEach, describe, expect, it } from 'vitest'
// @ts-expect-error script .mjs sin tipos
import { lint } from './lint-i18n.mjs'

type Result = { errors: string[]; warnings: string[]; info: string[] }
const dirs: string[] = []
afterEach(() => dirs.splice(0).forEach((d) => rmSync(d, { recursive: true, force: true })))

const LANGS = `export const DEFAULT_LOCALE = 'es-ES'
export const LANGUAGES = [
  { code: 'es-ES', name: 'Español' },
  { code: 'en', name: 'English' },
]
`
const API = `<?php
return [
    'default' => 'es-ES',
    'languages' => [
        'es-ES' => 'es',
        'en' => 'en',
    ],
];
`

/** Crea una web mínima válida; `files` sobrescribe o añade ficheros relativos a la raíz de la web. */
function fixture(files: Record<string, string> = {}, opts: { api?: string | null; ci?: boolean } = {}): Result {
  const root = mkdtempSync(join(tmpdir(), 'lint-i18n-'))
  dirs.push(root)
  const all: Record<string, string> = {
    'src/i18n/languages.ts': LANGS,
    'src/locales/es-ES.json': JSON.stringify({ a: { b: 'Hola', n: 'En {seconds} s' } }),
    'src/locales/en.json': JSON.stringify({ a: { b: 'Hello', n: 'In {seconds} s' } }),
    'src/App.vue': `<script setup lang="ts">\nconst t = (k: string) => k\n</script>\n<template><p>{{ t('a.b') }}</p></template>\n`,
    ...files,
  }
  for (const [p, c] of Object.entries(all)) {
    mkdirSync(dirname(join(root, p)), { recursive: true })
    writeFileSync(join(root, p), c)
  }
  const apiPath = join(root, 'api', 'locales.php')
  if (opts.api !== null) {
    mkdirSync(dirname(apiPath), { recursive: true })
    writeFileSync(apiPath, opts.api ?? API)
  }
  return lint({ webRoot: root, apiRegistryPath: apiPath, ci: opts.ci ?? false })
}
const vue = (template: string, script = '') =>
  `<script setup lang="ts">\n${script}</script>\n${template}\n`

describe('lint:i18n', () => {
  it('REQ-CORE-099: una web correcta no da errores', () => {
    expect(fixture().errors).toEqual([])
  })

  describe('REQ-CORE-099 literales visibles', () => {
    it.each([
      ['<template lang="html"> con un literal', vue('<template lang="html"><p>Hola mundo</p></template>')],
      ['title con texto estático', vue(`<template><button title='Texto'>{{ 1 }}</button></template>`)],
      ['title enlazado a un literal', vue(`<template><button :title="'Texto'">{{ 1 }}</button></template>`)],
      ['atributo en la raíz del template', vue('<template v-if="true"><p aria-label="Cerrar"></p></template>')],
      ['texto dentro de <template v-if> anidado', vue('<template><div><template v-if="true">Texto suelto</template></div></template>')],
      ['placeholder con comillas dobles', vue('<template><input placeholder="Buscar" /></template>')],
      ['label de una opción', vue('<template><option label="Uno" /></template>')],
    ])('detecta %s', (_n, content) => {
      const r = fixture({ 'src/App.vue': content })
      expect(r.errors.length).toBeGreaterThan(0)
      expect(r.errors[0]).toMatch(/src\/App\.vue:\d+: /)
    })

    it('detecta document.title y alert con literal, con la línea', () => {
      const r = fixture({
        'src/App.vue': vue('<template><p>{{ 1 }}</p></template>', `document.title = 'Mi título'\nalert("Hola")\n`),
        'src/x.ts': `export const f = () => confirm('¿Seguro?')\n`,
      })
      expect(r.errors).toEqual(
        expect.arrayContaining([
          expect.stringMatching(/src\/App\.vue:2: literal visible en document\.title/),
          expect.stringMatching(/src\/App\.vue:3: literal visible en alert\(\)/),
          expect.stringMatching(/src\/x\.ts:1: literal visible en confirm\(\)/),
        ]),
      )
    })

    it('no considera literales las expresiones, los enlaces a variables ni las cadenas sin letras', () => {
      const r = fixture({
        'src/App.vue': vue(
          `<template><p :title="name" aria-label="">{{ l.name }} <span :label="x">·</span></p></template>`,
          'const name = 1\nconst x = 2\ndocument.title = t("a.b")\nalert(1)\n',
        ),
      })
      expect(r.errors).toEqual([])
    })
  })

  describe('REQ-CORE-097 claves referenciadas', () => {
    it('falla con una clave usada y no definida, con línea', () => {
      const r = fixture({ 'src/App.vue': vue(`<template><p>{{ t('a.noexiste') }}</p></template>`, `const t = (k: string) => k\n`) })
      expect(r.errors).toEqual([expect.stringMatching(/src\/App\.vue:\d+: la clave «a\.noexiste» no existe en es-ES/)])
    })

    it('reconoce $t e i18n.global.t y cuenta las claves dinámicas', () => {
      const r = fixture({
        'src/App.vue': vue(`<template><p>{{ $t('a.b') }} {{ t(dyn) }}</p></template>`, `i18n.global.t('a.malo')\n`),
      })
      expect(r.errors).toEqual([expect.stringContaining('«a.malo»')])
      expect(r.info.join(' ')).toMatch(/1 dinámicas/)
    })
  })

  describe('REQ-CORE-096 paridad', () => {
    it('falla con un parámetro renombrado', () => {
      const r = fixture({ 'src/locales/en.json': JSON.stringify({ a: { b: 'Hello', n: 'In {secs} s' } }) })
      expect(r.errors).toEqual([expect.stringContaining('parámetros distintos en a.n')])
    })

    it('falla con una clave que falta, una sobrante y un valor vacío', () => {
      const r = fixture({ 'src/locales/en.json': JSON.stringify({ a: { b: '', x: 'y' } }) })
      expect(r.errors.join('\n')).toMatch(/falta la clave a\.n/)
      expect(r.errors.join('\n')).toMatch(/clave sobrante a\.x/)
      expect(r.errors.join('\n')).toMatch(/valor vacío en a\.b/)
    })

    it('revisa los ficheros de idioma de los módulos', () => {
      const r = fixture({
        'src/modules/m/locales/es-ES.json': JSON.stringify({ m: { k: 'Texto {n}' } }),
        'src/modules/m/locales/en.json': JSON.stringify({ m: { k: 'Text {count}' } }),
      })
      expect(r.errors).toEqual([expect.stringMatching(/src\/modules\/m\/locales\/en\.json: parámetros distintos en m\.k/)])
    })
  })

  describe('REQ-CORE-095 coherencia de registros', () => {
    it('falla si un idioma está en la web y no en la API', () => {
      const r = fixture({}, { api: API.replace("        'en' => 'en',\n", '') })
      expect(r.errors).toEqual([expect.stringContaining('el idioma en está en la web y no en la API')])
    })

    it('falla si un idioma está en la API y no en la web', () => {
      const r = fixture({}, { api: API.replace("'en' => 'en',", "'en' => 'en',\n        'pt-PT' => 'pt_PT',") })
      expect(r.errors).toEqual([expect.stringContaining('el idioma pt-PT está en la API y no en la web')])
    })

    it('falla si el idioma por defecto difiere', () => {
      const r = fixture({}, { api: API.replace("'default' => 'es-ES'", "'default' => 'en'") })
      expect(r.errors).toEqual([expect.stringContaining('idioma por defecto distinto')])
    })

    it('sin apps/api fuera de CI avisa y sigue', () => {
      const r = fixture({}, { api: null, ci: false })
      expect(r.errors).toEqual([])
      expect(r.warnings).toEqual([expect.stringContaining('cruce de registros NO comprobado')])
    })

    it('sin apps/api con CI falla', () => {
      const r = fixture({}, { api: null, ci: true })
      expect(r.errors).toEqual([expect.stringContaining('cruce de registros NO comprobado')])
    })
  })
})
