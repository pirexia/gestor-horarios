import { readFileSync } from 'node:fs'
import { expect, test, type APIRequestContext } from '@playwright/test'

// REQ-CORE-082 · E2E real de aislamiento sobre la tabla real `branches` (paso 0.8, DEC-74).
// Mismo montaje que isolation.real.spec.ts: un proceso de API por organización en APP_ENV=testing y rutas de prueba.
// La semilla (apps/api/tests/Fixtures/E2E/seed.php) crea A y B con branches sintéticas de códigos iguales y deja en el
// nombre el centinela de cada organización.

interface Branch { publicId: string; code: string }
interface Org { internalId: number; publicId: string; sentinel: string; branches: Branch[] }
interface Manifest { organizations: { A: Org; B: Org } }

function required(name: string): string {
  const value = process.env[name]
  if (!value) throw new Error(`Falta ${name}: el E2E real necesita el manifiesto y las URL de las APIs de A y B (ver compose.yaml, perfil e2e, y ci-e2e-real.yml).`)
  return value
}

const manifest = JSON.parse(readFileSync(required('E2E_MANIFEST'), 'utf-8')) as Manifest
const urls = { A: required('E2E_API_A_URL'), B: required('E2E_API_B_URL') }
const { A, B } = manifest.organizations

function firstBranch(org: Org): Branch {
  const first = org.branches[0]
  if (!first) throw new Error('El manifiesto no trae branches para la organización.')
  return first
}

const MISSING_ID = '01m99999999999999999999999'

async function get(request: APIRequestContext, base: string, path: string) {
  const response = await request.get(base + path, { headers: { Accept: 'application/json' } })
  return { status: response.status(), text: await response.text() }
}

for (const [key, own, other] of [['A', A, B], ['B', B, A]] as const) {
  test.describe(`identificado como ${key}`, () => {
    test(`REQ-CORE-082 · el listado de branches solo trae las de ${key} y ningún centinela ajeno`, async ({ request }) => {
      const { status, text } = await get(request, urls[key], '/api/_testing/branches')

      expect(status).toBe(200)
      const rows = (JSON.parse(text) as { data: { public_id: string; code: string; name: string }[] }).data
      expect(rows.map((r) => ({ publicId: r.public_id, code: r.code }))).toEqual(own.branches)
      expect(rows.map((r) => r.name)).toEqual(own.branches.map(() => own.sentinel))
      expect(text).not.toContain(other.sentinel)
      for (const b of other.branches) expect(text).not.toContain(b.publicId)
    })

    test(`REQ-CORE-082 · el detalle de una branch propia responde 200 y el de una de ${key === 'A' ? 'B' : 'A'} da 404 idéntico a una inexistente`, async ({ request }) => {
      const mine = await get(request, urls[key], `/api/_testing/branches/${firstBranch(own).publicId}`)
      expect(mine.status).toBe(200)
      expect(mine.text).toContain(own.sentinel)

      const missing = await get(request, urls[key], `/api/_testing/branches/${MISSING_ID}`)
      expect(missing.status).toBe(404)

      for (const b of other.branches) {
        const foreign = await get(request, urls[key], `/api/_testing/branches/${b.publicId}`)
        expect(foreign.status).toBe(404)
        expect(foreign.text).toBe(missing.text)
        expect(foreign.text).not.toContain(other.sentinel)
      }
    })
  })
}

test('REQ-CORE-082 · la API sin variable (la de la SPA) no tiene las rutas de prueba de branches', async ({ request, baseURL }) => {
  const list = await get(request, baseURL!, '/api/_testing/branches')
  const detail = await get(request, baseURL!, `/api/_testing/branches/${firstBranch(A).publicId}`)

  expect(list.status).toBe(404)
  expect(detail.status).toBe(404)
  for (const body of [list.text, detail.text]) {
    expect(body).not.toContain(A.sentinel)
    expect(body).not.toContain(B.sentinel)
  }
})
