import { useEffect, useRef, useState, useSyncExternalStore } from 'react'
import { BrowserQRCodeReader } from '@zxing/browser'
import type { IScannerControls } from '@zxing/browser'
import {
  AlertTriangle,
  Camera,
  CameraOff,
  CheckCircle2,
  Clock,
  Keyboard,
  Search,
  SwitchCamera,
  Upload,
  UserCheck,
  XCircle,
  type LucideIcon,
} from 'lucide-react'
import { API_BASE, api, ApiError } from '../../lib/api'
import { extractCheckinToken } from '../../lib/qrDecode'
import { decodeQrImageFile, imageFileFromClipboard, QrImageError, ACCEPTED_QR_IMAGE_TYPES } from '../../lib/qrImageDecode'
import { formatKathmanduTime } from '../../lib/datetime'
import { Alert, Button, Input } from '../ui'
import { Icon } from '../ui/Icon'
import { useMediaQuery } from '../ui/Popover'
import { StatusChip } from '../ui/Badge'
import { toneBannerClasses, type StatusTone } from '../../lib/status'

type CheckinLookupResult = {
  id: string
  registration_number: string
  full_name: string
  email: string
  category_name: string
  status: 'pending' | 'confirmed' | 'waitlisted' | 'cancelled'
  already_checked_in_today: boolean
  checked_in_at: string | null
  can_confirm: boolean
}

type SearchResult = {
  id: string
  registration_number: string
  full_name: string
  email: string
  category_name: string
  status: string
}

export type CheckInScope = { type: 'conference' } | { type: 'session'; sessionId: string }

function endpointsFor(conferenceId: string, scope: CheckInScope) {
  const base = scope.type === 'session' ? `/conferences/${conferenceId}/sessions/${scope.sessionId}` : `/conferences/${conferenceId}`
  return {
    checkinQr: `${base}/checkin`,
    checkinManual: `${base}/checkin/manual`,
    lookup: `/conferences/${conferenceId}/registrations/lookup`,
    search: `/conferences/${conferenceId}/registrations/search`,
    confirm: (registrationId: string) => `/conferences/${conferenceId}/registrations/${registrationId}/confirm`,
  }
}

type CheckInTab = 'scan' | 'upload' | 'code'
const TAB_STORAGE_KEY = 'checkin-last-tab'

function readStoredTab(): CheckInTab {
  try {
    const v = localStorage.getItem(TAB_STORAGE_KEY)
    if (v === 'scan' || v === 'upload' || v === 'code') return v
  } catch {
    // localStorage unavailable (private browsing, etc.) — just default below
  }
  return 'scan'
}

function storeTab(tab: CheckInTab): void {
  try {
    localStorage.setItem(TAB_STORAGE_KEY, tab)
  } catch {
    // ignore — remembering the tab is a nicety, not a requirement
  }
}

const TABS: Array<{ id: CheckInTab; label: string; icon: LucideIcon }> = [
  { id: 'scan', label: 'Scan with camera', icon: Camera },
  { id: 'upload', label: 'Upload QR image', icon: Upload },
  { id: 'code', label: 'Enter ticket code', icon: Keyboard },
]

function canCheckIn(result: CheckinLookupResult): boolean {
  return result.status === 'confirmed' && !result.already_checked_in_today
}

type Banner = { tone: StatusTone; icon: LucideIcon; title: string; message: string }

/** navigator.onLine, live. "Offline" is a hint only: the server is still what decides whether a check-in was saved. */
function useOnline(): boolean {
  return useSyncExternalStore(
    (onChange) => {
      window.addEventListener('online', onChange)
      window.addEventListener('offline', onChange)
      return () => {
        window.removeEventListener('online', onChange)
        window.removeEventListener('offline', onChange)
      }
    },
    () => navigator.onLine,
    () => true,
  )
}

/**
 * A short buzz on phones that support it (Android; iPhones ignore it), so the desk can scan without looking at the
 * screen: one pulse = checked in, three = look at the screen (already checked in, revoked, not found ...).
 */
function signalOutcome(tone: StatusTone) {
  if (tone === 'info' || typeof navigator === 'undefined' || typeof navigator.vibrate !== 'function') return
  try {
    navigator.vibrate(tone === 'success' ? 70 : [90, 60, 90, 60, 90])
  } catch {
    // Not allowed here (no recent tap, or the browser refuses): the message on screen is enough.
  }
}

