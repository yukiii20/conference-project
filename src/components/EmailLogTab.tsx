import { useCallback, useEffect, useRef, useState } from 'react'
import { api, ApiError } from '../lib/api'
import { humanizeTemplateKey } from '../lib/humanize'
import type { StatusTone } from '../lib/status'
import { Badge } from './ui/Badge'
import { Alert, Button, Input, Modal, Select, Table, useToast } from './ui'
import { SearchIcon } from './ui/icons'
import type { Column } from './ui/Table'
import { formatKathmandu } from '../lib/datetime'

type EmailLogRow = {
  id: number
  recipient_email: string
  template_key: string
  subject: string
  status: string
  attempts: number
  error_message: string | null
  queued_at: string
  sent_at: string | null
  updated_at?: string
  next_attempt_at?: string | null
  held?: boolean
}

type ListResponse = { entries: EmailLogRow[]; page: number; page_size?: number; total?: number }

type Counts = Partial<
  Record<
    | 'queued'
    | 'waiting'
    | 'held'
    | 'sending'
    | 'retrying'
    | 'failed'
    | 'sent'
    | 'delivered'
    | 'bounced'
    | 'accepted_24h'
    | 'failed_24h'
    | 'oldest_queued_minutes',
    number | null
  >
>

type Summary = {
  counts: Counts
  max_attempts: number
  mode?: string
  worker?: {
    state: string
    seen_seconds_ago: number | null
    paused_until: string | null
    last_batch_at: string | null
    not_before: string | null
    mode: string | null
  }
  provider?: { state: 'refusing' | 'accepting' | 'unknown'; error: string | null }
  quota?: { limit: number; remaining: number }
}

/** Filter values understood by the API; "retrying", "failed_final" and "waiting" are derived states. */
const FILTERS: { value: string; label: string }[] = [
  { value: '', label: 'All statuses' },
  { value: 'queued', label: 'Queued' },
  { value: 'waiting', label: 'Waiting for provider' },
  { value: 'sending', label: 'Sending' },
  { value: 'retrying', label: 'Retrying' },
  { value: 'sent', label: 'Accepted by provider' },
  { value: 'delivered', label: 'Delivered' },
  { value: 'bounced', label: 'Bounced or blocked' },
  { value: 'failed_final', label: 'Failed' },
]

const WAITING_PREFIX = 'Waiting for the email provider: '
const MAX_ATTEMPTS_DEFAULT = 5
const AUTO_REFRESH_MS = 30_000

type Shown = { key: string; label: string; tone: StatusTone; explain: string }

/** What a row means for a person reading the log. "Sent" only means the provider accepted it. */
function shownStatus(r: EmailLogRow, maxAttempts: number): Shown {
  if (r.held && r.status !== 'failed') {
    return {
      key: 'held',
      label: 'Held',
      tone: 'neutral',
      explain: 'Queued before automatic sending was switched on here, so it is not sent automatically.',
    }
  }
  switch (r.status) {
    case 'queued':
      return r.error_message?.startsWith(WAITING_PREFIX)
        ? {
            key: 'waiting',
            label: 'Waiting for provider',
            tone: 'warning',
            explain:
              'The email provider refused the account (not this message). It is sent automatically once the provider accepts again; no attempt is used up.',
          }
        : { key: 'queued', label: 'Queued', tone: 'info', explain: 'Waiting for the email worker.' }
    case 'sending':
      return { key: 'sending', label: 'Sending', tone: 'info', explain: 'The worker is handing it to the provider now.' }
    case 'sent':
      return {
        key: 'sent',
        label: 'Accepted by provider',
        tone: 'success',
        explain: 'The provider accepted it. That is not yet proof that it reached the inbox.',
      }
    case 'delivered':
      return {
        key: 'delivered',
        label: 'Delivered',
        tone: 'success',
        explain: "The provider reported that the recipient's mail server accepted it.",
      }
    case 'bounced':
      return {
        key: 'bounced',
        label: 'Bounced or blocked',
        tone: 'danger',
        explain: 'The provider reported that it was rejected or blocked. It will not arrive.',
      }
    case 'failed':
      if (r.error_message?.startsWith('Not delivered:')) {
        return {
          key: 'blocked',
          label: 'Blocked',
          tone: 'danger',
          explain:
            'Never sent: refused by the email safety rules before contacting the provider (see the reason). Fix the cause, then Retry.',
        }
      }
      return r.attempts < maxAttempts && !r.held
        ? { key: 'retrying', label: 'Retrying', tone: 'warning', explain: 'A temporary problem; it is tried again automatically.' }
        : {
            key: 'failed',
            label: 'Failed',
            tone: 'danger',
            explain: 'Not sent and not retried automatically. Check the reason; you can retry it.',
          }
    default:
      return { key: r.status, label: r.status, tone: 'neutral', explain: '' }
  }
}

