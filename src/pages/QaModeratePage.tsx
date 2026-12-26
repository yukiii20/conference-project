import { useState } from 'react'
import { useParams } from 'react-router-dom'
import { Check, EyeOff, MonitorPlay, RotateCcw, Star, Trash2, X } from 'lucide-react'
import { API_BASE, api, ApiError } from '../lib/api'
import { formatKathmanduTime } from '../lib/datetime'
import { useLivePoll } from '../lib/useLivePoll'
import { Badge, ConfirmDialog, EmptyState, ErrorState, Select, SkeletonText } from '../components/ui'
import { PollManager, type ModeratorPoll } from '../components/live/PollManager'
import { DirtyGuardProvider, GuardedLink, useDirtyGuard } from './convenor/DirtyGuard'

type Status = 'pending' | 'visible' | 'answered' | 'hidden'
type Question = {
  id: string
  body: string
  author_name: string | null
  asked_by: string
  is_anonymous: boolean
  status: Status
  vote_count: number
  is_highlighted: boolean
  created_at: string
}

type Data = {
  session: { id: string; title: string; starts_at: string; ends_at: string; status: string }
  room: { state: 'scheduled' | 'open' | 'closed'; open: boolean; premoderation: boolean; opens_at: string; closes_at: string }
  counts: Record<Status, number>
  questions: Question[]
  polls: ModeratorPoll[]
}

type HistoryEntry = { action: string; new_values: string | { status?: string; highlighted?: boolean } | null; occurred_at: string; moderator: string | null; body: string }

type Filter = 'pending' | 'open' | 'answered' | 'hidden' | 'all'
const POLL_MS = 5_000
const ACTIONS: Record<string, string> = {
  'qa.question_moderated': 'changed status',
  'qa.question_highlighted': 'highlight',
  'qa.question_deleted': 'deleted',
}

/**
 * /moderate/:conferenceId/:sessionId - the chair's live Q&A and poll view, made for holding a phone at the
 * lectern: big text, top-voted first, one tap to approve, highlight, mark answered, hide or delete. Refreshes
 * every 5 seconds while visible. Chairs of this session, convenors and managers only (checked by the server).
 */
export function QaModeratePage() {
  // A poll being written is not lost by leaving or closing the page by mistake (same guard as the organiser portal).
  return (
    <DirtyGuardProvider>
      <QaModeratePageInner />
    </DirtyGuardProvider>
  )
}