/**
 * Maps a scan or check-in failure to a clear banner, reusing the server's own message text: revoked or replaced
 * ticket (410 + code), outside the session's check-in time, already checked in (409), wrong conference, no
 * permission, no connection (status 0: nothing was recorded), or simply not found.
 */
export function describeScanError(err: unknown, fallbackTitle = 'Not checked in'): Banner {
  if (!(err instanceof ApiError)) return { tone: 'danger', icon: XCircle, title: fallbackTitle, message: 'Could not check this person in.' }
  const message = err.message
  if (err.code === 'ticket_revoked') return { tone: 'danger', icon: XCircle, title: 'Ticket revoked', message }
  if (err.code === 'ticket_replaced') return { tone: 'warning', icon: AlertTriangle, title: 'Old ticket', message }
  if (err.code === 'outside_window') return { tone: 'warning', icon: Clock, title: 'Outside check-in time', message }
  if (err.status === 0) return { tone: 'danger', icon: XCircle, title: 'No connection', message: `${message} Nothing was recorded.` }
  if (err.status === 409) return { tone: 'warning', icon: AlertTriangle, title: 'Already checked in', message }
  if (err.status === 403) return { tone: 'danger', icon: XCircle, title: 'Not allowed', message }
  if (err.status === 400 && /different conference|not confirmed for this conference/i.test(message)) return { tone: 'danger', icon: XCircle, title: 'Wrong conference', message }
  if (err.status === 404) return { tone: 'danger', icon: XCircle, title: 'Not found', message }
  return { tone: 'danger', icon: XCircle, title: fallbackTitle, message }
}

const sessionErrorBanner = (err: unknown): Banner => describeScanError(err)

/** One id per scan attempt: a retry after a lost answer is recognised by the server instead of being a duplicate. */
function newRequestId(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID()
  const bytes = new Uint8Array(16)
  crypto.getRandomValues(bytes)
  return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('')
}

/** POSTs a check-in; on a network failure (nothing reached the server, or the answer was lost) retries once with the same id. */
async function postCheckIn<T>(path: string, body: Record<string, unknown>): Promise<T> {
  const payload = { ...body, request_id: newRequestId() }
  try {
    return await api.post<T>(path, payload)
  } catch (err) {
    if (err instanceof ApiError && err.status === 0) return await api.post<T>(path, payload)
    throw err
  }
}

/** "Print badge" link shown under the result for any confirmed registration — not just a just-checked-in one, since the desk may want to (re)print without re-checking someone in. Session-scoped check-in has no conference-level registration badge, so the caller never passes this for that scope. */
function PrintBadgeLink({ conferenceId, registrationId }: { conferenceId: string; registrationId: string }) {
  return (
    <a
      href={`${API_BASE}/conferences/${conferenceId}/registrations/${registrationId}/badge.pdf`}
      className="inline-flex min-h-8 items-center text-sm font-medium text-button-ink underline-offset-2 hover:underline"
    >
      Print badge
    </a>
  )
}

