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
    // Humo de despliegue (paso 0.12, REQ-CORE-936/952): imágenes `prod` con Podman tras el punto de entrada; lo lanza
    // infra/smoke/humo-despliegue.sh con HUMO_URL. No forma parte de `real` ni de `simulado`.
    {
      name: 'humo',
      testMatch: /.*\.humo\.spec\.ts/,
      use: { ...devices['Desktop Chrome'], baseURL: process.env.HUMO_URL },
    },
  ],
  webServer: process.env.E2E_REAL || process.env.E2E_HUMO
    ? undefined
    : { command: 'npx vite --port 5199 --strictPort', url: 'http://127.0.0.1:5199', reuseExistingServer: false, timeout: 60_000 },
})
