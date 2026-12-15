// Controles positivos de `lint:docs` (spec 0.11 §7 y §10): cada regla D1 a D12 debe fallar con un caso sabotaje.
// REQ-CORE-915 (D1, D2, D3), REQ-CORE-916 (D4, D5, D6, D7), REQ-CORE-917/918/919/920/922 (D7), REQ-CORE-921 (D8),
// REQ-CORE-924 (D11, D12), REQ-CORE-925 (D12), REQ-CORE-926 (D9, D12), REQ-CORE-928 (D10), REQ-CORE-929 (plantilla)
// y REQ-CORE-930 (la comprobación corre y falla cuando debe). Los valores sensibles se construyen aquí por
// concatenación y son inventados; ninguna prueba exige que la salida los repita (al contrario: lo prohíbe).
import { mkdirSync, mkdtempSync, readFileSync, rmSync, symlinkSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { afterEach, describe, expect, it } from 'vitest'
// @ts-expect-error script .mjs sin tipos
import { ALL_TOKENS, DEFAULT_ACTIVE, DOCS, DRAFT_NOTICE, README_TARGETS, lintDocs, planModuleCodes, planSources } from './lint-docs.mjs'

type Doc = { path: string; draft?: boolean; estado?: boolean; headings?: string[] }
type Result = { errors: string[]; info: string[] }

const dirs: string[] = []
afterEach(() => dirs.splice(0).forEach((d) => rmSync(d, { recursive: true, force: true })))

const PLAN = `# Plan

## 6. Catálogo de módulos

| Código | Módulo |
|--------|--------|
| \`CORE\` | Núcleo |
| \`AUTH\` | Identidad |

## 7. Requisitos

### 7.1 Seguridad de la información

| Marco | Qué implica |
|-------|-------------|
| **ISO/IEC 27001:2022** (Anexo A) | Control de acceso |
| NIS2, ENS y SOC 2 | No aplican |

### 7.2 Normativa laboral [PVJ]

| Fuente (España) | Regla |
|-----------------|-------|
| ET art. 38 | Vacaciones |

### 7.3 Protección de datos

- Algo.
`

const MATRIX = `| ID | Marco y fuente | Aplica | Evidencias |
|----|----------------|--------|------------|
| CMP-001 | ISO/IEC 27001:2022 (Anexo A) | sí | EV-001 |
| CMP-002 | NIS2, ENS y SOC 2 | no, según D-26 | |
| CMP-003 | ET art. 38 | [PVJ] | |
`
const EVIDENCE = `| ID | Qué demuestra |
|----|---------------|
| EV-001 | CMP-001 |
`

function body(d: Doc): string {
  const parts = [`# ${d.path}`, '']
  if (d.estado) parts.push('> **Estado**: PROPUESTO', '')
  if (d.draft) parts.push(DRAFT_NOTICE, '')
  for (const h of d.headings ?? []) parts.push(`## ${h}`, '')
  if (d.path === 'docs/modulos/_PLANTILLA/permisos.md') parts.push('| Recurso | ver | intercambiar |', '')
  if (d.path === 'docs/cumplimiento/matriz-normas.md') parts.push(MATRIX)
  if (d.path === 'docs/cumplimiento/indice-evidencias.md') parts.push(EVIDENCE)
  if (d.path === 'docs/cumplimiento/preguntas-abiertas.md') parts.push('| CMP-OPEN-01 | Pregunta |', '')
  if (d.path === 'docs/adr/README.md') parts.push('| [ADR-001](ADR-001-uno.md) | Uno | ACEPTADA |', '')
  if (d.path === 'ARCHITECTURE.md') parts.push('CORE y AUTH. ADR-001. Ver `README.md` y `PE ADR-033`, `apps/web/<x>`.', '')
  if (d.path === 'README.md') parts.push(...README_TARGETS.map((t: string) => `- [${t}](${t})`), '')
  return parts.join('\n')
}

/** Árbol válido para todas las reglas; `over` sobrescribe (cadena) o borra (null) ficheros relativos a la raíz. */
function fixture(over: Record<string, string | null> = {}): string {
  const root = mkdtempSync(join(tmpdir(), 'lint-docs-'))
  dirs.push(root)
  const all: Record<string, string | null> = {
    'PLAN-IMPLEMENTACION.md': PLAN,
    'docs/adr/ADR-001-uno.md': '# ADR-001\n',
    ...Object.fromEntries((DOCS as Doc[]).map((d) => [d.path, body(d)])),
    ...over,
  }
  for (const [p, c] of Object.entries(all)) {
    if (c === null) continue
    mkdirSync(dirname(join(root, p)), { recursive: true })
    writeFileSync(join(root, p), c)
  }
  return root
}

const run = (over: Record<string, string | null> = {}, opts: Record<string, unknown> = {}): Result =>
  lintDocs({ root: fixture(over), active: ALL_TOKENS, privateTermsFile: undefined, ...opts })
const has = (r: Result, rule: string, part = '') => r.errors.some((e) => e.includes(`${rule} `) && e.includes(part))

describe('lint:docs · base', () => {
  it('REQ-CORE-930: un árbol válido con todas las reglas activas no da errores', () => {
    const r = run()
    expect(r.errors).toEqual([])
  })

  it('REQ-CORE-930: el repositorio real pasa con las reglas activas de esta entrega', () => {
    const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..', '..')
    expect(lintDocs({ root, active: DEFAULT_ACTIVE, privateTermsFile: undefined }).errors).toEqual([])
  })

  it('REQ-CORE-923: el CHANGELOG real tiene la entrada del 0.11 con sus REQ y el README no dice «Paso 0.11»', () => {
    const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..', '..')
    const changelog = readFileSync(join(root, 'CHANGELOG.md'), 'utf8')
    expect(changelog).toContain('### Paso 0.11')
    expect(changelog).toMatch(/REQ-CORE-915 a 918, 923/)
    expect(readFileSync(join(root, 'README.md'), 'utf8')).not.toContain('Paso 0.11')
  })

  it('REQ-CORE-930: tras la entrega 5 todas las fichas del registro están activas por defecto', () => {
    // README, SYSADMIN, CHANGELOG y el índice de ADR no tienen reglas de estructura: solo su ficha de existencia.
    const sinEstructura = (DOCS as Doc[]).filter((d) => !d.headings && !d.draft && !d.estado && !d.forbid && !d.requires).map((d) => `${d.path}#estructura`)
    expect([...ALL_TOKENS].filter((t) => !DEFAULT_ACTIVE.has(t) && !sinEstructura.includes(t))).toEqual([])
  })

  it('REQ-CORE-927: el ISMS está activo por defecto y su falta, sus apartados o su aviso de borrador rotos fallan', () => {
    const isms = (DOCS as Doc[]).filter((d) => d.path.startsWith('docs/security/isms/'))
    expect(isms.length).toBe(8)
    for (const d of isms) {
      const sinDoc = lintDocs({ root: fixture({ [d.path]: null }), active: DEFAULT_ACTIVE, privateTermsFile: undefined })
      expect(has(sinDoc, 'D1', d.path)).toBe(true)
      const sinAviso = lintDocs({ root: fixture({ [d.path]: body({ ...d, draft: false }) }), active: DEFAULT_ACTIVE, privateTermsFile: undefined })
      expect(has(sinAviso, 'D8', d.path)).toBe(true)
      if (d.headings?.length) {
        const sinApartado = lintDocs({ root: fixture({ [d.path]: `# Documento sin apartados\n\n${DRAFT_NOTICE}\n` }), active: DEFAULT_ACTIVE, privateTermsFile: undefined })
        expect(has(sinApartado, 'D7', d.path)).toBe(true)
      }
    }
  })

  it('REQ-CORE-920, 921, 924, 925 y 926: PRIVACY.md y el expediente están activos por defecto y su falta o su aviso de borrador rotos fallan', () => {
    const docs = ['PRIVACY.md', 'docs/cumplimiento/README.md', 'docs/cumplimiento/matriz-normas.md', 'docs/cumplimiento/preguntas-abiertas.md', 'docs/cumplimiento/indice-evidencias.md']
    for (const doc of docs) {
      expect(DEFAULT_ACTIVE.has(doc)).toBe(true)
      expect(DEFAULT_ACTIVE.has(`${doc}#estructura`)).toBe(true)
      const sinDoc = lintDocs({ root: fixture({ [doc]: null }), active: DEFAULT_ACTIVE, privateTermsFile: undefined })
      expect(has(sinDoc, 'D1', doc)).toBe(true)
      const d = (DOCS as Doc[]).find((x) => x.path === doc) as Doc
      expect(d.draft).toBe(true)
      const sinAviso = lintDocs({ root: fixture({ [doc]: body({ ...d, draft: false }) }), active: DEFAULT_ACTIVE, privateTermsFile: undefined })
      expect(has(sinAviso, 'D8', doc)).toBe(true)
    }
  })

  it('REQ-CORE-919 y REQ-CORE-922: SECURITY.md y RUNBOOK.md están activos por defecto (D1, D3, D7 y D8) y su falta, sus apartados o el aviso de borrador rotos fallan', () => {
    for (const doc of ['SECURITY.md', 'RUNBOOK.md']) {
      expect(DEFAULT_ACTIVE.has(doc)).toBe(true)
      expect(DEFAULT_ACTIVE.has(`${doc}#estructura`)).toBe(true)
      const sinDoc = lintDocs({ root: fixture({ [doc]: null }), active: DEFAULT_ACTIVE, privateTermsFile: undefined })
      expect(has(sinDoc, 'D1', doc)).toBe(true)
      const sinApartado = lintDocs({ root: fixture({ [doc]: `# Documento sin apartados\n\n${DRAFT_NOTICE}\n` }), active: DEFAULT_ACTIVE, privateTermsFile: undefined })
      expect(has(sinApartado, 'D7', doc)).toBe(true)
    }
    const security = (DOCS as Doc[]).find((d) => d.path === 'SECURITY.md') as Doc
    expect(security.draft).toBe(true)
    const sinAviso = lintDocs({ root: fixture({ 'SECURITY.md': body({ ...security, draft: false }) }), active: DEFAULT_ACTIVE, privateTermsFile: undefined })
    expect(has(sinAviso, 'D8', 'SECURITY.md')).toBe(true)
    const sinEnlace = lintDocs({ root: fixture({ 'README.md': '[RUNBOOK.md](RUNBOOK.md)\n[CHANGELOG.md](CHANGELOG.md)\n[SYSADMIN.md](SYSADMIN.md)\n[ARCHITECTURE.md](ARCHITECTURE.md)\n[CONTRIBUTING.md](CONTRIBUTING.md)\n' }), active: DEFAULT_ACTIVE, privateTermsFile: undefined })
    expect(has(sinEnlace, 'D3', 'SECURITY.md')).toBe(true)
  })

  it('REQ-CORE-915 y REQ-CORE-918: ARCHITECTURE.md y CONTRIBUTING.md están activos por defecto (D1, D3 y D7) y su falta o sus apartados rotos fallan', () => {
    for (const doc of ['ARCHITECTURE.md', 'CONTRIBUTING.md']) {
      expect(DEFAULT_ACTIVE.has(doc)).toBe(true)
      expect(DEFAULT_ACTIVE.has(`${doc}#estructura`)).toBe(true)
      const sinDoc = lintDocs({ root: fixture({ [doc]: null }), active: DEFAULT_ACTIVE, privateTermsFile: undefined })
      expect(has(sinDoc, 'D1', doc)).toBe(true)
      const sinApartado = lintDocs({ root: fixture({ [doc]: '# Documento sin apartados\n\nCORE y AUTH. ADR-001.\n' }), active: DEFAULT_ACTIVE, privateTermsFile: undefined })
      expect(has(sinApartado, 'D7', doc)).toBe(true)
    }
    const sinEnlace = lintDocs({ root: fixture({ 'README.md': '[RUNBOOK.md](RUNBOOK.md)\n[CHANGELOG.md](CHANGELOG.md)\n[SYSADMIN.md](SYSADMIN.md)\n' }), active: DEFAULT_ACTIVE, privateTermsFile: undefined })
    expect(has(sinEnlace, 'D3', 'ARCHITECTURE.md')).toBe(true)
    expect(has(sinEnlace, 'D3', 'CONTRIBUTING.md')).toBe(true)
  })

  it('el plan se interpreta: códigos de módulo y fuentes de §7.1 y §7.2', () => {
    expect(planModuleCodes(PLAN)).toEqual(['CORE', 'AUTH'])
    expect(planSources(PLAN).map((s: { block: string }) => s.block)).toEqual(['7.1', '7.1', '7.2'])
  })
})

describe('lint:docs · D1 a D3 (REQ-CORE-915)', () => {
  it('D1: falla si falta un documento de la lista', () => {
    expect(has(run({ 'SECURITY.md': null }), 'D1', 'SECURITY.md')).toBe(true)
    expect(has(run({ 'docs/modulos/_PLANTILLA/api.md': null }), 'D1', '_PLANTILLA/api.md')).toBe(true)
  })
  it('D2: falla con un enlace relativo roto y no con anclas, URL ni código', () => {
    const roto = run({ 'docs/x.md': 'Ver [a](no-existe.md).\n' })
    expect(has(roto, 'D2', 'docs/x.md:1')).toBe(true)
    const bien = run({ 'docs/x.md': '[a](#ancla) [b](https://example.com) `[c](no.md)`\n```\n[d](no.md)\n```\n[e](../README.md#x)\n' })
    expect(has(bien, 'D2')).toBe(false)
  })
  it('D2: un destino que sale de la raíz es error sin consultar su existencia (L-3)', () => {
    const r = run({ 'docs/x.md': '[a](../../etc/passwd)\n' })
    expect(has(r, 'D2', 'docs/x.md:1')).toBe(true)
    expect(has(r, 'D2', 'sale de la raíz')).toBe(true)
  })
  it('walk descarta enlaces simbólicos (L-2)', () => {
    const root = fixture({ 'docs/x.md': 'ok\n' })
    symlinkSync('/etc/hostname', join(root, 'docs', 'enlace.md'))
    const r = lintDocs({ root, active: new Set(ALL_TOKENS), privateTermsFile: undefined })
    expect(r.errors.join('\n')).not.toContain('enlace.md')
  })
  it('REQ-CORE-923: D3 falla si README no enlaza un documento raíz', () => {
    const links = README_TARGETS.filter((t: string) => t !== 'PRIVACY.md').map((t: string) => `[${t}](${t})`).join('\n')
    expect(has(run({ 'README.md': links }), 'D3', 'PRIVACY.md')).toBe(true)
  })
})

describe('lint:docs · D4 a D6 (REQ-CORE-916)', () => {
  it('D4: un ADR sin listar en ARCHITECTURE o en el índice falla; un ADR citado sin fichero también', () => {
    const r = run({ 'docs/adr/ADR-999-nuevo.md': '# ADR-999\n' })
    expect(has(r, 'D4', 'ARCHITECTURE.md')).toBe(true)
    expect(has(r, 'D4', 'docs/adr/README.md')).toBe(true)
    const colgante = run({ 'docs/adr/README.md': '[ADR-001](x) ADR-042\n' })
    expect(has(colgante, 'D4', 'ADR-042')).toBe(true)
  })
  it('D5: falta un código de módulo del §6 del plan', () => {
    expect(has(run({ 'ARCHITECTURE.md': body({ path: 'ARCHITECTURE.md', headings: DOCS.find((d: Doc) => d.path === 'ARCHITECTURE.md').headings }).replace('AUTH', 'X') }), 'D5', 'AUTH')).toBe(true)
  })
  it('D6: una ruta citada inexistente falla; plantillas y comodines no', () => {
    const base = body(DOCS.find((d: Doc) => d.path === 'ARCHITECTURE.md'))
    expect(has(run({ 'ARCHITECTURE.md': `${base}\nVer \`apps/api/no/existe.php\`.\n` }), 'D6')).toBe(true)
    expect(has(run({ 'ARCHITECTURE.md': `${base}\nVer \`apps/*/x\` y \`docs/<MOD>/a.md\` y \`GET /api/health\`.\n` }), 'D6')).toBe(false)
  })
})

describe('lint:docs · D7 y D8 (REQ-CORE-916 a 922, 929; REQ-CORE-921)', () => {
  it('D7: falta un apartado obligatorio', () => {
    const arch = body(DOCS.find((d: Doc) => d.path === 'ARCHITECTURE.md')).replace('## Cómo crece\n', '')
    expect(has(run({ 'ARCHITECTURE.md': arch }), 'D7', 'Cómo crece')).toBe(true)
  })
  it('D7: la plantilla pierde la línea Estado, exige timestampsTz o pierde «intercambiar» (REQ-CORE-929)', () => {
    const p = 'docs/modulos/_PLANTILLA'
    expect(run({ [`${p}/api.md`]: '# API\n' }).errors.some((e: string) => e.includes('api.md') && e.includes('Estado'))).toBe(true)
    expect(has(run({ [`${p}/datos.md`]: '> **Estado**: X\n- [ ] `timestampsTz()`\n' }), 'D7', 'timestampsTz')).toBe(true)
    expect(has(run({ [`${p}/permisos.md`]: '> **Estado**: X\n| Recurso | ver |\n' }), 'D7', 'intercambiar')).toBe(true)
    expect(has(run({ [`${p}/operacion.md`]: '> **Estado**: X\n' }), 'D7', 'Reversión')).toBe(true)
  })
  it('D7: la fila Estado de funcional.md en tabla también vale', () => {
    const f = '| Campo | Valor |\n|---|---|\n| Estado | APROBADO |\n## Cumplimiento\n## E2E real\n'
    expect(run({ 'docs/modulos/_PLANTILLA/funcional.md': f }).errors).toEqual([])
  })
  it('D8: falta el aviso de borrador o difiere del texto exacto', () => {
    const priv = body(DOCS.find((d: Doc) => d.path === 'PRIVACY.md'))
    expect(has(run({ 'PRIVACY.md': priv.replace(DRAFT_NOTICE, '') }), 'D8', 'PRIVACY.md')).toBe(true)
    expect(has(run({ 'PRIVACY.md': priv.replace('SIN VALOR', 'CON VALOR') }), 'D8', 'PRIVACY.md')).toBe(true)
    expect(has(run({ 'docs/security/isms/eipd.md': '# x\n' }), 'D8', 'eipd.md')).toBe(true)
  })
})

describe('lint:docs · D9 (REQ-CORE-926)', () => {
  it.each(['a.pdf', 'b.png', 'c.csv', 'sin-extension'])('falla con %s en docs/cumplimiento y en docs/security', (name) => {
    expect(has(run({ [`docs/cumplimiento/${name}`]: 'x' }), 'D9', name)).toBe(true)
    expect(has(run({ [`docs/security/isms/${name}`]: 'x' }), 'D9', name)).toBe(true)
  })
})

describe('lint:docs · D10 (REQ-CORE-928)', () => {
  const sondas: Record<string, string> = {
    D10a: 'persona.ficticia' + '@' + 'empresa-no-reservada.es',
    D10b: '3f2b8c1d-' + '9a4e-4b7c-8d21-5e6f7a8b9c0d',
    D10c: 'https://prod-00.westeurope.' + 'logic.azure.com' + '/workflows/abc',
    D10d: '12345678Z',
    D10e: 'ghp_' + 'a1B2c3D4e5F6g7H8i9J0k1L2m3N4o5P6q7R8',
  }
  it.each(Object.entries(sondas))('%s falla y la salida no repite el valor', (rule, valor) => {
    const r = run({ 'docs/x.md': `Línea 1\nDato: ${valor}\n` })
    expect(has(r, rule, 'docs/x.md:2')).toBe(true)
    expect(r.errors.join('\n')).not.toContain(valor)
  })
  it('D10d cubre NIE, NIF portugués, IBAN y teléfonos', () => {
    for (const v of ['X1234567L', '123456789', 'ES91 2100 0418 4502 0005 1332', '+34 600 123 456', '+351 912 345 678']) {
      expect(has(run({ 'docs/x.md': `Dato ${v}\n` }), 'D10d', 'docs/x.md:1'), v).toBe(true)
    }
  })
  it('D10e: clave privada', () => {
    const v = '-----BEGIN ' + 'RSA PRIVATE KEY-----'
    expect(has(run({ 'docs/x.md': v }), 'D10e')).toBe(true)
  })
  it.each([
    ['APP_KEY', 'base64:' + 'A1b2C3d4E5f6G7h8I9j0K1l2M3n4O5p6Q7r8S9t0U1v='],
    ['JWT', 'eyJ' + 'hbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.firma'],
    ['asignación', 'PASSWORD' + '=Abcdef123456xyz'],
  ])('D10e (L-3 M-3): %s falla y no se repite', (_n, valor) => {
    const r = run({ 'docs/x.md': `Línea 1\nDato: ${valor}\n` })
    expect(has(r, 'D10e', 'docs/x.md:2')).toBe(true)
    expect(r.errors.join('\n')).not.toContain(valor)
  })
  it('D10e: control negativo, prosa y marcadores no fallan', () => {
    const ok = 'El valor de APP_KEY va en base64: se genera con artisan. TOKEN: pendiente. PASSWORD=<valor> KEY=corta eyJ solo'
    expect(has(run({ 'docs/x.md': ok }), 'D10e')).toBe(false)
  })
  it('D10a: un correo pegado a un carácter de local no se salta el límite izquierdo (L-1)', () => {
    expect(has(run({ 'docs/x.md': 'persona.ficticia' + '@' + 'empresa-no-reservada.es' }), 'D10a')).toBe(true)
    expect(has(run({ 'docs/x.md': 'a@example.com' }), 'D10a')).toBe(false)
  })
  it('lo reservado y lo ficticio no falla', () => {
    const ok = 'a@example.com b@example.org c@x.test d@x.invalid e@host.localhost f@x.example 00000000-0000-0000-0000-000000000000 npm@12.2.3 actions/checkout@v7.0.1 12345678A ghp_ 7 de 9 #119'
    expect(has(run({ 'docs/x.md': ok }), 'D10')).toBe(false)
  })
  it('las tolerancias son una lista cerrada que se pasa al script', () => {
    const v = 'x@' + 'empresa-no-reservada.es'
    expect(has(run({ 'docs/x.md': v }), 'D10a')).toBe(true)
    expect(has(run({ 'docs/x.md': v }, { tolerances: [{ regla: 'D10a', valor: v }] }), 'D10a')).toBe(false)
    expect(has(run({ 'docs/x.md': v }, { tolerances: [{ regla: 'D10a', valor: v, fichero: 'docs/otro.md' }] }), 'D10a')).toBe(true)
  })
  it('D10f: la lista privada es opcional; si existe, se usa y no se imprime el término', () => {
    const termino = 'termino-ficticio-' + 'zzq'
    const sin = run({ 'docs/x.md': `hola ${termino}\n` })
    expect(has(sin, 'D10f')).toBe(false)
    expect(sin.info.join()).toContain('omitida')
    expect(run({ 'docs/x.md': `hola\n` }, { privateTermsFile: join(tmpdir(), 'no-existe-xyz.txt') }).errors).toEqual([])
    const lista = join(fixture({}), 'lista.txt')
    writeFileSync(lista, `# comentario\n\n${termino}\n`)
    const r = run({ 'docs/x.md': `hola\nuno ${termino.toUpperCase()}\n` }, { privateTermsFile: lista })
    expect(has(r, 'D10f', 'docs/x.md:2')).toBe(true)
    expect(r.errors.join('\n').toLowerCase()).not.toContain(termino)
  })
  it('D10f: lista privada ilegible: mensaje fijo sin ruta (L-4)', () => {
    const dir = join(fixture({}), 'ilegible')
    mkdirSync(dir)
    const r = run({ 'docs/x.md': 'hola\n' }, { privateTermsFile: dir })
    expect(r.errors).toEqual([])
    expect(r.info.join()).toContain('ilegible')
    expect(r.info.join()).not.toContain('ilegible:' + dir)
    expect(r.info.join()).not.toContain(dir)
  })
})

describe('lint:docs · D11 y D12 (REQ-CORE-924, 925, 926)', () => {
  const m = 'docs/cumplimiento/matriz-normas.md'
  const draft = (t: string) => `${DRAFT_NOTICE}\n\n## Seguridad de la información\n## Normativa laboral\n## Protección de datos\n## Operación\n${t}`
  it('D11: una fuente del plan sin fila falla', () => {
    expect(has(run({ [m]: draft(MATRIX.replace(/^\| CMP-002.*\n/m, '')) }), 'D11', 'sin fila CMP')).toBe(true)
  })
  it('D11: una fila del §7.2 sin [PVJ] falla', () => {
    expect(has(run({ [m]: draft(MATRIX.replace('[PVJ]', 'sí')) }), 'D11', 'CMP-003')).toBe(true)
  })
  it('D12: CMP repetido, EV repetido y EV colgante fallan', () => {
    expect(has(run({ [m]: draft(`${MATRIX}| CMP-001 | otra |\n`) }), 'D12', 'CMP-001 repetido')).toBe(true)
    expect(has(run({ [m]: draft(`${MATRIX}| CMP-004 | ET art. 38 [PVJ] | EV-077 |\n`) }), 'D12', 'EV-077')).toBe(true)
    expect(has(run({ 'docs/cumplimiento/indice-evidencias.md': `${DRAFT_NOTICE}\n${EVIDENCE}| EV-001 | otra |\n` }), 'D12', 'EV-001 repetido')).toBe(true)
    expect(has(run({ 'docs/cumplimiento/preguntas-abiertas.md': `${DRAFT_NOTICE}\n| CMP-OPEN-01 | a |\n| CMP-OPEN-01 | b |\n` }), 'D12', 'CMP-OPEN-01 repetido')).toBe(true)
  })
})
