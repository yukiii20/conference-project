export const API_BASE = import.meta.env.VITE_API_URL ?? '/api'

/**
 * Set while an admin is browsing a conference's convenor portal in
 * "View as admin" (read-only) mode — every request carries a header the
 * server rejects on any write, regardless of the admin's usual permission
 * bypass. Cleared the moment the admin leaves that view.
 */
let adminViewAsActive = false

export function setAdminViewAs(active: boolean): void {
  adminViewAsActive = active
}

export function isAdminViewAs(): boolean {
  return adminViewAsActive
}

// Short-lived per-session cache for GET responses, so switching between
// tabs that re-mount the same component (e.g. convenor sidebar nav) doesn't
// always pay a fresh round trip for data that hasn't changed. Cleared
// wholesale on every write (POST/PATCH/PUT/DELETE/upload) so nothing stays
// stale past the next action the visitor actually takes - the TTL below is
// just a bound on how long a read-only navigation can see slightly old data.
const GET_CACHE_TTL_MS = 20_000
const getCache = new Map<string, { data: unknown; expiresAt: number }>()
// Two callers racing to fetch the same URL at the same instant (e.g. the
// notification bell and the notifications tab both mounting at once) await
// the one request already in flight instead of each firing their own.
const pendingGets = new Map<string, Promise<unknown>>()

// Bumped on every write. A GET that started before a write may carry the pre-save answer, so
// it must neither be cached nor shared with callers that start after the write. (Without
// this, a GET still in flight when "Save" finished re-filled the cache with the old values
// for 20 s, so a freshly saved date looked unsaved until it was saved a second time.)
let writeGeneration = 0

function clearGetCache(): void {
  writeGeneration++
  getCache.clear()
  pendingGets.clear()
}

// A few public answers (conference list and page, public programme, platform settings) carry
// `Cache-Control: public, max-age=60, stale-while-revalidate=300`, so the browser's own HTTP cache may hand back the
// pre-save version for up to six minutes, even after the in-memory cache above was cleared: a replaced logo or an
// edited conference stayed old until a hard refresh. For that long after a successful write in this browser (any
// tab: the time is shared through localStorage), reads ask the server to revalidate (`cache: 'no-cache'`): an
// unchanged answer still comes back as a cheap 304 thanks to its ETag, so nothing is downloaded twice.
const REVALIDATE_AFTER_WRITE_MS = 6 * 60_000
const LAST_WRITE_KEY = 'cms:last-write'
let lastWriteAt = 0

function noteWrite(): void {
  lastWriteAt = Date.now()
  try {
    window.localStorage.setItem(LAST_WRITE_KEY, String(lastWriteAt))
  } catch {
    // Private mode or storage disabled: this tab still knows.
  }
}

function wroteRecently(): boolean {
  let last = lastWriteAt
  try {
    last = Math.max(last, Number(window.localStorage.getItem(LAST_WRITE_KEY)) || 0)
  } catch {
    // ignore
  }
  return last > 0 && Date.now() - last < REVALIDATE_AFTER_WRITE_MS
}

/** The fetch cache mode for a GET: revalidate when asked for fresh data or after a recent write, otherwise default. */
export function getCacheMode(fresh?: boolean): RequestCache {
  return fresh || wroteRecently() ? 'no-cache' : 'default'
}

/** Called after every successful write: forget cached reads and make the next reads revalidate. */
function afterWrite(): void {
  clearGetCache()
  noteWrite()
}

export class ApiError extends Error {
  status: number
  fields?: Record<string, string>
  /** Machine-readable reason from the server (e.g. 'no_role_at_conference', 'account_exists', 'wrong_conference'). */
  code?: string
  /** Seconds the server asked us to wait (Retry-After on a 429), when it said. */
  retryAfterSeconds?: number

  constructor(status: number, message: string, fields?: Record<string, string>, code?: string, retryAfterSeconds?: number) {
    super(message)
    this.status = status
    this.fields = fields
    this.code = code
    this.retryAfterSeconds = retryAfterSeconds
  }
}

