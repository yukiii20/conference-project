import { useEffect, useState } from 'react'
import { Loader2 } from 'lucide-react'
import { onSlowRequest } from '../lib/api'
import { Icon } from './ui/Icon'

/**
 * Shown once any request (see api.ts's trackSlowRequest) has been waiting for more than 5 seconds, hidden as soon
 * as none is. A small note at the bottom of the screen: it must not cover the page header or the controls people
 * are using. (It used to say "Waking up the server", from when the API ran on a free plan that slept.)
 */
export function SlowRequestBanner() {
  const [slow, setSlow] = useState(false)

  useEffect(() => onSlowRequest(setSlow), [])

  if (!slow) return null

  return (
    <div
      role="status"
      className="pointer-events-none fixed bottom-3 left-1/2 z-[70] flex -translate-x-1/2 animate-slide-up items-center gap-2 rounded-full bg-brand px-4 py-2 text-sm text-on-brand shadow-md ring-1 ring-pop-edge"
    >
      <Icon icon={Loader2} size={16} className="animate-spin" />
      Still working, this is taking longer than usual…
    </div>
  )
}
