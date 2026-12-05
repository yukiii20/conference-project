import { useCallback, useRef } from 'react'

/**
 * For lists that reload as people type or filter: a slower, older answer must not replace a newer one.
 * Call the returned function at the start of each load; it gives back `isCurrent()`, which stays true only
 * until a later load starts.
 *
 *   const startRequest = useLatestRequest()
 *   const load = useCallback(async () => {
 *     const isCurrent = startRequest()
 *     const data = await api.get(...)
 *     if (!isCurrent()) return
 *     setRows(data.rows)
 *   }, [...])
 */
export function useLatestRequest(): () => () => boolean {
  const latest = useRef(0)
  return useCallback(() => {
    const id = ++latest.current
    return () => id === latest.current
  }, [])
}
