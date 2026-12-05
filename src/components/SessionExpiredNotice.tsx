import { useEffect, useRef, useState } from 'react'
import { api, SESSION_EXPIRED_EVENT, API_SAVED_EVENT } from '../lib/api'
import { useAuth } from '../lib/authContext'
import { AlertTriangleIcon } from './ui/icons'

/**
 * When a request is refused because the session ended (timeout, signed out in another tab, password changed),
 * every page used to show its own "please sign in" error with no way forward. This shows one notice instead,
 * after checking with the server that the session really is over. That check deliberately does not change the shared
 * sign-in state: the page stays exactly as it is (a signed-out state would replace it). The sign-in page opens in a
 * new tab, so anything typed here stays: sign in there, come back, and try again.
 */
export function SessionExpiredNotice() {
  const { user, isAdmin, conference } = useAuth()
  const [ended, setEnded] = useState(false)
  // Where to sign in: remembered while still signed in, because the answer is gone once the session is.
  const signInPath = useRef('/login')
  if (user) signInPath.current = isAdmin ? '/super-admin/login' : conference ? `/c/${conference.slug}/login` : '/login'
  const wasSignedIn = useRef(false)
  wasSignedIn.current = wasSignedIn.current || Boolean(user)

  useEffect(() => {
    let checking = false
    const onExpired = async () => {
      if (checking || !wasSignedIn.current) return
      checking = true
      try {
        // Only a definite "signed out" counts; an unreachable server is reported by the page itself.
        const session = await api.get<{ user: unknown }>('/auth/session')
        if (session.user === null) setEnded(true)
      } catch {
        // Could not check: say nothing rather than guess.
      } finally {
        checking = false
      }
    }
    window.addEventListener(SESSION_EXPIRED_EVENT, onExpired)
    return () => window.removeEventListener(SESSION_EXPIRED_EVENT, onExpired)
  }, [])

  // The next successful change after signing in again (in the other tab) clears the notice.
  useEffect(() => {
    const onSaved = () => setEnded(false)
    window.addEventListener(API_SAVED_EVENT, onSaved)
    return () => window.removeEventListener(API_SAVED_EVENT, onSaved)
  }, [])

  if (!ended) return null
  return (
    <div role="alert" className="animate-slide-up fixed inset-x-3 bottom-3 z-[80] mx-auto flex max-w-xl flex-wrap items-center gap-x-3 gap-y-2 rounded-xl border border-gold bg-surface px-4 py-3 text-sm text-text shadow-lg sm:inset-x-auto sm:left-1/2 sm:-translate-x-1/2">
      <AlertTriangleIcon className="h-5 w-5 shrink-0 text-gold-ink" />
      <span className="min-w-0 flex-1">Your session has ended. Sign in again, then repeat your last action. What you typed here is kept.</span>
      <a
        href={signInPath.current}
        target="_blank"
        rel="noopener"
        className="inline-flex min-h-10 items-center rounded-lg bg-button px-3 font-medium text-white hover:bg-button-hover focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-button"
      >
        Sign in<span className="sr-only"> (opens a new tab)</span>
      </a>
      <button type="button" onClick={() => setEnded(false)} className="min-h-10 rounded-lg px-3 font-medium text-text-muted hover:bg-surface-muted focus-visible:outline-2 focus-visible:outline-button">
        Dismiss
      </button>
    </div>
  )
}
