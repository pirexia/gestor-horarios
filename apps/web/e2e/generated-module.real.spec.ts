import { expect, test, type APIRequestContext } from '@playwright/test'

// REQ-CORE-914 · E2E real del módulo generado (spec 0.10, DEC-145 y DEC-147). Contra las APIs reales de A y de B en
// APP_ENV=testing (como isolation.real.spec.ts): el dorado ZFIX (tabla `zfix_things`, migrada en la base del E2E por la
// siembra) con rutas SOLO de testing `api/_testing/zfix/*`. Verifica INV-001 (aislamiento y 404 idéntico) e INV-003
// (la creación deja una fila `created` en la auditoría de la organización). Datos sintéticos.

function required(name: string): string {
  const value = process.env[name]
  if (!value) throw new Error(`Falta ${name}: el E2E real necesita las URL de las APIs de A y B (ver compose.yaml, perfil e2e, y ci-e2e-real.yml).`)
  return value
}

const urls = { A: required('E2E_API_A_URL'), B: required('E2E_API_B_URL') }
const MISSING_ID = '01J99999999999999999999999'

async function call(request: APIRequestContext, method: 'GET' | 'POST', base: string, path: string) {
  const response = await request.fetch(base + path, { method, headers: { Accept: 'application/json' } })
  return { status: response.status(), text: await response.text() }
}

const ids = async (request: APIRequestContext, base: string): Promise<string[]> => {
  const { status, text } = await call(request, 'GET', base, '/api/_testing/zfix/things')
  expect(status).toBe(200)
  return (JSON.parse(text) as { data: { public_id: string }[] }).data.map((r) => r.public_id)
}

const created = async (request: APIRequestContext, base: string): Promise<number> => {
  const { status, text } = await call(request, 'GET', base, '/api/_testing/zfix/audit-count')
  expect(status).toBe(200)
  return (JSON.parse(text) as { data: { created: number } }).data.created
}

const rawCount = async (request: APIRequestContext, base: string): Promise<number> => {
  const { status, text } = await call(request, 'GET', base, '/api/_testing/zfix/raw-count')
  expect(status).toBe(200)
  return (JSON.parse(text) as { data: { count: number } }).data.count
}

test('REQ-CORE-914 · una fila creada como A solo la ve A, B recibe un 404 idéntico al de una inexistente y la auditoría de A sube en uno', async ({ request }) => {
  const auditBeforeA = await created(request, urls.A)
  const auditBeforeB = await created(request, urls.B)
  const idsBeforeB = await ids(request, urls.B)
  const rawBeforeA = await rawCount(request, urls.A)
  const rawBeforeB = await rawCount(request, urls.B)

  const creation = await call(request, 'POST', urls.A, '/api/_testing/zfix/things')
  expect(creation.status).toBe(201)
  const publicId = (JSON.parse(creation.text) as { data: { public_id: string } }).data.public_id
  expect(publicId).toMatch(/^[0-9a-z]{26}$/)

  // Como A: aparece en el listado y el detalle responde 200.
  expect(await ids(request, urls.A)).toContain(publicId)
  expect((await call(request, 'GET', urls.A, `/api/_testing/zfix/things/${publicId}`)).status).toBe(200)

  // Como B: no aparece, y su public_id es un 404 idéntico al de uno inexistente.
  const listedByB = await ids(request, urls.B)
  expect(listedByB).not.toContain(publicId)
  expect(listedByB).toEqual(idsBeforeB)
  const missing = await call(request, 'GET', urls.B, `/api/_testing/zfix/things/${MISSING_ID}`)
  const foreign = await call(request, 'GET', urls.B, `/api/_testing/zfix/things/${publicId}`)
  expect(missing.status).toBe(404)
  expect(foreign.status).toBe(404)
  expect(foreign.text).toBe(missing.text)
  expect(foreign.text).not.toContain(publicId)

  // RLS (INV-001, barrera primaria): una consulta SIN el modelo tampoco ve filas de la otra organización.
  expect(await rawCount(request, urls.A)).toBe(rawBeforeA + 1)
  expect(await rawCount(request, urls.B)).toBe(rawBeforeB)

  // Auditoría (INV-003): +1 fila `created` en A, ninguna en B.
  expect(await created(request, urls.A)).toBe(auditBeforeA + 1)
  expect(await created(request, urls.B)).toBe(auditBeforeB)
})

test('REQ-CORE-914 · la API sin variable (la de la SPA) no tiene las rutas del dorado', async ({ request, baseURL }) => {
  const list = await call(request, 'GET', baseURL!, '/api/_testing/zfix/things')
  const create = await call(request, 'POST', baseURL!, '/api/_testing/zfix/things')

  expect(list.status).toBe(404)
  expect(create.status).toBe(404)
})
