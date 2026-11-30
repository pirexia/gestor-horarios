import { expect, test } from '@playwright/test'

test('INV-009: la pantalla de inicio se ve en es-ES y muestra la API como disponible (API simulada)', async ({ page }) => {
  await page.route('**/api/health', (route) => route.fulfill({ json: { status: 'ok' } }))
  await page.goto('/')
  await expect(page.getByTestId('health-status')).toHaveText('La API responde correctamente.')
})

test('la pantalla de inicio informa de que la API no responde', async ({ page }) => {
  await page.route('**/api/health', (route) => route.abort())
  await page.goto('/')
  await expect(page.getByTestId('health-status')).toContainText('La API no responde.')
})

test('cambiar de idioma traduce la pantalla y actualiza <html lang>', async ({ page }) => {
  await page.route('**/api/health', (route) => route.fulfill({ json: { status: 'ok' } }))
  await page.goto('/')
  await page.getByRole('combobox').selectOption('en')
  await expect(page.getByTestId('health-status')).toHaveText('The API is responding correctly.')
  await expect(page.locator('html')).toHaveAttribute('lang', 'en')
})
