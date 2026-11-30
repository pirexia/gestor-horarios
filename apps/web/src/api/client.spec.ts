import { afterEach, describe, expect, it, vi } from 'vitest'
import { apiFetch, ApiError, NetworkError } from '@/api'

function mockFetch(response: Response | Error) {
  const fn = vi.fn(() => (response instanceof Error ? Promise.reject(response) : Promise.resolve(response)))
  vi.stubGlobal('fetch', fn)
  return fn
}

afterEach(() => {
  vi.unstubAllGlobals()
  document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT'
})

describe('apiFetch', () => {
  it('envía la cookie de sesión y devuelve el JSON', async () => {
    const fn = mockFetch(Response.json({ status: 'ok' }))
    await expect(apiFetch('/health')).resolves.toEqual({ status: 'ok' })
    const init = (fn.mock.calls[0] as unknown as [string, RequestInit])[1]
    expect(init.credentials).toBe('include')
  })

  it('añade X-XSRF-TOKEN solo en escrituras', async () => {
    document.cookie = 'XSRF-TOKEN=abc%3D'
    const fn = mockFetch(Response.json({}))
    await apiFetch('/x', { method: 'POST', body: { a: 1 } })
    await apiFetch('/x')
    const [post, get] = fn.mock.calls.map((c) => (c as unknown as [string, RequestInit])[1].headers as Headers)
    expect(post?.get('X-XSRF-TOKEN')).toBe('abc=')
    expect(get?.get('X-XSRF-TOKEN')).toBeNull()
  })

  it('traduce un 422 a ApiError con errores por campo', async () => {
    mockFetch(Response.json({ message: 'Inválido', errors: { email: ['x'] } }, { status: 422 }))
    const error = await apiFetch('/x').catch((e: unknown) => e)
    expect(error).toBeInstanceOf(ApiError)
    expect((error as ApiError).isValidation).toBe(true)
    expect((error as ApiError).fieldErrors).toEqual({ email: ['x'] })
  })

  it('expone Retry-After en un 429', async () => {
    mockFetch(Response.json({}, { status: 429, headers: { 'Retry-After': '30' } }))
    const error = (await apiFetch('/x').catch((e: unknown) => e)) as ApiError
    expect(error.isRateLimited).toBe(true)
    expect(error.retryAfter).toBe(30)
  })

  it('distingue la red caída de un error HTTP', async () => {
    mockFetch(new TypeError('failed'))
    await expect(apiFetch('/x')).rejects.toBeInstanceOf(NetworkError)
  })
})
