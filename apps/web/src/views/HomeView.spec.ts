import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { i18n } from '@/i18n'
import HomeView from './HomeView.vue'

afterEach(() => vi.unstubAllGlobals())

describe('HomeView', () => {
  it('muestra que la API responde', async () => {
    vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(Response.json({ status: 'ok' }))))
    const w = mount(HomeView, { global: { plugins: [i18n] } })
    await flushPromises()
    expect(w.get('[data-testid=health-status]').text()).toBe('La API responde correctamente.')
  })

  it('muestra el error de red sin romper la vista', async () => {
    vi.stubGlobal('fetch', vi.fn(() => Promise.reject(new TypeError('x'))))
    const w = mount(HomeView, { global: { plugins: [i18n] } })
    await flushPromises()
    expect(w.get('[data-testid=health-status]').text()).toContain('No se pudo conectar')
  })
})