function ago(seconds: number | null | undefined): string {
  if (seconds === null || seconds === undefined) return 'never'
  if (seconds < 90) return `${seconds} s ago`
  if (seconds < 5400) return `${Math.round(seconds / 60)} min ago`
  return `${Math.round(seconds / 3600)} h ago`
}

const WORKER_LABEL: Record<string, { label: string; tone: StatusTone }> = {
  running: { label: 'Running', tone: 'success' },
  paused: { label: 'Paused: provider refused', tone: 'warning' },
  stopped: { label: 'Stopped', tone: 'neutral' },
  not_responding: { label: 'Not responding', tone: 'danger' },
  never_seen: { label: 'Not seen yet', tone: 'neutral' },
}

type Scope = 'admin' | { conferenceId: string }

/** Admin "Email log" page and convenor "Emails" tab share this — only the base URL differs. */
export function EmailLogTab({ scope }: { scope: Scope }) {
  const basePath = scope === 'admin' ? '/admin/email-log' : `/conferences/${scope.conferenceId}/email-log`
  const { showToast } = useToast()

  const [rows, setRows] = useState<EmailLogRow[]>([])
  const [total, setTotal] = useState<number | null>(null)
  const [pageSize, setPageSize] = useState(50)
  const [summary, setSummary] = useState<Summary | null>(null)
  const [status, setStatus] = useState('')
  const [search, setSearch] = useState('')
  const [query, setQuery] = useState('')
  const [page, setPage] = useState(1)
  const [loading, setLoading] = useState(true)
  const [refreshing, setRefreshing] = useState(false)
  const [updatedAt, setUpdatedAt] = useState<Date | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [retryingId, setRetryingId] = useState<number | null>(null)
  const [selected, setSelected] = useState<EmailLogRow | null>(null)
  const requestId = useRef(0)

  const maxAttempts = summary?.max_attempts ?? MAX_ATTEMPTS_DEFAULT

  // Debounced search: the list reloads 350 ms after typing stops.
  useEffect(() => {
    const t = window.setTimeout(() => {
      const next = search.trim()
      setQuery((prev) => {
        if (prev !== next) setPage(1)
        return next
      })
    }, 350)
    return () => window.clearTimeout(t)
  }, [search])

  const load = useCallback(
    async (opts: { fresh?: boolean; quiet?: boolean } = {}) => {
      const id = ++requestId.current
      if (opts.quiet) setRefreshing(true)
      else setLoading(true)
      try {
        const [list, sum] = await Promise.all([
          api.get<ListResponse>(
            basePath,
            { status: status || undefined, q: query || undefined, page: String(page) },
            { fresh: opts.fresh },
          ),
          api.get<Summary>(`${basePath}/summary`, undefined, { fresh: opts.fresh }).catch(() => null),
        ])
        if (id !== requestId.current) return // a newer request (other filter or page) already answered
        setRows(list.entries)
        setTotal(typeof list.total === 'number' ? list.total : null)
        if (list.page_size) setPageSize(list.page_size)
        if (sum) setSummary(sum)
        setUpdatedAt(new Date())
        setError(null)
      } catch (err) {
        if (id !== requestId.current) return
        setError(err instanceof ApiError ? err.message : 'Could not load the email log.')
      } finally {
        if (id === requestId.current) {
          setLoading(false)
          setRefreshing(false)
        }
      }
    },
    [basePath, status, query, page],
  )

  useEffect(() => {
    load()
  }, [load])

  // While something is still on its way, refresh quietly every 30 s (only when the page is visible).
  const counts = summary?.counts
  const busy =
    !!counts && (counts.queued ?? 0) + (counts.sending ?? 0) + (counts.retrying ?? 0) + (counts.waiting ?? 0) > 0
  useEffect(() => {
    if (!busy) return
    const t = window.setInterval(() => {
      if (document.visibilityState === 'visible') load({ fresh: true, quiet: true })
    }, AUTO_REFRESH_MS)
    return () => window.clearInterval(t)
  }, [busy, load])

  async function handleRetry(row: EmailLogRow) {
    if (retryingId !== null) return // one retry at a time; a second click does nothing
    setRetryingId(row.id)
    try {
      const retryPath =
        scope === 'admin' ? `/admin/email-log/${row.id}/retry` : `/conferences/${scope.conferenceId}/email-log/${row.id}/retry`
      await api.post(retryPath)
      showToast(`Queued again: ${row.subject}`, 'success')
      setSelected(null)
    } catch (err) {
      showToast(err instanceof ApiError ? err.message : 'Could not retry this email.', 'error')
    } finally {
      setRetryingId(null)
    }
    await load({ fresh: true, quiet: true })
  }

  function filterBy(value: string) {
    setStatus(value)
    setPage(1)
  }

  const pages = total !== null ? Math.max(1, Math.ceil(total / pageSize)) : null
  const filtered = status !== '' || query !== ''

  const columns: Column<EmailLogRow>[] = [
    {
      key: 'email',
      header: 'Email and recipient',
      render: (r) => (
        <div className="max-w-[260px]">
          <p className="truncate font-medium text-text" title={r.subject}>
            {r.subject}
          </p>
          <p className="truncate text-xs text-text-muted" title={`${r.recipient_email} · ${humanizeTemplateKey(r.template_key)}`}>
            <span className="text-text">{r.recipient_email}</span> · {humanizeTemplateKey(r.template_key)}
          </p>
        </div>
      ),
    },
    {
      key: 'status',
      header: 'Status',
      render: (r) => {
        const s = shownStatus(r, maxAttempts)
        return (
          <div className="max-w-[190px]">
            <span title={s.explain}>
              <Badge tone={s.tone}>{s.label}</Badge>
            </span>
            {r.error_message ? (
              <span
                className={`mt-1 block truncate text-xs ${r.status === 'queued' ? 'text-text-muted' : 'text-danger-ink'}`}
                title={r.error_message}
              >
                {r.error_message.replace(WAITING_PREFIX, '')}
              </span>
            ) : null}
          </div>
        )
      },
    },
    {
      key: 'attempts',
      header: 'Attempts',
      render: (r) => (
        <span className="tabular-nums">
          {r.attempts}/{maxAttempts}
        </span>
      ),
    },
    {
      key: 'when',
      header: 'Queued / next',
      className: 'whitespace-nowrap',
      render: (r) => (
        <div className="text-xs">
          <p>{formatKathmandu(r.queued_at)}</p>
          {r.status === 'failed' && r.next_attempt_at && r.attempts < maxAttempts && !r.held ? (
            <p className="text-text-muted">Next try {formatKathmandu(r.next_attempt_at)}</p>
          ) : r.sent_at ? (
            <p className="text-text-muted">Accepted {formatKathmandu(r.sent_at)}</p>
          ) : null}
        </div>
      ),
    },
    {
      key: 'actions',
      header: '',
      render: (r) => (
        <div className="flex justify-end gap-2 whitespace-nowrap">
          <Button
            type="button"
            variant="ghost"
            size="sm"
            onClick={() => setSelected(r)}
            aria-label={`Details of the email to ${r.recipient_email}`}
          >
            Details
          </Button>
          {r.status === 'failed' ? (
            <Button
              type="button"
              variant="secondary"
              size="sm"
              loading={retryingId === r.id}
              disabled={retryingId !== null && retryingId !== r.id}
              onClick={() => handleRetry(r)}
            >
              Retry
            </Button>
          ) : null}
        </div>
      ),
    },
  ]

  const c: Counts = counts ?? {}
  const tiles: { key: string; label: string; value: number | null | undefined; filter: string }[] = [
    { key: 'queued', label: 'Queued', value: c.queued, filter: 'queued' },
    { key: 'waiting', label: 'Waiting for provider', value: c.waiting, filter: 'waiting' },
    { key: 'retrying', label: 'Retrying', value: c.retrying, filter: 'retrying' },
    { key: 'failed', label: 'Failed', value: c.failed, filter: 'failed_final' },
    { key: 'sent', label: 'Accepted', value: c.sent, filter: 'sent' },
    { key: 'delivered', label: 'Delivered', value: c.delivered, filter: 'delivered' },
    { key: 'bounced', label: 'Bounced', value: c.bounced, filter: 'bounced' },
  ]
  const held = c.held ?? 0

  return (
    <div className="mt-6">
      {summary?.worker ? <SystemPanel summary={summary} /> : null}

      {held > 0 ? (
        <div className="mt-4">
          <Alert variant="info">
            {held} email{held === 1 ? ' was' : 's were'} queued before automatic sending was switched on here, so{' '}
            {held === 1 ? 'it is' : 'they are'} held and not sent automatically.
          </Alert>
        </div>
      ) : null}

      {/* Status counts double as quick filters. */}
      <div className="mt-4 grid grid-cols-2 gap-2 sm:grid-cols-4 lg:grid-cols-7" role="group" aria-label="Filter by status">
        {tiles.map((t) => {
          const active = status === t.filter
          return (
            <button
              key={t.key}
              type="button"
              aria-pressed={active}
              onClick={() => filterBy(active ? '' : t.filter)}
              className={`rounded-xl border bg-surface px-3 py-2 text-left shadow-card transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-button ${
                active ? 'border-button' : 'border-border-soft hover:border-border'
              }`}
            >
              <span className="block text-xs text-text-muted">{t.label}</span>
              <span className="mt-0.5 block font-display text-xl font-semibold tabular-nums text-brand-ink">
                {summary ? (t.value ?? 0).toLocaleString('en-US') : '…'}
              </span>
            </button>
          )
        })}
      </div>

      {error ? (
        <div className="mt-4">
          <Alert variant="danger">{error}</Alert>
        </div>
      ) : null}

      <div className="mt-4 flex flex-wrap items-center gap-3">
        <div className="relative w-full sm:w-72">
          <SearchIcon
            className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-text-muted"
            aria-hidden="true"
          />
          <Input
            type="search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search recipient or subject"
            aria-label="Search recipient or subject"
            className="pl-9"
            maxLength={200}
          />
        </div>
        <div className="w-full sm:w-56">
          <Select value={status} onChange={(e) => filterBy(e.target.value)} aria-label="Status">
            {FILTERS.map((f) => (
              <option key={f.value} value={f.value}>
                {f.label}
              </option>
            ))}
          </Select>
        </div>
        <Button type="button" variant="secondary" size="sm" loading={refreshing} onClick={() => load({ fresh: true, quiet: true })}>
          Refresh
        </Button>
        <span className="text-xs text-text-muted" aria-live="polite">
          {updatedAt ? `Updated ${updatedAt.toLocaleTimeString('en-GB')}` : ''}
          {busy ? ' · refreshes every 30 s while email is on its way' : ''}
        </span>
      </div>
      <p className="mt-2 text-xs text-text-muted">
        Accepted = the email provider took the message · Delivered = the provider confirmed the recipient's mail server accepted it ·
        Bounced = rejected or blocked, will not arrive
      </p>

      <div className="mt-4">
        <Table
          columns={columns}
          rows={rows}
          rowKey={(r) => String(r.id)}
          loading={loading}
          emptyTitle={filtered ? 'No emails match these filters.' : 'No emails yet.'}
          emptyMessage={filtered ? 'Clear the search or choose another status.' : 'Emails the system sends will be listed here.'}
          minWidth={820}
        />
      </div>

      <div className="mt-4 flex flex-wrap items-center gap-2">
        <Button
          type="button"
          variant="secondary"
          size="sm"
          onClick={() => setPage((p) => Math.max(1, p - 1))}
          disabled={page === 1 || loading}
        >
          Previous
        </Button>
        <span className="text-sm text-text-muted">
          Page {page}
          {pages !== null ? ` of ${pages}` : ''}
          {total !== null ? ` · ${total.toLocaleString('en-US')} email${total === 1 ? '' : 's'}` : ''}
        </span>
        <Button
          type="button"
          variant="secondary"
          size="sm"
          onClick={() => setPage((p) => p + 1)}
          disabled={loading || (pages !== null ? page >= pages : rows.length < pageSize)}
        >
          Next
        </Button>
        {filtered ? (
          <Button
            type="button"
            variant="ghost"
            size="sm"
            onClick={() => {
              setSearch('')
              setQuery('')
              filterBy('')
            }}
          >
            Clear filters
          </Button>
        ) : null}
      </div>

      <EmailDetails
        row={selected}
        basePath={basePath}
        maxAttempts={maxAttempts}
        retrying={selected !== null && retryingId === selected.id}
        retryBusy={retryingId !== null}
        onRetry={handleRetry}
        onClose={() => setSelected(null)}
      />
    </div>
  )
}

