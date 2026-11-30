/**
 * Registro de idiomas ampliable (D-18). Añadir un idioma = una entrada aquí + su
 * `src/locales/<code>.json`; `lint:i18n` exige que tenga las mismas claves que es-ES.
 * El nombre se escribe en el propio idioma (autónimo) y no se traduce.
 */
export interface LanguageDef {
  code: string
  name: string
}

export const DEFAULT_LOCALE = 'es-ES'

export const LANGUAGES: readonly LanguageDef[] = [
  { code: 'es-ES', name: 'Español' },
  { code: 'en', name: 'English' },
  { code: 'pt-PT', name: 'Português' },
]
