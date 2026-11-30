import { ApiError, NetworkError, type FieldErrors } from './errors'

const SAFE_METHODS = new Set(['GET', 'HEAD', 'OPTIONS'])

/** Único punto de salida HTTP de la SPA: cookie de sesión + CSRF. Prohibido `fetch` directo y tokens en el navegador. */
export interface ApiOptions extends Omit<RequestInit, 'body' | 'credentials'> {
  body?: unknown
  /** Idioma activo, para que el servidor devuelva los mensajes traducidos. */
  locale?: string
}

function readXsrfToken(): string | null {
  const match = document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))
  return match ? decodeURIComponent(match.slice('XSRF-TOKEN='.length)) : null
}

function parseRetryAfter(value: string | null): number | null {
  if (value === null) return null
  const seconds = Number.parseInt(value, 10)
  return Number.isFinite(seconds) ? seconds : null
}

export async function apiFetch<T>(path: string, options: ApiOptions = {}): Promise<T> {
  const { body, locale, headers: extra, method = 'GET', ...rest } = options
  const headers = new Headers(extra)
  headers.set('Accept', 'application/json')
  headers.set('X-Requested-With', 'XMLHttpRequest')
  if (locale) headers.set('Accept-Language', locale)
  if (body !== undefined) headers.set('Content-Type', 'application/json')
  if (!SAFE_METHODS.has(method.toUpperCase())) {
    const token = readXsrfToken()
    if (token) headers.set('X-XSRF-TOKEN', token)
  }

  let response: Response
  try {
    response = await fetch(`/api${path}`, {
      ...rest,
      method,
      headers,
      credentials: 'include',
      body: body === undefined ? undefined : JSON.stringify(body),
    })
  } catch (cause) {
    throw new NetworkError({ cause })
  }

  const payload: unknown = response.status === 204 ? null : await response.json().catch(() => null)

  if (!response.ok) {
    const data = (payload ?? {}) as { message?: unknown; errors?: unknown }
    throw new ApiError(
      response.status,
      typeof data.message === 'string' ? data.message : '',
      (typeof data.errors === 'object' && data.errors !== null ? data.errors : {}) as FieldErrors,
      parseRetryAfter(response.headers.get('Retry-After')),
    )
  }
  return payload as T
}
