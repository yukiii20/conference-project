import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { API_BASE, api, ApiError } from '../../lib/api'
import { formatKathmandu } from '../../lib/datetime'
import { formatMoney } from '../../lib/money'
import { useAuth } from '../../lib/authContext'
import { ConfirmDialog } from '../../components/ui/Modal'
import { useConferenceEnded } from '../../lib/conferenceEndedContext'
import { PaymentInstructions, ReceiptUploadForm, usePaymentInfo } from './ReceiptUpload'
import { themedInk } from '../../lib/color'

type Category = {
  id: string
  code: string
  name: string
  is_active: boolean
  current_fee?: { amount: number; currency: string; valid_until: string } | null
  priced?: boolean
}

function categoryLabel(c: Category): string {
  if (c.current_fee && c.current_fee.amount > 0) return `${c.name} — ${formatMoney(c.current_fee.amount, c.current_fee.currency)}`
  if (c.priced && !c.current_fee) return `${c.name} — not available now`
  return `${c.name} — free`
}
type MyRegistration = {
  id: string
  registration_number: string
  status: 'pending' | 'confirmed' | 'waitlisted' | 'cancelled'
  category_name: string
  amount_due?: string
  amount_paid?: string
  currency?: string
  registered_at: string
  // changes-nov2, Part 6: payment receipt
  has_receipt?: number | boolean
  receipt_original_name?: string | null
  receipt_amount?: string | null
  receipt_paid_on?: string | null
  receipt_reference?: string | null
  receipt_uploaded_at?: string | null
  rejection_reason?: string | null
  rejected_at?: string | null
  /** Present only while the organisers have revoked the QR ticket (then no QR is shown). */
  ticket_revoked?: boolean
  ticket_revoked_reason?: string | null
}
type MyCertificate = {
  id: string
  certificate_type: string
  certificate_number: string
  status: string
}

const STATUS_NOTE: Record<MyRegistration['status'], string> = {
  pending: "You're registered, but payment hasn't been confirmed yet — the organisers will confirm it once they've received it.",
  confirmed: 'You are registered to attend.',
  waitlisted: "You're on the waitlist — the organisers will confirm your spot if one opens up.",
  cancelled: 'This registration was cancelled.',
}

