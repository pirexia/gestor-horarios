import { createI18n } from 'vue-i18n'
import esES from '@/locales/es-ES.json'
import { DEFAULT_LOCALE, LANGUAGES } from './languages'

export type MessageSchema = typeof esES

// es-ES va en el paquete principal (idioma por defecto y de reserva); el resto se carga bajo demanda.
const loaders = import.meta.glob<{ default: MessageSchema }>(['../locales/*.json', '!../locales/es-ES.json'])

/**
 * Clave ausente (REQ-CORE-097, DEC-105). En desarrollo y en tests, excepción: un hueco no pasa inadvertido.
 * En producción se registra `i18n.missing_key` (clave e idioma, sin datos personales) y se devuelve la clave para
 * que `vue-i18n` siga con el respaldo (es-ES).
 */
export function handleMissingKey(locale: string, key: string): string {
  if (import.meta.env.DEV || import.meta.env.MODE === 'test') throw new Error(`i18n.missing_key: ${key} (${locale})`)
  console.error('i18n.missing_key', { key, locale })
  return key
}

export const i18n = createI18n<[MessageSchema], string, false>({
  legacy: false,
  locale: DEFAULT_LOCALE,
  fallbackLocale: DEFAULT_LOCALE,
  messages: { [DEFAULT_LOCALE]: esES },
  missingWarn: false,
  missing: (locale, key) => handleMissingKey(locale, key),
})

export function isSupported(code: string): boolean {
  return LANGUAGES.some((l) => l.code === code)
}

/** Elige el idioma soportado que mejor encaja con el del navegador (`es` → `es-ES`, `pt` → `pt-PT`). */
export function resolveLocale(requested: readonly string[]): string {
  for (const tag of requested) {
    const exact = LANGUAGES.find((l) => l.code.toLowerCase() === tag.toLowerCase())
    if (exact) return exact.code
    const base = tag.split('-')[0]?.toLowerCase()
    const partial = LANGUAGES.find((l) => l.code.split('-')[0]?.toLowerCase() === base)
    if (partial) return partial.code
  }
  return DEFAULT_LOCALE
}

export async function setLocale(code: string): Promise<void> {
  if (!isSupported(code)) throw new Error(`Idioma no soportado: ${code}`)
  if (!i18n.global.availableLocales.includes(code)) {
    const load = loaders[`../locales/${code}.json`]
    if (!load) throw new Error(`Falta el fichero de idioma: ${code}`)
    i18n.global.setLocaleMessage(code, (await load()).default)
  }
  i18n.global.locale.value = code
  document.documentElement.lang = code
}
