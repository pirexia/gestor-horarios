// REQ-CORE-939 (imágenes por digest), REQ-CORE-940 (construcción y escaneo en cada PR), REQ-CORE-941 (publicación y promoción),
// REQ-CORE-942 (SBOM), REQ-CORE-943 (firma) y REQ-CORE-944 (escaneo programado); spec 0.12 §6.1, §6.2, §8 y §9; INV-015.
// Cada regla tiene su control positivo: un sabotaje del fichero real que la deja en rojo con un mensaje concreto.
//
// QUEDA PARA CI Y PARA EL PRIMER PUSH A develop, que estas pruebas NO sustituyen (analizan ficheros, no ejecutan GitHub):
//   - REQ-CORE-940 (C): que las imágenes se construyan de verdad, que Trivy salga con 1 ante una CVE corregible (demostración
//     en rojo con un paquete vulnerable en un PR desechable, §9) y que `check-images.sh image` pase dentro de las imágenes.
//   - REQ-CORE-941/942/943 (C, R): subida a GHCR, firma sin claves, atestación y verificación; promoción a staging/main;
//     «verificar con una identidad distinta» (§9) y el fallo de promocionar un commit sin imagen.
//   - REQ-CORE-944 (C): el primer `schedule` real.
import { spawnSync } from 'node:child_process'
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { afterEach, describe, expect, it } from 'vitest'
// @ts-expect-error script .mjs sin tipos
import { ALLOWED_ACTIONS, JOB_NAMES, checkContainerfile, checkRenovate, checkRepository, checkWorkflow } from './check-images-workflow.mjs'
// @ts-expect-error script .mjs sin tipos
import { parseYaml } from './mini-yaml.mjs'

const REPO = join(dirname(fileURLToPath(import.meta.url)), '..', '..', '..')
const read = (...p: string[]) => readFileSync(join(REPO, ...p), 'utf8')
const WORKFLOW = read('.github', 'workflows', 'build-images.yml')
const check = (raw: string): string[] => checkWorkflow(parseYaml(raw), raw)

/** Sustituye `from` por `to` y comprueba que el sabotaje cambió algo (un sabotaje que no cambia nada no prueba nada). */
function sabotage(raw: string, from: string | RegExp, to: string): string {
  const out = raw.replace(from, to)
  expect(out).not.toBe(raw)
  return out
}
const expectRed = (raw: string, fragment: string) => {
  const errors = check(raw)
  expect(errors.some((e) => e.includes(fragment)), `se esperaba «${fragment}» en:\n${errors.join('\n')}`).toBe(true)
}

const SHA = 'a8e7f9af00fb55bc3357693f703166ca82b4dca4865f1f6cf8ca158c6e40e5c4'

describe('el estado real del repositorio cumple (REQ-CORE-939 a 944)', () => {
  it('REQ-CORE-939 · Containerfile, renovate.json y build-images.yml cumplen todas las reglas', () => {
    expect(checkRepository()).toEqual([])
  })

  it('REQ-CORE-940 · los nombres de job nuevos son los de la spec y ningún check existente se renombró (DEC-180)', () => {
    expect(JOB_NAMES.images).toBe('Imágenes (build, contenido y Trivy)')
    const names: Record<string, string[]> = {
      'ci-api.yml': ['API (Pint, Larastan, Pest)', 'Imagen de producción sin tests/'],
      'ci-e2e-real.yml': ['E2E real (SPA + API real + PostgreSQL)'],
      'ci-web.yml': ['Web (ESLint, i18n, vue-tsc, build, Vitest, E2E simulado)'],
      'dependency-scan.yml': ['Trivy (composer.lock y package-lock.json)'],
      'sast.yml': ['Semgrep (PHP y Laravel)', 'CodeQL (JavaScript y TypeScript)'],
    }
    for (const [file, expected] of Object.entries(names)) {
      const jobs = Object.values(parseYaml(read('.github', 'workflows', file)).jobs as Record<string, { name: string }>)
      for (const name of expected) expect(jobs.map((j) => j.name), `${file}: ${name}`).toContain(name)
    }
  })
})

