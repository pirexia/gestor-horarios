// Paso 0.11 · REQ-CORE-915 a 930 (spec docs/specs/0.11-expediente-cumplimiento.md §7). Sin dependencias nuevas.
// Comprobación automática de la documentación: reglas D1 a D12. Se ejecuta con `npm run lint:docs` (job
// «Web (ESLint, i18n, vue-tsc, build, Vitest, E2E simulado)») y lee fuera de `apps/web`: la raíz del repositorio.
//
// ACTIVACIÓN POR ENTREGA: las reglas que dependen de ficheros que aún no existen están preparadas pero no activas.
// `DEFAULT_ACTIVE` lista las fichas activas; cada entrega que crea un documento añade aquí su ficha y su
// `#estructura` (encabezados, aviso de borrador). Los tests de `lint-docs.spec.ts` activan todo (`ALL_TOKENS`).
//
// LÍMITES CONOCIDOS (REQ-CORE-928): D10 no detecta un nombre real de empresa o de persona sin la lista privada
// (OPEN-11-02 B); no revisa el histórico de Git ni los issues; no revisa ficheros fuera de la raíz y `docs/`
// (`.claude/`, `apps/`), que siguen cubiertos por *secret scanning* y por revisión. D2 no comprueba anclas.
// La salida nunca repite un valor coincidente de D10: solo fichero, línea y familia.
import { existsSync, readdirSync, readFileSync } from 'node:fs'
import { dirname, join, relative, resolve, sep } from 'node:path'
import { fileURLToPath, pathToFileURL } from 'node:url'

/** DEC-154: texto exacto del aviso de borrador. */
export const DRAFT_NOTICE = '**BORRADOR SIN VALOR JURÍDICO** · Pendiente de validación del DPO (D-35).'

/** Variable de entorno con la ruta de la lista privada de términos (fuera del repositorio, OPEN-11-02 B). */
export const PRIVATE_TERMS_ENV = 'DOCS_TERMINOS_PRIVADOS'

const TEMPLATE = 'docs/modulos/_PLANTILLA'
const ESTADO_LINE = /^(?:>\s*)?(?:\|\s*)?\*{0,2}Estado\*{0,2}\s*(?:\||:)/m

/**
 * Registro cerrado de documentos (spec §2 y §5). `headings`: palabras que debe contener un encabezado Markdown
 * cada una (D7). `draft`: exige el aviso de DEC-154 (D8). `forbid`: patrones que no pueden aparecer.
 */
