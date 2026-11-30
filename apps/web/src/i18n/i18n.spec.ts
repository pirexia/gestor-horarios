import { describe, expect, it } from 'vitest'
import { i18n, resolveLocale, setLocale } from '@/i18n'

describe('i18n', () => {
  it('resuelve idiomas del navegador al soportado más cercano', () => {
    expect(resolveLocale(['es'])).toBe('es-ES')
    expect(resolveLocale(['pt-BR'])).toBe('pt-PT')
    expect(resolveLocale(['en-GB'])).toBe('en')
    expect(resolveLocale(['fr'])).toBe('es-ES')
  })

  it('carga un idioma bajo demanda y cambia <html lang>', async () => {
    await setLocale('pt-PT')
    expect(i18n.global.t('common.retry')).toBe('Tentar novamente')
    expect(document.documentElement.lang).toBe('pt-PT')
    await setLocale('es-ES')
  })

  it('rechaza un idioma que no está en el registro', async () => {
    await expect(setLocale('fr')).rejects.toThrow()
  })
})
