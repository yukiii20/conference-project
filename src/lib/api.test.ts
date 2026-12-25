import { afterEach, describe, expect, it, vi } from 'vitest'
import { api, clearApiCacheForTesting, toApiPath } from './api'

function jsonResponse(body: unknown, ok = true) {
  return {
    ok,
    status: ok ? 200 : 500,
    headers: { get: (name: string) => (name === 'content-type' ? 'application/json' : null) },
    json: async () => body,
  }
}

afterEach(() => {
  vi.unstubAllGlobals()
  clearApiCacheForTesting()
})

describe('api GET cache', () => {
  it('serves a repeated GET for the same URL from cache instead of refetching', async () => {
    const fetchMock = vi.fn(async () => jsonResponse({ value: 1 }))
    vi.stubGlobal('fetch', fetchMock)

    const first = await api.get('/widgets')
    const second = await api.get('/widgets')

    expect(first).toEqual({ value: 1 })
    expect(second).toEqual({ value: 1 })
    expect(fetchMock).toHaveBeenCalledTimes(1)
  })

  it('dedupes two concurrent GETs for the same URL into a single network request', async () => {
    const fetchMock = vi.fn(async () => jsonResponse({ value: 2 }))
    vi.stubGlobal('fetch', fetchMock)

    const [a, b] = await Promise.all([api.get('/concurrent'), api.get('/concurrent')])

    expect(a).toEqual({ value: 2 })
    expect(b).toEqual({ value: 2 })
    expect(fetchMock).toHaveBeenCalledTimes(1)
  })

  it('invalidates the cache after a write, so the next GET fetches fresh data', async () => {
    const fetchMock = vi
      .fn()
      .mockResolvedValueOnce(jsonResponse({ value: 'old' }))
      .mockResolvedValueOnce(jsonResponse({ message: 'updated' }))
      .mockResolvedValueOnce(jsonResponse({ value: 'new' }))
    vi.stubGlobal('fetch', fetchMock)

    expect(await api.get('/thing')).toEqual({ value: 'old' })
    await api.post('/thing', { value: 'new' })
    expect(await api.get('/thing')).toEqual({ value: 'new' })

    expect(fetchMock).toHaveBeenCalledTimes(3)
  })

  it('lets the browser HTTP cache answer reads until a write, then revalidates them (stale logo / conference fix)', async () => {
    const fetchMock = vi.fn(async (..._args: unknown[]) => jsonResponse({ ok: true }))
    vi.stubGlobal('fetch', fetchMock)
    const modeOf = (call: number) => (fetchMock.mock.calls[call]?.[1] as RequestInit | undefined)?.cache

    await api.get('/conferences/public')
    expect(modeOf(0)).toBe('default')
    await api.get('/conferences/other', undefined, { fresh: true })
    expect(modeOf(1)).toBe('no-cache')

    await api.patch('/conferences/c1', { name: 'New name' })
    expect(modeOf(2)).toBeUndefined()
    await api.get('/conferences/public')
    // Public answers say max-age=60 + stale-while-revalidate=300: after a save the browser must ask again (ETag/304).
    expect(modeOf(3)).toBe('no-cache')
  })

  it('an upload clears cached reads too, so the list re-read after it shows the new picture', async () => {
    const fetchMock = vi
      .fn()
      .mockResolvedValueOnce(jsonResponse({ speakers: [{ photo_path: 'old.png' }] }))
      .mockResolvedValueOnce(jsonResponse({ path: 'new.png' }))
      .mockResolvedValueOnce(jsonResponse({ speakers: [{ photo_path: 'new.png' }] }))
    vi.stubGlobal('fetch', fetchMock)

    await api.get('/conferences/c1/speakers')
    await api.upload('/conferences/c1/speakers/s1/photo', new FormData())
    expect(await api.get('/conferences/c1/speakers')).toEqual({ speakers: [{ photo_path: 'new.png' }] })
    expect((fetchMock.mock.calls[2]?.[1] as RequestInit).cache).toBe('no-cache')
  })

  it('caches GET requests separately per query string', async () => {
    const fetchMock = vi
      .fn()
      .mockResolvedValueOnce(jsonResponse({ value: 'a' }))
      .mockResolvedValueOnce(jsonResponse({ value: 'b' }))
    vi.stubGlobal('fetch', fetchMock)

    expect(await api.get('/search', { q: 'a' })).toEqual({ value: 'a' })
    expect(await api.get('/search', { q: 'b' })).toEqual({ value: 'b' })
    expect(fetchMock).toHaveBeenCalledTimes(2)
  })
})