export const DOCS = [
  { path: 'README.md' },
  { path: 'SYSADMIN.md' },
  { path: 'CHANGELOG.md' },
  { path: 'RUNBOOK.md', headings: ['Cómo usar este runbook', 'Partición anual', 'Sospecha de fuga', 'Secreto expuesto', 'Colas y trabajos fallidos', 'Restauración', 'Despliegue y reversión', 'Entra ID caído'] },
  { path: 'docs/adr/README.md' },
  {
    path: 'ARCHITECTURE.md',
    headings: ['Visión', 'Mapa del repositorio', 'Capas y contenedores', 'Multiorganización', 'Módulos', 'Reglas de frontera', 'Flujos transversales', 'Auditoría', 'Tiempo', 'Decisiones', 'Cómo crece'],
  },
  {
    path: 'CONTRIBUTING.md',
    headings: ['Quién contribuye', 'Antes de empezar', 'Entorno', 'Ramas y commits', 'Pull requests', 'Tests', 'Crear un módulo', 'Idiomas', 'Documentación', 'Datos y secretos', 'Seguridad'],
  },
  {
    path: 'SECURITY.md',
    draft: true,
    headings: ['Notificar una vulnerabilidad', 'Versiones soportadas', 'Alcance', 'Puerto seguro', 'Resumen de controles', 'Datos'],
  },
  {
    path: 'PRIVACY.md',
    draft: true,
    headings: ['Alcance', 'Roles', 'Tratamientos', 'Encargados', 'Cookies', 'Derechos', 'Conservación', 'EIPD'],
  },
  { path: 'docs/cumplimiento/README.md', draft: true, headings: ['Relación', 'Evidencias', 'Mantenimiento'] },
  { path: 'docs/cumplimiento/matriz-normas.md', draft: true, headings: ['Seguridad de la información', 'Normativa laboral', 'Protección de datos', 'Operación'] },
  { path: 'docs/cumplimiento/preguntas-abiertas.md', draft: true },
  { path: 'docs/cumplimiento/indice-evidencias.md', draft: true },
  { path: 'docs/security/isms/README.md', draft: true, headings: ['Alcance', 'Marcos'] },
  { path: 'docs/security/isms/politica-seguridad.md', draft: true, headings: ['Objetivos', 'Responsabilidades'] },
  { path: 'docs/security/isms/analisis-riesgos.md', draft: true, headings: ['Metodología', 'Riesgos'] },
  { path: 'docs/security/isms/declaracion-aplicabilidad.md', draft: true, headings: ['Controles'] },
  { path: 'docs/security/isms/respuesta-incidentes.md', draft: true, headings: ['Clasificación', 'Fases'] },
  { path: 'docs/security/isms/proveedores.md', draft: true, headings: ['Terceros'] },
  { path: 'docs/security/isms/eipd.md', draft: true, headings: ['Tratamientos', 'Necesidad y proporcionalidad', 'Riesgos'] },
  { path: 'docs/security/isms/continuidad-bcp.md', draft: true, headings: ['RTO', 'Restauración'] },
  // Plantilla de módulo (§5.10): los cinco ficheros, con línea `Estado` (H-02).
  { path: `${TEMPLATE}/funcional.md`, estado: true, headings: ['Cumplimiento', 'E2E real'] },
  { path: `${TEMPLATE}/datos.md`, estado: true, forbid: [{ re: /timestampsTz/, msg: 'datos.md de la plantilla no puede exigir timestampsTz() (H-01)' }] },
  { path: `${TEMPLATE}/api.md`, estado: true },
  { path: `${TEMPLATE}/permisos.md`, estado: true, requires: [{ re: /\|\s*intercambiar\s*\|/, msg: 'permisos.md de la plantilla: falta la columna «intercambiar» en la matriz' }] },
  { path: `${TEMPLATE}/operacion.md`, estado: true, headings: ['Reversión'] },
]

/** Fichas activas hoy (existencia y enlaces) y sus `#estructura` (encabezados, borrador, prohibiciones). */
export const DEFAULT_ACTIVE = new Set([
  'README.md',
  'SYSADMIN.md',
  'CHANGELOG.md',
  'docs/adr/README.md',
  ...['ARCHITECTURE.md', 'CONTRIBUTING.md', 'SECURITY.md', 'RUNBOOK.md', 'PRIVACY.md'].flatMap((d) => [d, `${d}#estructura`]),
  ...['README', 'matriz-normas', 'preguntas-abiertas', 'indice-evidencias'].flatMap((f) => [`docs/cumplimiento/${f}.md`, `docs/cumplimiento/${f}.md#estructura`]),
  ...DOCS.filter((d) => d.path.startsWith('docs/security/isms/')).flatMap((d) => [d.path, `${d.path}#estructura`]),
  ...['funcional', 'datos', 'api', 'permisos', 'operacion'].flatMap((f) => [`${TEMPLATE}/${f}.md`, `${TEMPLATE}/${f}.md#estructura`]),
])

/** Todas las fichas y estructuras (para los controles positivos). */
export const ALL_TOKENS = new Set(DOCS.flatMap((d) => [d.path, `${d.path}#estructura`]))

/** Documentos de la raíz que `README.md` debe enlazar (D3). */
export const README_TARGETS = ['ARCHITECTURE.md', 'SECURITY.md', 'PRIVACY.md', 'RUNBOOK.md', 'CONTRIBUTING.md', 'CHANGELOG.md', 'SYSADMIN.md', 'docs/cumplimiento/README.md']

/**
 * Tolerancias de D10: lista CERRADA; solo se amplía con aprobación del usuario y nunca contiene datos reales.
 * `{ regla, valor, fichero? }`: se compara en minúsculas con el valor coincidente; `fichero` (opcional) limita la
 * tolerancia a un documento. Todo valor aquí es ficticio o es un nombre de dominio público citado como regla.
 */
