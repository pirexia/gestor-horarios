import { describe, expect, it, vi } from 'vitest'
import { handleMissingKey, i18n, resolveLocale, setLocale } from '@/i18n'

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

// REQ-CORE-097 (DEC-105): clave ausente.
describe('clave ausente', () => {
  it('REQ-CORE-097: en test lanza la excepción', () => {
    expect(() => i18n.global.t('no.existe.nunca')).toThrow('i18n.missing_key: no.existe.nunca')
  })

  it('REQ-CORE-097: en producción registra i18n.missing_key sin lanzar y devuelve la clave (respaldo)', async () => {
    vi.stubEnv('MODE', 'production')
    vi.stubEnv('DEV', false)
    const log = vi.spyOn(console, 'error').mockImplementation(() => undefined)
    expect(handleMissingKey('pt-PT', 'a.b')).toBe('a.b')
    expect(log).toHaveBeenCalledWith('i18n.missing_key', { key: 'a.b', locale: 'pt-PT' })
    log.mockRestore()
    vi.unstubAllEnvs()
  })
})

describe('respaldo en producción', () => {
  it('REQ-CORE-097: un idioma sin la clave muestra el texto es-ES y registra el hueco', () => {
    vi.stubEnv('MODE', 'production')
    vi.stubEnv('DEV', false)
    const log = vi.spyOn(console, 'error').mockImplementation(() => undefined)
    i18n.global.setLocaleMessage('zz', {})
    i18n.global.locale.value = 'zz'
    expect(i18n.global.t('common.retry')).toBe('Reintentar')
    expect(log).toHaveBeenCalledWith('i18n.missing_key', { key: 'common.retry', locale: 'zz' })
    i18n.global.locale.value = 'es-ES'
    log.mockRestore()
    vi.unstubAllEnvs()
  })
})
