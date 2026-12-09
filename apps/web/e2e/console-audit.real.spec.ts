import { execSync } from 'node:child_process'
import { expect, test } from '@playwright/test'

// Paso 0.9 · INV-003 · E2E real de consola: REQ-CORE-093 (rastro de plataforma de la purga de colas) y
// REQ-CORE-094 (sincronización de plantillas auditada, una fila por rol). Los comandos de plataforma se ejecutan contra la
// base real del E2E por la vía SOLO DE TESTING tests/Fixtures/E2E/console.php (E2E_CONSOLE, ver SYSADMIN.md §5) y sus
// rastros se leen con ella como `horarios_owner`. Datos solo sintéticos. No usa la SPA ni las APIs de A y B.

interface TrailRow { id: number; event: string; actor_type: string; affected_organization_id: number | null; request_id: string; context: Record<string, unknown> }
interface AuditRow { actor_type: string; actor_user_id: number | null; event: string; auditable_type: string; auditable_id: number; changes: Record<string, unknown>; context: Record<string, unknown> }
interface Snapshot { platform: TrailRow[]; audit: { A: AuditRow[]; B: AuditRow[] }; jobs: Record<string, number> }
interface Prepared extends Snapshot { organizations: Record<'A' | 'B', { internalId: number; publicId: string; roles: Record<string, number> }> }
interface Run extends Snapshot { exitCode: number; output: string }

const consoleCommand = process.env.E2E_CONSOLE
if (!consoleCommand) throw new Error('Falta E2E_CONSOLE: la vía de testing de consola del E2E real (ver compose.yaml, servicio e2e-console, y ci-e2e-real.yml).')

function consoleRun<T>(action: string, ...args: string[]): T {
  const stdout = execSync([consoleCommand, action, ...args].join(' '), { encoding: 'utf-8', maxBuffer: 16 * 1024 * 1024, stdio: ['ignore', 'pipe', 'inherit'] })
  const line = stdout.split('\n').reverse().find((l) => l.startsWith('E2E_CONSOLE_RESULT='))
  if (!line) throw new Error('La consola del E2E no devolvió resultado.')
  return JSON.parse(line.slice('E2E_CONSOLE_RESULT='.length)) as T
}

function roleId(roles: Record<string, number>, key: string): number {
  const id = roles[key]
  if (id === undefined) throw new Error(`Falta el rol de sistema ${key} en el estado preparado.`)
  return id
}

test.describe.configure({ mode: 'serial' })

let prepared: Prepared
let baseline = 0

test.beforeAll(() => {
  prepared = consoleRun<Prepared>('prepare')
  baseline = Math.max(0, ...prepared.platform.map((row) => row.id))
})

test('REQ-CORE-093 · la purga de colas de A deja la fila de inicio y la de fin en platform_audit_logs, sin payloads, y solo borra lo de A', () => {
  const A = prepared.organizations.A
  expect(prepared.jobs).toEqual({ [A.internalId]: 3, [prepared.organizations.B.internalId]: 1 })

  const run = consoleRun<Run>('purge', A.publicId)

  expect(run.exitCode, run.output).toBe(0)
  const rows = run.platform.filter((row) => row.id > baseline)
  expect(rows.map((row) => row.event)).toEqual(['queue.purge_started', 'queue.purge_finished'])
  const [started, finished] = rows
  if (!started || !finished) throw new Error('Faltan las filas de inicio y de fin.')
  for (const row of rows) {
    expect(row.actor_type).toBe('consola')
    expect(row.affected_organization_id).toBe(A.internalId)
    expect(row.context).toMatchObject({ origin: 'console', command: 'organizations:purge-queue' })
  }
  expect(started.request_id).toBe(finished.request_id)
  expect(finished.context).toMatchObject({ jobs_deleted: 2, failed_jobs_deleted: 0, reserved_skipped: 1, unattributable: 0 })
  expect(JSON.stringify(rows)).not.toContain('CENTINELA-SINTETICO')
  // Solo se borran los trabajos de A que no estaban reservados; los de B quedan intactos.
  expect(run.jobs).toEqual({ [A.internalId]: 1, [prepared.organizations.B.internalId]: 1 })
})

test('REQ-CORE-094 · roles:sync-templates deja una fila por rol de sistema modificado en el audit_logs de cada organización, y la segunda ejecución no añade', () => {
  const run = consoleRun<Run>('sync')

  expect(run.exitCode, run.output).toBe(0)
  for (const key of ['A', 'B'] as const) {
    const { roles } = prepared.organizations[key]
    const expected: [number, Record<string, unknown>][] = [
      [roleId(roles, 'empleado'), {
        'fic.cuadrante.editar': { before: 'organizacion', after: 'propio' },
        'fic.cuadrante.publicar': { before: 'propio' },
        'fic.cuadrante.ver': { after: 'equipo' },
      }],
      [roleId(roles, 'rrhh'), { 'fic.cuadrante.ver': { after: 'organizacion' } }],
    ]
    expected.sort((a, b) => a[0] - b[0])
    const rows = run.audit[key]
    expect(rows.map((row) => [row.auditable_id, row.changes])).toEqual(expected)
    for (const row of rows) {
      expect(row).toMatchObject({ actor_type: 'sistema', actor_user_id: null, event: 'role_permissions.synced', auditable_type: 'role' })
      expect(row.context).toEqual({ origin: 'console', command: 'roles:sync-templates' })
    }
    // El rol no afectado no deja fila, y las filas de una organización no mencionan roles de la otra.
    expect(rows.map((row) => row.auditable_id)).not.toContain(roleId(roles, 'visualizador'))
  }
  const other = (key: 'A' | 'B') => (key === 'A' ? 'B' : 'A')
  for (const key of ['A', 'B'] as const) {
    const foreign = Object.values(prepared.organizations[other(key)].roles)
    expect(run.audit[key].map((row) => row.auditable_id).filter((id) => foreign.includes(id))).toEqual([])
  }

  const second = consoleRun<Run>('sync')
  expect(second.exitCode, second.output).toBe(0)
  expect(second.audit).toEqual(run.audit)
})