export const TOLERANCES = [
  { regla: 'D10a', valor: 'git@github.com' },
  { regla: 'D10a', valor: 'noreply@anthropic.com' },
  // GUID obviamente ficticio de los ejemplos de organización sintética (ADR-003 y spec 0.8).
  { regla: 'D10b', valor: '00000000-0000-4000-8000-00000000000a' },
  // La spec 0.11 nombra los dominios que D10c prohíbe (la regla, no una URL).
  { regla: 'D10c', valor: 'logic.azure.com', fichero: 'docs/specs/0.11-expediente-cumplimiento.md' },
  { regla: 'D10c', valor: 'webhook.office.com', fichero: 'docs/specs/0.11-expediente-cumplimiento.md' },
  { regla: 'D10c', valor: 'powerplatform.com', fichero: 'docs/specs/0.11-expediente-cumplimiento.md' },
]

const KNOWN_EXT = /\.(?:md|php|ts|vue|mjs|js|json|ya?ml|sh|sql|env|toml|lock|conf|css|html)$/i
const RESERVED_DOMAINS = new Set(['example.com', 'example.org', 'example.net'])
const RESERVED_TLDS = ['test', 'example', 'invalid', 'localhost']
const SKIP_DIRS = new Set(['node_modules', '.git'])

const lineOf = (text, index) => text.slice(0, index).split('\n').length
const norm = (s) => s.replace(/\[PVJ\]/gi, '').replace(/[*`_]/g, '').replace(/\s+/g, ' ').trim().toLowerCase()

function walk(dir, filter) {
  if (!existsSync(dir)) return []
  return readdirSync(dir, { withFileTypes: true }).flatMap((e) => {
    if (SKIP_DIRS.has(e.name) || e.isSymbolicLink()) return []
    const p = join(dir, e.name)
    return e.isDirectory() ? walk(p, filter) : filter(e.name) ? [p] : []
  })
}

/** Sustituye bloques de código y código en línea por espacios, conservando los saltos de línea. */
function maskCode(text) {
  const blank = (m) => m.replace(/[^\n]/g, ' ')
  return text.replace(/^(```|~~~)[^\n]*\n[\s\S]*?^\1[^\n]*$/gm, blank).replace(/`[^`\n]*`/g, blank)
}

/** El destino está dentro de la raíz (L-3): fuera de ella no se consulta su existencia. */
const insideRoot = (root, p) => p === root || p.startsWith(root + sep)

const read = (root, rel) => readFileSync(join(root, rel), 'utf8')

// --- D1 ---
function checkExistence(ctx) {
  for (const d of DOCS) if (ctx.active.has(d.path) && !existsSync(join(ctx.root, d.path))) ctx.err(`${d.path}: D1 falta el documento`)
}

// --- D2 ---
function markdownFiles(root) {
  const top = readdirSync(root, { withFileTypes: true }).filter((e) => e.isFile() && e.name.endsWith('.md')).map((e) => join(root, e.name))
  return [...top, ...walk(join(root, 'docs'), (n) => n.endsWith('.md'))]
}

function checkLinks(ctx, files) {
  for (const file of files) {
    const masked = maskCode(readFileSync(file, 'utf8'))
    for (const m of masked.matchAll(/\[[^\]\n]*\]\(([^)\s]+)(?:\s+"[^"]*")?\)/g)) {
      let target = m[1]
      if (/^[a-z][a-z0-9+.-]*:/i.test(target) || target.startsWith('#') || /[<>{}]/.test(target)) continue
      target = target.split('#')[0].split('?')[0]
      if (!target) continue
      try {
        target = decodeURIComponent(target)
      } catch {
        /* se deja tal cual */
      }
      const dest = resolve(dirname(file), target)
      if (!insideRoot(ctx.root, dest)) ctx.err(`${ctx.rel(file)}:${lineOf(masked, m.index)}: D2 enlace que sale de la raíz del repositorio`)
      else if (!existsSync(dest)) ctx.err(`${ctx.rel(file)}:${lineOf(masked, m.index)}: D2 enlace roto`)
    }
  }
}

// --- D3 ---
function checkReadme(ctx) {
  if (!ctx.active.has('README.md') || !existsSync(join(ctx.root, 'README.md'))) return
  const masked = maskCode(read(ctx.root, 'README.md'))
  const targets = [...masked.matchAll(/\[[^\]\n]*\]\(([^)\s]+)/g)].map((m) => resolve(ctx.root, m[1].split('#')[0]))
  for (const t of README_TARGETS) {
    if (!ctx.active.has(t)) continue
    if (!targets.includes(resolve(ctx.root, t))) ctx.err(`README.md: D3 falta el enlace a ${t}`)
  }
}

// --- D4 ---
function checkAdrIndex(ctx) {
  const adrDir = join(ctx.root, 'docs', 'adr')
  const files = existsSync(adrDir) ? readdirSync(adrDir).filter((f) => /^ADR-\d{3}-.+\.md$/.test(f)) : []
  const ids = new Set(files.map((f) => f.slice(0, 7)))
  for (const doc of ['docs/adr/README.md', 'ARCHITECTURE.md']) {
    if (!ctx.active.has(doc) || !existsSync(join(ctx.root, doc))) continue
    const text = read(ctx.root, doc)
    const cited = new Set([...text.matchAll(/(?<!PE )\bADR-(\d{3})\b/g)].map((m) => `ADR-${m[1]}`))
    for (const id of ids) if (!cited.has(id)) ctx.err(`${doc}: D4 ${id} existe en docs/adr/ y no aparece aquí`)
    for (const id of cited) if (!ids.has(id)) ctx.err(`${doc}: D4 ${id} citado y sin fichero en docs/adr/`)
  }
}

// --- D5 ---
/** Códigos de la tabla del §6 del plan. */
export function planModuleCodes(plan) {
  const section = /^## 6\.[^\n]*\n([\s\S]*?)^## 7\./m.exec(plan)
  if (!section) return []
  return [...section[1].matchAll(/^\|\s*`([A-Z0-9]+)`\s*\|/gm)].map((m) => m[1])
}

function checkModuleCatalog(ctx, plan) {
  if (!ctx.active.has('ARCHITECTURE.md') || !existsSync(join(ctx.root, 'ARCHITECTURE.md'))) return
  const text = read(ctx.root, 'ARCHITECTURE.md')
  const codes = planModuleCodes(plan)
  if (codes.length === 0) ctx.err('PLAN-IMPLEMENTACION.md: D5 no se encuentra la tabla del §6')
  for (const c of codes) if (!new RegExp(`\\b${c}\\b`).test(text)) ctx.err(`ARCHITECTURE.md: D5 falta el código de módulo ${c}`)
}

// --- D6 ---
function checkCitedPaths(ctx) {
  if (!ctx.active.has('ARCHITECTURE.md') || !existsSync(join(ctx.root, 'ARCHITECTURE.md'))) return
  const text = read(ctx.root, 'ARCHITECTURE.md')
  const noFences = text.replace(/^(```|~~~)[^\n]*\n[\s\S]*?^\1[^\n]*$/gm, (m) => m.replace(/[^\n]/g, ' '))
  for (const m of noFences.matchAll(/`([^`\n]+)`/g)) {
    const p = m[1].trim()
    if (/[\s<>*…:$={}()|,;]/.test(p) || p.startsWith('/')) continue
    if (!(p.includes('/') || KNOWN_EXT.test(p))) continue
    const dest = resolve(ctx.root, p)
    if (!insideRoot(ctx.root, dest)) ctx.err(`ARCHITECTURE.md:${lineOf(text, m.index)}: D6 ruta citada fuera de la raíz del repositorio`)
    else if (!existsSync(dest)) ctx.err(`ARCHITECTURE.md:${lineOf(text, m.index)}: D6 ruta citada inexistente`)
  }
}

// --- D7 y D8 ---
function checkStructure(ctx) {
  for (const d of DOCS) {
    if (!ctx.active.has(`${d.path}#estructura`) || !existsSync(join(ctx.root, d.path))) continue
    const text = read(ctx.root, d.path)
    const headings = [...text.matchAll(/^#{1,6}\s+(.+)$/gm)].map((m) => m[1].toLowerCase())
    for (const h of d.headings ?? []) {
      if (!headings.some((x) => x.includes(h.toLowerCase()))) ctx.err(`${d.path}: D7 falta el apartado «${h}»`)
    }
    if (d.estado && !ESTADO_LINE.test(text)) ctx.err(`${d.path}: D7 falta la línea «Estado»`)
    for (const f of d.forbid ?? []) if (f.re.test(text)) ctx.err(`${d.path}: D7 ${f.msg}`)
    for (const r of d.requires ?? []) if (!r.re.test(text)) ctx.err(`${d.path}: D7 ${r.msg}`)
    if (d.draft && !text.includes(DRAFT_NOTICE)) ctx.err(`${d.path}: D8 falta el aviso de borrador (DEC-154) o difiere del texto exacto`)
  }
}