function QaModeratePageInner() {
  const { beginEdit, markDirty } = useDirtyGuard()
  const { conferenceId = '', sessionId = '' } = useParams()
  const [sort, setSort] = useState<'votes' | 'recent'>('votes')
  const [filter, setFilter] = useState<Filter>('open')
  const [busyId, setBusyId] = useState<string | null>(null)
  const [actionError, setActionError] = useState<string | null>(null)
  const [confirmDelete, setConfirmDelete] = useState<Question | null>(null)
  const [history, setHistory] = useState<HistoryEntry[] | null>(null)

  const sessionBase = `/conferences/${conferenceId}/sessions/${sessionId}`
  const base = `${sessionBase}/questions`
  const live = useLivePoll<Data>(`${sessionBase}/live/moderate`, { intervalMs: POLL_MS, query: { sort } })
  const data = live.data

  async function act(id: string, fn: () => Promise<unknown>, failure: string) {
    setBusyId(id)
    setActionError(null)
    try {
      await fn()
      await live.refresh()
    } catch (err) {
      setActionError(err instanceof ApiError ? err.message : failure)
    } finally {
      setBusyId(null)
    }
  }
  const setStatus = (q: Question, status: 'visible' | 'answered' | 'hidden') => act(q.id, () => api.patch(`${base}/${q.id}`, { status }), 'Could not update this question.')
  const highlight = (q: Question) => act(q.id, () => api.patch(`${base}/${q.id}/highlight`, { highlighted: !q.is_highlighted }), 'Could not update this question.')
  const room = (body: Record<string, unknown>) => act('room', () => api.put(`${sessionBase}/qa-settings`, body), 'Could not change the Q&A settings.')
  async function remove(q: Question) {
    await act(q.id, () => api.del(`${base}/${q.id}`), 'Could not delete this question.')
    setConfirmDelete(null)
  }
  async function loadHistory() {
    try {
      setHistory((await api.get<{ history: HistoryEntry[] }>(`${base}/history`, undefined, { fresh: true })).history)
    } catch (err) {
      setActionError(err instanceof ApiError ? err.message : 'Could not load the history.')
    }
  }

  const visible = (data?.questions ?? []).filter((q) => (filter === 'all' ? true : filter === 'open' ? q.status === 'visible' : q.status === filter))
  const counts = { pending: data?.counts.pending ?? 0, open: data?.counts.visible ?? 0, answered: data?.counts.answered ?? 0, hidden: data?.counts.hidden ?? 0 }
  const tabs: Filter[] = data?.room.premoderation || counts.pending > 0 ? ['pending', 'open', 'answered', 'hidden', 'all'] : ['open', 'answered', 'hidden', 'all']

  return (
    <div
      className="min-h-dvh bg-page-bg px-4 py-4"
      onFocusCapture={beginEdit}
      onPointerDownCapture={beginEdit}
      onKeyDownCapture={beginEdit}
      onChangeCapture={markDirty}
      onInputCapture={markDirty}
    >
      <main className="mx-auto w-full max-w-xl">
        {live.error && !data ? (
          live.error.status === 401 ? (
            <ErrorState message="Sign in to moderate this session." />
          ) : (
            <ErrorState message={live.error.message} onRetry={live.error.status === 403 ? undefined : live.refresh} />
          )
        ) : !data ? (
          <SkeletonText lines={6} />
        ) : (
          <>
            <header className="sticky top-0 z-10 -mx-4 border-b border-border-soft bg-page-bg/95 px-4 pb-3 backdrop-blur">
              <p className="text-xs text-text-muted">
                Q&A · {formatKathmanduTime(data.session.starts_at)}–{formatKathmanduTime(data.session.ends_at)} ·{' '}
                {data.room.open ? <span className="font-medium text-success-ink">open</span> : 'closed'}
                {data.room.state !== 'scheduled' ? ' (set by a moderator)' : ''}
                {live.error ? <span className="ml-1 text-danger-ink"> · connection problem, retrying</span> : null}
              </p>
              <h1 className="font-display text-lg font-semibold text-text">{data.session.title}</h1>
              <div className="mt-2 flex flex-wrap items-center gap-2 text-sm">
                <Select aria-label="Questions are" className="w-auto text-sm" value={data.room.state} disabled={busyId === 'room'} onChange={(e) => room({ qa_state: e.target.value })}>
                  <option value="scheduled">Open during the session (automatic)</option>
                  <option value="open">Open now</option>
                  <option value="closed">Closed</option>
                </Select>
                <label className="flex min-h-10 items-center gap-2 text-text">
                  <input type="checkbox" checked={data.room.premoderation} disabled={busyId === 'room'} onChange={(e) => room({ qa_premoderation: e.target.checked })} />
                  Approve before showing
                </label>
                <a className="ml-auto inline-flex min-h-10 items-center gap-1.5 rounded-full bg-surface px-3 text-text" href={`/display/${conferenceId}/${sessionId}`} target="_blank" rel="noreferrer">
                  <MonitorPlay size={16} aria-hidden="true" /> Projector view
                </a>
              </div>
              <div className="mt-2 flex gap-1 overflow-x-auto text-sm" role="tablist">
                {tabs.map((f) => (
                  <button
                    key={f}
                    type="button"
                    role="tab"
                    aria-selected={filter === f}
                    onClick={() => setFilter(f)}
                    className={`min-h-10 shrink-0 rounded-full px-3 capitalize ${filter === f ? 'bg-button text-on-brand' : 'bg-surface text-text'}`}
                  >
                    {f}
                    {f !== 'all' ? ` (${counts[f]})` : ''}
                  </button>
                ))}
                <button type="button" onClick={() => setSort(sort === 'votes' ? 'recent' : 'votes')} className="ml-auto min-h-10 shrink-0 rounded-full bg-surface px-3 text-text">
                  {sort === 'votes' ? 'Top votes' : 'Newest'}
                </button>
              </div>
            </header>
            {actionError ? (
              <p className="mt-2 text-sm text-danger-ink" role="alert">
                {actionError}
              </p>
            ) : null}
            {visible.length === 0 ? (
              <EmptyState title={filter === 'pending' ? 'Nothing waiting for approval' : filter === 'open' ? 'No open questions' : 'Nothing here'} message="New questions appear here automatically." />
            ) : (
              <ul className="mt-3 space-y-3">
                {visible.map((q) => (
                  <li key={q.id} className={`rounded-xl border bg-surface p-4 ${q.is_highlighted ? 'border-button' : 'border-border'} ${q.status === 'hidden' ? 'opacity-60' : ''}`}>
                    <div className="flex items-start gap-3">
                      <span className="flex h-12 w-12 shrink-0 flex-col items-center justify-center rounded-lg bg-indigo-soft text-button-ink">
                        <span className="text-lg font-semibold leading-none">{q.vote_count}</span>
                        <span className="text-[10px]">votes</span>
                      </span>
                      <div className="min-w-0 flex-1">
                        <p className="whitespace-pre-line break-words text-lg leading-snug text-text">{q.body}</p>
                        <p className="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-text-muted">
                          {q.is_anonymous ? `Anonymous to the audience (asked by ${q.asked_by})` : q.asked_by} · {formatKathmanduTime(q.created_at)}
                          {q.status === 'pending' ? <Badge tone="warning">Waiting for approval</Badge> : null}
                          {q.status === 'answered' ? <Badge tone="success">Answered</Badge> : null}
                          {q.status === 'hidden' ? <Badge tone="warning">Hidden</Badge> : null}
                          {q.is_highlighted ? <Badge tone="info">Highlighted</Badge> : null}
                        </p>
                      </div>
                    </div>
                    <div className="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-4">
                      {q.status === 'pending' ? (
                        <>
                          <ActionButton onClick={() => setStatus(q, 'visible')} disabled={busyId === q.id} icon={<Check size={16} />} label="Approve" />
                          <ActionButton onClick={() => setStatus(q, 'hidden')} disabled={busyId === q.id} icon={<X size={16} />} label="Reject" />
                        </>
                      ) : (
                        <>
                          {q.status === 'visible' ? (
                            <ActionButton onClick={() => setStatus(q, 'answered')} disabled={busyId === q.id} icon={<Check size={16} />} label="Answered" />
                          ) : (
                            <ActionButton onClick={() => setStatus(q, 'visible')} disabled={busyId === q.id} icon={<RotateCcw size={16} />} label={q.status === 'hidden' ? 'Show' : 'Reopen'} />
                          )}
                          {q.status !== 'hidden' ? (
                            <ActionButton onClick={() => setStatus(q, 'hidden')} disabled={busyId === q.id} icon={<EyeOff size={16} />} label="Hide" />
                          ) : (
                            <span />
                          )}
                        </>
                      )}
                      {q.status === 'visible' || q.status === 'answered' ? (
                        <ActionButton onClick={() => highlight(q)} disabled={busyId === q.id} icon={<Star size={16} />} label={q.is_highlighted ? 'Unhighlight' : 'Highlight'} />
                      ) : (
                        <span />
                      )}
                      <ActionButton onClick={() => setConfirmDelete(q)} disabled={busyId === q.id} icon={<Trash2 size={16} />} label="Delete" danger />
                    </div>
                  </li>
                ))}
              </ul>
            )}

            <PollManager conferenceId={conferenceId} sessionId={sessionId} polls={data.polls} onChanged={live.refresh} />

            <section className="mt-6 rounded-xl border border-border bg-surface p-4">
              <div className="flex flex-wrap items-center gap-3 text-sm">
                <button type="button" className="underline" onClick={loadHistory}>
                  {history ? 'Refresh moderation history' : 'Show moderation history'}
                </button>
                <a className="underline" href={`${API_BASE}${base}/export.csv`}>
                  Export Q&A report (CSV)
                </a>
              </div>
              {history ? (
                history.length === 0 ? (
                  <p className="mt-2 text-sm text-text-muted">No moderation yet.</p>
                ) : (
                  <ul className="mt-2 space-y-1 text-xs text-text-muted">
                    {history.map((h, i) => {
                      const values = typeof h.new_values === 'string' ? (JSON.parse(h.new_values) as { status?: string; highlighted?: boolean }) : h.new_values
                      const detail = values?.status ?? (values?.highlighted === undefined ? '' : values.highlighted ? 'on' : 'off')
                      return (
                        <li key={i} className="break-words">
                          {formatKathmanduTime(h.occurred_at)} · {h.moderator ?? 'Someone'} {ACTIONS[h.action] ?? h.action} {detail ? `(${detail})` : ''}: “{h.body.slice(0, 80)}”
                        </li>
                      )
                    })}
                  </ul>
                )
              ) : null}
            </section>

            <p className="mt-6 text-center text-xs text-text-muted">
              <GuardedLink to="/portal/session-chair" className="underline">
                Back to my sessions
              </GuardedLink>
            </p>
          </>
        )}
      </main>
      <ConfirmDialog
        open={confirmDelete !== null}
        title="Delete this question?"
        message="It disappears for everyone. This is recorded in the activity log."
        confirmLabel="Delete"
        onConfirm={() => confirmDelete && remove(confirmDelete)}
        onCancel={() => setConfirmDelete(null)}
        busy={busyId !== null}
      />
    </div>
  )
}

function ActionButton({ onClick, disabled, icon, label, danger }: { onClick: () => void; disabled: boolean; icon: React.ReactNode; label: string; danger?: boolean }) {
  return (
    <button
      type="button"
      onClick={onClick}
      disabled={disabled}
      className={`flex min-h-11 items-center justify-center gap-1.5 rounded-lg border text-sm font-medium disabled:opacity-50 ${
        danger ? 'border-danger/30 text-danger-ink' : 'border-border text-text'
      }`}
    >
      <span aria-hidden="true">{icon}</span>
      {label}
    </button>
  )
}
