import { defineConfig, devices } from '@playwright/test'

// `simulado`: SPA aislada con la API interceptada (no prueba el contrato).
// `real`: contra el compose levantado (API real). Skill espera-e2e.
export default defineConfig({
  testDir: './e2e',
  reporter: [['list']],
  use: { trace: 'retain-on-failure', locale: 'es-ES' },
  projects: [
    {
      name: 'simulado',
      testMatch: /.*\.sim\.spec\.ts/,
      use: { ...devices['Desktop Chrome'], baseURL: 'http://127.0.0.1:5199' },
    },
    {
      name: 'real',
      testMatch: /.*\.real\.spec\.ts/,
      testIgnore: /console-audit\.real\.spec\.ts/,
      use: { ...devices['Desktop Chrome'], baseURL: process.env.E2E_BASE_URL ?? 'http://127.0.0.1:5183' },
    },
    // Solo el spec de consola (REQ-CORE-093 y 094): necesita E2E_CONSOLE y, en CI, tiene su propio paso con credenciales.
    {
      name: 'real-consola',
      testMatch: /console-audit\.real\.spec\.ts/,
      use: { ...devices['Desktop Chrome'], baseURL: process.env.E2E_BASE_URL ?? 'http://127.0.0.1:5183' },
    },
  ],
  webServer: process.env.E2E_REAL
    ? undefined
    : { command: 'npx vite --port 5199 --strictPort', url: 'http://127.0.0.1:5199', reuseExistingServer: false, timeout: 60_000 },
})