// --- D9 ---
function checkNoEvidence(ctx) {
  for (const base of ['docs/cumplimiento', 'docs/security']) {
    for (const f of walk(join(ctx.root, base), () => true)) {
      if (!f.endsWith('.md')) ctx.err(`${ctx.rel(f)}: D9 solo se admiten ficheros .md (sin evidencias en Git, DEC-155)`)
    }
  }
}

// --- D10 ---
const validDni = (n, l) => 'TRWAGMYFPDXBNJZSQVHLCKE'[Number(n) % 23] === l
const validNie = (p, n, l) => validDni(String('XYZ'.indexOf(p)) + n, l)
function validNifPt(d) {
  if (!/^[1235689]/.test(d)) return false
  const sum = [...d.slice(0, 8)].reduce((s, c, i) => s + Number(c) * (9 - i), 0)
  const check = 11 - (sum % 11)
  return Number(d[8]) === (check >= 10 ? 0 : check)
}
function validIban(raw) {
  const s = raw.replace(/\s/g, '').toUpperCase()
  if (s.length < 15 || s.length > 34) return false
  const rearranged = s.slice(4) + s.slice(0, 4)
  let rem = 0
  for (const ch of rearranged) {
    const v = /\d/.test(ch) ? ch : String(ch.charCodeAt(0) - 55)
    for (const digit of v) rem = (rem * 10 + Number(digit)) % 97
  }
  return rem === 1
}