export function RegistrationPanel({
  conferenceId,
  conferenceSlug,
  accent,
  contactEmail,
}: {
  conferenceId: string
  /** Sends a signed-out visitor to THIS conference's sign-in page. */
  conferenceSlug?: string | null
  accent: string
  /** Shown as a "who to contact" line while a registration is pending — omitted (not every caller has it) just drops that line. */
  contactEmail?: string | null
}) {
  const { user, loading: authLoading, refresh, conference: sessionConference } = useAuth()
  // The phone ticket page lives at /c/:slug/ticket; the portal passes no slug, so use the session's conference.
  const ticketSlug = conferenceSlug ?? (sessionConference?.id === conferenceId ? sessionConference.slug : null)
  const [registration, setRegistration] = useState<MyRegistration | null>(null)
  const [certificates, setCertificates] = useState<MyCertificate[]>([])
  const [categories, setCategories] = useState<Category[]>([])
  const [categoryId, setCategoryId] = useState('')
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  // Part 2 (changes-nov2): in the portal of an ended conference the ticket stays visible, but
  // registering and cancelling are closed (the server refuses them too).
  const ended = useConferenceEnded()
  const paymentInfo = usePaymentInfo(conferenceId)
  const [replacingReceipt, setReplacingReceipt] = useState(false)

  useEffect(() => {
    refresh()
  }, [refresh])

  const load = useCallback(async () => {
    if (!user) {
      setLoading(false)
      return
    }
    setLoading(true)
    try {
      const [regData, certData] = await Promise.all([
        api.get<{ registration: MyRegistration | null }>(`/conferences/${conferenceId}/my-registration`),
        api.get<{ certificates: MyCertificate[] }>(`/conferences/${conferenceId}/my-certificates`),
      ])
      setRegistration(regData.registration)
      setCertificates(certData.certificates)
      if (!regData.registration) {
        const catData = await api.get<{ categories: Category[] }>(`/conferences/${conferenceId}/registration-categories`)
        setCategories(catData.categories.filter((c) => c.is_active))
      }
      setError(null)
    } catch (err) {
      setError(err instanceof ApiError ? err.message : 'Could not load your registration.')
    } finally {
      setLoading(false)
    }
  }, [conferenceId, user])

  useEffect(() => {
    if (!authLoading) load()
  }, [authLoading, load])

  async function register() {
    if (!categoryId) return
    setBusy(true)
    setError(null)
    try {
      await api.post(`/conferences/${conferenceId}/register`, { category_id: categoryId })
      await load()
    } catch (err) {
      setError(err instanceof ApiError ? err.message : 'Could not register you for this conference.')
    } finally {
      setBusy(false)
    }
  }

  const [confirmingCancel, setConfirmingCancel] = useState(false)

  async function cancel() {
    setConfirmingCancel(false)
    setBusy(true)
    setError(null)
    try {
      await api.del(`/conferences/${conferenceId}/my-registration`)
      await load()
    } catch (err) {
      setError(err instanceof ApiError ? err.message : 'Could not cancel your registration.')
    } finally {
      setBusy(false)
    }
  }

  if (authLoading || loading) {
    return <p className="text-sm text-ink/70">Loading…</p>
  }

  if (!user) {
    return (
      <div className="rounded-lg border border-dashed border-line bg-surface px-4 py-6 text-sm text-ink/70">
        <Link
          to={conferenceSlug ? `/c/${encodeURIComponent(conferenceSlug)}/login` : '/login'}
          style={{ color: themedInk(accent) }}
          className="font-medium underline"
        >
          Sign in
        </Link>{' '}
        to register to attend this conference.
      </div>
    )
  }

  return (
    <div className="space-y-6">
      {error ? <p className="text-sm text-red-600">{error}</p> : null}

      {!registration ? (
        ended ? (
          <p className="text-sm text-ink/70">Registration is closed because this conference has ended.</p>
        ) : categories.length === 0 ? (
          <p className="text-sm text-ink/70">Registration is not open yet.</p>
        ) : (
          <div className="rounded-lg border border-line bg-surface p-5">
            <p className="text-sm font-medium text-ink">Register to attend</p>
            <div className="mt-2 flex flex-wrap items-end gap-2">
              <select
                aria-label="Registration category"
                value={categoryId}
                onChange={(e) => setCategoryId(e.target.value)}
                className="rounded-md border border-line bg-surface px-3 py-2 text-sm focus:border-button"
              >
                <option value="">Choose a category</option>
                {categories.map((c) => (
                  <option key={c.id} value={c.id} disabled={Boolean(c.priced && !c.current_fee)}>
                    {categoryLabel(c)}
                  </option>
                ))}
              </select>
              <button
                type="button"
                onClick={register}
                disabled={busy || !categoryId}
                style={{ backgroundColor: accent }}
                className="rounded-md px-4 py-2 text-sm font-medium text-white hover:opacity-90 disabled:opacity-50"
              >
                {busy ? 'Registering…' : 'Register to attend'}
              </button>
            </div>
            {(() => {
              const chosen = categories.find((c) => c.id === categoryId)
              if (!chosen?.current_fee || chosen.current_fee.amount === 0) return null
              return (
                <>
                  <p className="mt-2 text-xs text-ink/70">
                    Fee {formatMoney(chosen.current_fee.amount, chosen.current_fee.currency)} — this price applies until{' '}
                    {formatKathmandu(chosen.current_fee.valid_until)}. After registering, upload your payment receipt; your QR ticket is issued
                    once the organisers confirm it.
                  </p>
                  <PaymentInstructions conferenceId={conferenceId} info={paymentInfo} />
                </>
              )
            })()}
          </div>
        )
      ) : (
        <div className="rounded-lg border border-line bg-surface p-5">
          <p className="text-sm font-medium text-ink">Your ticket</p>
          <p className="mt-2 font-mono text-lg">{registration.registration_number}</p>
          <p className="mt-1 text-sm text-ink/70">{registration.category_name}</p>
          {Number(registration.amount_due ?? 0) > 0 && registration.currency ? (
            <p className="mt-1 text-sm text-ink/70">
              Fee {formatMoney(registration.amount_due!, registration.currency)}
              {Number(registration.amount_paid ?? 0) >= Number(registration.amount_due)
                ? ' · paid'
                : ` · paid ${formatMoney(registration.amount_paid ?? 0, registration.currency)}, ${formatMoney(
                    Number(registration.amount_due) - Number(registration.amount_paid ?? 0),
                    registration.currency,
                  )} still to pay`}
            </p>
          ) : null}
          {(() => {
            // changes-nov2, Part 6: a paid, pending registration goes through the receipt flow.
            const paid = registration.status === 'pending' && Number(registration.amount_due ?? 0) > 0
            if (!paid) return <p className="mt-1 text-sm text-ink/70">{STATUS_NOTE[registration.status]}</p>
            const rejected = Boolean(registration.rejected_at)
            const hasReceipt = Boolean(registration.has_receipt)
            const showForm = !ended && (!hasReceipt || rejected || replacingReceipt)
            return (
              <div data-testid="receipt-status">
                {rejected ? (
                  <p className="mt-2 rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">
                    Your receipt was not accepted{registration.rejection_reason ? `: ${registration.rejection_reason}` : '.'} Please upload a new one.
                  </p>
                ) : hasReceipt ? (
                  <p className="mt-2 text-sm text-ink/70">
                    <span className="font-medium text-ink">Pending confirmation.</span> We received your receipt
                    {registration.receipt_reference ? ` (ref. ${registration.receipt_reference})` : ''}. Your QR ticket will be issued once the
                    organisers confirm it.
                  </p>
                ) : (
                  <p className="mt-2 text-sm text-ink/70">Pay the fee, then upload your receipt below. Your QR ticket is issued once it is confirmed.</p>
                )}
                {hasReceipt ? (
                  <div className="mt-1 flex flex-wrap gap-3 text-sm">
                    <a
                      href={`${API_BASE}/conferences/${conferenceId}/my-registration/receipt`}
                      target="_blank"
                      rel="noopener noreferrer"
                      className="underline hover:text-ink"
                    >
                      View my receipt
                    </a>
                    {!rejected && !replacingReceipt && !ended ? (
                      <button type="button" onClick={() => setReplacingReceipt(true)} className="underline hover:text-ink">
                        Upload a different receipt
                      </button>
                    ) : null}
                  </div>
                ) : null}
                {showForm ? (
                  <>
                    <PaymentInstructions conferenceId={conferenceId} info={paymentInfo} />
                    <ReceiptUploadForm
                      conferenceId={conferenceId}
                      accent={accent}
                      defaultAmount={registration.amount_due}
                      onUploaded={() => {
                        setReplacingReceipt(false)
                        load()
                      }}
                    />
                  </>
                ) : null}
              </div>
            )
          })()}
          {registration.status === 'pending' && contactEmail ? (
            <p className="mt-1 text-sm text-ink/70">
              Already paid? Contact{' '}
              <a href={`mailto:${contactEmail}`} className="underline hover:text-ink">
                {contactEmail}
              </a>{' '}
              to confirm it.
            </p>
          ) : null}

          {registration.status === 'pending' && !ended ? (
            // changes-nov2, Part 6: no QR before confirmation, but the registration can still be cancelled.
            <button
              type="button"
              onClick={() => setConfirmingCancel(true)}
              disabled={busy}
              className="mt-4 block min-h-10 rounded-md border border-red-200 px-4 py-2 text-sm text-red-600 hover:bg-red-50 disabled:opacity-50"
            >
              Cancel registration
            </button>
          ) : null}

          {registration.ticket_revoked ? (
            <p className="mt-4 rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" role="status">
              Your ticket has been revoked{registration.ticket_revoked_reason ? `: ${registration.ticket_revoked_reason}` : ''}. Please contact the
              registration desk; they can issue a new one.
            </p>
          ) : registration.status === 'confirmed' || registration.status === 'waitlisted' ? (
            // Phones: the QR is shown large and centred on white (what the desk's camera reads best), with the actions
            // full width below it; Cancel registration is kept apart from them so it is not tapped by mistake.
            <div className="mt-4 flex flex-col items-stretch gap-4 sm:flex-row sm:flex-wrap sm:items-center">
              {registration.status === 'confirmed' ? (
              <img
                src={`${API_BASE}/conferences/${conferenceId}/my-registration/qr.png`}
                alt="Your check-in QR code"
                className="mx-auto aspect-square w-full max-w-[16rem] rounded-md border border-line bg-white p-2 sm:mx-0 sm:h-36 sm:w-36 sm:p-0"
              />
              ) : null}
              <div className="space-y-2">
                {ticketSlug ? (
                  <Link
                    to={`/c/${encodeURIComponent(ticketSlug)}/ticket`}
                    style={{ backgroundColor: accent }}
                    className="flex min-h-11 items-center justify-center rounded-md px-3 py-1.5 text-center text-sm font-medium text-white hover:opacity-90 sm:block sm:min-h-0"
                  >
                    Open ticket (print, save, email)
                  </Link>
                ) : null}
                {registration.status === 'confirmed' ? (
                <a
                  href={`${API_BASE}/conferences/${conferenceId}/my-registration/qr.png`}
                  download="ticket-qr.png"
                  className="flex min-h-11 items-center justify-center rounded-md border border-line px-3 py-1.5 text-sm hover:bg-background sm:block sm:min-h-0"
                >
                  Download QR (PNG)
                </a>
                ) : null}
                {ended ? null : (
                  <button
                    type="button"
                    onClick={() => setConfirmingCancel(true)}
                    disabled={busy}
                    className="block min-h-10 rounded-md border border-red-200 px-4 py-2 text-sm text-red-600 hover:bg-red-50 disabled:opacity-50 max-sm:!mt-6 max-sm:w-full"
                  >
                    Cancel registration
                  </button>
                )}
              </div>
            </div>
          ) : null}
        </div>
      )}

      <ConfirmDialog
        open={confirmingCancel}
        title="Cancel your registration?"
        message="You can register again later if space is still available."
        confirmLabel="Cancel registration"
        busy={busy}
        onConfirm={cancel}
        onCancel={() => setConfirmingCancel(false)}
      />

      {certificates.length > 0 ? (
        <div className="rounded-lg border border-line bg-surface p-5">
          <p className="text-sm font-medium text-ink">Your certificates</p>
          <ul className="mt-2 space-y-1">
            {certificates.map((c) => (
              <li key={c.id} className="flex items-center justify-between gap-2 text-sm">
                <span>
                  {c.certificate_type} <span className="font-mono text-xs text-ink/50">{c.certificate_number}</span>
                </span>
                {c.status === 'issued' ? (
                  <a
                    href={`${API_BASE}/conferences/${conferenceId}/certificates/${c.id}/download`}
                    target="_blank"
                    rel="noopener noreferrer"
                    style={{ color: themedInk(accent) }}
                    className="font-medium hover:underline"
                  >
                    Download
                  </a>
                ) : (
                  <span className="text-ink/50">Revoked</span>
                )}
              </li>
            ))}
          </ul>
        </div>
      ) : null}

      {registration ? (
        <p className="text-xs text-ink/50">Registered {formatKathmandu(registration.registered_at)}</p>
      ) : null}
    </div>
  )
}