describe('api GET cache vs. a save (date saved once must stay saved)', () => {
  it('never caches or shares a GET that started before a write finished', async () => {
    let releaseStaleGet: (() => void) | null = null
    let serverValue = 'old-date'
    const fetchMock = vi.fn(async (_url: string, init?: { method?: string }) => {
      if (init?.method && init.method !== 'GET') {
        serverValue = 'new-date'
        return jsonResponse({ ok: true })
      }
      const answer = serverValue
      // The first GET is slow (e.g. Render waking up): it answers after the save.
      if (fetchMock.mock.calls.length === 1) await new Promise<void>((resolve) => (releaseStaleGet = resolve))
      return jsonResponse({ date: answer })
    })
    vi.stubGlobal('fetch', fetchMock)

    const staleGet = api.get<{ date: string }>('/conferences/c1/details')
    await api.patch('/conferences/c1', { start_date: 'new-date' })
    // A tab mounting right after the save must not join the old in-flight request...
    const afterSave = api.get<{ date: string }>('/conferences/c1/details')
    releaseStaleGet!()
    expect((await staleGet).date).toBe('old-date')
    expect((await afterSave).date).toBe('new-date')
    // ...and the old answer must not have been put back into the cache.
    expect((await api.get<{ date: string }>('/conferences/c1/details')).date).toBe('new-date')
  })
})

describe('api errors without a usable answer', () => {
  function htmlResponse(status: number) {
    return { ok: false, status, headers: { get: () => 'text/html' }, json: async () => null }
  }

  it('a read that cannot reach the server says so and suggests trying again', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => { throw new TypeError('Failed to fetch') }))
    await expect(api.get('/offline-read')).rejects.toMatchObject({ status: 0, code: 'network', message: 'Could not reach the server. Check your connection and try again.' })
  })

  it('a write that was cut off does not claim it failed or succeeded', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => { throw new TypeError('Failed to fetch') }))
    await expect(api.post('/offline-write', { a: 1 })).rejects.toMatchObject({ status: 0, message: expect.stringContaining('may not have been saved') })
  })

  it('a timed-out read becomes a clear message', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => { throw new DOMException('signal timed out', 'TimeoutError') }))
    await expect(api.get('/slow-read')).rejects.toMatchObject({ status: 0, code: 'timeout' })
  })

  it('only reads carry a time limit', async () => {
    const fetchMock = vi.fn(async () => jsonResponse({}))
    vi.stubGlobal('fetch', fetchMock)
    await api.get('/limited')
    await api.post('/unlimited', {})
    const calls = fetchMock.mock.calls as unknown as Array<[string, RequestInit]>
    expect(calls[0][1].signal).toBeInstanceOf(AbortSignal)
    expect(calls[1][1].signal).toBeUndefined()
  })

  it('a proxy error page (no JSON) is explained as the server being busy', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => htmlResponse(502)))
    await expect(api.get('/restarting')).rejects.toMatchObject({ status: 502, message: 'The server is busy or restarting. Please try again in a moment.' })
  })

  it('the server\'s own message still wins', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => ({ ...jsonResponse({ error: { message: 'Too many attempts.' } }, false), status: 429 })))
    await expect(api.get('/limited-by-server')).rejects.toMatchObject({ status: 429, message: 'Too many attempts.' })
  })

  it('a 401 outside sign-in announces that the session ended; sign-in requests do not', async () => {
    const seen = vi.fn()
    vi.stubGlobal('window', new EventTarget())
    window.addEventListener('cms:session-expired', seen)
    vi.stubGlobal('fetch', vi.fn(async () => ({ ...jsonResponse({ error: { message: 'Sign in' } }, false), status: 401 })))
    await expect(api.get('/conferences/x/members')).rejects.toMatchObject({ status: 401 })
    await expect(api.post('/auth/login', {})).rejects.toMatchObject({ status: 401 })
    window.removeEventListener('cms:session-expired', seen)
    expect(seen).toHaveBeenCalledTimes(1)
  })
  it('after a 401 the next read asks the server again instead of using the cache', async () => {
    vi.stubGlobal('window', new EventTarget())
    const fetchMock = vi.fn(async (url: string) => (url.includes('/auth/session') ? jsonResponse({ user: { id: 1 } }) : { ...jsonResponse({ error: { message: 'Sign in' } }, false), status: 401 }))
    vi.stubGlobal('fetch', fetchMock)
    await api.get('/auth/session')
    await expect(api.get('/conferences/x/papers')).rejects.toMatchObject({ status: 401 })
    await api.get('/auth/session')
    expect(fetchMock.mock.calls.filter(([u]) => String(u).includes('/auth/session'))).toHaveLength(2)
  })
})

describe('toApiPath', () => {
  it('turns the full URLs the image uploader is given into client paths', () => {
    expect(toApiPath('/api/conferences/c1/logo')).toBe('/conferences/c1/logo')
    expect(toApiPath('/api/me/photo')).toBe('/me/photo')
    expect(toApiPath('/conferences/c1/logo')).toBe('/conferences/c1/logo')
  })
})