const emailAllowed = (domain) => RESERVED_DOMAINS.has(domain) || RESERVED_TLDS.some((t) => domain === t || domain.endsWith(`.${t}`))
const repeatedDigit = (guid) => /^(.)\1{7}-(\1{4}-){3}\1{12}$/i.test(guid)

/** Familias de D10 (a) a (e). Cada una devuelve las coincidencias no válidas de la línea. */
const D10_FAMILIES = [
  {
    id: 'D10a',
    msg: 'correo fuera de los dominios reservados',
    find: (text) =>
      [...text.matchAll(/(?<![A-Za-z0-9._%+-])[A-Za-z0-9._%+-]+@([A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,})\b/g)]
        .filter((m) => !emailAllowed(m[1].toLowerCase()))
        .map((m) => ({ index: m.index, value: m[0] })),
  },
  {
    id: 'D10b',
    msg: 'identificador con forma de GUID (posible tid o client_id)',
    find: (text) =>
      [...text.matchAll(/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/gi)]
        .filter((m) => !repeatedDigit(m[0]))
        .map((m) => ({ index: m.index, value: m[0] })),
  },
  {
    id: 'D10c',
    msg: 'URL de Workflows de Teams o Power Automate',
    find: (text) => [...text.matchAll(/(?:logic\.azure\.com|webhook\.office\.com|powerplatform\.com)/gi)].map((m) => ({ index: m.index, value: m[0] })),
  },
  {
    id: 'D10d',
    msg: 'formato de DNI, NIE, NIF portugués, IBAN o teléfono',
    find: (text) => {
      const out = []
      for (const m of text.matchAll(/\b(\d{8})([A-Z])\b/g)) if (validDni(m[1], m[2])) out.push({ index: m.index, value: m[0] })
      for (const m of text.matchAll(/\b([XYZ])(\d{7})([A-Z])\b/g)) if (validNie(m[1], m[2], m[3])) out.push({ index: m.index, value: m[0] })
      for (const m of text.matchAll(/(?<![\d.\-/])(\d{9})(?![\d.\-/])/g)) if (validNifPt(m[1])) out.push({ index: m.index, value: m[0] })
      for (const m of text.matchAll(/\b[A-Z]{2}\d{2}(?:[ ]?[A-Z0-9]{4}){2,7}(?:[ ]?[A-Z0-9]{1,3})?\b/g)) if (validIban(m[0])) out.push({ index: m.index, value: m[0] })
      for (const m of text.matchAll(/\+(?:34|351)[\s.-]?\d(?:[\s.-]?\d){8}\b/g)) out.push({ index: m.index, value: m[0] })
      return out
    },
  },
  {
    id: 'D10e',
    msg: 'patrón de secreto',
    // Patrones de secretos conocidos (lista no exhaustiva); el control principal es el secret scanning de GitHub.
    find: (text) =>
      [
        ...text.matchAll(
          /-----BEGIN [A-Z ]*PRIVATE KEY-----|\bghp_[A-Za-z0-9]{20,}|\bgithub_pat_[A-Za-z0-9_]{20,}|\bAKIA[0-9A-Z]{16}\b|\bxox[abprs]-[A-Za-z0-9-]{10,}|\bbase64:[A-Za-z0-9+/=]{32,}|\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.|\b(?:PASSWORD|SECRET|TOKEN|KEY)\s*[=:]\s*\S{12,}/g,
        ),
      ].map((m) => ({
        index: m.index,
        value: m[0],
      })),
  },
]

