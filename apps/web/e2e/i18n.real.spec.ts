import { readFileSync } from 'node:fs'
import { expect, test } from '@playwright/test'

// REQ-CORE-099 (flujo 4 de la especificación del 0.9): la SPA contra la API real, cambiando de idioma con el selector.
// Sin credenciales: las pantallas existentes (estado del servicio y página no encontrada) son públicas.

type Tree = { [k: string]: string | Tree }
const load = (code: string): Tree => JSON.parse(readFileSync(new URL(`../src/locales/${code}.json`, import.meta.url), 'utf8'))
const get = (tree: Tree, path: string): string => path.split('.').reduce<string | Tree>((n, k) => (n as Tree)[k] as string | Tree, tree) as string

const es = load('es-ES')
const SCREENS = [
  { name: 'estado del servicio', path: '/', keys: ['app.title', 'common.language', 'health.title', 'health.ok', 'health.check'] },
  { name: 'página no encontrada', path: '/esta-ruta-no-existe', keys: ['app.title', 'notFound.title', 'notFound.back'] },
]
// Una clave sin resolver se ve como `a.b` (identificadores unidos por puntos), sin espacios.
const UNRESOLVED_KEY = /(?<![\w.])[a-z][a-zA-Z]*(?:\.[a-zA-Z]+)+(?![\w.])/

for (const code of ['en', 'pt-PT']) {
  const target = load(code)
  for (const screen of SCREENS) {
    test(`REQ-CORE-099: ${screen.name} en ${code} sin claves sin resolver ni texto es-ES`, async ({ page }) => {
      await page.goto(screen.path)
      await page.getByRole('combobox').selectOption(code)
      await expect(page.locator('html')).toHaveAttribute('lang', code)
      if (screen.path === '/') await expect(page.getByTestId('health-status')).toHaveText(get(target, 'health.ok'))

      const body = page.locator('body')
      for (const key of screen.keys) {
        const text = get(target, key)
        await expect(body).toContainText(text)
        // El texto es-ES de una clave traducida no debe seguir visible (salvo que ambos idiomas coincidan).
        if (get(es, key) !== text) await expect(body).not.toContainText(get(es, key))
      }
      const visible = await body.innerText()
      expect(visible).not.toMatch(UNRESOLVED_KEY)
    })
  }
}
