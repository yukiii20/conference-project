import { useCallback, useEffect, useMemo, useState } from 'react'
import { ClipboardList, Percent, Ticket, UserCheck, UserX } from 'lucide-react'
import { API_BASE, api, ApiError } from '../../lib/api'
import { formatKathmandu, formatKathmanduTime } from '../../lib/datetime'
import { useLivePoll } from '../../lib/useLivePoll'
import { Alert, Badge, Button, Checkbox, FormField, Input, Select, StatCard, Table, Textarea } from '../ui'
import type { Column } from '../ui/Table'

type SessionRow = {
  id: string
  title: string
  starts_at: string
  ends_at: string
  status: string
  attendance_active: boolean
  attended: number
  settings: {
    attendance_enabled: boolean | null
    checkin_window_enforced: boolean
    checkin_opens_minutes_before: number
    checkin_closes_minutes_after: number
    required_for_certificate: boolean
  }
}
type Summary = {
  date: string
  timezone: string
  eligible: number
  checked_in: number
  not_checked_in: number
  percentage: number
  checked_in_on_date: number
  by_category: { category_id: string; name: string; eligible: number; checked_in: number }[]
  by_day: { date: string; checked_in: number }[]
  sessions: SessionRow[]
  corrections: number
  revoked_tickets: number
}
type Attendee = {
  registration_id: string
  registration_number: string
  full_name: string
  email: string
  category_name: string
  ticket_revoked: boolean
  first_checked_in_at: string | null
  days_attended: number
  sessions_attended: number
}
type AttendeePage = { total: number; page: number; page_size: number; attendees: Attendee[] }
type Correction = { id: string; scope: 'conference' | 'session'; action: 'add' | 'remove'; attendance_date: string | null; reason: string; created_at: string; session_title: string | null; registration_number: string; full_name: string; corrected_by: string | null }

const PAGE_SIZE = 25

/** Builds the query string shared by the list and the exports (only filters that are set). */
export function attendeeQuery(f: { q: string; status: string; category_id: string; session_id: string; date: string }, page?: number): Record<string, string | undefined> {
  return {
    q: f.q.trim() || undefined,
    status: f.status || undefined,
    category_id: f.category_id || undefined,
    session_id: f.session_id || undefined,
    date: f.date || undefined,
    page: page === undefined ? undefined : String(page),
    page_size: page === undefined ? undefined : String(PAGE_SIZE),
  }
}

function queryString(query: Record<string, string | undefined>): string {
  const p = new URLSearchParams()
  for (const [k, v] of Object.entries(query)) if (v !== undefined) p.set(k, v)
  const s = p.toString()
  return s ? `?${s}` : ''
}

/**
 * Attendance overview for organisers: totals, categories, days, sessions (with their attendance settings), the
 * searchable attendee list with CSV/Excel export, corrections with a reason, and ticket revocation/reissue.
 * The totals refresh every 30 seconds while the page is visible; nothing else polls.
 */