/** Platform administrators only: worker, provider and daily-limit state. */
function SystemPanel({ summary }: { summary: Summary }) {
  const worker = summary.worker!
  const w = WORKER_LABEL[worker.state] ?? { label: worker.state, tone: 'neutral' as StatusTone }
  const provider = summary.provider
  const quota = summary.quota
  const providerTone: StatusTone =
    provider?.state === 'refusing' ? 'danger' : provider?.state === 'accepting' ? 'success' : 'neutral'
  const providerLabel =
    provider?.state === 'refusing' ? 'Refusing' : provider?.state === 'accepting' ? 'Accepting' : 'No sends in 24 h'
  const oldest = summary.counts.oldest_queued_minutes
  return (
    <section className="rounded-xl border border-border-soft bg-surface p-4 shadow-card" aria-label="Email system status">
      <dl className="grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
        <div>
          <dt className="text-xs text-text-muted">Email worker</dt>
          <dd className="mt-1 flex flex-wrap items-center gap-2">
            <Badge tone={w.tone}>{w.label}</Badge>
            <span className="text-xs text-text-muted">seen {ago(worker.seen_seconds_ago)}</span>
          </dd>
          {worker.paused_until ? (
            <dd className="mt-1 text-xs text-text-muted">Next try {formatKathmandu(worker.paused_until)}</dd>
          ) : null}
        </div>
        <div>
          <dt className="text-xs text-text-muted">Email provider</dt>
          <dd className="mt-1 flex flex-wrap items-center gap-2">
            <Badge tone={providerTone}>{providerLabel}</Badge>
            <span className="text-xs text-text-muted">mode {worker.mode ?? summary.mode}</span>
          </dd>
        </div>
        <div>
          <dt className="text-xs text-text-muted">Daily limit (UTC day)</dt>
          <dd className="mt-1 font-medium tabular-nums text-text">
            {quota ? `${quota.remaining.toLocaleString('en-US')} of ${quota.limit.toLocaleString('en-US')} left` : '—'}
          </dd>
        </div>
        <div>
          <dt className="text-xs text-text-muted">Last 24 hours</dt>
          <dd className="mt-1 text-text">
            <span className="tabular-nums">{summary.counts.accepted_24h ?? 0}</span> accepted ·{' '}
            <span className="tabular-nums">{summary.counts.failed_24h ?? 0}</span> failed
            {oldest !== null && oldest !== undefined ? (
              <span className="block text-xs text-text-muted">oldest queued: {oldest} min</span>
            ) : null}
          </dd>
        </div>
      </dl>
      {provider?.state === 'refusing' && provider.error ? (
        <div className="mt-3">
          <Alert variant="warning">
            <span className="break-words">{provider.error}</span>
          </Alert>
        </div>
      ) : null}
      {worker.state === 'never_seen' || worker.state === 'stopped' || worker.state === 'not_responding' ? (
        <p className="mt-3 text-xs text-text-muted">
          Queued email is not sent while the worker is not running. Member invitations and verification links are still attempted right
          away.
        </p>
      ) : null}
    </section>
  )
}

