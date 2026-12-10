import { fileURLToPath, URL } from 'node:url'
import tailwindcss from '@tailwindcss/vite'
import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vitest/config'

// El proxy evita CORS en desarrollo y mantiene la cookie de sesión en el mismo origen.
export default defineConfig({
  plugins: [vue(), tailwindcss()],
  resolve: { alias: { '@': fileURLToPath(new URL('./src', import.meta.url)) } },
  server: {
    host: '0.0.0.0',
    port: 5173,
    proxy: { '/api': { target: process.env.API_PROXY_TARGET ?? 'http://api:8000', changeOrigin: false } },
  },
  test: { environment: 'happy-dom', include: ['src/**/*.spec.ts', 'scripts/**/*.spec.ts'] },
})