export function AttendanceInsights({ conferenceId, refreshKey }: { conferenceId: string; refreshKey: number }) {
  const base = `/conferences/${conferenceId}`
  const summary = useLivePoll<Summary>(`${base}/attendance/summary`, { intervalMs: 30_000, maxIntervalMs: 120_000 })
  const { refresh } = summary
  useEffect(() => {
    if (refreshKey > 0) void refresh()
  }, [refreshKey, refresh])
  const s = summary.data

  const [filters, setFilters] = useState({ q: '', status: '', category_id: '', session_id: '', date: '' })
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const [list, setList] = useState<AttendeePage | null>(null)
  const [listError, setListError] = useState<string | null>(null)
  const [selected, setSelected] = useState<Attendee | null>(null)
  const [corrections, setCorrections] = useState<Correction[] | null>(null)
  const [message, setMessage] = useState<{ text: string; error: boolean } | null>(null)

  // Debounced search: one request after typing stops, not one per key.
  useEffect(() => {
    const t = setTimeout(() => {
      setFilters((f) => ({ ...f, q: search }))
      setPage(1)
    }, 350)
    return () => clearTimeout(t)
  }, [search])

  const loadList = useCallback(async () => {
    try {
      setList(await api.get<AttendeePage>(`${base}/attendance/attendees`, attendeeQuery(filters, page), { fresh: true }))
      setListError(null)
    } catch (err) {
      setListError(err instanceof ApiError ? err.message : 'Could not load the attendee list.')
    }
  }, [base, filters, page])
  useEffect(() => {
    void loadList()
  }, [loadList, refreshKey])

  const loadCorrections = useCallback(async () => {
    try {
      setCorrections((await api.get<{ corrections: Correction[] }>(`${base}/attendance/corrections`, { page_size: '10' }, { fresh: true })).corrections)
    } catch {
      setCorrections([])
    }
  }, [base])
  useEffect(() => {
    void loadCorrections()
  }, [loadCorrections, refreshKey])

  function afterChange(text: string) {
    setMessage({ text, error: false })
    setSelected(null)
    void refresh()
    void loadList()
    void loadCorrections()
  }

  const exportQuery = queryString(attendeeQuery(filters))
  const pages = list ? Math.max(1, Math.ceil(list.total / list.page_size)) : 1

  const attendeeColumns: Column<Attendee>[] = useMemo(
    () => [
      { key: 'name', header: 'Name', render: (a) => (<span><span className="font-medium text-text">{a.full_name}</span><br /><span className="text-xs text-text-muted">{a.email}</span></span>) },
      { key: 'code', header: 'Ticket', render: (a) => (<span className="whitespace-nowrap font-mono text-xs">{a.registration_number}{a.ticket_revoked ? <span className="ml-1"><Badge tone="danger">Revoked</Badge></span> : null}</span>) },
      { key: 'category', header: 'Category', render: (a) => a.category_name },
      { key: 'checked', header: 'First check-in', render: (a) => (a.first_checked_in_at ? formatKathmandu(a.first_checked_in_at) : <span className="text-text-muted">Not yet</span>) },
      { key: 'days', header: 'Days', render: (a) => a.days_attended, className: 'text-right' },
      { key: 'sessions', header: 'Sessions', render: (a) => a.sessions_attended, className: 'text-right' },
      { key: 'actions', header: '', render: (a) => (<Button variant="link" size="sm" onClick={() => { setSelected(a); setMessage(null) }}>Correct / ticket</Button>) },
    ],
    [],
  )

  return (
    <section className="mt-6" aria-labelledby="attendance-overview">
      <h2 id="attendance-overview" className="sr-only">
        Attendance overview
      </h2>
      {!s ? (
        summary.error ? <Alert variant="danger">{summary.error.message}</Alert> : null
      ) : (
        <>
          <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
            <StatCard label="Eligible (confirmed)" value={s.eligible} icon={Ticket} />
            <StatCard label="Checked in" value={s.checked_in} icon={UserCheck} hint={`${s.checked_in_on_date} today`} />
            <StatCard label="Not checked in" value={s.not_checked_in} icon={UserX} />
            <StatCard label="Attendance" value={`${s.percentage}%`} icon={Percent} hint={`${s.corrections} corrections · ${s.revoked_tickets} revoked tickets`} />
          </div>
          <div className="mt-6 grid gap-6 lg:grid-cols-2">
            <div>
              <h3 className="font-display text-base font-semibold text-text">By registration category</h3>
              <ul className="mt-2 space-y-2 text-sm">
                {s.by_category.length === 0 ? <li className="text-text-muted">No confirmed registrations yet.</li> : null}
                {s.by_category.map((c) => {
                  const pct = c.eligible ? Math.round((c.checked_in * 100) / c.eligible) : 0
                  return (
                    <li key={c.category_id}>
                      <div className="flex justify-between gap-2">
                        <span className="text-text">{c.name}</span>
                        <span className="tabular-nums text-text-muted">
                          {c.checked_in}/{c.eligible} · {pct}%
                        </span>
                      </div>
                      <div className="mt-1 h-2 overflow-hidden rounded-full bg-surface-muted" aria-hidden="true">
                        <div className="h-full rounded-full bg-button" style={{ width: `${pct}%` }} />
                      </div>
                    </li>
                  )
                })}
              </ul>
              {s.by_day.length > 0 ? (
                <p className="mt-3 text-xs text-text-muted">
                  By day: {s.by_day.map((d) => `${d.date} ${d.checked_in}`).join(' · ')} ({s.timezone})
                </p>
              ) : null}
            </div>
            <SessionsPanel conferenceId={conferenceId} sessions={s.sessions} onSaved={() => void refresh()} />
          </div>
        </>
      )}

      <div className="mt-8">
        <div className="flex flex-wrap items-end gap-2">
          <FormField label="Search">
            <Input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Name, e-mail or ticket code" className="w-56" />
          </FormField>
          <FormField label="Status">
            <Select value={filters.status} onChange={(e) => { setFilters({ ...filters, status: e.target.value }); setPage(1) }}>
              <option value="">Everyone confirmed</option>
              <option value="checked_in">Checked in</option>
              <option value="not_checked_in">Not checked in</option>
            </Select>
          </FormField>
          <FormField label="Category">
            <Select value={filters.category_id} onChange={(e) => { setFilters({ ...filters, category_id: e.target.value }); setPage(1) }}>
              <option value="">All</option>
              {s?.by_category.map((c) => (<option key={c.category_id} value={c.category_id}>{c.name}</option>))}
            </Select>
          </FormField>
          <FormField label="Attended session">
            <Select value={filters.session_id} onChange={(e) => { setFilters({ ...filters, session_id: e.target.value }); setPage(1) }}>
              <option value="">Any</option>
              {s?.sessions.map((x) => (<option key={x.id} value={x.id}>{x.title}</option>))}
            </Select>
          </FormField>
          <FormField label="Day">
            <Input type="date" value={filters.date} onChange={(e) => { setFilters({ ...filters, date: e.target.value }); setPage(1) }} />
          </FormField>
          <div className="ml-auto flex gap-2">
            <a className="inline-flex min-h-10 items-center rounded-lg border border-border px-3 text-sm text-text" href={`${API_BASE}${base}/attendance/export.csv${exportQuery}`}>
              Export CSV
            </a>
            <a className="inline-flex min-h-10 items-center rounded-lg border border-border px-3 text-sm text-text" href={`${API_BASE}${base}/attendance/export.xlsx${exportQuery}`}>
              Export Excel
            </a>
          </div>
        </div>
        <p className="mt-1 text-xs text-text-muted">Exports contain e-mail addresses: store them securely and delete them when no longer needed.</p>
        {message ? (
          <div className="mt-2">
            <Alert variant={message.error ? 'danger' : 'success'}>{message.text}</Alert>
          </div>
        ) : null}
        {listError ? (
          <div className="mt-2">
            <Alert variant="danger">{listError}</Alert>
          </div>
        ) : null}
        {selected ? <AttendeeActions conferenceId={conferenceId} attendee={selected} sessions={s?.sessions ?? []} today={s?.date ?? ''} onDone={afterChange} onCancel={() => setSelected(null)} /> : null}
        <div className="mt-3">
          <Table columns={attendeeColumns} rows={list?.attendees ?? []} rowKey={(a) => a.registration_id} loading={!list && !listError} emptyTitle="Nobody matches these filters." minWidth={760} />
        </div>
        {list && list.total > list.page_size ? (
          <nav className="mt-3 flex items-center justify-between text-sm" aria-label="Pages">
            <Button variant="secondary" size="sm" disabled={page <= 1} onClick={() => setPage(page - 1)}>
              Previous
            </Button>
            <span className="text-text-muted">
              Page {list.page} of {pages} · {list.total} people
            </span>
            <Button variant="secondary" size="sm" disabled={page >= pages} onClick={() => setPage(page + 1)}>
              Next
            </Button>
          </nav>
        ) : list ? (
          <p className="mt-2 text-xs text-text-muted">{list.total} people</p>
        ) : null}
      </div>

      <div className="mt-8">
        <h3 className="flex items-center gap-2 font-display text-base font-semibold text-text">
          <ClipboardList size={18} aria-hidden="true" /> Recent corrections
        </h3>
        {!corrections || corrections.length === 0 ? (
          <p className="mt-2 text-sm text-text-muted">No manual corrections.</p>
        ) : (
          <ul className="mt-2 space-y-1 text-sm">
            {corrections.map((c) => (
              <li key={c.id} className="break-words text-text">
                <span className="text-text-muted">{formatKathmandu(c.created_at)}</span> · {c.corrected_by ?? 'Someone'} {c.action === 'add' ? 'added' : 'removed'}{' '}
                {c.scope === 'session' ? `"${c.session_title}"` : `day ${c.attendance_date}`} for {c.full_name} ({c.registration_number}): {c.reason}
              </li>
            ))}
          </ul>
        )}
      </div>
    </section>
  )
}

