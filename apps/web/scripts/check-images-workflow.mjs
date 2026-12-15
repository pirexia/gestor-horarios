// Reglas de contenido de las imágenes de contenedor y de su workflow (spec 0.12 §6.1, §6.2 y §8; REQ-CORE-939 a 944).
// Se ejecutan como prueba de Vitest (check-images-workflow.spec.ts, con sabotaje por regla) y como CLI:
//   node scripts/check-images-workflow.mjs        comprueba Containerfile, renovate.json y .github/workflows/build-images.yml
// Analizan los ficheros; NO demuestran que el workflow funcione en GitHub (publicar, firmar y verificar se ven en el primer
// `push` a develop, ver el informe de la entrega 3).
import { existsSync, readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { parseYaml } from './mini-yaml.mjs'

export const REQ = {
  digest: 'REQ-CORE-939',
  pr: 'REQ-CORE-940',
  publish: 'REQ-CORE-941',
  sbom: 'REQ-CORE-942',
  sign: 'REQ-CORE-943',
  scan: 'REQ-CORE-944',
}

/** Nombres de job nuevos (OPEN-12-09: candidatos a check requerido; no se renombra ninguno existente, DEC-180). */
export const JOB_NAMES = {
  images: 'Imágenes (build, contenido y Trivy)',
  publish: 'Publicar imágenes (GHCR, SBOM y firma)',
  promote: 'Promocionar imágenes (etiqueta sobre el mismo digest)',
}

/** Acciones de terceros admitidas y su justificación (DEC-166, §6.12). Cualquier otra acción en este workflow es un error. */
export const ALLOWED_ACTIONS = new Set(['actions/checkout', 'aquasecurity/trivy-action', 'sigstore/cosign-installer'])

const SHA_RE = /^[0-9a-f]{40}$/
const DIGEST_RE = /@sha256:[0-9a-f]{64}$/

/** `FROM` y `COPY --from=` de un Containerfile: toda imagen externa con etiqueta legible Y digest (REQ-CORE-939). */
export function checkContainerfile(text, label = 'Containerfile') {
  const errors = []
  const aliases = new Set()
  const lines = text.split('\n').map((l) => l.trim())
  for (const line of lines) {
    const from = line.match(/^FROM\s+(?:--\S+\s+)*(\S+)(?:\s+AS\s+(\S+))?/i)
    const copy = line.match(/^COPY\s+(?:--\S+\s+)*--from=(\S+)/i)
    const ref = from?.[1] ?? copy?.[1]
    if (ref !== undefined && !aliases.has(ref) && ref !== 'scratch' && !/^\d+$/.test(ref)) {
      if (!/:[^/]+$/.test(ref.replace(/@.*$/, ''))) errors.push(`${label}: ${ref} sin etiqueta legible antes del digest (${REQ.digest}, DEC-167)`)
      if (!DIGEST_RE.test(ref)) errors.push(`${label}: ${ref} sin digest sha256 de 64 hex (${REQ.digest}, DEC-167)`)
    }
    if (from?.[2]) aliases.add(from[2])
  }
  return errors
}

/** `renovate.json` mantiene los digests de los Containerfile (REQ-CORE-939). */
export function checkRenovate(config) {
  const rules = config?.packageRules ?? []
  const rule = rules.find((r) => Array.isArray(r.matchManagers) && r.matchManagers.includes('dockerfile') && r.pinDigests === true)
  return rule ? [] : [`renovate.json: falta la regla {matchManagers:[dockerfile], pinDigests:true} (${REQ.digest}, DEC-167)`]
}

const stepsOf = (job) => job?.steps ?? []
const runOf = (step) => (typeof step.run === 'string' ? step.run : '')
const allRuns = (job) => stepsOf(job).map(runOf).join('\n')
const writeScopes = (perm) =>
  perm && typeof perm === 'object' ? Object.entries(perm).filter(([, v]) => v === 'write').map(([k]) => k) : []
const indexOfStep = (job, pred) => stepsOf(job).findIndex(pred)

/** Posición de la primera aparición de `needle` en el texto de los `run` del job (-1 si no aparece). */
const at = (job, needle) => allRuns(job).indexOf(needle)

/** Toda verificación cosign (firma y atestación) ata el commit con --certificate-github-workflow-sha "$COMMIT_SHA". */
function pinCommit(id, runs) {
  const errors = []
  for (const cmd of ['cosign verify --certificate-identity', 'cosign verify-attestation']) {
    const lines = runs.split('\n').filter((l) => l.includes(cmd))
    if (lines.length === 0 || lines.some((l) => !l.includes('--certificate-github-workflow-sha "$COMMIT_SHA"'))) {
      errors.push(`job ${id}: «${cmd}» debe llevar --certificate-github-workflow-sha "$COMMIT_SHA" (la verificación ata el commit) (${REQ.sign})`)
    }
  }
  return errors
}

/**
 * Reglas del workflow `build-images.yml`. `raw` es el texto (para comentarios); `wf` el árbol de `parseYaml`.
 * Devuelve la lista de infracciones; vacía si cumple.
 */
export function checkWorkflow(wf, raw) {
  const e = []
  const jobs = wf?.jobs ?? {}
  const on = wf?.on ?? {}

  // --- Disparadores (§6.2) ---------------------------------------------------------------------------------------------
  if (!('pull_request' in on)) e.push(`falta el disparador pull_request (${REQ.pr})`)
  if ('pull_request_target' in on) e.push('pull_request_target prohibido: ejecutaría código de un PR con permisos de escritura')
  const push = on.push ?? {}
  for (const b of ['develop', 'staging', 'main']) {
    if (!(push.branches ?? []).includes(b)) e.push(`push no incluye la rama ${b} (${REQ.publish})`)
  }
  if (!(push.tags ?? []).some((t) => /\[0-9\]\+\\?\.\[0-9\]\+\\?\.\[0-9\]\+/.test(t))) e.push(`push no incluye la etiqueta semver vX.Y.Z (${REQ.publish})`)
  const cron = (on.schedule ?? [])[0]?.cron
  if (!cron || !/^\S+ \S+ \S+ \S+ [0-7]$/.test(cron)) e.push(`schedule: falta un cron semanal (día de la semana fijo) (${REQ.scan})`)

  // --- Permisos mínimos por job ----------------------------------------------------------------------------------------
  if (JSON.stringify(wf?.permissions) !== JSON.stringify({ contents: 'read' })) e.push('permissions del workflow debe ser solo {contents: read}')
  for (const [id, job] of Object.entries(jobs)) {
    if (!job.permissions || typeof job.permissions !== 'object') {
      e.push(`job ${id}: sin permissions propios (no hereda en silencio)`)
      continue
    }
    if (job.permissions.contents !== 'read') e.push(`job ${id}: contents debe ser read`)
    const writes = writeScopes(job.permissions)
    for (const scope of writes) {
      const ok = (scope === 'packages' && ['publish', 'promote'].includes(id)) || (scope === 'id-token' && id === 'publish')
      if (!ok) e.push(`job ${id}: permiso ${scope}: write no admitido (packages solo en publish y promote; id-token solo en publish)`)
    }
    for (const [scope, level] of Object.entries(job.permissions)) {
      if (!['read', 'write', 'none'].includes(level)) e.push(`job ${id}: permiso ${scope} con valor ${level}`)
    }
  }
  if (jobs.publish && !(writeScopes(jobs.publish.permissions).includes('packages') && writeScopes(jobs.publish.permissions).includes('id-token'))) {
    e.push(`job publish: necesita packages: write e id-token: write (firma sin claves) (${REQ.sign})`)
  }
  if (jobs.promote && writeScopes(jobs.promote.permissions).includes('id-token')) e.push('job promote: no firma, no necesita id-token')

  // --- Acciones: SHA de 40 hex y lista cerrada -------------------------------------------------------------------------
  const usedActions = new Set()
  for (const [id, job] of Object.entries(jobs)) {
    if (job.uses !== undefined) e.push(`job ${id}: workflow reutilizable no admitido (uses a nivel de job)`)
    for (const step of stepsOf(job)) {
      if (typeof step.uses !== 'string') continue
      const [name, ref = ''] = step.uses.split('@')
      usedActions.add(name)
      if (!SHA_RE.test(ref)) e.push(`job ${id}: acción ${step.uses} sin SHA de 40 hex`)
      if (!ALLOWED_ACTIONS.has(name)) e.push(`job ${id}: acción ${name} fuera de la lista admitida (DEC-166, §6.12)`)
    }
  }
  for (const line of raw.split('\n')) {
    const m = line.match(/uses:\s*(\S+)@([0-9a-f]{40})(.*)$/)
    if (m && !/#\s*v?\d+(\.\d+)*/.test(m[3])) e.push(`acción ${m[1]} sin comentario con su versión legible`)
  }
  if (usedActions.has('sigstore/cosign-installer')) {
    const idx = raw.indexOf('uses: sigstore/cosign-installer')
    const before = raw.slice(Math.max(0, idx - 700), idx)
    if (!/DEC-166/.test(before) || !/Apache-2\.0/.test(before)) e.push('cosign-installer sin comentario de justificación (DEC-166, licencia) justo antes del primer uso')
    for (const [id, job] of Object.entries(jobs)) {
      for (const step of stepsOf(job).filter((s) => String(s.uses).startsWith('sigstore/cosign-installer'))) {
        if (!/^v\d+\.\d+\.\d+$/.test(step.with?.['cosign-release'] ?? '')) e.push(`job ${id}: cosign-installer sin cosign-release fijado (vX.Y.Z)`)
      }
    }
  }

  // --- Sin PAT ni secretos (plan §10) ----------------------------------------------------------------------------------
  const secretRefs = [...raw.matchAll(/secrets\.([A-Za-z0-9_]+)/g)].map((m) => m[1])
  for (const s of secretRefs) if (s !== 'GITHUB_TOKEN') e.push(`secreto ${s} no admitido: solo GITHUB_TOKEN, sin PAT (plan §10)`)
  if (/secrets:\s*inherit/.test(raw)) e.push('secrets: inherit prohibido')
  if (/\bPAT\b|personal[-_ ]access/i.test(raw.replace(/sin PAT/gi, ''))) e.push('mención a un PAT fuera de la frase «sin PAT»')

  // --- Nombre de imagen: propietario del repositorio, sin literales de empresa ----------------------------------------------
  for (const m of raw.matchAll(/ghcr\.io\/([^\s"'/$]+)/g)) e.push(`literal ghcr.io/${m[1]}: usa github.repository_owner (sin nombres de empresa)`)
  const prefixes = raw.match(/ghcr\.io\/\$\{GITHUB_REPOSITORY_OWNER,,\}\/gestor-horarios/g) ?? []
  if (prefixes.length < 2) e.push('el nombre de imagen debe construirse con ghcr.io/${GITHUB_REPOSITORY_OWNER,,}/gestor-horarios (minúsculas)')

  // --- Job de PR: construye, comprueba, escanea y NO publica (REQ-940) -----------------------------------------------------
  const images = jobs.images
  if (!images) e.push(`falta el job images (${REQ.pr})`)
  else {
    if (images.name !== JOB_NAMES.images) e.push(`job images: nombre ${images.name} distinto de «${JOB_NAMES.images}» (OPEN-12-09)`)
    if (!/pull_request/.test(String(images.if))) e.push('job images: debe correr en pull_request')
    for (const t of ['api', 'web']) {
      if (!new RegExp(`docker build --target prod -f infra/containers/${t}/Containerfile`).test(allRuns(images))) e.push(`job images: no construye la etapa prod de ${t} (${REQ.pr})`)
      if (!new RegExp(`check-images\\.sh image ${t} `).test(allRuns(images))) e.push(`job images: no ejecuta la comprobación de contenido con control positivo de ${t} (${REQ.pr})`)
      if (!stepsOf(images).some((s) => String(s.uses).startsWith('aquasecurity/trivy-action') && String(s.with?.['image-ref']).includes(`horarios-${t}:`))) e.push(`job images: no escanea la imagen ${t} con Trivy (${REQ.pr})`)
    }
    if (/docker push|docker login|cosign|imagetools create|buildx build/.test(allRuns(images))) e.push(`job images: no puede publicar, autenticarse ni firmar (${REQ.pr})`)
    if (images.permissions?.packages !== undefined || images.permissions?.['id-token'] !== undefined) e.push('job images: solo contents: read')
  }

  // --- Trivy: parámetros exactos en TODOS los escaneos (REQ-940, REQ-944) ------------------------------------------------
  for (const [id, job] of Object.entries(jobs)) {
    for (const step of stepsOf(job).filter((s) => String(s.uses).startsWith('aquasecurity/trivy-action'))) {
      const w = step.with ?? {}
      if (w.format === 'cyclonedx') continue // SBOM: no es un escaneo de vulnerabilidades
      if (w['scan-type'] !== 'image') e.push(`job ${id}: Trivy con scan-type distinto de image`)
      if (w.severity !== 'HIGH,CRITICAL') e.push(`job ${id}: Trivy sin severity HIGH,CRITICAL`)
      if (w['ignore-unfixed'] !== true) e.push(`job ${id}: Trivy sin ignore-unfixed: true`)
      if (w['exit-code'] !== '1') e.push(`job ${id}: Trivy sin exit-code "1"`)
      if (w.trivyignores !== '.trivyignore') e.push(`job ${id}: Trivy sin trivyignores: .trivyignore`)
    }
  }

  // --- Publicación: solo push a develop, escanea antes de subir, firma, atesta y verifica (REQ-941 a 943) --------------------------
  const publish = jobs.publish
  if (!publish) e.push(`falta el job publish (${REQ.publish})`)
  else {
    const cond = String(publish.if)
    if (!(cond.includes("github.event_name == 'push'") && cond.includes("github.ref == 'refs/heads/develop'"))) e.push(`job publish: solo en push a refs/heads/develop (${REQ.publish})`)
    if (/pull_request|staging|main|schedule/.test(cond)) e.push('job publish: la condición no puede mencionar PR, staging, main ni schedule')
    if (!String(publish.needs).includes('images')) e.push('job publish: debe depender de images (nada se publica si falla la verificación)')
    if (publish.name !== JOB_NAMES.publish) e.push(`job publish: nombre distinto de «${JOB_NAMES.publish}»`)
    const runs = allRuns(publish)
    const shas = (runs.match(/sha-\$\{COMMIT_SHA\}/g) ?? []).length
    if (shas < 2 || /:latest|\$\{?GITHUB_REF/.test(runs)) e.push(`job publish: etiqueta sha-<commit completo> y nada de latest ni de la rama (${REQ.publish})`)
    if (!stepsOf(publish).some((s) => s.env?.COMMIT_SHA === '${{ github.sha }}' && /docker push/.test(runOf(s)))) e.push('job publish: COMMIT_SHA debe ser github.sha (40 hex)')
    const iPush = at(publish, 'docker push')
    const iSign = at(publish, 'cosign sign')
    const iAttest = at(publish, 'cosign attest')
    const iVerify = at(publish, 'cosign verify --certificate-identity')
    const iVerifyAtt = at(publish, 'cosign verify-attestation')
    if (!(iPush >= 0 && iSign > iPush)) e.push(`job publish: debe firmar después de subir (${REQ.sign})`)
    if (!(iAttest > iSign)) e.push(`job publish: debe atestar el SBOM después de firmar (${REQ.sbom})`)
    if (!(iVerify > iAttest && iVerifyAtt > iVerify)) e.push(`job publish: debe verificar la firma y la atestación tras firmar (${REQ.sign})`)
    if (!/cosign sign --yes "\$\{image\}@\$\{digest\}"/.test(runs) || !/cosign attest [^\n]*"\$\{image\}@\$\{digest\}"/.test(runs)) e.push(`job publish: firma y atestación van sobre el digest, no sobre la etiqueta (${REQ.sign})`)
    if (!/--type cyclonedx --predicate "sbom-\$\{name\}\.cdx\.json"/.test(runs)) e.push(`job publish: atestación del SBOM CycloneDX ausente (${REQ.sbom})`)
    if (stepsOf(publish).filter((s) => String(s.uses).startsWith('aquasecurity/trivy-action') && s.with?.format === 'cyclonedx').length !== 2) e.push(`job publish: falta el SBOM de api y de web con Trivy (${REQ.sbom})`)
    const firstPushStep = indexOfStep(publish, (s) => /docker push/.test(runOf(s)))
    const lastTrivy = Math.max(...stepsOf(publish).map((s, i) => (String(s.uses).startsWith('aquasecurity/trivy-action') ? i : -1)))
    if (!(firstPushStep > lastTrivy && lastTrivy >= 0)) e.push(`job publish: el escaneo y el SBOM van antes de subir (${REQ.pr})`)
    const identity = 'https://github.com/${GITHUB_REPOSITORY}/.github/workflows/build-images.yml@refs/heads/develop'
    if (!runs.includes(`identity="${identity}"`)) e.push(`job publish: identidad de firma debe ser ${identity} (${REQ.sign})`)
    if (!runs.includes('issuer="https://token.actions.githubusercontent.com"')) e.push(`job publish: emisor OIDC de GitHub ausente (${REQ.sign})`)
    e.push(...pinCommit('publish', runs))
    // La etiqueta sha-<commit> es inmutable: se comprueba que no existe ANTES de subir, y solo «no existe» deja continuar.
    const iExists = runs.indexOf('imagetools inspect "${image}:sha-${COMMIT_SHA}"')
    if (!(iExists >= 0 && iExists < iPush)) e.push(`job publish: debe comprobar que sha-<commit> no existe antes de subir (no se sobrescribe) (${REQ.publish})`)
    if (!/if \[ "\$status" = 0 \]; then\n[^\n]*\n\s*exit 1\n\s*fi/.test(runs.slice(iExists, iPush))) e.push(`job publish: si sha-<commit> ya existe debe fallar sin subir (${REQ.publish})`)
    if (!/not found\|manifest unknown/.test(runs.slice(iExists, iPush))) e.push(`job publish: solo «no existe» permite subir; otro error falla (${REQ.publish})`)
  }

  // --- Promoción: no reconstruye, verifica la firma antes de etiquetar el mismo digest (REQ-941) -----------------------------------
  const promote = jobs.promote
  if (!promote) e.push(`falta el job promote (${REQ.publish})`)
  else {
    const cond = String(promote.if).replace(/\s+/g, ' ')
    for (const needle of ["github.event_name == 'push'", "github.ref == 'refs/heads/staging'", "github.ref == 'refs/heads/main'", "startsWith(github.ref, 'refs/tags/v')"]) {
      if (!cond.includes(needle)) e.push(`job promote: la condición no contiene ${needle}`)
    }
    if (/refs\/heads\/develop|pull_request/.test(cond)) e.push('job promote: no corre en develop ni en PR')
    const runs = allRuns(promote)
    if (/docker build(?!x)|buildx build|docker push|docker tag|build-push|trivy|docker run|compose/.test(runs) || stepsOf(promote).some((s) => /build-push|docker\/build/.test(String(s.uses)))) {
      e.push(`job promote: no reconstruye ni sube imágenes, solo etiqueta el digest existente (${REQ.publish})`)
    }
    const iVerify = at(promote, 'cosign verify --certificate-identity')
    const iVerifyAtt = at(promote, 'cosign verify-attestation')
    const iCreate = at(promote, 'docker buildx imagetools create')
    if (!(iVerify >= 0 && iVerifyAtt > iVerify && iCreate > iVerifyAtt)) e.push(`job promote: verifica la firma y la atestación ANTES de etiquetar (${REQ.publish})`)
    if (!/imagetools create --tag "\$\{image\}:\$\{REF_NAME\}" "\$\{image\}@\$\{digest\}"/.test(runs)) e.push(`job promote: la etiqueta se añade sobre ${'${image}@${digest}'} (mismo digest) (${REQ.publish})`)
    if (!/imagetools inspect "\$\{image\}:sha-\$\{COMMIT_SHA\}"/.test(runs)) e.push(`job promote: localiza la imagen sha-<commit> publicada y falla si no existe (${REQ.publish})`)
    if (/identity-regexp/.test(raw)) e.push('verificación con identidad por expresión regular prohibida: identidad exacta (REQ-CORE-943)')
    if (!runs.includes('identity="https://github.com/${GITHUB_REPOSITORY}/.github/workflows/build-images.yml@refs/heads/develop"')) e.push(`job promote: identidad exigida = workflow build-images.yml en develop (${REQ.sign})`)
    e.push(...pinCommit('promote', runs))
    if (!/merge-base --is-ancestor/.test(runs)) e.push('job promote: la etiqueta semver debe apuntar a un commit de main')
    if (promote.name !== JOB_NAMES.promote) e.push(`job promote: nombre distinto de «${JOB_NAMES.promote}»`)
  }

  // --- Escaneo programado (REQ-944) -----------------------------------------------------------------------------------------
  const scan = jobs['scan-published']
  if (!scan) e.push(`falta el job scan-published (${REQ.scan})`)
  else {
    if (!/github\.event_name == 'schedule'/.test(String(scan.if)) || /push|pull_request/.test(String(scan.if))) e.push('job scan-published: solo en schedule')
    const m = scan.strategy?.matrix ?? {}
    for (const v of ['staging', 'main']) if (!(m.tag ?? []).includes(v)) e.push(`job scan-published: falta la etiqueta ${v} en la matriz (${REQ.scan})`)
    for (const v of ['api', 'web']) if (!(m.image ?? []).includes(v)) e.push(`job scan-published: falta la imagen ${v} en la matriz (${REQ.scan})`)
    const trivy = stepsOf(scan).find((s) => String(s.uses).startsWith('aquasecurity/trivy-action'))
    if (!trivy || !/@sha256|steps\.digest\.outputs\.ref/.test(String(trivy.with?.['image-ref']))) e.push(`job scan-published: Trivy debe escanear el digest resuelto (${REQ.scan})`)
    if (!/imagetools inspect/.test(allRuns(scan)) || !/@\$\{digest\}/.test(allRuns(scan))) e.push(`job scan-published: debe resolver la etiqueta a digest (${REQ.scan})`)
    if (!/not found\|manifest unknown/.test(allRuns(scan)) || !/exit 1/.test(allRuns(scan))) e.push(`job scan-published: solo omite «no existe»; otro error falla (${REQ.scan})`)
    if (/docker push|cosign|imagetools create|docker build(?!x)/.test(allRuns(scan))) e.push('job scan-published: no publica ni construye')
    if (writeScopes(scan.permissions).length > 0 || scan.permissions?.packages !== 'read') e.push('job scan-published: packages: read y sin escritura')
  }

  // --- Cola de concurrencia: nunca se cancela ni se sustituye una publicación -------------------------------------------------
  const group = String(wf?.concurrency?.group)
  for (const part of ['github.event_name', 'github.ref', 'github.sha']) {
    if (!group.includes(part)) e.push(`concurrency.group debe incluir ${part} (un run en cola de publish o promote no puede ser sustituido por otro)`)
  }
  if (String(wf?.concurrency?.['cancel-in-progress']).replace(/\s+/g, '') !== '${{github.event_name==\'pull_request\'}}') e.push('concurrency.cancel-in-progress solo para pull_request (no cancelar una publicación)')

  // --- Solo publica el job publish; ningún otro sube ni firma --------------------------------------------------------------
  for (const [id, job] of Object.entries(jobs)) {
    if (id === 'publish') continue
    if (/docker push|cosign sign|cosign attest/.test(allRuns(job))) e.push(`job ${id}: solo publish puede subir, firmar o atestar (${REQ.publish})`)
  }
  return e
}

/** Raíz del repositorio (este fichero vive en apps/web/scripts). */
export const REPO = join(dirname(fileURLToPath(import.meta.url)), '..', '..', '..')

/** Comprueba los ficheros reales; devuelve todas las infracciones. */
export function checkRepository(repo = REPO) {
  const errors = []
  for (const t of ['api', 'web']) {
    const file = join(repo, 'infra', 'containers', t, 'Containerfile')
    errors.push(...checkContainerfile(readFileSync(file, 'utf8'), `infra/containers/${t}/Containerfile`))
  }
  errors.push(...checkRenovate(JSON.parse(readFileSync(join(repo, 'renovate.json'), 'utf8'))))
  const wfPath = join(repo, '.github', 'workflows', 'build-images.yml')
  if (!existsSync(wfPath)) errors.push('falta .github/workflows/build-images.yml (REQ-CORE-940)')
  else {
    const raw = readFileSync(wfPath, 'utf8')
    errors.push(...checkWorkflow(parseYaml(raw), raw))
  }
  return errors
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
  const errors = checkRepository()
  if (errors.length) {
    console.error(errors.map((x) => `- ${x}`).join('\n'))
    process.exit(1)
  }
  console.log('Imágenes y workflow de imágenes: correctos.')
}
