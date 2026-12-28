import { ApiError } from './api'

/**
 * What every sign-in page shows when a sign-in is refused (UAT defect D-2: a 429 from the shared sign-in limit
 * must never read like a wrong password, and must say how long to wait).
 */
export const INVALID_CREDENTIALS_MESSAGE = 'Email or password is incorrect.'
export const RATE_LIMITED_MESSAGE = 'Too many sign-in attempts. Please try again later.'
export const NETWORK_MESSAGE = "Can't reach the server. Check your connection."

export type SignInFailure =
  | { kind: 'invalid'; message: string }
  /** retryUntil: epoch ms when the server said a new attempt may succeed (from Retry-After), or null if it did not say. */
  | { kind: 'rate_limited'; message: string; retryUntil: number | null }
  | { kind: 'network'; message: string }
  /** Any other refusal (403 with a reason, 400, 5xx): the server's own message. */
  | { kind: 'other'; message: string }

export function classifySignInFailure(error: unknown, now = Date.now()): SignInFailure {
  if (!(error instanceof ApiError) || error.status === 0) {
    return { kind: 'network', message: error instanceof ApiError ? error.message : NETWORK_MESSAGE }
  }
  if (error.status === 429) {
    const seconds = error.retryAfterSeconds
    return { kind: 'rate_limited', message: RATE_LIMITED_MESSAGE, retryUntil: seconds && seconds > 0 ? now + seconds * 1000 : null }
  }
  if (error.status === 401) return { kind: 'invalid', message: INVALID_CREDENTIALS_MESSAGE }
  return { kind: 'other', message: error.message }
}

/** "You can try again in about 15 minutes." Whole minutes above one minute, so a screen reader is not told every second. */
export function formatRetryWait(secondsLeft: number): string | null {
  if (!(secondsLeft > 0)) return null
  if (secondsLeft < 60) return 'You can try again in less than a minute.'
  const minutes = Math.ceil(secondsLeft / 60)
  return `You can try again in about ${minutes} minute${minutes === 1 ? '' : 's'}.`
}
