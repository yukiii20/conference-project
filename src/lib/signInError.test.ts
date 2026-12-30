import { afterEach, describe, expect, it, vi } from 'vitest'
import { api, ApiError, clearApiCacheForTesting, parseRetryAfter } from './api'
import {
  classifySignInFailure,
  formatRetryWait,
  INVALID_CREDENTIALS_MESSAGE,
  NETWORK_MESSAGE,
  RATE_LIMITED_MESSAGE,
} from './signInError'

/** A fetch Response stand-in carrying the given status, headers and JSON body. */
function response(status: number, body: unknown, headers: Record<string, string> = {}) {
  const all: Record<string, string> = { 'content-type': 'application/json', ...headers }
  return {
    ok: status >= 200 && status < 300,
    status,
    headers: { get: (name: string) => all[name.toLowerCase()] ?? null },
    json: async () => body,
  }
}

/** The exact answers the PHP API gives (RateLimit::auth and AuthService::GENERIC_LOGIN_ERROR), seen on UAT 2026-12-28. */
const incorrectCredentialsResponse = () => response(401, { error: { message: 'Email or password is incorrect.' } })
const RATE_LIMITED = () =>
  response(429, { error: { message: 'Too many attempts. Please wait a few minutes and try again.' } }, { 'retry-after': '896' })

async function signInFailure(path: string, now: number) {
  try {
    await api.post(path, { email: 'someone@example.com', password: 'x' })
  } catch (err) {
    return classifySignInFailure(err, now)
  }
  throw new Error('sign-in unexpectedly succeeded')
}

afterEach(() => {
  vi.unstubAllGlobals()
  clearApiCacheForTesting()
})

describe('sign-in refusals (UAT defect D-2)', () => {
  for (const path of ['/auth/admin-login', '/auth/login']) {
    it(`${path}: a 401 says the email or password is incorrect`, async () => {
      vi.stubGlobal('fetch', vi.fn(async () => incorrectCredentialsResponse()))
      const failure = await signInFailure(path, 0)
      expect(failure).toEqual({ kind: 'invalid', message: INVALID_CREDENTIALS_MESSAGE })
    })

    it(`${path}: a 429 says too many attempts, never "incorrect", and carries the Retry-After wait`, async () => {
      vi.stubGlobal('fetch', vi.fn(async () => RATE_LIMITED()))
      const now = 1_800_000_000_000
      const failure = await signInFailure(path, now)
      expect(failure.kind).toBe('rate_limited')
      expect(failure.message).toBe(RATE_LIMITED_MESSAGE)
      expect(failure.message).not.toMatch(/incorrect/i)
      expect(failure.kind === 'rate_limited' && failure.retryUntil).toBe(now + 896_000)
    })

    it(`${path}: after the rate-limit window, the next sign-in succeeds`, async () => {
      const fetchMock = vi
        .fn()
        .mockResolvedValueOnce(RATE_LIMITED())
        .mockResolvedValueOnce(response(200, { user: { id: '1' }, roles: [], conference: null }))
      vi.stubGlobal('fetch', fetchMock)

      const now = 1_800_000_000_000
      const failure = await signInFailure(path, now)
      expect(failure.kind === 'rate_limited' && failure.retryUntil).toBe(now + 896_000)

      // The window has passed: the form sends again and the answer is a normal sign-in.
      await expect(api.post(path, { email: 'someone@example.com', password: 'right' })).resolves.toMatchObject({ user: { id: '1' } })
      expect(fetchMock).toHaveBeenCalledTimes(2)
    })
  }

  it('a 429 without Retry-After still says too many attempts, with no wait time', () => {
    const failure = classifySignInFailure(new ApiError(429, 'Too many attempts.'))
    expect(failure).toEqual({ kind: 'rate_limited', message: RATE_LIMITED_MESSAGE, retryUntil: null })
  })

  it('a refusal with a reason (403) keeps the server message; no answer is a connection problem', () => {
    expect(classifySignInFailure(new ApiError(403, 'You have no role here.', undefined, 'no_role_at_conference'))).toEqual({
      kind: 'other',
      message: 'You have no role here.',
    })
    expect(classifySignInFailure(new TypeError('Failed to fetch'))).toEqual({ kind: 'network', message: NETWORK_MESSAGE })
  })
})

describe('parseRetryAfter', () => {
  it('reads delta-seconds and HTTP dates, and ignores anything else', () => {
    const now = Date.parse('2026-12-28T10:00:00Z')
    expect(parseRetryAfter('896', now)).toBe(896)
    expect(parseRetryAfter(' 0 ', now)).toBe(0)
    expect(parseRetryAfter('Mon, 28 Dec 2026 10:02:30 GMT', now)).toBe(150)
    expect(parseRetryAfter('Mon, 28 Dec 2026 09:00:00 GMT', now)).toBe(0)
    expect(parseRetryAfter('soon', now)).toBeUndefined()
    expect(parseRetryAfter(null, now)).toBeUndefined()
    expect(parseRetryAfter('', now)).toBeUndefined()
  })

  it('is only attached to 429 answers', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => response(401, { error: { message: 'no' } }, { 'retry-after': '60' })))
    await expect(api.post('/auth/login', {})).rejects.toMatchObject({ status: 401, retryAfterSeconds: undefined })
  })
})

describe('formatRetryWait', () => {
  it('shows whole minutes, then "less than a minute", then nothing', () => {
    expect(formatRetryWait(896)).toBe('You can try again in about 15 minutes.')
    expect(formatRetryWait(60)).toBe('You can try again in about 1 minute.')
    expect(formatRetryWait(59)).toBe('You can try again in less than a minute.')
    expect(formatRetryWait(0)).toBeNull()
  })
})