/** The one colour+icon+message block every tab's result renders into — see Step 10 spec: "all three show the same result panel". */
function ResultPanel({
  result,
  justCheckedIn,
  notFound,
  busy,
  conferenceId,
  showPrintBadge,
  onCheckIn,
  onConfirm,
}: {
  result: CheckinLookupResult | null
  justCheckedIn: boolean
  notFound: Banner | null
  busy: boolean
  conferenceId: string
  showPrintBadge: boolean
  onCheckIn: () => void
  onConfirm: () => void
}) {
  if (notFound) {
    return (
      <StatusBanner tone={notFound.tone} icon={notFound.icon} title={notFound.title} message={notFound.message} />
    )
  }
  if (!result) return null

  const header = (
    <div className="flex flex-wrap items-start justify-between gap-2">
      <div>
        <p className="font-semibold text-text">{result.full_name}</p>
        <p className="text-sm text-text-muted">
          {result.registration_number} · {result.category_name}
        </p>
      </div>
      <StatusChip status={result.status} />
    </div>
  )

  if (result.status === 'cancelled') {
    return (
      <div className="space-y-3">
        {header}
        <StatusBanner tone="danger" icon={XCircle} title="Cancelled" message="This registration has been cancelled." />
      </div>
    )
  }

  if (result.status === 'pending' || result.status === 'waitlisted') {
    const pending = result.status === 'pending'
    return (
      <div className="space-y-3">
        {header}
        <StatusBanner
          tone="warning"
          icon={Clock}
          title={pending ? 'Payment pending' : 'Waitlisted'}
          message={pending ? 'Confirm registration first.' : 'This registration is waitlisted, not confirmed yet.'}
        />
        {pending && result.can_confirm ? (
          <Button type="button" size="sm" onClick={onConfirm} loading={busy}>
            Confirm registration
          </Button>
        ) : null}
      </div>
    )
  }

  if (justCheckedIn) {
    return (
      <div className="space-y-3">
        {header}
        <StatusBanner tone="success" icon={CheckCircle2} title="Checked in" message="This person has been checked in." />
        {showPrintBadge ? <PrintBadgeLink conferenceId={conferenceId} registrationId={result.id} /> : null}
      </div>
    )
  }

  if (result.already_checked_in_today) {
    return (
      <div className="space-y-3">
        {header}
        <StatusBanner
          tone="warning"
          icon={AlertTriangle}
          title="Already checked in today"
          message={result.checked_in_at ? `Checked in today at ${formatKathmanduTime(result.checked_in_at)}.` : 'Already checked in today.'}
        />
        {showPrintBadge ? <PrintBadgeLink conferenceId={conferenceId} registrationId={result.id} /> : null}
      </div>
    )
  }

  return (
    <div className="space-y-3">
      {header}
      <StatusBanner tone="info" icon={UserCheck} title="Ready to check in" message="Confirmed, not yet checked in today." />
      <div className="flex flex-wrap items-center gap-3">
        <Button type="button" size="sm" onClick={onCheckIn} loading={busy}>
          Check in
        </Button>
        {showPrintBadge ? <PrintBadgeLink conferenceId={conferenceId} registrationId={result.id} /> : null}
      </div>
    </div>
  )
}

function StatusBanner({ tone, icon, title, message }: { tone: StatusTone; icon: LucideIcon; title: string; message: string }) {
  return (
    <div className={`flex items-start gap-3 rounded-md border px-4 py-3 ${toneBannerClasses(tone)}`}>
      <Icon icon={icon} size={22} className="mt-0.5 flex-shrink-0" />
      <div>
        <p className="text-base font-semibold">{title}</p>
        <p className="text-sm">{message}</p>
      </div>
    </div>
  )
}

/**
 * Shared by the convenor/manager Attendance tab, the staff check-in page,
 * and (session-scoped) the session chair's "check attendees into this
 * session" panel. Three ways to identify someone (scan the camera, upload a
 * QR image, type a ticket code) all funnel into the same lookup+result-panel
 * flow, so the outcome always looks the same regardless of how staff found
 * the person.
 */
