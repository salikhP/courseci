import type { Page } from './types'

export class ApiError extends Error {
  constructor(
    public status: number,
    message: string,
    public errors: Record<string, string[]> = {},
    public retryAfter = 0,
  ) {
    super(message)
  }
}
const origin = (import.meta.env.VITE_API_BASE_URL || '').replace(/\/$/, '')
const cookie = () => {
  const token = document.cookie
    .split('; ')
    .find((part) => part.startsWith('XSRF-TOKEN='))
    ?.slice(11)
  return token ? decodeURIComponent(token) : ''
}
let csrfRequest: Promise<void> | undefined
async function csrf() {
  if (!csrfRequest) {
    csrfRequest = fetch(`${origin}/sanctum/csrf-cookie`, { credentials: 'include' })
      .then((r) => {
        if (!r.ok)
          throw new ApiError(r.status, 'We couldn’t start a secure session. Please try again.')
      })
      .finally(() => {
        csrfRequest = undefined
      })
  }
  return csrfRequest
}
async function request<T>(path: string, init: RequestInit = {}, retry = true): Promise<T> {
  const method = init.method || 'GET'
  if (!['GET', 'HEAD'].includes(method) && !cookie()) await csrf()
  const headers = new Headers(init.headers)
  headers.set('Accept', 'application/json')
  if (init.body) headers.set('Content-Type', 'application/json')
  if (cookie()) headers.set('X-XSRF-TOKEN', cookie())
  let response: Response
  try {
    response = await fetch(`${origin}/api/v1${path}`, {
      ...init,
      headers,
      credentials: 'include',
      signal: init.signal || AbortSignal.timeout(20000),
    })
  } catch (error) {
    if (error instanceof DOMException && error.name === 'AbortError') throw error
    throw new ApiError(0, 'We couldn’t reach CourseCI. Check your connection and try again.')
  }
  if (response.status === 419 && retry) {
    await csrf()
    return request<T>(path, init, false)
  }
  if (!response.ok) {
    const body = await response.json().catch(() => ({}))
    if (response.status === 401) window.dispatchEvent(new Event('api:unauthorized'))
    const wait = Number(response.headers.get('Retry-After')) || 0
    const message =
      response.status === 429
        ? `A little too fast. Please try again in ${wait || 60} seconds.`
        : response.status >= 500
          ? 'Something went wrong on our side. Please try again.'
          : body.message || 'We couldn’t complete that request.'
    throw new ApiError(response.status, message, body.errors || {}, wait)
  }
  return response.status === 204 ? (undefined as T) : (response.json() as Promise<T>)
}
export const api = {
  get: async <T>(path: string, signal?: AbortSignal) =>
    (await request<{ data: T }>(path, { signal })).data,
  post: async <T>(path: string, body: unknown, headers?: HeadersInit) =>
    (await request<{ data: T }>(path, { method: 'POST', body: JSON.stringify(body), headers }))
      .data,
  patch: async <T>(path: string, body: unknown) =>
    (await request<{ data: T }>(path, { method: 'PATCH', body: JSON.stringify(body) })).data,
  delete: (path: string) => request<void>(path, { method: 'DELETE' }),
  page: <T>(path: string, page = 1) =>
    request<Page<T>>(`${path}${path.includes('?') ? '&' : '?'}page=${page}`),
  all: async <T>(path: string) => {
    const records: T[] = []
    let number = 1
    let last = 1
    do {
      const page = await api.page<T>(path, number++)
      records.push(...page.data)
      last = page.meta.last_page
    } while (number <= last)
    return records
  },
}
export const messageOf = (error: unknown) =>
  error instanceof Error ? error.message : 'Something went wrong. Please try again.'