describe('REQ-CORE-939 · imágenes por digest (§6.1, DEC-167)', () => {
  const API = read('infra', 'containers', 'api', 'Containerfile')
  const WEB = read('infra', 'containers', 'web', 'Containerfile')

  it('REQ-CORE-939 · todo FROM y COPY --from externo lleva etiqueta legible y digest; los alias de etapa están exentos', () => {
    expect(checkContainerfile(API)).toEqual([])
    expect(checkContainerfile(WEB)).toEqual([])
    expect(API.match(/@sha256:[0-9a-f]{64}/g)).toHaveLength(3) // frankenphp + composer (dev y build)
    expect(WEB.match(/@sha256:[0-9a-f]{64}/g)).toHaveLength(2) // node + nginx
  })

  it('REQ-CORE-939 · control positivo: un FROM con etiqueta sola (sin digest) falla', () => {
    const sabotaged = sabotage(API, `:1-php8.4-bookworm@sha256:${SHA}`, ':1-php8.4-bookworm')
    expect(checkContainerfile(sabotaged, 'api')).toEqual([expect.stringContaining('sin digest sha256 de 64 hex')])
  })

  it('REQ-CORE-939 · control positivo: un COPY --from con imagen externa sin digest falla', () => {
    const sabotaged = sabotage(API, /(COPY --from=docker\.io\/library\/composer:2)@sha256:[0-9a-f]{64}/, '$1')
    expect(checkContainerfile(sabotaged).some((e) => e.includes('composer:2 sin digest'))).toBe(true)
  })

  it('REQ-CORE-939 · control positivo: un digest sin etiqueta legible (solo @sha256) falla', () => {
    const sabotaged = sabotage(WEB, /node:26-bookworm-slim@/, 'node@')
    expect(checkContainerfile(sabotaged).some((e) => e.includes('sin etiqueta legible'))).toBe(true)
  })

  it('REQ-CORE-939 · control positivo: un digest truncado o con mayúsculas no cuenta', () => {
    expect(checkContainerfile(sabotage(WEB, /(nginx-unprivileged:1\.31-alpine@sha256:)[0-9a-f]{64}/, '$1abc123')).length).toBeGreaterThan(0)
    expect(checkContainerfile(sabotage(WEB, /(node:26-bookworm-slim@sha256:)([0-9a-f]{3})/, '$1ABC')).length).toBeGreaterThan(0)
  })

  it('REQ-CORE-939 · una etapa que parte de un alias (FROM base AS dev) no necesita digest', () => {
    expect(checkContainerfile(`FROM docker.io/x/y:1@sha256:${SHA} AS base\nFROM base AS dev\nCOPY --from=base /a /b\n`)).toEqual([])
    expect(checkContainerfile('FROM docker.io/x/y:1 AS base\nFROM base AS dev\n')).toHaveLength(1)
  })

  it('REQ-CORE-939 · renovate.json tiene la regla que mantiene los digests', () => {
    expect(checkRenovate(JSON.parse(read('renovate.json')))).toEqual([])
  })

  it('REQ-CORE-939 · control positivo: sin la regla de digests de Dockerfile, Renovate no los mantiene', () => {
    const cfg = JSON.parse(read('renovate.json'))
    cfg.packageRules = cfg.packageRules.filter((r: { pinDigests?: boolean }) => r.pinDigests !== true)
    expect(checkRenovate(cfg)).toHaveLength(1)
    const off = JSON.parse(read('renovate.json'))
    off.packageRules.find((r: { pinDigests?: boolean }) => r.pinDigests === true).pinDigests = false
    expect(checkRenovate(off)).toHaveLength(1)
  })
})

describe('REQ-CORE-940 · construcción y escaneo en cada PR, sin publicar (§6.2)', () => {
  it('REQ-CORE-940 · el job images construye api y web prod, comprueba su contenido y las escanea con Trivy', () => {
    const jobs = parseYaml(WORKFLOW).jobs
    expect(jobs.images.name).toBe(JOB_NAMES.images)
    expect(jobs.images.permissions).toEqual({ contents: 'read' })
    const runs = jobs.images.steps.map((s: { run?: string }) => s.run ?? '').join('\n')
    expect(runs).toContain('check-images.sh image api horarios-api:prod-check')
    expect(runs).toContain('check-images.sh image web horarios-web:prod-check')
  })

  it('REQ-CORE-940 · control positivo: quitar la construcción de la web falla', () => {
    expectRed(
      sabotage(WORKFLOW, 'docker build --target prod -f infra/containers/web/Containerfile -t horarios-web:prod-check apps/web\n      - name: Contenido de la imagen de la API', 'true\n      - name: Contenido de la imagen de la API'),
      'job images: no construye la etapa prod de web',
    )
  })

  it('REQ-CORE-940 · control positivo: quitar la comprobación de contenido de la API o de la web falla', () => {
    expectRed(sabotage(WORKFLOW, 'check-images.sh image api horarios-api:prod-check', 'true'), 'no ejecuta la comprobación de contenido con control positivo de api')
    expectRed(sabotage(WORKFLOW, 'check-images.sh image web horarios-web:prod-check', 'true'), 'no ejecuta la comprobación de contenido con control positivo de web')
  })

  it('REQ-CORE-940 · control positivo: quitar el Trivy de la imagen web del job images falla', () => {
    expectRed(
      sabotage(WORKFLOW, /(- name: Trivy de la imagen de la web\n\s+uses: [^\n]+\n\s+with:\n\s+scan-type: image\n\s+image-ref: )horarios-web:prod-check/, '$1ghcr.io/x/y:z'),
      'no escanea la imagen web con Trivy',
    )
  })

  it.each([
    ['severity: HIGH,CRITICAL', 'severity: CRITICAL', 'Trivy sin severity HIGH,CRITICAL'],
    ['ignore-unfixed: true', 'ignore-unfixed: false', 'Trivy sin ignore-unfixed: true'],
    ['exit-code: "1"', 'exit-code: "0"', 'Trivy sin exit-code "1"'],
    ['trivyignores: .trivyignore', 'trivyignores: otro', 'Trivy sin trivyignores: .trivyignore'],
    ['scan-type: image', 'scan-type: fs', 'Trivy con scan-type distinto de image'],
  ])('REQ-CORE-940 · control positivo: %s -> %s en un escaneo falla', (from, to, fragment) => {
    expectRed(sabotage(WORKFLOW, from, to), fragment)
  })

  it('REQ-CORE-940 · control positivo: el job de PR no puede publicar, autenticarse ni firmar', () => {
    expectRed(sabotage(WORKFLOW, 'run: sh infra/containers/check-images.sh image api horarios-api:prod-check', 'run: docker push ghcr.io/x/y:z'), 'job images: no puede publicar')
    expectRed(sabotage(WORKFLOW, /(  images:[\s\S]*?permissions:\n\s+contents: read)/, '$1\n      packages: write'), 'job images: permiso packages: write no admitido')
  })

  it('REQ-CORE-940 · control positivo: sin el disparador pull_request no se construye en cada PR', () => {
    expectRed(sabotage(WORKFLOW, /on:\n {2}pull_request:\n/, 'on:\n  workflow_dispatch:\n'), 'falta el disparador pull_request')
  })

  it('REQ-CORE-940 · control positivo: pull_request_target está prohibido', () => {
    expectRed(sabotage(WORKFLOW, /on:\n {2}pull_request:\n/, 'on:\n  pull_request:\n  pull_request_target:\n'), 'pull_request_target prohibido')
  })
})