type RequestOptions = {
  method?: 'GET' | 'POST' | 'PATCH' | 'PUT' | 'DELETE'
  body?: unknown
  query?: Record<string, string | undefined>
  /** GET only: skip the 20-second cache (an explicit "Refresh", or polling a status that changes by itself). */
  fresh?: boolean
}

/** "/api/conferences/1/logo" or `${API_BASE}/conferences/1/logo` → "/conferences/1/logo" (a path for this client). */
export function toApiPath(url: string): string {
  if (API_BASE !== '/api' && url.startsWith(API_BASE)) return url.slice(API_BASE.length)
  return url.startsWith('/api/') ? url.slice(4) : url
}

function buildUrl(path: string, query?: Record<string, string | undefined>): string {
  const url = `${API_BASE}${path}`
  if (!query) return url
  const params = new URLSearchParams()
  for (const [key, value] of Object.entries(query)) {
    if (value !== undefined) params.set(key, value)
  }
  const qs = params.toString()
  return qs ? `${url}?${qs}` : url
}

// Render's free tier can take up to ~50s to wake a sleeping instance - a
// request stuck past this long is almost certainly that, not a normal slow
// query. Anything that cares (see SlowRequestBanner) can subscribe here
// instead of guessing from timing itself.
const SLOW_REQUEST_MS = 5_000
type SlowRequestListener = (isSlow: boolean) => void
const slowRequestListeners = new Set<SlowRequestListener>()
let slowRequestCount = 0

/** Subscribes to "is at least one request currently past the slow threshold" — returns an unsubscribe function. */
export function onSlowRequest(listener: SlowRequestListener): () => void {
  slowRequestListeners.add(listener)
  return () => {
    slowRequestListeners.delete(listener)
  }
}

function setSlowRequestCount(next: number): void {
  const wasSlow = slowRequestCount > 0
  slowRequestCount = next
  const isSlow = slowRequestCount > 0
  if (wasSlow !== isSlow) {
    for (const listener of slowRequestListeners) listener(isSlow)
  }
}

/** Wraps a fetch promise so SlowRequestBanner finds out if it's still pending after SLOW_REQUEST_MS — never affects the request itself (no abort, no real timeout). */
function trackSlowRequest<T>(promise: Promise<T>): Promise<T> {
  let firedSlow = false
  const timer = setTimeout(() => {
    firedSlow = true
    setSlowRequestCount(slowRequestCount + 1)
  }, SLOW_REQUEST_MS)
  return promise.finally(() => {
    clearTimeout(timer)
    if (firedSlow) setSlowRequestCount(slowRequestCount - 1)
  })
}

/**
 * Thin fetch wrapper for the new Node/Express backend. Always sends cookies
 * (the session lives in an httpOnly cookie, never in JS) and throws ApiError
 * with the server's { error: { message, fields? } } body on non-2xx.
 */
/** Reads that get no answer within this time end with an error the page can offer to retry. Writes never time out. */
export const READ_TIMEOUT_MS = 30_000

/** Fired on window when the server says the session is over (401) on a request that needed one. */
export const SESSION_EXPIRED_EVENT = 'cms:session-expired'

/**
 * The message people see when no HTTP answer arrived at all. A write that was cut off may or may not have been saved,
 * so it says so instead of claiming either.
 */
export function connectionError(err: unknown, method: string): ApiError {
  if (err instanceof DOMException && (err.name === 'TimeoutError' || err.name === 'AbortError')) {
    return new ApiError(0, 'The server took too long to answer. Please try again.', undefined, 'timeout')
  }
  const offline = typeof navigator !== 'undefined' && navigator.onLine === false
  const reach = offline ? 'You appear to be offline.' : 'Could not reach the server.'
  return method === 'GET'
    ? new ApiError(0, `${reach} Check your connection and try again.`, undefined, offline ? 'offline' : 'network')
    : new ApiError(0, `${reach} Your change may not have been saved: check, then try again.`, undefined, offline ? 'offline' : 'network')
}