function loadPrivateTerms(file, ctx) {
  if (!file || !existsSync(file)) {
    ctx.info.push('lista privada de términos omitida')
    return []
  }
  let content
  try {
    content = readFileSync(file, 'utf8')
  } catch {
    // Mensaje fijo: sin ruta ni causa (la ruta puede ser sensible).
    ctx.info.push('lista privada de términos ilegible: omitida')
    return []
  }
  const terms = content
    .split(/\r?\n/)
    .map((l) => l.trim().toLowerCase())
    .filter((l) => l.length >= 3 && !l.startsWith('#'))
  ctx.info.push(`lista privada de términos aplicada (${terms.length})`)
  return terms
}

function checkSensitive(ctx, files, tolerances, privateTermsFile) {
  const terms = loadPrivateTerms(privateTermsFile, ctx)
  const tolerated = (id, value, rel) =>
    tolerances.some((t) => t.regla === id && t.valor.toLowerCase() === value.toLowerCase() && (!t.fichero || t.fichero === rel))
  for (const file of files) {
    const text = readFileSync(file, 'utf8')
    for (const fam of D10_FAMILIES) {
      for (const hit of fam.find(text)) {
        if (!tolerated(fam.id, hit.value, ctx.rel(file))) ctx.err(`${ctx.rel(file)}:${lineOf(text, hit.index)}: ${fam.id} ${fam.msg}`)
      }
    }
    if (terms.length) {
      const lines = text.toLowerCase().split('\n')
      lines.forEach((line, i) => {
        if (terms.some((t) => line.includes(t))) ctx.err(`${ctx.rel(file)}:${i + 1}: D10f término de la lista privada`)
      })
    }
  }
}