type Preview = { subject: string; html: string | null; text: string | null; note: string | null }

function EmailDetails({
  row,
  basePath,
  maxAttempts,
  retrying,
  retryBusy,
  onRetry,
  onClose,
}: {
  row: EmailLogRow | null
  basePath: string
  maxAttempts: number
  retrying: boolean
  retryBusy: boolean
  onRetry: (row: EmailLogRow) => void
  onClose: () => void
}) {
  const [preview, setPreview] = useState<{ id: number; data: Preview } | null>(null)
  const [previewError, setPreviewError] = useState<{ id: number; message: string } | null>(null)
  const [showText, setShowText] = useState(false)
  const rowId = row?.id ?? null

  useEffect(() => {
    if (rowId === null) return
    let alive = true
    api
      .get<Preview>(`${basePath}/${rowId}/preview`, undefined, { fresh: true })
      .then((p) => {
        if (alive) setPreview({ id: rowId, data: p })
      })
      .catch((err) => {
        if (alive) setPreviewError({ id: rowId, message: err instanceof ApiError ? err.message : 'The preview could not be loaded.' })
      })
    return () => {
      alive = false
    }
  }, [rowId, basePath])

  if (!row) return null
  const s = shownStatus(row, maxAttempts)
  const shown = preview?.id === row.id ? preview.data : null
  const failedPreview = previewError?.id === row.id ? previewError.message : null
  return (
    <Modal
      open
      onClose={() => {
        setShowText(false)
        onClose()
      }}
      title={row.subject}
      description={humanizeTemplateKey(row.template_key)}
      size="lg"
      showClose
      footer={
        <>
          {row.status === 'failed' ? (
            <Button type="button" variant="secondary" loading={retrying} disabled={retryBusy && !retrying} onClick={() => onRetry(row)}>
              Retry
            </Button>
          ) : null}
          <Button
            type="button"
            variant="primary"
            onClick={() => {
              setShowText(false)
              onClose()
            }}
          >
            Close
          </Button>
        </>
      }
    >
      <dl className="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
        <div>
          <dt className="text-xs text-text-muted">Recipient</dt>
          <dd className="break-all">{row.recipient_email}</dd>
        </div>
        <div>
          <dt className="text-xs text-text-muted">Status</dt>
          <dd>
            <Badge tone={s.tone}>{s.label}</Badge>
            <p className="mt-1 text-xs text-text-muted">{s.explain}</p>
          </dd>
        </div>
        <div>
          <dt className="text-xs text-text-muted">Queued</dt>
          <dd>{formatKathmandu(row.queued_at)}</dd>
        </div>
        <div>
          <dt className="text-xs text-text-muted">Attempts</dt>
          <dd className="tabular-nums">
            {row.attempts} of {maxAttempts}
          </dd>
        </div>
        {row.updated_at ? (
          <div>
            <dt className="text-xs text-text-muted">Last change</dt>
            <dd>{formatKathmandu(row.updated_at)}</dd>
          </div>
        ) : null}
        {row.status === 'failed' && row.next_attempt_at && row.attempts < maxAttempts && !row.held ? (
          <div>
            <dt className="text-xs text-text-muted">Next automatic try</dt>
            <dd>{formatKathmandu(row.next_attempt_at)}</dd>
          </div>
        ) : null}
        {row.sent_at ? (
          <div>
            <dt className="text-xs text-text-muted">Accepted by provider</dt>
            <dd>{formatKathmandu(row.sent_at)}</dd>
          </div>
        ) : null}
      </dl>
      {row.error_message ? (
        <div className="mt-4">
          <Alert variant={row.status === 'queued' ? 'warning' : 'danger'}>
            <span className="break-words">{row.error_message}</span>
          </Alert>
        </div>
      ) : null}

      <div className="mt-5">
        <div className="flex items-center justify-between gap-3">
          <h3 className="text-sm font-semibold text-text">Preview</h3>
          {shown?.html ? (
            <Button type="button" variant="ghost" size="sm" onClick={() => setShowText((v) => !v)} aria-pressed={showText}>
              {showText ? 'Show formatted' : 'Show plain text'}
            </Button>
          ) : null}
        </div>
        <p className="mt-1 text-xs text-text-muted">Links that sign people in are hidden in this preview.</p>
        <div className="mt-2 overflow-hidden rounded-lg border border-border-soft">
          {failedPreview ? (
            <p className="p-4 text-sm text-danger-ink">{failedPreview}</p>
          ) : !shown ? (
            <p className="p-4 text-sm text-text-muted">Loading the preview…</p>
          ) : shown.note ? (
            <p className="p-4 text-sm text-text-muted">{shown.note}</p>
          ) : showText ? (
            <pre className="max-h-80 overflow-auto whitespace-pre-wrap p-4 text-xs text-text">{shown.text}</pre>
          ) : (
            // Rendered without scripts, forms or navigation: the HTML comes from templates and escaped values.
            <iframe title="Email preview" sandbox="" srcDoc={shown.html ?? ''} className="h-80 w-full bg-white" />
          )}
        </div>
      </div>
    </Modal>
  )
}