/** Retry-After as whole seconds from now: delta-seconds or an HTTP date (RFC 9110 §10.2.3). Unusable → undefined. */
export function parseRetryAfter(value: string | null | undefined, now = Date.now()): number | undefined {
  const raw = value?.trim()
  if (!raw) return undefined
  if (/^\d+$/.test(raw)) return Number(raw)
  const at = Date.parse(raw)
  return Number.isNaN(at) ? undefined : Math.max(0, Math.ceil((at - now) / 1000))
}

/** Turns an error response into an ApiError. Proxy pages (no JSON) get a message about the server instead of a generic one. */
async function responseError(res: Response, path: string): Promise<ApiError> {
  const isJson = res.headers.get('content-type')?.includes('application/json')
  const data = isJson ? await res.json().catch(() => null) : null
  if (res.status === 401 && !path.includes('/auth/')) {
    // Nothing cached is trustworthy now, including the "signed in" answer the notice checks again.
    clearGetCache()
    if (typeof window !== 'undefined') window.dispatchEvent(new Event(SESSION_EXPIRED_EVENT))
  }
  const fallback = [502, 503, 504].includes(res.status)
    ? 'The server is busy or restarting. Please try again in a moment.'
    : 'Something went wrong. Please try again.'
  const retryAfter = res.status === 429 ? parseRetryAfter(res.headers.get('retry-after')) : undefined
  return new ApiError(res.status, data?.error?.message ?? fallback, data?.error?.fields, data?.error?.code, retryAfter)
}

async function performFetch(url: string, method: string, options: RequestOptions): Promise<unknown> {
  const headers: Record<string, string> = {}
  if (options.body) headers['Content-Type'] = 'application/json'
  if (adminViewAsActive) headers['X-Admin-View-As'] = '1'

  let res: Response
  try {
    res = await trackSlowRequest(
      fetch(url, {
        method,
        credentials: 'include',
        headers: Object.keys(headers).length > 0 ? headers : undefined,
        body: options.body ? JSON.stringify(options.body) : undefined,
        cache: method === 'GET' ? getCacheMode(options.fresh) : undefined,
        signal: method === 'GET' && typeof AbortSignal !== 'undefined' && 'timeout' in AbortSignal ? AbortSignal.timeout(READ_TIMEOUT_MS) : undefined,
      }),
    )
  } catch (err) {
    throw connectionError(err, method)
  }

  if (!res.ok) throw await responseError(res, url)

  const isJson = res.headers.get('content-type')?.includes('application/json')
  return isJson ? await res.json().catch(() => null) : null
}

/** Fired on window after any successful POST/PATCH/PUT/DELETE through this client. */
export const API_SAVED_EVENT = 'cms:api-saved'

let savesInFlight = 0
/** True while a POST/PATCH/PUT/DELETE made through this client has not been answered yet. */
export const isSaving = () => savesInFlight > 0

async function apiRequest<T>(path: string, options: RequestOptions = {}): Promise<T> {
  const method = options.method ?? 'GET'
  const url = buildUrl(path, options.query)

  if (method !== 'GET') {
    savesInFlight++
    const data = await performFetch(url, method, options).finally(() => savesInFlight--)
    afterWrite()
    // Lets the unsaved-changes guard (DirtyGuard) know a save went through, including saves
    // made by a plain button rather than a <form> submit.
    if (typeof window !== 'undefined') window.dispatchEvent(new Event(API_SAVED_EVENT))
    return data as T
  }

  const cached = options.fresh ? undefined : getCache.get(url)
  if (cached && cached.expiresAt > Date.now()) {
    return cached.data as T
  }

  const pending = pendingGets.get(url)
  if (pending) {
    return pending as Promise<T>
  }

  const startedAt = writeGeneration
  const request: Promise<unknown> = performFetch(url, method, options)
    .then((data) => {
      if (startedAt === writeGeneration) getCache.set(url, { data, expiresAt: Date.now() + GET_CACHE_TTL_MS })
      return data
    })
    .finally(() => {
      if (pendingGets.get(url) === request) pendingGets.delete(url)
    })
  pendingGets.set(url, request)
  return request as Promise<T>
}

/** Bytes sent so far and in total. `total` is 0 when the browser cannot tell. */
export type UploadProgress = { loaded: number; total: number }

