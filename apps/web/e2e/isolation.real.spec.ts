import { readFileSync } from 'node:fs'
import { expect, test, type APIRequestContext } from '@playwright/test'

// REQ-CORE-054 · E2E real de aislamiento entre organizaciones (paso 0.7, DEC-30 a DEC-33).
// Contra procesos de API reales en APP_ENV=testing, uno por organización: el resolutor de prueba toma la organización
// de una variable del PROCESO (ID interno), nunca de la petición (DEC-24, D-36). El manifiesto lo escribe la semilla
// (apps/api/tests/Fixtures/E2E/seed.php) con datos sintéticos.

interface Parent { publicId: string; code: string }
interface Org { internalId: number; publicId: string; sentinel: string; parents: Parent[] }
interface Manifest { organizations: { A: Org; B: Org } }

function required(name: string): string {
  const value = process.env[name]
  if (!value) throw new Error(`Falta ${name}: el E2E real necesita el manifiesto y las URL de las APIs de A y B (ver compose.yaml, perfil e2e, y ci-e2e-real.yml).`)
  return value
}

const manifest = JSON.parse(readFileSync(required('E2E_MANIFEST'), 'utf-8')) as Manifest
const urls = { A: required('E2E_API_A_URL'), B: required('E2E_API_B_URL') }
const { A, B } = manifest.organizations

function firstParent(org: Org): Parent {
  const first = org.parents[0]
  if (!first) throw new Error('El manifiesto no trae filas para la organización.')
  return first
}

const MISSING_ID = '01J99999999999999999999999'

async function get(request: APIRequestContext, base: string, path: string, headers: Record<string, string> = {}) {
  const response = await request.get(base + path, { headers: { Accept: 'application/json', ...headers } })
  return { status: response.status(), text: await response.text() }
}

for (const [key, own, other] of [['A', A, B], ['B', B, A]] as const) {
  test.describe(`identificado como ${key}`, () => {
    test(`REQ-CORE-054 · el listado solo trae filas de ${key} y ningún centinela ajeno`, async ({ request }) => {
      const { status, text } = await get(request, urls[key], '/api/_testing/probe-parents')

      expect(status).toBe(200)
      const rows = (JSON.parse(text) as { data: { public_id: string; code: string; secret_note: string }[] }).data
      expect(rows).toHaveLength(own.parents.length)
      expect(rows.map((r) => r.secret_note)).toEqual(own.parents.map(() => own.sentinel))
      expect(rows.map((r) => r.public_id).sort()).toEqual(own.parents.map((p) => p.publicId).sort())
      expect(text).not.toContain(other.sentinel)
      for (const p of other.parents) expect(text).not.toContain(p.publicId)
    })

    test(`REQ-CORE-054 · el detalle propio responde 200 y el de ${key === 'A' ? 'B' : 'A'} da 404 idéntico a una fila inexistente`, async ({ request }) => {
      const mine = await get(request, urls[key], `/api/_testing/probe-parents/${firstParent(own).publicId}`)
      expect(mine.status).toBe(200)
      expect(mine.text).toContain(own.sentinel)

      const missing = await get(request, urls[key], `/api/_testing/probe-parents/${MISSING_ID}`)
      expect(missing.status).toBe(404)

      for (const p of other.parents) {
        const foreign = await get(request, urls[key], `/api/_testing/probe-parents/${p.publicId}`)
        expect(foreign.status).toBe(404)
        expect(foreign.text).toBe(missing.text)
        expect(foreign.text).not.toContain(other.sentinel)
      }
    })

    test(`REQ-CORE-054 · una cabecera del cliente no cambia la organización (D-36)`, async ({ request }) => {
      const headers = { 'X-Organization-Id': String(other.internalId), 'X-Organization': other.publicId }
      const { status, text } = await get(request, urls[key], '/api/_testing/probe-parents', headers)

      expect(status).toBe(200)
      expect(text).toContain(own.sentinel)
      expect(text).not.toContain(other.sentinel)
    })
  })
}

test('REQ-CORE-054 · las APIs de A y B tienen APP_KEY y cifran (el .env de desarrollo no se monta)', async ({ request }) => {
  for (const base of [urls.A, urls.B]) {
    const { status, text } = await get(request, base, '/api/_testing/crypt-probe')
    expect(status).toBe(200)
    expect(JSON.parse(text)).toEqual({ ok: true })
  }
})

test('REQ-CORE-050 · REQ-CORE-054 · la API sin variable (la de la SPA) no tiene rutas de prueba', async ({ request, baseURL }) => {
  const list = await get(request, baseURL!, '/api/_testing/probe-parents')
  const detail = await get(request, baseURL!, `/api/_testing/probe-parents/${firstParent(A).publicId}`)

  expect(list.status).toBe(404)
  expect(detail.status).toBe(404)
  for (const body of [list.text, detail.text]) {
    expect(body).not.toContain(A.sentinel)
    expect(body).not.toContain(B.sentinel)
  }
})