// --- D11 y D12 ---
/** Primeras columnas de las tablas del §7.1 y §7.2 del plan: { bloque: '7.1' | '7.2', fuente }. */
export function planSources(plan) {
  const out = []
  for (const [block, re] of [
    ['7.1', /^### 7\.1[^\n]*\n([\s\S]*?)^### 7\.2/m],
    ['7.2', /^### 7\.2[^\n]*\n([\s\S]*?)^### 7\.3/m],
  ]) {
    const section = re.exec(plan)
    if (!section) continue
    for (const line of section[1].split('\n')) {
      if (!line.startsWith('|')) continue
      const first = line.split('|')[1]?.trim() ?? ''
      if (!first || /^-+$/.test(first.replace(/:/g, '')) || /^(Marco|Fuente)\b/.test(first)) continue
      out.push({ block, fuente: first })
    }
  }
  return out
}

const tableRows = (text) => text.split('\n').filter((l) => l.startsWith('|')).map((l) => ({ line: l, cells: l.split('|').slice(1, -1).map((c) => c.trim()) }))

function checkMatrix(ctx, plan) {
  const matrix = 'docs/cumplimiento/matriz-normas.md'
  if (!ctx.active.has(matrix) || !existsSync(join(ctx.root, matrix))) return
  const text = read(ctx.root, matrix)
  const rows = tableRows(text)
  const cmpRows = rows.filter((r) => /^CMP-\d{3}$/.test(r.cells[0]))
  const seen = new Set()
  for (const r of cmpRows) {
    if (seen.has(r.cells[0])) ctx.err(`${matrix}: D12 ${r.cells[0]} repetido`)
    seen.add(r.cells[0])
  }
  for (const { block, fuente } of planSources(plan)) {
    const key = norm(fuente)
    const found = cmpRows.filter((r) => norm(r.line).includes(key))
    if (found.length === 0) ctx.err(`${matrix}: D11 fuente del §${block} del plan sin fila CMP («${fuente.replace(/[*`]/g, '').slice(0, 60)}»)`)
    else if (block === '7.2') for (const r of found) if (!/\[PVJ\]/.test(r.line)) ctx.err(`${matrix}: D11 ${r.cells[0]} (§7.2) sin [PVJ]`)
  }
  // D12: EV citados en la matriz existen en el índice.
  const evFile = 'docs/cumplimiento/indice-evidencias.md'
  const evIds = new Set()
  if (existsSync(join(ctx.root, evFile))) {
    for (const r of tableRows(read(ctx.root, evFile))) {
      if (!/^EV-\d{3}$/.test(r.cells[0])) continue
      if (evIds.has(r.cells[0])) ctx.err(`${evFile}: D12 ${r.cells[0]} repetido`)
      evIds.add(r.cells[0])
    }
  } else if (ctx.active.has(evFile)) ctx.err(`${evFile}: D12 falta el índice de evidencias`)
  for (const r of cmpRows) for (const m of r.line.matchAll(/\bEV-\d{3}\b/g)) if (!evIds.has(m[0])) ctx.err(`${matrix}: D12 ${m[0]} citado y ausente del índice (${r.cells[0]})`)
  const open = 'docs/cumplimiento/preguntas-abiertas.md'
  if (existsSync(join(ctx.root, open))) {
    const ids = new Set()
    for (const r of tableRows(read(ctx.root, open))) {
      if (!/^CMP-OPEN-\d{2}$/.test(r.cells[0])) continue
      if (ids.has(r.cells[0])) ctx.err(`${open}: D12 ${r.cells[0]} repetido`)
      ids.add(r.cells[0])
    }
  }
}

/**
 * Ejecuta las reglas D1 a D12 sobre `root` (raíz del repositorio).
 * @returns {{ errors: string[], info: string[] }}
 */
export function lintDocs({ root, active = DEFAULT_ACTIVE, tolerances = TOLERANCES, privateTermsFile = process.env[PRIVATE_TERMS_ENV] } = {}) {
  const errors = []
  const info = []
  const ctx = { root, active, info, err: (m) => errors.push(m), rel: (f) => relative(root, f).split(sep).join('/') }
  const files = markdownFiles(root)
  const planPath = join(root, 'PLAN-IMPLEMENTACION.md')
  const needsPlan = active.has('ARCHITECTURE.md') || active.has('docs/cumplimiento/matriz-normas.md')
  const plan = existsSync(planPath) ? readFileSync(planPath, 'utf8') : ''
  if (needsPlan && !plan) errors.push('PLAN-IMPLEMENTACION.md: no existe (D5 y D11 lo necesitan)')

  checkExistence(ctx)
  checkLinks(ctx, files)
  checkReadme(ctx)
  checkAdrIndex(ctx)
  checkModuleCatalog(ctx, plan)
  checkCitedPaths(ctx)
  checkStructure(ctx)
  checkNoEvidence(ctx)
  checkSensitive(ctx, files, tolerances, privateTermsFile)
  checkMatrix(ctx, plan)
  info.unshift(`${files.length} documentos .md revisados`)
  return { errors, info }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  const root = resolve(fileURLToPath(new URL('../../..', import.meta.url)))
  const { errors, info } = lintDocs({ root })
  if (errors.length) {
    console.error(errors.join('\n'))
    console.error(`lint:docs: ${errors.length} error(es)`)
    process.exit(1)
  }
  console.log(`lint:docs correcto (${info.join('; ')})`)
}