/**
 * Sends a multipart body with XMLHttpRequest, the only browser API that reports upload progress. Same cookies,
 * headers and error handling as fetch. The returned object stands in for a fetch Response.
 */
function xhrUpload(url: string, formData: FormData, onProgress: (p: UploadProgress) => void): Promise<Response> {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest()
    xhr.open('POST', url)
    xhr.withCredentials = true
    if (adminViewAsActive) xhr.setRequestHeader('X-Admin-View-As', '1')
    xhr.upload.onprogress = (e) => onProgress({ loaded: e.loaded, total: e.lengthComputable ? e.total : 0 })
    xhr.onload = () => resolve(new Response(xhr.status === 204 ? null : xhr.responseText, { status: xhr.status, headers: { 'content-type': xhr.getResponseHeader('content-type') ?? '' } }))
    xhr.onerror = () => reject(new TypeError('Network error'))
    xhr.ontimeout = () => reject(new DOMException('Timed out', 'TimeoutError'))
    xhr.send(formData)
  })
}

/** POSTs a multipart/form-data body (file uploads) — never JSON-encoded, so the browser sets its own boundary header. */
async function apiUpload<T>(path: string, formData: FormData, onProgress?: (p: UploadProgress) => void): Promise<T> {
  const url = buildUrl(path)
  let res: Response
  try {
    // An upload that shows its own progress does not also need the "taking longer than usual" note.
    res = onProgress
      ? await xhrUpload(url, formData, onProgress)
      : await trackSlowRequest(fetch(url, { method: 'POST', credentials: 'include', headers: adminViewAsActive ? { 'X-Admin-View-As': '1' } : undefined, body: formData }))
  } catch (err) {
    throw connectionError(err, 'POST')
  }

  if (!res.ok) throw await responseError(res, url)
  const isJson = res.headers.get('content-type')?.includes('application/json')
  const data = isJson ? await res.json().catch(() => null) : null

  afterWrite()
  if (typeof window !== 'undefined') window.dispatchEvent(new Event(API_SAVED_EVENT))
  return data as T
}

/** POSTs JSON and returns the response body as a Blob (e.g. a generated PDF for a live preview). */
async function apiPostBlob(path: string, body: unknown): Promise<Blob> {
  const headers: Record<string, string> = { 'Content-Type': 'application/json' }
  if (adminViewAsActive) headers['X-Admin-View-As'] = '1'
  let res: Response
  try {
    res = await fetch(buildUrl(path), { method: 'POST', credentials: 'include', headers, body: JSON.stringify(body) })
  } catch (err) {
    throw connectionError(err, 'GET')   // a preview changes nothing, so it can simply be tried again
  }
  if (!res.ok) throw await responseError(res, path)
  return res.blob()
}

/** Test-only seam: lets tests start each case with a clean cache instead of leaking state between them. */
export function clearApiCacheForTesting(): void {
  clearGetCache()
  pendingGets.clear()
  lastWriteAt = 0
  try {
    window.localStorage.removeItem(LAST_WRITE_KEY)
  } catch {
    // ignore
  }
}

export const api = {
  get: <T>(path: string, query?: Record<string, string | undefined>, opts?: { fresh?: boolean }) =>
    apiRequest<T>(path, { method: 'GET', query, fresh: opts?.fresh }),
  post: <T>(path: string, body?: unknown) => apiRequest<T>(path, { method: 'POST', body }),
  patch: <T>(path: string, body?: unknown) => apiRequest<T>(path, { method: 'PATCH', body }),
  put: <T>(path: string, body?: unknown) => apiRequest<T>(path, { method: 'PUT', body }),
  del: <T>(path: string) => apiRequest<T>(path, { method: 'DELETE' }),
  /** With onProgress the upload reports real progress (bytes sent); without it, it is a plain fetch. */
  upload: <T>(path: string, formData: FormData, onProgress?: (p: UploadProgress) => void) => apiUpload<T>(path, formData, onProgress),
  postBlob: (path: string, body: unknown) => apiPostBlob(path, body),
}
