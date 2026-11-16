import { vi } from 'vitest'

export function json(status: number, body: unknown, headers: Record<string, string> = {}): Response {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json', ...headers } })
}

export function apiError(status: number, code: string, message = 'm', fields?: Record<string, string[]>, headers: Record<string, string> = {}): Response {
  return json(status, { error: { code, message, ...(fields ? { details: { fields } } : {}) } }, headers)
}

export interface Call {
  url: string
  method: string
  headers: Record<string, string>
  body: unknown
  credentials: RequestCredentials | undefined
}

// A fetch that answers from a list (one answer per call, the last one repeats) and records what it was asked.
export function fakeFetch(...answers: Array<Response | Error | (() => Response | Promise<Response>)>) {
  const calls: Call[] = []
  const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
    calls.push({
      url: String(input),
      method: init?.method ?? 'GET',
      headers: (init?.headers ?? {}) as Record<string, string>,
      body: typeof init?.body === 'string' ? JSON.parse(init.body) : init?.body,
      credentials: init?.credentials,
    })
    const answer = answers[Math.min(calls.length - 1, answers.length - 1)]
    if (answer !== undefined && typeof answer !== 'function' && !(answer instanceof Response)) throw answer
    // A Response can be read once, so an answer used again is cloned from a fresh copy.
    return typeof answer === 'function' ? answer() : (answer ?? new Response(null, { status: 204 })).clone()
  })
  return { fetch: fetchMock as unknown as typeof fetch, calls }
}
