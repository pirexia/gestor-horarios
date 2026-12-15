// Reglas de contenido de .github/workflows/scorecard.yml (spec 0.12 §6.9 y §6.12; REQ-CORE-955; DEC-166).
// Se ejecutan como prueba de Vitest (check-scorecard.spec.ts, con sabotaje por regla) y como CLI:
//   node scripts/check-scorecard.mjs
// Analizan el fichero; NO demuestran que el workflow funcione en GitHub (se ve en el primer push a develop).
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { parseYaml } from './mini-yaml.mjs'

export const REQ = 'REQ-CORE-955'
export const DEFAULT_BRANCH = 'develop'
export const ALLOWED_ACTIONS = new Set(['actions/checkout', 'ossf/scorecard-action', 'github/codeql-action/upload-sarif'])
const SHA_RE = /^[0-9a-f]{40}$/

/** @param {any} doc workflow ya analizado @param {string} raw texto original (para el comentario de versión) */
export function checkWorkflow(doc, raw) {
  const errors = []
  const err = (m) => errors.push(`scorecard.yml: ${m} (${REQ})`)
  if (/pull_request_target/.test(raw)) err('usa pull_request_target (prohibido)')
  const on = doc?.on ?? doc?.[true]
  const triggers = Object.keys(on ?? {})
  for (const t of triggers) if (!['push', 'schedule'].includes(t)) err(`disparador no admitido: ${t}`)
  const branches = on?.push?.branches
  if (!Array.isArray(branches) || branches.length !== 1 || branches[0] !== DEFAULT_BRANCH) {
    err(`push debe limitarse a la rama por defecto [${DEFAULT_BRANCH}] (publicar fuera de ella no está permitido)`)
  }
  const sched = on?.schedule
  if (!Array.isArray(sched) || !sched.some((s) => typeof s?.cron === 'string' && s.cron.trim().split(/\s+/).length === 5)) {
    err('falta el disparador semanal (schedule con cron)')
  }
  const top = doc?.permissions
  if (!top || typeof top !== 'object' || Object.keys(top).join() !== 'contents' || top.contents !== 'read') {
    err('permissions de nivel raíz debe ser exactamente {contents: read}')
  }
  const jobs = Object.entries(doc?.jobs ?? {})
  if (jobs.length !== 1) err('debe haber un único job')
  for (const [id, job] of jobs) {
    const p = job.permissions ?? {}
    const allowed = { contents: 'read', 'security-events': 'write', 'id-token': 'write' }
    for (const [k, v] of Object.entries(p)) if (allowed[k] !== v) err(`job ${id}: permiso de más o con nivel distinto: ${k}: ${v}`)
    for (const [k, v] of Object.entries(allowed)) if (p[k] !== v) err(`job ${id}: falta el permiso ${k}: ${v}`)
    for (const step of job.steps ?? []) {
      if (typeof step.uses !== 'string') {
        err(`job ${id}: pasos run no admitidos (la acción restringe los pasos al publicar)`)
        continue
      }
      const [name, ref] = step.uses.split('@')
      if (!ALLOWED_ACTIONS.has(name)) err(`acción no admitida: ${name} (DEC-166)`)
      if (!SHA_RE.test(ref ?? '')) err(`${name} no está fijada por SHA de 40 hex`)
      if (!new RegExp(`${name}@${ref}\\s+#\\s*v\\d`).test(raw)) err(`${name} sin comentario de versión`)
      if (name === 'ossf/scorecard-action') {
        if (String(step.with?.publish_results) !== 'true') err('publish_results debe ser true (repositorio público, id-token: write)')
        if (step.with?.results_format !== 'sarif') err('results_format debe ser sarif')
      }
      if (name === 'github/codeql-action/upload-sarif' && step.with?.sarif_file !== step.with?.sarif_file?.trim()) err('sarif_file inválido')
      if (name === 'actions/checkout' && String(step.with?.['persist-credentials']) !== 'false') err('checkout sin persist-credentials: false')
    }
    const used = (job.steps ?? []).map((s) => (s.uses ?? '').split('@')[0])
    if (!used.includes('ossf/scorecard-action')) err('falta ossf/scorecard-action')
    if (!used.includes('github/codeql-action/upload-sarif')) err('falta la subida SARIF a code scanning')
  }
  return errors
}

export function checkRepository(repo = join(dirname(fileURLToPath(import.meta.url)), '..', '..', '..')) {
  const raw = readFileSync(join(repo, '.github', 'workflows', 'scorecard.yml'), 'utf8')
  return checkWorkflow(parseYaml(raw), raw)
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const errors = checkRepository()
  for (const e of errors) console.error(e)
  process.exit(errors.length ? 1 : 0)
}
