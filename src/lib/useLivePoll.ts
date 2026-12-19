import { useCallback, useEffect, useRef, useState } from 'react'
import { api, ApiError } from './api'

export type LivePollOptions = {
  /** Normal refresh interval while the page is visible and the last request worked. */
  intervalMs: number
  /** Upper bound for the back-off after repeated failures. */
  maxIntervalMs?: number
  /** Stop polling entirely (e.g. no session chosen). */
  enabled?: boolean
  query?: Record<string, string | undefined>
}

export type LivePollState<T> = {
  data: T | null
  error: ApiError | null
  /** Consecutive failures; the delay doubles with each (bounded), and resets after a success. */
  failures: number
  loading: boolean
  refresh: () => Promise<void>
}

/** Next delay: the base interval, doubled per consecutive failure, capped; never below the base. */
export function nextDelay(baseMs: number, failures: number, maxMs: number): number {
  if (failures <= 0) return baseMs
  return Math.min(maxMs, baseMs * 2 ** Math.min(failures, 6))
}

/** Errors that a retry cannot fix: stop polling until the user acts (sign in again, wrong conference, gone). */
export function isPermanent(err: ApiError): boolean {
  return err.status === 401 || err.status === 403 || err.status === 404
}

/**
 * Near-real-time data by bounded, adaptive polling of one small JSON endpoint (no WebSocket, no extra server):
 * - always bypasses the 20-second GET cache (fresh: true), so a 5-second interval really means 5 seconds;
 * - one request at a time (a slow answer never stacks up requests);
 * - paused while the tab is hidden, refreshed at once when it becomes visible again;
 * - exponential back-off after failures (capped), stops on 401/403/404; refresh() starts it again;
 * - an answer that arrives after the path changed (another session) or after unmount is ignored.
 */
export function useLivePoll<T>(path: string | null, { intervalMs, maxIntervalMs = 60_000, enabled = true, query }: LivePollOptions): LivePollState<T> {
  const [data, setData] = useState<T | null>(null)
  const [error, setError] = useState<ApiError | null>(null)
  const [failures, setFailures] = useState(0)
  const [loading, setLoading] = useState(false)
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null)
  /** Generation of the request in flight (null: none). A new path or query starts a new generation. */
  const inFlight = useRef<number | null>(null)
  const generation = useRef(0)
  const failuresRef = useRef(0)
  const stopped = useRef(false)
  /** Starts the timer chain again if it ended (after a permanent error). */
  const restart = useRef<(() => void) | null>(null)
  const queryKey = JSON.stringify(query ?? {})

  const fetchOnce = useCallback(async () => {
    const gen = generation.current
    if (!path || inFlight.current === gen) return
    inFlight.current = gen
    setLoading(true)
    try {
      const next = await api.get<T>(path, JSON.parse(queryKey) as Record<string, string | undefined>, { fresh: true })
      if (gen !== generation.current) return
      setData(next)
      setError(null)
      failuresRef.current = 0
      setFailures(0)
    } catch (err) {
      if (gen !== generation.current) return
      const apiErr = err instanceof ApiError ? err : new ApiError(0, "Can't reach the server.")
      setError(apiErr)
      failuresRef.current += 1
      setFailures(failuresRef.current)
      if (isPermanent(apiErr)) stopped.current = true
    } finally {
      if (inFlight.current === gen) {
        inFlight.current = null
        setLoading(false)
      }
    }
  }, [path, queryKey])

  useEffect(() => {
    generation.current += 1
    stopped.current = false
    failuresRef.current = 0
    setData(null)
    setError(null)
    setFailures(0)
    setLoading(false)
    if (!path || !enabled) return
    let cancelled = false
    let running = false
    const schedule = () => {
      running = false
      if (cancelled || stopped.current) return
      running = true
      timer.current = setTimeout(async () => {
        if (document.visibilityState === 'visible') await fetchOnce()
        schedule()
      }, nextDelay(intervalMs, failuresRef.current, maxIntervalMs))
    }
    const onVisible = () => {
      if (document.visibilityState === 'visible' && !stopped.current) void fetchOnce()
    }
    restart.current = () => {
      if (!running && !cancelled) schedule()
    }
    // The first request counts as a running chain: a refresh() while it is in flight (a moderator action, a sort
    // change, a parent's refreshKey) must not start a second timer chain, which would double the polling rate.
    running = true
    void fetchOnce().then(schedule)
    document.addEventListener('visibilitychange', onVisible)
    return () => {
      cancelled = true
      generation.current += 1
      restart.current = null
      if (timer.current) clearTimeout(timer.current)
      document.removeEventListener('visibilitychange', onVisible)
    }
  }, [path, enabled, intervalMs, maxIntervalMs, fetchOnce])

  const refresh = useCallback(async () => {
    stopped.current = false
    await fetchOnce()
    restart.current?.()
  }, [fetchOnce])

  return { data, error, failures, loading, refresh }
}
