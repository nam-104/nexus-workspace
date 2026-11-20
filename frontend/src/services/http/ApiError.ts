// An answer that was not a success, in the shape of the API error format ({ error: { code, message, details } }),
// or a failure to get an answer at all (status 0). Callers branch on `code`, never on `message`.
export class ApiError extends Error {
  readonly status: number
  readonly code: string
  readonly fields: Record<string, string[]>
  // The rest of error.details (for example the permissions a role change was missing), for the screens that explain more.
  readonly details: Record<string, unknown>
  // Seconds to wait before trying again (429), from the Retry-After header.
  readonly retryAfter: number | null
  readonly requestId: string | null

  constructor(init: { status: number; code: string; message: string; fields?: Record<string, string[]>; details?: Record<string, unknown>; retryAfter?: number | null; requestId?: string | null }) {
    super(init.message)
    this.name = 'ApiError'
    this.status = init.status
    this.code = init.code
    this.fields = init.fields ?? {}
    this.details = init.details ?? {}
    this.retryAfter = init.retryAfter ?? null
    this.requestId = init.requestId ?? null
  }
}

export function isApiError(error: unknown, code?: string): error is ApiError {
  return error instanceof ApiError && (code === undefined || error.code === code)
}
