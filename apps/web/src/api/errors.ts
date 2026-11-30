/** Errores tipados del cliente de API. La UI muestra `message` (ya traducido por el servidor). */
export interface FieldErrors {
  [field: string]: string[]
}

export class ApiError extends Error {
  constructor(
    readonly status: number,
    message: string,
    readonly fieldErrors: FieldErrors = {},
    /** Segundos indicados por `Retry-After` (429/503), si vienen. */
    readonly retryAfter: number | null = null,
  ) {
    super(message)
    this.name = 'ApiError'
  }

  get isUnauthenticated(): boolean { return this.status === 401 }
  get isForbidden(): boolean { return this.status === 403 }
  get isNotFound(): boolean { return this.status === 404 }
  get isValidation(): boolean { return this.status === 422 }
  get isRateLimited(): boolean { return this.status === 429 }
}

/** Sin respuesta HTTP: red caída, CORS, servidor inaccesible. */
export class NetworkError extends Error {
  constructor(options?: { cause?: unknown }) {
    super('network', options)
    this.name = 'NetworkError'
  }
}