/** Per-session attendance settings (convenors and managers; the server checks). */
function SessionsPanel({ conferenceId, sessions, onSaved }: { conferenceId: string; sessions: SessionRow[]; onSaved: () => void }) {
  const [editing, setEditing] = useState<string | null>(null)
  const [form, setForm] = useState<SessionRow['settings'] | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function save(id: string) {
    if (!form) return
    setBusy(true)
    setError(null)
    try {
      await api.put(`/conferences/${conferenceId}/sessions/${id}/attendance-settings`, form)
      setEditing(null)
      onSaved()
    } catch (err) {
      setError(err instanceof ApiError ? err.message : 'Could not save.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <div>
      <h3 className="font-display text-base font-semibold text-text">Session attendance</h3>
      {error ? <p className="mt-1 text-sm text-danger-ink" role="alert">{error}</p> : null}
      {sessions.length === 0 ? <p className="mt-2 text-sm text-text-muted">No published sessions.</p> : null}
      <ul className="mt-2 space-y-2 text-sm">
        {sessions.map((x) => (
          <li key={x.id} className="rounded-lg border border-border bg-surface p-3">
            <div className="flex flex-wrap items-center gap-2">
              <span className="min-w-0 flex-1 break-words font-medium text-text">{x.title}</span>
              <span className="text-xs text-text-muted">
                {formatKathmandu(x.starts_at)}–{formatKathmanduTime(x.ends_at)}
              </span>
            </div>
            <div className="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-text-muted">
              <span className="tabular-nums">{x.attended} attended</span>
              <Badge tone={x.attendance_active ? 'success' : 'neutral'}>{x.attendance_active ? 'Scanning on' : 'Scanning off'}</Badge>
              {x.settings.checkin_window_enforced ? <Badge tone="info">{`${x.settings.checkin_opens_minutes_before} min before – ${x.settings.checkin_closes_minutes_after} min after`}</Badge> : null}
              {x.settings.required_for_certificate ? <Badge tone="warning">Required for certificate</Badge> : null}
              <Button variant="link" size="sm" onClick={() => { setEditing(editing === x.id ? null : x.id); setForm(x.settings); setError(null) }}>
                {editing === x.id ? 'Close' : 'Settings'}
              </Button>
            </div>
            {editing === x.id && form ? (
              <div className="mt-2 space-y-2 border-t border-border-soft pt-2">
                <FormField label="Attendance scanning">
                  <Select value={form.attendance_enabled === null ? '' : form.attendance_enabled ? 'on' : 'off'} onChange={(e) => setForm({ ...form, attendance_enabled: e.target.value === '' ? null : e.target.value === 'on' })}>
                    <option value="">Same as the conference setting</option>
                    <option value="on">On for this session</option>
                    <option value="off">Off for this session</option>
                  </Select>
                </FormField>
                <Checkbox label="Only accept scans near the session time (server clock)" checked={form.checkin_window_enforced} onChange={(e) => setForm({ ...form, checkin_window_enforced: e.target.checked })} />
                {form.checkin_window_enforced ? (
                  <div className="flex flex-wrap gap-2">
                    <FormField label="Minutes before start">
                      <Input type="number" min={0} max={1440} className="w-24" value={form.checkin_opens_minutes_before} onChange={(e) => setForm({ ...form, checkin_opens_minutes_before: Math.max(0, Math.min(1440, Number(e.target.value) || 0)) })} />
                    </FormField>
                    <FormField label="Minutes after end">
                      <Input type="number" min={0} max={1440} className="w-24" value={form.checkin_closes_minutes_after} onChange={(e) => setForm({ ...form, checkin_closes_minutes_after: Math.max(0, Math.min(1440, Number(e.target.value) || 0)) })} />
                    </FormField>
                  </div>
                ) : null}
                <Checkbox label="Required for the participation certificate" checked={form.required_for_certificate} onChange={(e) => setForm({ ...form, required_for_certificate: e.target.checked })} />
                <Button size="sm" loading={busy} onClick={() => save(x.id)}>
                  Save
                </Button>
              </div>
            ) : null}
          </li>
        ))}
      </ul>
    </div>
  )
}

/** Correct one person's attendance, or revoke / reissue their ticket. Every action needs a reason. */
function AttendeeActions({ conferenceId, attendee, sessions, today, onDone, onCancel }: { conferenceId: string; attendee: Attendee; sessions: SessionRow[]; today: string; onDone: (text: string) => void; onCancel: () => void }) {
  const [scope, setScope] = useState<'conference' | 'session'>('conference')
  const [action, setAction] = useState<'add' | 'remove'>('add')
  const [date, setDate] = useState(today)
  const [sessionId, setSessionId] = useState(sessions[0]?.id ?? '')
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function run(fn: () => Promise<unknown>, text: string) {
    if (reason.trim().length < 3) return setError('Give a reason (at least 3 characters). It is kept in the activity log.')
    setBusy(true)
    setError(null)
    try {
      await fn()
      onDone(text)
    } catch (err) {
      setError(err instanceof ApiError ? err.message : 'Could not save. Check your connection and try again.')
    } finally {
      setBusy(false)
    }
  }
  const base = `/conferences/${conferenceId}`
  const correct = () =>
    run(
      () => api.post(`${base}/attendance/corrections`, { registration_id: attendee.registration_id, scope, action, reason: reason.trim(), ...(scope === 'conference' ? { date } : { session_id: sessionId }) }),
      action === 'add' ? 'Attendance added.' : 'Attendance removed.',
    )

  return (
    <div className="mt-3 rounded-xl border border-border bg-surface p-4" role="region" aria-label={`Actions for ${attendee.full_name}`}>
      <p className="font-medium text-text">
        {attendee.full_name} <span className="font-mono text-xs text-text-muted">{attendee.registration_number}</span>
      </p>
      <div className="mt-3 flex flex-wrap items-end gap-2">
        <FormField label="Correction">
          <Select value={action} onChange={(e) => setAction(e.target.value as 'add' | 'remove')}>
            <option value="add">Mark as attended</option>
            <option value="remove">Remove a wrong check-in</option>
          </Select>
        </FormField>
        <FormField label="Of">
          <Select value={scope} onChange={(e) => setScope(e.target.value as 'conference' | 'session')}>
            <option value="conference">Conference day</option>
            <option value="session">Session</option>
          </Select>
        </FormField>
        {scope === 'conference' ? (
          <FormField label="Day">
            <Input type="date" value={date} onChange={(e) => setDate(e.target.value)} />
          </FormField>
        ) : (
          <FormField label="Session">
            <Select value={sessionId} onChange={(e) => setSessionId(e.target.value)}>
              {sessions.map((x) => (<option key={x.id} value={x.id}>{x.title}</option>))}
            </Select>
          </FormField>
        )}
      </div>
      <FormField label="Reason (required, kept in the activity log)">
        <Textarea rows={2} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} />
      </FormField>
      {error ? <p className="mt-1 text-sm text-danger-ink" role="alert">{error}</p> : null}
      <div className="mt-3 flex flex-wrap gap-2">
        <Button size="sm" loading={busy} onClick={correct}>
          Save correction
        </Button>
        {attendee.ticket_revoked ? null : (
          <Button size="sm" variant="secondary" disabled={busy} onClick={() => run(() => api.post(`${base}/registrations/${attendee.registration_id}/ticket/revoke`, { reason: reason.trim() }), 'Ticket revoked. Its QR code no longer checks in.')}>
            Revoke ticket
          </Button>
        )}
        <Button size="sm" variant="secondary" disabled={busy} onClick={() => run(() => api.post(`${base}/registrations/${attendee.registration_id}/ticket/reissue`, { reason: reason.trim() }), 'New ticket issued. Older copies no longer work; the participant was notified.')}>
          Issue a new ticket
        </Button>
        <Button size="sm" variant="ghost" onClick={onCancel}>
          Cancel
        </Button>
      </div>
    </div>
  )
}
