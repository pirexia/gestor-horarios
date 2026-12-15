// REQ-CORE-936 (parcial: contenido de nginx.conf), REQ-CORE-937 (regla «sin proxy_pass/upstream») y REQ-CORE-938
// (.dockerignore y contenido de la imagen), spec 0.12 §6.7 y §8; INV-015. Cada regla tiene su control positivo:
// la configuración antigua (H-01) y cada sabotaje deben dar errores concretos.
//
// QUEDA PARA LA ENTREGA 5 (humo con Podman), que estas pruebas NO sustituyen:
//   - REQ-CORE-936 (E): pedir `/`, una ruta de la SPA, `index.html` y un fichero de `/assets/` a la imagen `prod`
//     en marcha y ver las cabeceras reales; cargar la SPA en un navegador y fallar ante cualquier violación de CSP
//     (riesgos R-05: estilos en línea de la UI y compilación de mensajes de vue-i18n sin eval).
//   - REQ-CORE-937 (E): `/` la sirve la web y `/api/health` la API, al mismo origen, desde el punto de entrada.
//   - REQ-CORE-938: la imagen construida con el contexto real (aquí solo se prueba el script de contenido).
// Estas pruebas analizan el fichero; no demuestran que nginx envíe las cabeceras ni que la CSP no rompa la SPA.
import { spawnSync } from 'node:child_process'
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { afterEach, describe, expect, it } from 'vitest'
// @ts-expect-error script .mjs sin tipos
import { CSP, checkDockerignore, checkNginx, checkWebFiles, REQUIRED_HEADERS } from './check-web-image.mjs'

type Check = (conf: string, resolve: (p: string) => string | null) => string[]
const nginx = checkNginx as Check
const dockerignore = checkDockerignore as (t: string | null, c?: string | null) => string[]

const WEB = join(dirname(fileURLToPath(import.meta.url)), '..')
const IMAGE_SCRIPT = join(WEB, '..', '..', 'infra', 'containers', 'web', 'check-prod-image.sh')
const read = (name: string) => readFileSync(join(WEB, name), 'utf8')
const CONF = read('nginx.conf')
const SNIPPET = read('security-headers.conf')
const resolve = (p: string) => (p.endsWith('security-headers.conf') ? SNIPPET : null)
const resolveWith = (snippet: string) => (p: string) => (p.endsWith('security-headers.conf') ? snippet : null)

/** nginx.conf anterior a esta entrega (H-01): las `location` declaran su Cache-Control y pierden las del server. */
const LEGACY_CONF = `server {
  listen 8080;
  root /usr/share/nginx/html;
  index index.html;
  add_header X-Content-Type-Options "nosniff" always;
  add_header Referrer-Policy "same-origin" always;
  add_header X-Frame-Options "DENY" always;
  location /assets/ {
    add_header Cache-Control "public, max-age=31536000, immutable";
    try_files $uri =404;
  }
  location / {
    add_header Cache-Control "no-store";
    try_files $uri /index.html;
  }
}
`

const dirs: string[] = []
afterEach(() => dirs.splice(0).forEach((d) => rmSync(d, { recursive: true, force: true })))

