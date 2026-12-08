import { readFileSync } from 'node:fs'
import { expect, test, type APIRequestContext } from '@playwright/test'

// Paso 0.9 · INV-003 · E2E real de auditoría, flujos 1 a 3 de la spec §11.3.
// REQ-CORE-085 y 089 (escritura), REQ-CORE-091 y 087 (lectura sensible), REQ-CORE-092 («no encontrado»).
// Mismo montaje que isolation.real.spec.ts: un proceso de API por organización en APP_ENV=testing, con su usuario
// sintético, y rutas de prueba sobre el *fixture* auditable. La semilla deja el manifiesto. La spec §11.3 deja los
// requisitos de consola y de esquema (057, 058) cubiertos por el flujo 1.

interface Org {
  actorUserId: number
  auditItem: { publicId: string; sensitive: string }
}
interface Manifest { organizations: { A: Org; B: Org } }
interface TrailRow { event: string; actor_type: string; actor_user_id: number | null; request_id: string }

function required(name: string): string {
  const value = process.env[name]
  if (!value) throw new Error(`Falta ${name}: el E2E real necesita el manifiesto y las URL de las APIs de A y B (ver compose.yaml, perfil e2e, y ci-e2e-real.yml).`)
  return value
}

const manifest = JSON.parse(readFileSync(required('E2E_MANIFEST'), 'utf-8')) as Manifest
const urls = { A: required('E2E_API_A_URL'), B: required('E2E_API_B_URL') }
const { A, B } = manifest.organizations

const MISSING_ID = '01k00000000000000000000009'
const MALFORMED_ID = 'no-es-un-ulid'
const CLIENT_REQUEST_ID = '01k00000000000000000000001'
const headers = { Accept: 'application/json', 'X-Request-Id': CLIENT_REQUEST_ID }
const items = `${urls.A}/api/_testing/audit/items`

async function get(request: APIRequestContext, url: string) {
  const response = await request.get(url, { headers })
  return { status: response.status(), text: await response.text(), requestId: response.headers()['x-request-id'] }
}

async function trail(request: APIRequestContext, publicId: string): Promise<TrailRow[]> {
  const { status, text } = await get(request, `${items}/${publicId}/trail`)
  expect(status).toBe(200)
  return (JSON.parse(text) as { data: TrailRow[] }).data
}

test('REQ-CORE-085 · REQ-CORE-089 · crear y modificar dejan una fila cada una, con el usuario y el request_id de su respuesta', async ({ request }) => {
  const created = await request.post(items, { headers })
  expect(created.status()).toBe(201)
  const publicId = ((await created.json()) as { data: { public_id: string } }).data.public_id

  const updated = await request.patch(`${items}/${publicId}`, { headers })
  expect(updated.status()).toBe(200)

  const requestIds = [created.headers()['x-request-id'], updated.headers()['x-request-id']]
  expect(requestIds).not.toContain(CLIENT_REQUEST_ID)
  expect(requestIds[0]).not.toBe(requestIds[1])
  expect(await trail(request, publicId)).toEqual([
    { event: 'created', actor_type: 'usuario', actor_user_id: A.actorUserId, request_id: requestIds[0] },
    { event: 'updated', actor_type: 'usuario', actor_user_id: A.actorUserId, request_id: requestIds[1] },
  ])
})

test('REQ-CORE-091 · REQ-CORE-087 · leer el dato sensible lo devuelve y añade exactamente una fila read', async ({ request }) => {
  const { publicId, sensitive } = A.auditItem
  const reads = async () => (await trail(request, publicId)).filter((row) => row.event === 'read')
  const before = (await reads()).length

  const ordinary = await get(request, `${items}/${publicId}`)
  expect(ordinary.status).toBe(200)
  expect(ordinary.text).not.toContain(sensitive)

  const unrecorded = await get(request, `${items}/${publicId}/unrecorded`)
  expect(unrecorded.status).toBe(500)
  expect(unrecorded.text).not.toContain(sensitive)
  expect((await reads()).length).toBe(before)

  const read = await get(request, `${items}/${publicId}/sensitive`)
  expect(read.status).toBe(200)
  expect(read.text).toContain(sensitive)

  const after = await reads()
  expect(after).toHaveLength(before + 1)
  expect(after.at(-1)).toEqual({ event: 'read', actor_type: 'usuario', actor_user_id: A.actorUserId, request_id: read.requestId })
})

for (const [name, suffix] of [['el detalle', ''], ['la lectura sensible', '/sensitive']] as const) {
  test(`REQ-CORE-092 · ${name} de un elemento de B responde a A el mismo 404 que uno inexistente o mal formado`, async ({ request }) => {
    const missing = await get(request, `${items}/${MISSING_ID}${suffix}`)
    expect(missing.status).toBe(404)

    for (const id of [B.auditItem.publicId, MALFORMED_ID]) {
      const other = await get(request, `${items}/${id}${suffix}`)
      expect(other.status).toBe(404)
      expect(other.text).toBe(missing.text)
    }
    expect(missing.text).not.toContain(B.auditItem.sensitive)

    // Control: el elemento existe, y su organización sí lo ve.
    const owner = await get(request, `${urls.B}/api/_testing/audit/items/${B.auditItem.publicId}`)
    expect(owner.status).toBe(200)
  })
}
