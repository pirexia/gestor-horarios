import { expect, test } from '@playwright/test'

// Contra la API real (compose): demuestra el contrato de GET /api/health a través del proxy.
test('la SPA habla con la API real', async ({ page }) => {
  await page.goto('/')
  await expect(page.getByTestId('health-status')).toHaveText('La API responde correctamente.')
})