describe('REQ-CORE-940 · permisos mínimos, acciones fijadas por SHA y sin PAT', () => {
  it('REQ-CORE-941 · cada job declara sus permisos; packages: write solo en publish y promote; id-token: write solo en publish', () => {
    const jobs = parseYaml(WORKFLOW).jobs
    expect(jobs.images.permissions).toEqual({ contents: 'read' })
    expect(jobs.publish.permissions).toEqual({ contents: 'read', packages: 'write', 'id-token': 'write' })
    expect(jobs.promote.permissions).toEqual({ contents: 'read', packages: 'write' })
    expect(jobs['scan-published'].permissions).toEqual({ contents: 'read', packages: 'read' })
    expect(parseYaml(WORKFLOW).permissions).toEqual({ contents: 'read' })
  })

  it('REQ-CORE-941 · control positivo: un job sin permissions propios falla', () => {
    expectRed(sabotage(WORKFLOW, /(  images:[\s\S]*?)    permissions:\n {6}contents: read\n/, '$1'), 'job images: sin permissions propios')
  })

  it('REQ-CORE-941 · control positivo: id-token: write fuera de publish falla', () => {
    expectRed(sabotage(WORKFLOW, /(  promote:[\s\S]*?packages: write)/, '$1\n      id-token: write'), 'job promote: permiso id-token: write no admitido')
  })

  it('REQ-CORE-941 · control positivo: packages: write en el job de escaneo programado falla', () => {
    expectRed(sabotage(WORKFLOW, 'packages: read', 'packages: write'), 'job scan-published: permiso packages: write no admitido')
  })

  it('REQ-CORE-941 · control positivo: contents: write o write-all en un job falla', () => {
    expectRed(sabotage(WORKFLOW, /(  images:[\s\S]*?permissions:\n\s+)contents: read/, '$1contents: write'), 'job images: contents debe ser read')
    expectRed(sabotage(WORKFLOW, /(  images:[\s\S]*?)permissions:\n\s+contents: read/, '$1permissions: write-all'), 'sin permissions propios')
  })

  it('REQ-CORE-941 · control positivo: permisos de escritura a nivel de workflow fallan', () => {
    expectRed(sabotage(WORKFLOW, /^permissions:\n {2}contents: read\n/m, 'permissions:\n  contents: read\n  packages: write\n'), 'permissions del workflow debe ser solo')
  })

  it('REQ-CORE-941 · toda acción va fijada por SHA de 40 hex y solo se usan las admitidas', () => {
    expect([...ALLOWED_ACTIONS].sort()).toEqual(['actions/checkout', 'aquasecurity/trivy-action', 'sigstore/cosign-installer'])
    const uses = [...WORKFLOW.matchAll(/uses:\s*(\S+)/g)].map((m) => m[1])
    expect(uses.length).toBeGreaterThan(5)
    for (const u of uses) expect(u, u).toMatch(/^[\w./-]+@[0-9a-f]{40}$/)
  })

  it('REQ-CORE-941 · control positivo: una acción por etiqueta o por rama falla', () => {
    expectRed(sabotage(WORKFLOW, /(uses: sigstore\/cosign-installer)@[0-9a-f]{40} # v4\.1\.4/, '$1@v4'), 'sin SHA de 40 hex')
    expectRed(sabotage(WORKFLOW, /(uses: actions\/checkout)@[0-9a-f]{40}/, '$1@main'), 'sin SHA de 40 hex')
  })

  it('REQ-CORE-941 · control positivo: un SHA corto o con caracteres no hex falla', () => {
    expectRed(sabotage(WORKFLOW, /(uses: aquasecurity\/trivy-action@)[0-9a-f]{40}/, '$1ed142fd'), 'sin SHA de 40 hex')
    expectRed(sabotage(WORKFLOW, /(uses: aquasecurity\/trivy-action@)[0-9a-f]{40}/, '$1zd142fd0673e97e23eac54620cfb913e5ce36c2'), 'sin SHA de 40 hex')
  })

  it('REQ-CORE-941 · control positivo: una acción de construcción o publicación de terceros falla (DEC-166)', () => {
    expectRed(sabotage(WORKFLOW, /uses: actions\/checkout@([0-9a-f]{40}) # v7\.0\.1/, 'uses: docker/build-push-action@$1 # v6.0.0'), 'fuera de la lista admitida')
  })

  it('REQ-CORE-943 · control positivo: cosign-installer sin versión de cosign fijada o sin justificación falla', () => {
    expectRed(sabotage(WORKFLOW, /\n\s+with:\n\s+cosign-release: v3\.1\.5/, ''), 'sin cosign-release fijado')
    expectRed(sabotage(WORKFLOW, '# Única acción nueva (DEC-166, §6.12)', '# Una acción'), 'sin comentario de justificación')
  })

  it('REQ-CORE-941 · control positivo: una acción sin comentario con su versión legible falla', () => {
    expectRed(sabotage(WORKFLOW, /(uses: actions\/checkout@[0-9a-f]{40}) # v7\.0\.1/, '$1'), 'sin comentario con su versión legible')
  })

  it('REQ-CORE-941 · control positivo: un secreto distinto de GITHUB_TOKEN (un PAT) falla', () => {
    expectRed(sabotage(WORKFLOW, 'REGISTRY_TOKEN: ${{ secrets.GITHUB_TOKEN }}', 'REGISTRY_TOKEN: ${{ secrets.GHCR_PAT }}'), 'secreto GHCR_PAT no admitido')
    expectRed(sabotage(WORKFLOW, /(jobs:\n)/, 'env:\n  X: ${{ secrets.DEPLOY_KEY }}\n$1'), 'secreto DEPLOY_KEY no admitido')
  })

  it('REQ-CORE-941 · control positivo: «PAT» fuera de la frase «sin PAT» falla', () => {
    expectRed(sabotage(WORKFLOW, '# Sin renombrar', '# Usa un PAT personal\n# Sin renombrar'), 'mención a un PAT')
  })

  it('REQ-CORE-941 · el nombre de la imagen sale del propietario del repositorio, sin literales de empresa', () => {
    expect(WORKFLOW).toContain('GITHUB_REPOSITORY_OWNER,,')
    expect(WORKFLOW.match(/ghcr\.io\/[^\s"']+/g)?.every((r) => r.startsWith('ghcr.io/${GITHUB_REPOSITORY_OWNER,,}/gestor-horarios'))).toBe(true)
  })

  it('REQ-CORE-941 · control positivo: un literal ghcr.io/<organización> falla', () => {
    expectRed(sabotage(WORKFLOW, 'echo "IMAGE_PREFIX=ghcr.io/${GITHUB_REPOSITORY_OWNER,,}/gestor-horarios" >> "$GITHUB_ENV"\n      - name: Iniciar sesión en GHCR (GITHUB_TOKEN del job, sin PAT)\n        env:\n          REGISTRY_TOKEN: ${{ secrets.GITHUB_TOKEN }}\n        run: printf \'%s\' "$REGISTRY_TOKEN" | docker login ghcr.io -u "$GITHUB_ACTOR" --password-stdin\n      # Se reconstruye', 'echo "IMAGE_PREFIX=ghcr.io/acme-corp/gestor-horarios" >> "$GITHUB_ENV"\n      - name: Iniciar sesión en GHCR (GITHUB_TOKEN del job, sin PAT)\n        env:\n          REGISTRY_TOKEN: ${{ secrets.GITHUB_TOKEN }}\n        run: printf \'%s\' "$REGISTRY_TOKEN" | docker login ghcr.io -u "$GITHUB_ACTOR" --password-stdin\n      # Se reconstruye'), 'literal ghcr.io/acme-corp')
  })
})

describe('REQ-CORE-941 · publicar solo en push a develop (OPEN-12-07 A)', () => {
  it('REQ-CORE-941 · el job publish solo corre en push a refs/heads/develop y depende de images', () => {
    const publish = parseYaml(WORKFLOW).jobs.publish
    expect(publish.if).toBe("github.event_name == 'push' && github.ref == 'refs/heads/develop'")
    expect(publish.needs).toBe('images')
  })

  it.each([
    ["github.ref == 'refs/heads/develop'", "github.ref == 'refs/heads/main'"],
    ["github.event_name == 'push' && github.ref == 'refs/heads/develop'", "github.ref == 'refs/heads/develop'"],
    ["github.event_name == 'push' && github.ref == 'refs/heads/develop'", "github.event_name == 'pull_request' || github.ref == 'refs/heads/develop'"],
  ])('REQ-CORE-941 · control positivo: la condición de publish alterada (%s) falla', (_from, to) => {
    expectRed(sabotage(WORKFLOW, /(  publish:[\s\S]*?\n {4}if: )[^\n]+/, `$1${to}`), 'job publish: solo en push a refs/heads/develop')
  })

  it('REQ-CORE-941 · control positivo: publicar sin depender de images falla', () => {
    expectRed(sabotage(WORKFLOW, '    needs: images\n', ''), 'debe depender de images')
  })

  it('REQ-CORE-941 · control positivo: la etiqueta latest o la de la rama en publish falla; la etiqueta es sha-<commit completo>', () => {
    expectRed(sabotage(WORKFLOW, 'docker tag "horarios-${name}:prod-check" "${image}:sha-${COMMIT_SHA}"', 'docker tag "horarios-${name}:prod-check" "${image}:latest"'), 'etiqueta sha-<commit completo>')
    expectRed(sabotage(WORKFLOW, 'COMMIT_SHA: ${{ github.sha }}\n        run: |\n          set -eu\n          identity', 'COMMIT_SHA: ${{ github.ref_name }}\n        run: |\n          set -eu\n          identity'), 'COMMIT_SHA debe ser github.sha')
  })

  it('REQ-CORE-941 · control positivo: solo publish puede subir, firmar o atestar (promote y los demás no)', () => {
    expectRed(sabotage(WORKFLOW, 'docker buildx imagetools create --tag', 'docker push x; docker buildx imagetools create --tag'), 'job promote: no reconstruye ni sube imágenes')
    expectRed(sabotage(WORKFLOW, /(imagetools inspect "\$\{prefix\}-\$\{IMAGE_NAME\}:\$\{IMAGE_TAG\}")/, 'cosign sign x; $1'), 'job scan-published')
  })

  it('REQ-CORE-941 · control positivo: subir antes de escanear y generar el SBOM falla', () => {
    expectRed(sabotage(WORKFLOW, /(  publish:[\s\S]*?)(      - name: Trivy de la imagen de la API)/, '$1      - run: docker push ghcr.io/x/y:z\n$2'), 'job publish: el escaneo y el SBOM van antes de subir')
  })
})

describe('REQ-CORE-941 · promoción: mismo digest, sin reconstruir (staging, main y etiquetas semver)', () => {
  it('REQ-CORE-941 · el job promote corre en push a staging, main y etiquetas v*, nunca en develop ni en PR', () => {
    const promote = parseYaml(WORKFLOW).jobs.promote
    expect(promote.name).toBe(JOB_NAMES.promote)
    const cond = String(promote.if).replace(/\s+/g, ' ')
    expect(cond).toContain("github.ref == 'refs/heads/staging'")
    expect(cond).toContain("github.ref == 'refs/heads/main'")
    expect(cond).toContain("startsWith(github.ref, 'refs/tags/v')")
    expect(cond).not.toContain('develop')
    const on = parseYaml(WORKFLOW).on
    expect(on.push.branches).toEqual(['develop', 'staging', 'main'])
    expect(on.push.tags).toEqual(['v[0-9]+.[0-9]+.[0-9]+'])
  })

  it('REQ-CORE-941 · control positivo: reconstruir en promote (docker build o build-push) falla', () => {
    expectRed(sabotage(WORKFLOW, /(- name: Verificar la firma y añadir la etiqueta[\s\S]*?run: \|\n\s+set -eu\n)/, '$1          docker build -t x apps/api\n'), 'job promote: no reconstruye ni sube imágenes')
    expectRed(sabotage(WORKFLOW, /(  promote:[\s\S]*?steps:\n)/, '$1      - uses: docker/build-push-action@3d3c42e5aac5ba805825da76410c181273ba90b1 # v6.0.0\n'), 'job promote: no reconstruye ni sube imágenes')
  })

  it('REQ-CORE-941 · control positivo: etiquetar antes de verificar la firma falla', () => {
    const tag = 'docker buildx imagetools create --tag "${image}:${REF_NAME}" "${image}@${digest}"\n'
    const raw = sabotage(sabotage(WORKFLOW, `            ${tag}`, ''), /(            digest="\$\(docker buildx imagetools inspect "\$\{image\}:sha-\$\{COMMIT_SHA\}" --format '\{\{\.Manifest\.Digest\}\}'\)"\n            case "\$digest" in sha256:\*\) ;; \*\) echo "No hay imagen)/, `            ${tag}$1`)
    expectRed(raw, 'job promote: verifica la firma y la atestación ANTES de etiquetar')
  })

  it('REQ-CORE-941 · control positivo: etiquetar otro digest que el verificado (por etiqueta) falla', () => {
    expectRed(sabotage(WORKFLOW, '"${image}:${REF_NAME}" "${image}@${digest}"', '"${image}:${REF_NAME}" "${image}:sha-${COMMIT_SHA}"'), 'la etiqueta se añade sobre')
  })

  it('REQ-CORE-941 · control positivo: no localizar sha-<commit> (o no fallar si no existe) falla', () => {
    expectRed(sabotage(WORKFLOW, /(promote:[\s\S]*?)imagetools inspect "\$\{image\}:sha-\$\{COMMIT_SHA\}"/, '$1imagetools inspect "${image}:staging"'), 'localiza la imagen sha-<commit> publicada')
  })

  it('REQ-CORE-941 · control positivo: una etiqueta semver que no apunta a main no se promociona', () => {
    expectRed(sabotage(WORKFLOW, 'git merge-base --is-ancestor', 'true'), 'debe apuntar a un commit de main')
  })

  it.each([
    ["github.ref == 'refs/heads/staging' || ", ''],
    ["github.ref == 'refs/heads/main' || ", ''],
    [" || startsWith(github.ref, 'refs/tags/v')", ''],
  ])('REQ-CORE-941 · control positivo: quitar un disparador de promoción (%s) falla', (from, to) => {
    expectRed(sabotage(WORKFLOW, from, to), 'job promote: la condición no contiene')
  })
})

describe('REQ-CORE-942 y REQ-CORE-943 · SBOM y firma sin claves', () => {
  it('REQ-CORE-943 · se firma, se atesta el SBOM y se verifica con la identidad exacta del workflow en develop', () => {
    const run = parseYaml(WORKFLOW).jobs.publish.steps.map((s: { run?: string }) => s.run ?? '').join('\n')
    expect(run).toContain('identity="https://github.com/${GITHUB_REPOSITORY}/.github/workflows/build-images.yml@refs/heads/develop"')
    expect(run).toContain('issuer="https://token.actions.githubusercontent.com"')
    expect(run.indexOf('cosign sign')).toBeLessThan(run.indexOf('cosign attest'))
    expect(run.indexOf('cosign attest')).toBeLessThan(run.indexOf('cosign verify --certificate-identity'))
    expect(WORKFLOW).not.toMatch(/identity-regexp/)
  })

  it('REQ-CORE-943 · control positivo: no verificar tras firmar falla', () => {
    expectRed(sabotage(WORKFLOW, /\n {12}cosign verify --certificate-identity "\$identity" --certificate-oidc-issuer "\$issuer" --certificate-github-workflow-sha "\$COMMIT_SHA" "\$\{image\}@\$\{digest\}" > \/dev\/null\n {12}cosign verify-attestation[^\n]+\n {12}echo "\$\{name\}: \$\{image\}@/, '\n            echo "${name}: ${image}@'), 'debe verificar la firma y la atestación tras firmar')
  })

  it('REQ-CORE-943 · control positivo: firmar la etiqueta en vez del digest falla', () => {
    expectRed(sabotage(WORKFLOW, 'cosign sign --yes "${image}@${digest}"', 'cosign sign --yes "${image}:sha-${COMMIT_SHA}"'), 'firma y atestación van sobre el digest')
  })

  it('REQ-CORE-943 · control positivo: una identidad distinta o por expresión regular falla', () => {
    expectRed(sabotage(WORKFLOW, /(  publish:[\s\S]*?)build-images\.yml@refs\/heads\/develop/, '$1build-images.yml@refs/heads/main'), 'identidad de firma debe ser')
    expectRed(sabotage(WORKFLOW, /(  promote:[\s\S]*?)--certificate-identity "\$identity"/, '$1--certificate-identity-regexp ".*"'), 'identidad por expresión regular prohibida')
    expectRed(sabotage(WORKFLOW, /(  promote:[\s\S]*?)build-images\.yml@refs\/heads\/develop/, '$1build-images.yml@refs/heads/staging'), 'identidad exigida = workflow build-images.yml en develop')
  })

  it('REQ-CORE-943 · control positivo: sin id-token: write en publish no hay firma sin claves', () => {
    expectRed(sabotage(WORKFLOW, '      id-token: write\n', ''), 'job publish: necesita packages: write e id-token: write')
  })

  it('REQ-CORE-942 · control positivo: sin atestación del SBOM falla; sin SBOM de la web falla', () => {
    expectRed(sabotage(WORKFLOW, /\n {12}cosign attest[^\n]+/, ''), 'debe atestar el SBOM después de firmar')
    expectRed(sabotage(WORKFLOW, 'output: sbom-web.cdx.json', 'output: sbom-web.txt').replace('format: cyclonedx\n          output: sbom-web.txt', 'format: table\n          output: sbom-web.txt'), 'falta el SBOM de api y de web con Trivy')
  })

  it('REQ-CORE-942 · control positivo: atestar en otro formato que CycloneDX falla', () => {
    expectRed(sabotage(WORKFLOW, '--type cyclonedx --predicate', '--type custom --predicate'), 'atestación del SBOM CycloneDX ausente')
  })
})

describe('REQ-CORE-944 · escaneo semanal de los digests staging y main', () => {
  it('REQ-CORE-944 · el job scan-published corre solo en schedule, recorre api/web × staging/main y escanea por digest', () => {
    const wf = parseYaml(WORKFLOW)
    expect(wf.on.schedule).toHaveLength(1)
    expect(wf.on.schedule[0].cron).toMatch(/^\d+ \d+ \* \* [0-7]$/)
    expect(wf.jobs['scan-published'].if).toBe("github.event_name == 'schedule'")
    expect(wf.jobs['scan-published'].strategy.matrix).toEqual({ image: ['api', 'web'], tag: ['staging', 'main'] })
  })

  it('REQ-CORE-944 · control positivo: quitar el schedule o hacerlo diario falla', () => {
    expectRed(sabotage(WORKFLOW, /  schedule:\n {4}- cron: "30 5 \* \* 1"\n/, ''), 'falta un cron semanal')
    expectRed(sabotage(WORKFLOW, 'cron: "30 5 * * 1"', 'cron: "30 5 * * *"'), 'falta un cron semanal')
  })

  it('REQ-CORE-944 · control positivo: quitar main de la matriz o la web falla', () => {
    expectRed(sabotage(WORKFLOW, 'tag: [staging, main]', 'tag: [staging]'), 'falta la etiqueta main')
    expectRed(sabotage(WORKFLOW, 'image: [api, web]', 'image: [api]'), 'falta la imagen web')
  })

  it('REQ-CORE-944 · control positivo: escanear sin digest, o ignorar errores distintos de «no existe», falla', () => {
    expectRed(sabotage(WORKFLOW, 'image-ref: ${{ steps.digest.outputs.ref }}', 'image-ref: ghcr.io/x/y:main'), 'Trivy debe escanear el digest resuelto')
    expectRed(sabotage(WORKFLOW, /(scan-published:[\s\S]*?)not found\|manifest unknown\|name unknown/, '$1unauthorized|denied'), 'solo omite «no existe»')
  })

  it('REQ-CORE-944 · control positivo: ejecutar el escaneo programado también en push o PR falla', () => {
    expectRed(sabotage(WORKFLOW, "if: github.event_name == 'schedule'", "if: github.event_name == 'schedule' || github.event_name == 'push'"), 'job scan-published: solo en schedule')
  })
})

describe('REQ-CORE-941 · el grupo de concurrencia no sustituye publicaciones ni promociones en cola', () => {
  it('REQ-CORE-941 · control positivo: un grupo solo por ref (un run en cola sería sustituido) falla', () => {
    expectRed(sabotage(WORKFLOW, /group: \$\{\{[^\n]+/, 'group: build-images-${{ github.ref }}'), 'concurrency.group debe incluir github.event_name')
  })

  it('REQ-CORE-941 · control positivo: un grupo sin el commit falla', () => {
    expectRed(sabotage(WORKFLOW, /(format\('build-images-\{0\}-\{1\}-\{2\}', github\.event_name, github\.ref, )github\.sha/, '$1github.run_id'), 'concurrency.group debe incluir github.sha')
  })
})

describe('REQ-CORE-943 · la verificación ata el commit y sha-<commit> es inmutable', () => {
  it.each([
    ['publish', 'cosign verify --certificate-identity'],
    ['publish', 'cosign verify-attestation'],
    ['promote', 'cosign verify --certificate-identity'],
    ['promote', 'cosign verify-attestation'],
  ])('REQ-CORE-943 · control positivo: %s sin --certificate-github-workflow-sha en «%s» falla', (job, cmd) => {
    const re = new RegExp(`(  ${job}:[\\s\\S]*?${cmd}[^\\n]*?) --certificate-github-workflow-sha "\\$COMMIT_SHA"`)
    expectRed(sabotage(WORKFLOW, re, '$1'), `job ${job}: «${cmd}» debe llevar --certificate-github-workflow-sha`)
  })

  it('REQ-CORE-941 · control positivo: publish que no comprueba si sha-<commit> existe antes de subir falla', () => {
    expectRed(sabotage(WORKFLOW, /docker buildx imagetools inspect "\$\{image\}:sha-\$\{COMMIT_SHA\}" > \/dev\/null 2> err\.txt/, 'true'), 'debe comprobar que sha-<commit> no existe antes de subir')
  })

  it('REQ-CORE-941 · control positivo: publish que sobrescribe una etiqueta existente (no falla) falla', () => {
    expectRed(sabotage(WORKFLOW, /exit 1\n( +)fi\n( +)grep -Eqi/, 'true\n$1fi\n$2grep -Eqi'), 'si sha-<commit> ya existe debe fallar')
  })

  it('REQ-CORE-941 · control positivo: tratar cualquier error de inspect como «no existe» falla', () => {
    expectRed(sabotage(WORKFLOW, /(  publish:[\s\S]*?)not found\|manifest unknown\|name unknown/, '$1denied'), 'solo «no existe» permite subir')
  })
})

describe('check-images.sh · sin red al ejecutar código de la imagen (REQ-CORE-940)', () => {
  it('REQ-CORE-940 · todo docker run del script lleva --network none', () => {
    const lines = read('infra', 'containers', 'check-images.sh').split('\n').filter((l) => /^\s*docker run\b/.test(l))
    expect(lines.length).toBeGreaterThan(0)
    for (const l of lines) expect(l).toContain('--network none')
  })

  it('REQ-CORE-940 · control positivo: quitar --network none deja la comprobación en rojo', () => {
    const sabotaged = sabotage(read('infra', 'containers', 'check-images.sh'), ' --network none', '')
    expect(sabotaged.split('\n').filter((l) => /^\s*docker run\b/.test(l)).every((l) => l.includes('--network none'))).toBe(false)
  })
})

describe('REQ-CORE-940 · cancelación de concurrencia', () => {
  it('REQ-CORE-941 · control positivo: cancel-in-progress incondicional cancelaría publicaciones en curso', () => {
    expectRed(sabotage(WORKFLOW, "cancel-in-progress: ${{ github.event_name == 'pull_request' }}", 'cancel-in-progress: true'), 'cancel-in-progress solo para pull_request')
  })
})

describe('mini-yaml · el lector falla en cerrado y entiende lo que usan los workflows', () => {
  it('REQ-CORE-940 · lee mapas, secuencias, flujos, bloques y comentarios', () => {
    const y = parseYaml('a: 1 # c\nb:\n  - x: {k: v, n: false}\n    y: [p, "q r"]\n  - z\nc: |\n  l1 # no es comentario\n\n  l2\nd: >-\n  u\n  v\n')
    expect(y).toEqual({ a: '1', b: [{ x: { k: 'v', n: false }, y: ['p', 'q r'] }, 'z'], c: 'l1 # no es comentario\n\nl2\n', d: 'u v' })
  })

  it('REQ-CORE-940 · control positivo: anclas, etiquetas, varios documentos, tabuladores y claves duplicadas lanzan error', () => {
    for (const bad of ['a: &x 1\n', 'a: *x\n', 'a: !!str 1\n', '---\na: 1\n---\nb: 2\n', 'a:\n\tb: 1\n', 'a: 1\na: 2\n']) {
      expect(() => parseYaml(bad), bad).toThrow()
    }
  })
})

describe('check-images.sh · control positivo de las comprobaciones de contenido (REQ-CORE-940)', () => {
  const dirs: string[] = []
  afterEach(() => dirs.splice(0).forEach((d) => rmSync(d, { recursive: true, force: true })))
  const SCRIPT = join(REPO, 'infra', 'containers', 'check-images.sh')
  const run = (target: string, override?: string) =>
    spawnSync('sh', [SCRIPT, 'control', target], { encoding: 'utf8', env: { ...process.env, ...(override ? { CHECK_PROD_IMAGE_SCRIPT: override } : {}) } })
  const fake = (body: string) => {
    const dir = mkdtempSync(join(tmpdir(), 'check-images-'))
    dirs.push(dir)
    const file = join(dir, 'check.sh')
    writeFileSync(file, body)
    return file
  }

  it.each(['api', 'web'])('REQ-CORE-940 · el control positivo de %s pasa con el guion real', (target) => {
    const r = run(target)
    expect(r.status, r.stderr).toBe(0)
    expect(r.stdout).toContain(`Control positivo (${target}): el guion de contenido falla ante el material sembrado.`)
  })

  it.each(['api', 'web'])('REQ-CORE-940 · control positivo: un guion de contenido que siempre aprueba (%s) pone el control en rojo', (target) => {
    const r = run(target, fake('#!/bin/sh\nexit 0\n'))
    expect(r.status).toBe(1)
    expect(r.stderr).toContain('debía salir con código 1 y salió con 0')
  })

  it.each(['api', 'web'])('REQ-CORE-940 · control positivo: un guion que falla con un código distinto de 1 (%s) no vale', (target) => {
    const r = run(target, fake('#!/bin/sh\nexit 2\n'))
    expect(r.status).toBe(1)
    expect(r.stderr).toContain('salió con 2')
  })

  it.each(['api', 'web'])('REQ-CORE-940 · control positivo: un guion que sale con 1 pero no nombra los hallazgos (%s) pone el control en rojo', (target) => {
    const r = run(target, fake('#!/bin/sh\necho "algo va mal" >&2\nexit 1\n'))
    expect(r.status).toBe(1)
    expect(r.stderr).toContain('no detectó')
  })

  it('REQ-CORE-940 · control positivo: un guion que detecta solo una parte de lo sembrado también falla', () => {
    const real = readFileSync(join(REPO, 'infra', 'containers', 'api', 'check-prod-image.sh'), 'utf8').replace(' auth.json', '')
    const r = run('api', fake(real))
    expect(r.status).toBe(1)
    expect(r.stderr).toContain('no detectó auth.json')
  })

  it('REQ-CORE-940 · un destino desconocido falla', () => {
    expect(run('db').status).toBe(2)
  })
})