export function CheckInPanel({
  conferenceId,
  scope = { type: 'conference' },
  onCheckedIn,
}: {
  conferenceId: string
  scope?: CheckInScope
  /** Called after a successful check-in — lets a parent (e.g. the staff check-in desk) refresh its counts/recent-check-ins list. */
  onCheckedIn?: () => void
}) {
  const isSessionScope = scope.type === 'session'
  const [tab, setTab] = useState<CheckInTab>(readStoredTab)
  const [verifyOnly, setVerifyOnly] = useState(false)
  const [busy, setBusy] = useState(false)
  const [result, setResult] = useState<CheckinLookupResult | null>(null)
  const [justCheckedIn, setJustCheckedIn] = useState(false)
  const [notFound, setNotFoundBanner] = useState<Banner | null>(null)
  const setNotFound = (value: string | Banner | null) =>
    setNotFoundBanner(typeof value === 'string' ? { tone: 'danger', icon: XCircle, title: 'Not found', message: value } : value)
  // Session-scoped check-in (the session chair's "mark attendees into this
  // session" panel) can't use the conference-wide lookup/verify flow below —
  // a chair has permission to check people into their own session, but not
  // the conference-wide `attendance.record` permission the lookup endpoint
  // requires (see registration/routes.ts). So that scope gets a simpler,
  // direct check-in with its own plain result banner instead.
  const [simpleResult, setSimpleResult] = useState<{ tone: StatusTone; icon: LucideIcon; title: string; message: string } | null>(
    null,
  )

  const endpoints = endpointsFor(conferenceId, scope)
  const online = useOnline()

  // Each new outcome: buzz (phones), and bring the result into view when it is below the camera, off screen.
  const resultRef = useRef<HTMLDivElement>(null)
  useEffect(() => {
    const tone: StatusTone | null = justCheckedIn
      ? 'success'
      : notFound
        ? notFound.tone
        : simpleResult
          ? simpleResult.tone
          : result
            ? canCheckIn(result)
              ? 'info'
              : 'warning'
            : null
    if (!tone) return
    signalOutcome(tone)
    const el = resultRef.current
    if (!el) return
    const box = el.getBoundingClientRect()
    if (box.top < 64 || box.top > window.innerHeight - 80) {
      const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches
      el.scrollIntoView({ block: 'start', behavior: reduced ? 'auto' : 'smooth' })
    }
  }, [justCheckedIn, notFound, simpleResult, result])

  function selectTab(next: CheckInTab) {
    setTab(next)
    storeTab(next)
  }

  function clearResult() {
    setResult(null)
    setJustCheckedIn(false)
    setNotFound(null)
  }

  async function lookupByQrToken(token: string): Promise<CheckinLookupResult | null> {
    try {
      return await api.get<CheckinLookupResult>(endpoints.lookup, { qr_token: token }, { fresh: true })
    } catch (err) {
      setNotFound(describeScanError(err, 'Not found'))
      return null
    }
  }

  async function lookupByCode(code: string): Promise<CheckinLookupResult | null> {
    try {
      return await api.get<CheckinLookupResult>(endpoints.lookup, { code }, { fresh: true })
    } catch (err) {
      setNotFound(describeScanError(err, 'Not found'))
      return null
    }
  }

  /** Session scope: no lookup/verify-only, just a direct check-in call and a plain success/error banner — same as before this rewrite. */
  async function handleSessionToken(token: string) {
    setBusy(true)
    setSimpleResult(null)
    try {
      const res = await postCheckIn<{ full_name: string }>(endpoints.checkinQr, { qr_token: token })
      setSimpleResult({ tone: 'success', icon: CheckCircle2, title: 'Checked in', message: `Checked in: ${res.full_name}` })
      onCheckedIn?.()
    } catch (err) {
      setSimpleResult(sessionErrorBanner(err))
    } finally {
      setBusy(false)
    }
  }

  async function handleSessionManualCheckin(registrationId: string) {
    setBusy(true)
    setSimpleResult(null)
    try {
      const res = await postCheckIn<{ full_name: string }>(endpoints.checkinManual, { registration_id: registrationId })
      setSimpleResult({ tone: 'success', icon: CheckCircle2, title: 'Checked in', message: `Checked in: ${res.full_name}` })
      onCheckedIn?.()
    } catch (err) {
      setSimpleResult(sessionErrorBanner(err))
    } finally {
      setBusy(false)
    }
  }

  /** Scan/Upload: decode -> lookup -> (unless Verify only, or not eligible) auto check-in. */
  async function handleDecodedToken(token: string) {
    if (isSessionScope) {
      await handleSessionToken(token)
      return
    }
    setBusy(true)
    clearResult()
    try {
      const found = await lookupByQrToken(token)
      if (!found) return
      if (verifyOnly || !canCheckIn(found)) {
        setResult(found)
        return
      }
      try {
        await postCheckIn(endpoints.checkinQr, { qr_token: token })
        setResult(found)
        setJustCheckedIn(true)
        onCheckedIn?.()
      } catch (err) {
        // Race (someone else checked them in between the lookup and this
        // call, or their status changed) — fall back to showing the truth.
        const fresh = await lookupByQrToken(token)
        if (fresh) setResult(fresh)
        else if (err instanceof ApiError && err.status === 0) setNotFound(describeScanError(err))
      }
    } finally {
      setBusy(false)
    }
  }

  async function handleCheckInNow() {
    if (!result) return
    setBusy(true)
    try {
      await postCheckIn(endpoints.checkinManual, { registration_id: result.id })
      setJustCheckedIn(true)
      onCheckedIn?.()
    } catch (err) {
      setNotFound(null)
      // Refresh from the lookup endpoint so the panel reflects reality
      // (e.g. someone else just checked this person in).
      const fresh = result.registration_number ? await lookupByCode(result.registration_number) : null
      if (fresh) setResult(fresh)
      else setNotFound(describeScanError(err))
    } finally {
      setBusy(false)
    }
  }

  async function handleConfirmRegistration() {
    if (!result) return
    setBusy(true)
    try {
      await api.patch(endpoints.confirm(result.id))
      const fresh = await lookupByCode(result.registration_number)
      if (fresh) setResult(fresh)
    } catch (err) {
      setNotFound(err instanceof ApiError ? err.message : 'Could not confirm this registration.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <div>
      {!online ? (
        <div className="mb-3">
          <Alert variant="warning">
            This device is offline. Check-in needs a connection: nothing can be recorded until it is back.
          </Alert>
        </div>
      ) : null}
      {/* Phones: three equal tabs in one row (no wrapping onto a second line). */}
      <div role="tablist" className="grid grid-cols-3 gap-1 border-b border-border sm:flex sm:flex-wrap sm:gap-2">
        {TABS.map((t) => {
          const isActive = t.id === tab
          return (
            <button
              key={t.id}
              type="button"
              role="tab"
              aria-selected={isActive}
              onClick={() => selectTab(t.id)}
              className={`flex min-h-11 flex-col items-center justify-center gap-1 border-b-2 px-1 py-2 text-center text-xs font-medium leading-tight transition-colors sm:flex-row sm:gap-1.5 sm:whitespace-nowrap sm:px-3 sm:py-2.5 sm:text-sm ${
                isActive ? 'border-brand text-brand-ink' : 'border-transparent text-text-muted hover:text-text'
              }`}
            >
              <Icon icon={t.icon} size={16} />
              {t.label}
            </button>
          )
        })}
      </div>

      {!isSessionScope ? (
        <label className="mt-3 flex items-center gap-2 text-sm text-text-muted">
          <input
            type="checkbox"
            checked={verifyOnly}
            onChange={(e) => setVerifyOnly(e.target.checked)}
            className="h-4 w-4 rounded border-border text-brand-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-button"
          />
          Verify only — don't check in, just show the result
        </label>
      ) : null}

      <div className="mt-4">
        {tab === 'scan' ? <ScanTab onDecoded={handleDecodedToken} busy={busy} /> : null}
        {tab === 'upload' ? <UploadTab onDecoded={handleDecodedToken} busy={busy} onImageError={(m) => setNotFound(m)} /> : null}
        {tab === 'code' ? (
          <CodeTab
            busy={busy}
            searchUrl={endpoints.search}
            onPickResult={(r) => {
              if (isSessionScope) {
                handleSessionManualCheckin(r.id)
                return
              }
              setBusy(true)
              clearResult()
              lookupByCode(r.registration_number)
                .then((found) => {
                  if (found) setResult(found)
                })
                .finally(() => setBusy(false))
            }}
            onSubmitCode={
              isSessionScope
                ? undefined
                : (code) => {
                    setBusy(true)
                    clearResult()
                    lookupByCode(code)
                      .then((found) => {
                        if (found) setResult(found)
                      })
                      .finally(() => setBusy(false))
                  }
            }
          />
        ) : null}
      </div>

      <div ref={resultRef} className="mt-4 scroll-mt-20" data-testid="checkin-result" aria-live="polite">
        {isSessionScope
          ? simpleResult && (
              <StatusBanner tone={simpleResult.tone} icon={simpleResult.icon} title={simpleResult.title} message={simpleResult.message} />
            )
          : (
            <ResultPanel
              result={result}
              justCheckedIn={justCheckedIn}
              notFound={notFound}
              busy={busy}
              conferenceId={conferenceId}
              showPrintBadge={!isSessionScope}
              onCheckIn={handleCheckInNow}
              onConfirm={handleConfirmRegistration}
            />
          )}
      </div>
    </div>
  )
}

function ScanTab({ onDecoded, busy }: { onDecoded: (token: string) => void; busy: boolean }) {
  const [cameraOn, setCameraOn] = useState(false)
  const [cameraSupported, setCameraSupported] = useState(false)
  const [cameraMessage, setCameraMessage] = useState<string | null>(null)
  // Waiting for the camera (permission prompt, lens starting): shown so a slow start is not mistaken for a failure.
  const [starting, setStarting] = useState(false)
  // After a ticket was read the camera stops (one scan, one result); the button then offers the next scan.
  const [scannedOnce, setScannedOnce] = useState(false)
  const videoRef = useRef<HTMLVideoElement | null>(null)
  const readerRef = useRef<BrowserQRCodeReader | null>(null)
  const controlsRef = useRef<IScannerControls | null>(null)
  // Guards against the continuous decode loop firing again for every
  // subsequent frame while the same QR code is still in view.
  const scannedRef = useRef(false)
  // True from "Start camera" until it is stopped (button, decode, leaving the tab). Starting takes a moment: if it was
  // stopped meanwhile, the camera that arrives afterwards is switched off at once instead of staying on unseen.
  const activeRef = useRef(false)
  // Number of the latest start: after Stop, Start again, the first start's camera may still arrive; only the latest
  // start may keep its camera (an earlier one would otherwise stay on with nothing left to stop it).
  const startRef = useRef(0)

  useEffect(() => {
    setCameraSupported(typeof navigator !== 'undefined' && !!navigator.mediaDevices?.getUserMedia)
  }, [])

  function stopCamera() {
    activeRef.current = false
    setStarting(false)
    controlsRef.current?.stop()
    controlsRef.current = null
    setCameraOn(false)
  }

  // Rear camera by default (pointed at the attendee's phone); a tablet on a stand or a laptop may need the other one.
  // A preference, not a requirement: a device with one camera uses it either way.
  const [facing, setFacing] = useState<'environment' | 'user'>('environment')

  function switchCamera() {
    const next = facing === 'environment' ? 'user' : 'environment'
    setFacing(next)
    controlsRef.current?.stop()
    controlsRef.current = null
    void startCamera(next)
  }

  async function startCamera(facingMode: 'environment' | 'user' = facing) {
    setCameraMessage(null)
    scannedRef.current = false
    activeRef.current = true
    const attempt = ++startRef.current
    try {
      if (!readerRef.current) readerRef.current = new BrowserQRCodeReader()
      setCameraOn(true)
      setStarting(true)
      const controls = await readerRef.current.decodeFromConstraints(
        { video: { facingMode } },
        videoRef.current!,
        (result) => {
          if (result && !scannedRef.current) {
            scannedRef.current = true
            stopCamera()
            setScannedOnce(true)
            onDecoded(extractCheckinToken(result.getText()))
          }
        },
      )
      if (!activeRef.current || attempt !== startRef.current) {
        controls.stop()
        return
      }
      controlsRef.current = controls
      setStarting(false)
    } catch (err) {
      if (attempt !== startRef.current) return
      activeRef.current = false
      setStarting(false)
      setCameraOn(false)
      const name = err instanceof Error ? err.name : ''
      setCameraMessage(
        name === 'NotAllowedError' || name === 'SecurityError'
          ? 'Camera permission was refused. Allow the camera for this site in the browser settings, or use Upload QR image or Enter ticket code.'
          : name === 'NotFoundError' || name === 'OverconstrainedError'
            ? 'No camera was found on this device — use Upload QR image or Enter ticket code.'
            : name === 'NotReadableError'
              ? 'The camera is being used by another app. Close it and try again, or use Enter ticket code.'
              : 'Camera not available — use Upload QR image or Enter ticket code.',
      )
    }
  }

  useEffect(() => () => stopCamera(), [])

  if (!cameraSupported) {
    return (
      <Alert variant="info">
        {typeof window !== 'undefined' && !window.isSecureContext
          ? 'The camera needs a secure (https://) connection, and this address does not have one. Use Upload QR image or Enter ticket code instead.'
          : 'Camera not available — use Upload QR image or Enter ticket code.'}
      </Alert>
    )
  }

  return (
    <div className="rounded-lg border border-border bg-surface p-4">
      {cameraMessage ? (
        <div className="mb-3">
          <Alert variant="info">{cameraMessage}</Alert>
        </div>
      ) : null}
      {/* Always mounted (just hidden when off) so videoRef.current is a real
          DOM node before startCamera ever calls decodeFromConstraints. */}
      {/* Square preview with a scan frame: on a phone it fills the width, so the ticket is easy to aim at. */}
      <div className={`relative mx-auto w-full max-w-sm overflow-hidden rounded-xl bg-black ${cameraOn ? '' : 'hidden'}`}>
        <video ref={videoRef} className="aspect-square w-full object-cover" muted autoPlay playsInline />
        <div aria-hidden="true" className="pointer-events-none absolute inset-[14%] rounded-2xl border-2 border-white/85 shadow-[0_0_0_100vmax_rgb(0_0_0/0.35)]" />
        {starting ? (
          <p className="absolute inset-x-0 bottom-3 text-center text-sm font-medium text-white">Starting camera…</p>
        ) : null}
      </div>
      {cameraOn ? (
        <>
          <p className="mx-auto mt-2 max-w-sm text-center text-sm text-text-muted" role="status">
            {starting ? 'Allow the camera if the browser asks.' : 'Hold the ticket QR code inside the frame.'}
          </p>
          <div className="mx-auto mt-3 flex max-w-sm gap-2">
            <Button type="button" variant="secondary" className="flex-1" onClick={stopCamera} iconLeft={<Icon icon={CameraOff} size={16} />}>
              Stop camera
            </Button>
            <Button type="button" variant="secondary" className="flex-1" onClick={switchCamera} iconLeft={<Icon icon={SwitchCamera} size={16} />}>
              Switch camera
            </Button>
          </div>
        </>
      ) : (
        <Button
          type="button"
          size="lg"
          className="w-full sm:w-auto"
          onClick={() => void startCamera()}
          disabled={busy}
          iconLeft={<Icon icon={Camera} size={18} />}
        >
          {scannedOnce ? 'Scan next ticket' : 'Start camera'}
        </Button>
      )}
    </div>
  )
}

function UploadTab({
  onDecoded,
  onImageError,
  busy,
}: {
  onDecoded: (token: string) => void
  onImageError: (message: string) => void
  busy: boolean
}) {
  const [preview, setPreview] = useState<string | null>(null)
  const [decoding, setDecoding] = useState(false)
  const [dragOver, setDragOver] = useState(false)
  const fileInputRef = useRef<HTMLInputElement | null>(null)
  const dropRef = useRef<HTMLDivElement | null>(null)
  // Phones and tablets cannot drag files or press Ctrl+V: their instructions say "photo or screenshot" instead.
  const touch = useMediaQuery('(pointer: coarse)')

  useEffect(() => {
    return () => {
      if (preview) URL.revokeObjectURL(preview)
    }
  }, [preview])

  async function handleFile(file: File) {
    const previewUrl = URL.createObjectURL(file)
    setPreview(previewUrl)
    setDecoding(true)
    try {
      const token = await decodeQrImageFile(file)
      onDecoded(token)
    } catch (err) {
      onImageError(err instanceof QrImageError ? err.message : 'Could not read this image.')
    } finally {
      setDecoding(false)
    }
  }

  useEffect(() => {
    const el = dropRef.current
    if (!el) return
    function onPaste(e: ClipboardEvent) {
      const file = imageFileFromClipboard(e)
      if (file) {
        e.preventDefault()
        handleFile(file)
      }
    }
    el.addEventListener('paste', onPaste)
    return () => el.removeEventListener('paste', onPaste)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  return (
    <div
      ref={dropRef}
      tabIndex={0}
      onDragOver={(e) => {
        e.preventDefault()
        setDragOver(true)
      }}
      onDragLeave={() => setDragOver(false)}
      onDrop={(e) => {
        e.preventDefault()
        setDragOver(false)
        const file = e.dataTransfer.files[0]
        if (file) handleFile(file)
      }}
      className={`rounded-lg border-2 border-dashed p-4 text-center transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-button ${
        dragOver ? 'border-brand bg-surface-muted' : 'border-border bg-surface'
      }`}
    >
      {preview ? (
        <img src={preview} alt="Uploaded QR code preview" className="mx-auto mb-3 h-32 w-32 rounded-md border border-border object-contain bg-white" />
      ) : (
        <Icon icon={Upload} size={28} className="mx-auto mb-2 text-text-muted" />
      )}
      <p className="text-sm text-text">{touch ? 'A photo or screenshot of the ticket QR code:' : 'Drag and drop a QR image here, or'}</p>
      <input
        ref={fileInputRef}
        type="file"
        accept={ACCEPTED_QR_IMAGE_TYPES.join(',')}
        className="sr-only"
        onChange={(e) => {
          const file = e.target.files?.[0]
          if (file) handleFile(file)
          e.target.value = ''
        }}
      />
      <Button
        type="button"
        variant="secondary"
        className="mt-2 max-sm:w-full"
        disabled={decoding || busy}
        loading={decoding}
        onClick={() => fileInputRef.current?.click()}
      >
        {decoding ? 'Reading…' : touch ? 'Choose photo' : 'Choose file'}
      </Button>
      <p className="mt-2 text-xs text-text-muted">
        {touch ? 'PNG, JPG or WEBP, up to 5 MB.' : 'PNG, JPG or WEBP, up to 5 MB. Or click here and paste (Ctrl+V) a screenshot.'}
      </p>
    </div>
  )
}

function CodeTab({
  searchUrl,
  onPickResult,
  onSubmitCode,
  busy = false,
}: {
  /** A lookup or check-in is in progress: the button shows it and Enter cannot send the same code again. */
  busy?: boolean
  searchUrl: string
  /** Picking a result from the search-as-you-type list below — always has an id, so session scope can check in directly without the conference-wide lookup. */
  onPickResult: (result: SearchResult) => void
  /** Submitting the typed text directly as an exact ticket code (Enter / Look up). Omitted for session scope, which has no code-only lookup available to it — pick a result from the list instead. */
  onSubmitCode?: (code: string) => void
}) {
  const [query, setQuery] = useState('')
  const [results, setResults] = useState<SearchResult[]>([])

  useEffect(() => {
    let cancelled = false
    const t = setTimeout(async () => {
      if (!query.trim()) {
        setResults([])
        return
      }
      try {
        const data = await api.get<{ registrations: SearchResult[] }>(searchUrl, { q: query })
        if (!cancelled) setResults(data.registrations)
      } catch {
        if (!cancelled) setResults([])
      }
    }, 300)
    return () => {
      cancelled = true
      clearTimeout(t)
    }
  }, [query, searchUrl])

  function handleSubmit(e: React.FormEvent) {
    e.preventDefault()
    const trimmed = query.trim()
    if (!trimmed || !onSubmitCode || busy) return
    setResults([])
    onSubmitCode(trimmed)
  }

  function handlePick(r: SearchResult) {
    setQuery('')
    setResults([])
    onPickResult(r)
  }

  return (
    <div className="rounded-lg border border-border bg-surface p-4">
      <form onSubmit={handleSubmit} className="flex gap-2">
        <Input
          value={query}
          onChange={(e) => setQuery(e.target.value)}
          placeholder={onSubmitCode ? 'Ticket code (e.g. A112-R0001), name or email' : 'Name, email or ticket code'}
          aria-label={onSubmitCode ? 'Ticket code, name or email' : 'Name, email or ticket code'}
          className="min-w-0 flex-1"
          type="search"
          enterKeyHint="search"
          autoComplete="off"
          autoCapitalize="none"
          autoCorrect="off"
          spellCheck={false}
        />
        {onSubmitCode ? (
          <Button type="submit" className="shrink-0" loading={busy} disabled={busy} iconLeft={<Icon icon={Search} size={16} />}>
            Look up
          </Button>
        ) : null}
      </form>
      {results.length > 0 ? (
        <ul className="mt-2 space-y-1">
          {results.map((r) => (
            <li key={r.id} className="flex items-center justify-between gap-2 rounded-md border border-border px-3 py-2 text-sm">
              <span className="min-w-0 break-words">
                {r.full_name} <span className="text-text-muted">({r.registration_number}, {r.category_name})</span>
              </span>
              <Button type="button" size="sm" variant="secondary" onClick={() => handlePick(r)}>
                Select
              </Button>
            </li>
          ))}
        </ul>
      ) : null}
    </div>
  )
}

export default CheckInPanel
