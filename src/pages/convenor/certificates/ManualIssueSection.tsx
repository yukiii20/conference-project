import { useEffect, useState } from 'react'
import { CheckCircle2, XCircle } from 'lucide-react'
import { api, ApiError } from '../../../lib/api'
import { Alert, Button, FormField, Input, Select, Textarea } from '../../../components/ui'
import { TYPE_LABELS } from './shared'

type Person = { user_id: string; registration_number: string; full_name: string; email: string; category_name: string }
type Check = { key: string; label: string; met: boolean; detail: string }

/**
 * Explains the participation rule for one person and, when an exception is justified, issues a certificate
 * manually. The reason is stored with the certificate and in the activity log; duplicates are still refused.
 */
export function ManualIssueSection({ conferenceId, onIssued }: { conferenceId: string; onIssued: () => void }) {
  const [query, setQuery] = useState('')
  const [results, setResults] = useState<Person[]>([])
  const [person, setPerson] = useState<Person | null>(null)
  const [checks, setChecks] = useState<{ eligible: boolean; checks: Check[] } | null>(null)
  const [type, setType] = useState('participation')
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [message, setMessage] = useState<{ text: string; error: boolean } | null>(null)

  useEffect(() => {
    const q = query.trim()
    if (q.length < 2) return setResults([])
    const t = setTimeout(async () => {
      try {
        const data = await api.get<{ attendees: Person[] }>(`/conferences/${conferenceId}/attendance/attendees`, { q, page_size: '8' }, { fresh: true })
        setResults(data.attendees)
      } catch {
        setResults([])
      }
    }, 350)
    return () => clearTimeout(t)
  }, [query, conferenceId])

  async function pick(p: Person) {
    setPerson(p)
    setResults([])
    setQuery('')
    setMessage(null)
    setChecks(null)
    try {
      setChecks(await api.get(`/conferences/${conferenceId}/certificates/eligibility`, { user_id: p.user_id }, { fresh: true }))
    } catch (err) {
      setMessage({ text: err instanceof ApiError ? err.message : 'Could not check eligibility.', error: true })
    }
  }

  async function issue() {
    if (!person) return
    if (reason.trim().length < 3) return setMessage({ text: 'Give a reason (at least 3 characters).', error: true })
    setBusy(true)
    setMessage(null)
    try {
      await api.post(`/conferences/${conferenceId}/certificates/manual`, { user_id: person.user_id, certificate_type: type, reason: reason.trim() })
      setMessage({ text: `Certificate issued to ${person.full_name}.`, error: false })
      setReason('')
      onIssued()
    } catch (err) {
      setMessage({ text: err instanceof ApiError ? err.message : 'Could not issue the certificate.', error: true })
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="mt-10 max-w-2xl">
      <h2 className="font-display text-xl font-semibold text-brand-ink">Check eligibility or issue an exception</h2>
      <p className="text-sm text-text-muted">See why someone does or does not meet the participation rule. Issue manually only with a reason; it is recorded.</p>
      <FormField label="Find a registered participant">
        <Input value={query} onChange={(e) => setQuery(e.target.value)} placeholder="Name, e-mail or ticket code" autoComplete="off" />
      </FormField>
      {results.length > 0 ? (
        <ul className="mt-1 divide-y divide-border rounded-lg border border-border bg-surface text-sm" role="listbox" aria-label="Matching participants">
          {results.map((r) => (
            <li key={r.user_id}>
              <button type="button" className="w-full px-3 py-2 text-left hover:bg-surface-muted" onClick={() => pick(r)}>
                {r.full_name} <span className="text-text-muted">· {r.registration_number} · {r.category_name}</span>
              </button>
            </li>
          ))}
        </ul>
      ) : null}
      {person ? (
        <div className="mt-3 rounded-xl border border-border bg-surface p-4">
          <p className="font-medium text-text">{person.full_name}</p>
          {checks ? (
            <>
              <p className={`mt-1 text-sm font-medium ${checks.eligible ? 'text-success-ink' : 'text-danger-ink'}`}>
                {checks.eligible ? 'Meets the participation rule.' : 'Does not meet the participation rule.'}
              </p>
              <ul className="mt-2 space-y-1 text-sm">
                {checks.checks.map((c) => (
                  <li key={c.key} className="flex items-start gap-2">
                    {c.met ? <CheckCircle2 size={16} className="mt-0.5 shrink-0 text-success-ink" aria-label="Met" /> : <XCircle size={16} className="mt-0.5 shrink-0 text-danger-ink" aria-label="Not met" />}
                    <span className="text-text">
                      {c.label} <span className="text-text-muted">— {c.detail}</span>
                    </span>
                  </li>
                ))}
              </ul>
            </>
          ) : null}
          <div className="mt-3 flex flex-wrap items-end gap-2">
            <FormField label="Certificate type">
              <Select value={type} onChange={(e) => setType(e.target.value)}>
                {Object.entries(TYPE_LABELS).map(([k, v]) => (
                  <option key={k} value={k}>
                    {v}
                  </option>
                ))}
              </Select>
            </FormField>
          </div>
          <FormField label="Reason for issuing manually (required)">
            <Textarea rows={2} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} />
          </FormField>
          <Button className="mt-2" size="sm" loading={busy} onClick={issue}>
            Issue manually
          </Button>
        </div>
      ) : null}
      {message ? (
        <div className="mt-2">
          <Alert variant={message.error ? 'danger' : 'success'}>{message.text}</Alert>
        </div>
      ) : null}
    </div>
  )
}