describe('REQ-CORE-936 · cabeceras y CSP de la SPA en nginx.conf (§6.7, DEC-176, H-01)', () => {
  it('REQ-CORE-936 · la configuración real cumple: server y cada location llevan todas las cabeceras con always', () => {
    expect(nginx(CONF, resolve)).toEqual([])
    expect(checkWebFiles(WEB)).toEqual([])
  })

  it('REQ-CORE-936 · la CSP es la de DEC-176, sin unsafe-inline ni unsafe-eval', () => {
    expect(CSP).not.toMatch(/unsafe-/)
    expect(SNIPPET).toContain(`Content-Security-Policy "${CSP}" always;`)
    for (const d of ['default-src', 'script-src', 'style-src', 'img-src', 'font-src', 'connect-src']) expect(CSP).toContain(`${d} 'self'`)
    for (const d of ["object-src 'none'", "base-uri 'none'", "form-action 'self'", "frame-ancestors 'none'"]) expect(CSP).toContain(d)
    expect(Object.keys(REQUIRED_HEADERS)).toEqual([
      'Content-Security-Policy', 'X-Content-Type-Options', 'Referrer-Policy', 'X-Frame-Options', 'Permissions-Policy',
    ])
  })

  it('REQ-CORE-936 · control positivo: la nginx.conf anterior (H-01) falla en las dos location y por cada cabecera', () => {
    const errors = nginx(LEGACY_CONF, resolve)
    for (const loc of ['/assets/', '/']) {
      expect(errors.some((e) => e.includes(`location ${loc}:`) && e.includes('Content-Security-Policy'))).toBe(true)
      expect(errors.some((e) => e.includes(`location ${loc}:`) && e.includes('X-Frame-Options'))).toBe(true)
      expect(errors).toContain(`location ${loc}: no declara las cabeceras de seguridad (depende de la herencia, H-01)`)
    }
    expect(errors.some((e) => e.startsWith('server:') && e.includes('Content-Security-Policy'))).toBe(true)
  })

  it('REQ-CORE-936 · control positivo: quitar el include de una location la deja sin cabeceras (trampa de herencia)', () => {
    const sabotaged = CONF.replace(
      /(location \/assets\/ \{\n)\s*include [^\n]+\n/,
      '$1',
    )
    expect(sabotaged).not.toBe(CONF)
    const errors = nginx(sabotaged, resolve)
    expect(errors).toContain('location /assets/: no declara las cabeceras de seguridad (depende de la herencia, H-01)')
    expect(errors.some((e) => e.startsWith('location /assets/:') && e.includes('Content-Security-Policy'))).toBe(true)
    expect(errors.some((e) => e.startsWith('location /:'))).toBe(false)
  })

  it('REQ-CORE-936 · control positivo: quitar el include del server lo deja sin cabeceras', () => {
    const sabotaged = CONF.replace(/\n  include [^\n]+\n/, '\n')
    const errors = nginx(sabotaged, resolve)
    expect(errors.some((e) => e.startsWith('server:') && e.includes('X-Content-Type-Options'))).toBe(true)
  })

  it.each(Object.keys(REQUIRED_HEADERS))('REQ-CORE-936 · control positivo: quitar %s del snippet falla en server y en cada location', (header) => {
    const sabotaged = SNIPPET.split('\n').filter((l) => !l.startsWith(`add_header ${header} `)).join('\n')
    expect(sabotaged).not.toBe(SNIPPET)
    const errors = nginx(CONF, resolveWith(sabotaged))
    for (const label of ['server', 'location /assets/', 'location /']) {
      expect(errors).toContain(`${label}: falta la cabecera ${header} (REQ-CORE-936, H-01)`)
    }
  })

  it('REQ-CORE-936 · control positivo: relajar la CSP (unsafe-inline, unsafe-eval) o cambiar su valor falla', () => {
    const inline = SNIPPET.replace("style-src 'self'", "style-src 'self' 'unsafe-inline'")
    const evalCsp = SNIPPET.replace("script-src 'self'", "script-src 'self' 'unsafe-eval'")
    expect(nginx(CONF, resolveWith(inline)).some((e) => e.includes('unsafe-inline'))).toBe(true)
    expect(nginx(CONF, resolveWith(evalCsp)).some((e) => e.includes('unsafe-eval'))).toBe(true)
    expect(nginx(CONF, resolveWith(SNIPPET.replace("frame-ancestors 'none'", "frame-ancestors 'self'"))).some((e) => e.includes('valor distinto'))).toBe(true)
  })

  it('REQ-CORE-936 · control positivo: una cabecera sin always, o una Permissions-Policy vacía de restricciones, falla', () => {
    const noAlways = SNIPPET.replace('add_header X-Frame-Options "DENY" always;', 'add_header X-Frame-Options "DENY";')
    expect(nginx(CONF, resolveWith(noAlways)).some((e) => e.includes('X-Frame-Options sin "always"'))).toBe(true)
    const loose = SNIPPET.replace(/add_header Permissions-Policy "[^"]*"/, 'add_header Permissions-Policy "interest-cohort"')
    expect(nginx(CONF, resolveWith(loose)).some((e) => e.includes('Permissions-Policy no es restrictiva'))).toBe(true)
  })

  it('REQ-CORE-936 · un include que no se resuelve no pasa por bueno', () => {
    expect(nginx(CONF, () => null).some((e) => e.includes('include sin resolver'))).toBe(true)
  })

  it('REQ-CORE-936 · una location con cabeceras propias repetidas (sin include) también cumple, comprobable', () => {
    const inline = SNIPPET.split('\n').filter((l) => l.startsWith('add_header')).map((l) => `    ${l}`).join('\n')
    const repeated = `server {\n  listen 8080;\n${SNIPPET.split('\n').filter((l) => l.startsWith('add_header')).map((l) => `  ${l}`).join('\n')}\n  location / {\n${inline}\n    add_header Cache-Control "no-store";\n  }\n}\n`
    expect(nginx(repeated, () => null)).toEqual([])
  })

  it('REQ-CORE-936 · la Containerfile instala el snippet donde nginx.conf lo incluye', () => {
    const containerfile = readFileSync(join(WEB, '..', '..', 'infra', 'containers', 'web', 'Containerfile'), 'utf8')
    expect(containerfile).toContain('COPY security-headers.conf /etc/nginx/snippets/security-headers.conf')
    expect(CONF).toContain('include /etc/nginx/snippets/security-headers.conf;')
  })
})

describe('REQ-CORE-937 · la web no conoce la API: sin proxy_pass ni upstream (DEC-175, plan §10)', () => {
  it('REQ-CORE-937 · la configuración real no tiene proxy_pass ni upstream', () => {
    expect(CONF).not.toMatch(/^\s*(proxy_pass|upstream)\b/m)
    expect(nginx(CONF, resolve).filter((e) => e.includes('REQ-CORE-937'))).toEqual([])
  })

  it('REQ-CORE-937 · control positivo: proxy_pass en una location falla', () => {
    const sabotaged = CONF.replace('try_files $uri /index.html;', 'proxy_pass http://api:8000;')
    expect(nginx(sabotaged, resolve)).toContain('nginx.conf contiene proxy_pass (REQ-CORE-937, DEC-175)')
  })

  it('REQ-CORE-937 · control positivo: un bloque upstream falla', () => {
    const sabotaged = `upstream api { server api:8000; }\n${CONF}`
    expect(nginx(sabotaged, resolve)).toContain('nginx.conf contiene upstream (REQ-CORE-937, DEC-175)')
  })

  it('REQ-CORE-937 · mencionar proxy_pass solo en un comentario no es una infracción', () => {
    expect(nginx(`# sin proxy_pass ni upstream\n${CONF}`, resolve)).toEqual([])
  })
})

describe('REQ-CORE-938 · .dockerignore (H-03)', () => {
  const DI = read('.dockerignore')

  it('REQ-CORE-938 · existe y excluye node_modules, dist, .env*, mapas, .git y e2e sin excluir lo que la imagen copia', () => {
    expect(dockerignore(DI)).toEqual([])
  })

  it('REQ-CORE-938 · control positivo: sin .dockerignore falla', () => {
    expect(dockerignore(null)).toEqual(['no existe apps/web/.dockerignore (REQ-CORE-938, H-03)'])
  })

  it.each(['node_modules', 'dist', '.env', '.env.*', '*.map', '.git', 'e2e'])('REQ-CORE-938 · control positivo: quitar %s de .dockerignore falla', (entry) => {
    const sabotaged = DI.split('\n').filter((l) => l.replace(/^\*\*\//, '').trim() !== entry).join('\n')
    expect(sabotaged).not.toBe(DI)
    expect(dockerignore(sabotaged)).toContain(`.dockerignore no excluye ${entry} (REQ-CORE-938, H-03)`)
  })

  it('REQ-CORE-938 · control positivo: excluir un fichero que la imagen necesita falla', () => {
    expect(dockerignore(`${DI}\nnginx.conf\nsecurity-headers.conf\n`).filter((e) => e.includes('necesita'))).toHaveLength(2)
  })

  it('REQ-CORE-938 · control positivo: un .containerignore distinto anula al .dockerignore en Podman y falla', () => {
    expect(dockerignore(DI, 'node_modules\ndist\n').some((e) => e.includes('.containerignore'))).toBe(true)
    expect(dockerignore(DI, DI)).toEqual([])
  })

  it('REQ-CORE-938 · no existe un .containerignore divergente en apps/web', () => {
    expect(checkWebFiles(WEB).filter((e: string) => e.includes('.containerignore'))).toEqual([])
  })
})

describe('REQ-CORE-938 · contenido de la imagen web (infra/containers/web/check-prod-image.sh)', () => {
  /** Árbol servido de sonda: `index.html` más lo que se indique (rutas relativas, contenido vacío). */
  function tree(files: string[]): string {
    const root = mkdtempSync(join(tmpdir(), 'web-image-'))
    dirs.push(root)
    for (const f of ['index.html', 'assets/app-abc123.js', 'assets/app-abc123.css', ...files]) {
      mkdirSync(dirname(join(root, f)), { recursive: true })
      writeFileSync(join(root, f), '')
    }
    return root
  }
  const run = (root: string) => spawnSync('sh', [IMAGE_SCRIPT, root], { encoding: 'utf8' })

  it('REQ-CORE-938 · un árbol solo con la web construida pasa', () => {
    const r = run(tree([]))
    expect(r.status).toBe(0)
    expect(r.stderr).toBe('')
  })

  it.each([
    ['node_modules/vue/index.js', 'node_modules'],
    ['assets/app-abc123.js.map', 'assets/app-abc123.js.map'],
    ['.env', '.env'],
    ['.env.production', '.env.production'],
    ['src/main.ts', 'src'],
    ['assets/Fuente.vue', 'assets/Fuente.vue'],
    ['package.json', 'package.json'],
    ['e2e/health.real.spec.ts', 'e2e'],
    ['.git/HEAD', '.git'],
  ])('REQ-CORE-938 · control positivo: %s en la imagen sale con 1 y lo nombra', (file, reported) => {
    const r = run(tree([file]))
    expect(r.status).toBe(1)
    expect(r.stderr).toContain(`contiene ${reported} (REQ-CORE-938)`)
  })

  it('REQ-CORE-938 · control positivo: una ruta que no es una web construida (sin index.html) falla', () => {
    const root = mkdtempSync(join(tmpdir(), 'web-image-'))
    dirs.push(root)
    const r = run(root)
    expect(r.status).toBe(1)
    expect(r.stderr).toContain('no es una web construida')
  })

  it('REQ-CORE-938 · sin argumento el script falla', () => {
    const r = spawnSync('sh', [IMAGE_SCRIPT], { encoding: 'utf8' })
    expect(r.status).not.toBe(0)
  })
})
