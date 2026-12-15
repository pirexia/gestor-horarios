import { expect, test } from '@playwright/test'

// Humo de despliegue (paso 0.12, entrega 5; REQ-CORE-935, 936, 937 y 952; spec 0.12 §6.7, §9 y §11). E2E REAL contra el punto de
// entrada (Traefik) con las imágenes `prod` arrancadas con Podman por `infra/smoke/humo-despliegue.sh`, que lo lanza varias veces
// (tras arrancar, tras reiniciar la API, tras reiniciar PostgreSQL, tras rotar la contraseña y tras la reversión). No es un spec
// de `real` (no corre con la pila de desarrollo): proyecto propio `humo` y variable HUMO_URL. Sin navegador ni Podman no se ejecuta.
//
// Lo que prueba y NO cubre otro nivel:
//   - la SPA carga SIN ninguna violación de CSP registrada por el navegador (evento securitypolicyviolation, mensajes de consola y
//     errores de página): ni estilos en línea ni `eval` de vue-i18n al cambiar de idioma, que solo se ven con el bundle de producción;
//   - las cabeceras de §6.7 en `/`, `index.html`, una ruta de la SPA, un asset, un 404 de asset y la API (`/api/health`, 404);
//   - mismo origen (D-36): `/` la sirve la web y `/api/*` la API, sin que el reenvío de la SPA se trague `/api/`.
// Los valores esperados están escritos aquí A PROPÓSITO (no se importan de nginx.conf ni del middleware): si alguien relaja la
// configuración sin tocar la spec, este test se pone en rojo.

const SPA_CSP =
  "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self'; font-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'"
const SPA_HEADERS: Record<string, string> = {
  'content-security-policy': SPA_CSP,
  'x-content-type-options': 'nosniff',
  'referrer-policy': 'same-origin',
  'x-frame-options': 'DENY',
}
const API_CSP = "default-src 'none'; frame-ancestors 'none'"

test.beforeEach(() => {
  expect(process.env.HUMO_URL, 'falta HUMO_URL (lo fija infra/smoke/humo-despliegue.sh)').toBeTruthy()
})

function expectSpaHeaders(headers: Record<string, string>, label: string) {
  for (const [name, value] of Object.entries(SPA_HEADERS)) {
    expect(headers[name], `${label}: cabecera ${name}`).toBe(value)
  }
  expect(headers['permissions-policy'], `${label}: Permissions-Policy`).toContain('camera=()')
  expect(headers['content-security-policy'], `${label}: sin unsafe-inline`).not.toContain('unsafe-inline')
  expect(headers['content-security-policy'], `${label}: sin unsafe-eval`).not.toContain('unsafe-eval')
}

test('REQ-CORE-936 · la SPA carga y cambia de idioma sin ninguna violación de CSP', async ({ page }) => {
  const violations: string[] = []
  await page.exposeFunction('humoCsp', (message: string) => {
    violations.push(`securitypolicyviolation: ${message}`)
  })
  await page.addInitScript(() => {
    document.addEventListener('securitypolicyviolation', (e) => {
      ;(window as unknown as { humoCsp: (m: string) => void }).humoCsp(`${e.violatedDirective} ${e.blockedURI}`)
    })
  })
  page.on('console', (msg) => {
    if (/content[ -]security[ -]policy/i.test(msg.text())) violations.push(`consola: ${msg.text()}`)
  })
  page.on('pageerror', (error) => {
    // Un `eval` bloqueado por la CSP (compilación de mensajes de vue-i18n) llega como error de página, no como violación visible.
    if (/content[ -]security[ -]policy|unsafe-eval|EvalError/i.test(error.message)) violations.push(`error de página: ${error.message}`)
  })

  await page.goto('/')
  await expect(page.getByTestId('health-status')).toHaveText('La API responde correctamente.')

  // Cambiar de idioma compila mensajes de otros locales: es donde un `eval` bloqueado aparecería en el bundle de producción.
  const selector = page.locator('select').first()
  for (const code of ['en', 'pt-PT', 'es-ES']) {
    await selector.selectOption(code)
    await expect(page.getByTestId('health-status')).not.toBeEmpty()
  }

  // Una ruta de la SPA que no existe: la sirve index.html (try_files) y la SPA muestra su vista de «no encontrado».
  const response = await page.goto('/ruta-de-la-spa-humo')
  expect(response?.status()).toBe(200)
  await expect(page.locator('main, #app').first()).toBeVisible()

  expect(violations, `violaciones de CSP registradas por el navegador:\n${violations.join('\n')}`).toEqual([])
})

test('REQ-CORE-936 · las cabeceras de la SPA van en `/`, index.html, una ruta de la SPA, un asset y un 404', async ({ request }) => {
  const home = await request.get('/')
  expect(home.status()).toBe(200)
  expectSpaHeaders(home.headers(), '/')
  expect(home.headers()['cache-control'], '/ no se cachea').toContain('no-store')

  for (const path of ['/index.html', '/ruta-de-la-spa-humo']) {
    const response = await request.get(path)
    expect(response.status(), path).toBe(200)
    expectSpaHeaders(response.headers(), path)
  }

  const html = await home.text()
  const assetPath = /(?:src|href)="(\/assets\/[^"]+\.(?:js|css))"/.exec(html)?.[1]
  expect(assetPath, 'index.html referencia al menos un asset de /assets/').toBeTruthy()
  const asset = await request.get(assetPath as string)
  expect(asset.status()).toBe(200)
  expectSpaHeaders(asset.headers(), assetPath as string)
  expect(asset.headers()['cache-control'], 'los assets con hash son inmutables').toContain('immutable')

  // Un asset inexistente es un 404 de nginx, y las cabeceras van también en las respuestas de error (`always`).
  const missing = await request.get('/assets/no-existe-humo.js')
  expect(missing.status()).toBe(404)
  expectSpaHeaders(missing.headers(), '404 de asset')
})

test('REQ-CORE-935 · las cabeceras de la API van en /api/health y en un 404 de la API', async ({ request }) => {
  for (const [path, status] of [
    ['/api/health', 200],
    ['/api/no-existe-humo', 404],
  ] as const) {
    const response = await request.get(path)
    expect(response.status(), path).toBe(status)
    const headers = response.headers()
    expect(headers['x-content-type-options'], `${path}: nosniff`).toBe('nosniff')
    expect(headers['content-security-policy'], `${path}: CSP de la API`).toBe(API_CSP)
    expect(headers['referrer-policy'], `${path}: Referrer-Policy`).toBe('same-origin')
    expect(headers['cache-control'], `${path}: no-store`).toContain('no-store')
  }
})

test('REQ-CORE-937 · mismo origen: `/` la sirve la web y `/api/*` la API', async ({ request }) => {
  const home = await request.get('/')
  expect(home.headers()['content-type']).toContain('text/html')
  expect(await home.text()).toMatch(/<!doctype html/i)

  const health = await request.get('/api/health')
  expect(health.headers()['content-type']).toContain('application/json')
  expect(await health.json()).toEqual({ status: 'ok' })

  // `/api/...` no se resuelve con el reenvío a index.html de la SPA: un camino inexistente de la API es un 404 JSON de la API.
  const missing = await request.get('/api/no-existe-humo')
  expect(missing.status()).toBe(404)
  expect(missing.headers()['content-type']).toContain('application/json')
})
