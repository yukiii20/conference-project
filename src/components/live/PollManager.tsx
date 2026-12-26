import { useState } from 'react'
import { Plus, Trash2, X } from 'lucide-react'
import { API_BASE, api, ApiError } from '../../lib/api'
import { Badge, Button, ConfirmDialog, Input, Select } from '../ui'
import { PollResults, type LivePoll } from '../../pages/portal/audience/PollCard'

export type ModeratorPoll = Omit<LivePoll, 'status'> & { status: 'draft' | 'open' | 'closed'; opened_at: string | null; closed_at: string | null }

type Draft = {
  question: string
  options: string[]
  allow_multiple: boolean
  max_choices: string
  allow_vote_change: boolean
  results_visibility: 'live' | 'after_close' | 'hidden'
}

const EMPTY: Draft = { question: '', options: ['', ''], allow_multiple: false, max_choices: '', allow_vote_change: false, results_visibility: 'after_close' }
const VISIBILITY: Record<Draft['results_visibility'], string> = { live: 'Show results live', after_close: 'Show results when voting closes', hidden: 'Moderators only' }

/** Client-side check of a poll draft (the server checks the same and more). Returns a message, or null if fine. */
export function pollDraftProblem(d: Pick<Draft, 'question' | 'options' | 'allow_multiple' | 'max_choices'>): string | null {
  const options = d.options.map((o) => o.trim()).filter(Boolean)
  if (d.question.trim().length < 3) return 'Write a question of at least 3 characters.'
  if (options.length < 2) return 'Add at least two answer options.'
  if (new Set(options.map((o) => o.toLowerCase())).size !== options.length) return 'Each answer option must be different.'
  if (d.allow_multiple && d.max_choices !== '') {
    const n = Number(d.max_choices)
    if (!Number.isInteger(n) || n < 2 || n > options.length) return `The limit must be between 2 and ${options.length}.`
  }
  return null
}

/** Create, edit (drafts only), open, close and export the polls of one session. */
export function PollManager({ conferenceId, sessionId, polls, onChanged }: { conferenceId: string; sessionId: string; polls: ModeratorPoll[]; onChanged: () => void }) {
  const base = `/conferences/${conferenceId}/sessions/${sessionId}/polls`
  const [draft, setDraft] = useState<Draft | null>(null)
  const [editingId, setEditingId] = useState<string | null>(null)
  const [busy, setBusy] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [confirmDelete, setConfirmDelete] = useState<ModeratorPoll | null>(null)

  async function act(key: string, fn: () => Promise<unknown>) {
    setBusy(key)
    setError(null)
    try {
      await fn()
      onChanged()
      return true
    } catch (err) {
      setError(err instanceof ApiError ? err.message : 'Could not save. Check your connection and try again.')
      return false
    } finally {
      setBusy(null)
    }
  }

  async function save(e: React.FormEvent) {
    e.preventDefault()
    if (!draft) return
    const problem = pollDraftProblem(draft)
    if (problem) return setError(problem)
    const body = {
      question: draft.question.trim(),
      options: draft.options.map((o) => o.trim()).filter(Boolean),
      allow_multiple: draft.allow_multiple,
      max_choices: draft.allow_multiple && draft.max_choices !== '' ? Number(draft.max_choices) : null,
      allow_vote_change: draft.allow_vote_change,
      results_visibility: draft.results_visibility,
    }
    const ok = await act('save', () => (editingId ? api.put(`${base}/${editingId}`, body) : api.post(base, body)))
    if (ok) {
      setDraft(null)
      setEditingId(null)
    }
  }

  function edit(p: ModeratorPoll) {
    setEditingId(p.id)
    setDraft({
      question: p.question,
      options: p.options.map((o) => o.label),
      allow_multiple: p.allow_multiple,
      max_choices: p.max_choices === null ? '' : String(p.max_choices),
      allow_vote_change: p.allow_vote_change,
      results_visibility: p.results_visibility,
    })
  }

  return (
    <section className="mt-6" aria-labelledby="polls-heading">
      <div className="flex items-center justify-between gap-2">
        <h2 id="polls-heading" className="font-display text-base font-semibold text-text">
          Polls
        </h2>
        {!draft ? (
          <Button size="sm" variant="secondary" iconLeft={<Plus size={16} aria-hidden="true" />} onClick={() => { setEditingId(null); setDraft(EMPTY) }}>
            New poll
          </Button>
        ) : null}
      </div>
      {error ? (
        <p className="mt-2 text-sm text-danger-ink" role="alert">
          {error}
        </p>
      ) : null}

      {draft ? (
        <form onSubmit={save} className="mt-3 space-y-3 rounded-xl border border-border bg-surface p-4">
          <label className="block text-sm font-medium text-text">
            Question
            <Input className="mt-1" value={draft.question} maxLength={300} onChange={(e) => setDraft({ ...draft, question: e.target.value })} />
          </label>
          <fieldset>
            <legend className="text-sm font-medium text-text">Answer options</legend>
            <div className="mt-1 space-y-2">
              {draft.options.map((o, i) => (
                <div key={i} className="flex gap-2">
                  <Input aria-label={`Option ${i + 1}`} value={o} maxLength={200} onChange={(e) => setDraft({ ...draft, options: draft.options.map((x, j) => (j === i ? e.target.value : x)) })} />
                  {draft.options.length > 2 ? (
                    <Button type="button" variant="ghost" size="sm" aria-label={`Remove option ${i + 1}`} onClick={() => setDraft({ ...draft, options: draft.options.filter((_, j) => j !== i) })}>
                      <X size={16} aria-hidden="true" />
                    </Button>
                  ) : null}
                </div>
              ))}
            </div>
            {draft.options.length < 10 ? (
              <Button type="button" variant="ghost" size="sm" className="mt-1" onClick={() => setDraft({ ...draft, options: [...draft.options, ''] })}>
                Add option
              </Button>
            ) : null}
          </fieldset>
          <label className="flex min-h-10 items-center gap-2 text-sm text-text">
            <input type="checkbox" checked={draft.allow_multiple} onChange={(e) => setDraft({ ...draft, allow_multiple: e.target.checked, max_choices: '' })} />
            Allow more than one answer
          </label>
          {draft.allow_multiple ? (
            <label className="block text-sm text-text">
              At most (optional)
              <Input className="mt-1 w-28" inputMode="numeric" value={draft.max_choices} onChange={(e) => setDraft({ ...draft, max_choices: e.target.value.replace(/\D/g, '') })} />
            </label>
          ) : null}
          <label className="flex min-h-10 items-center gap-2 text-sm text-text">
            <input type="checkbox" checked={draft.allow_vote_change} onChange={(e) => setDraft({ ...draft, allow_vote_change: e.target.checked })} />
            Let people change their vote while voting is open
          </label>
          <label className="block text-sm text-text">
            Results
            <Select className="mt-1" value={draft.results_visibility} onChange={(e) => setDraft({ ...draft, results_visibility: e.target.value as Draft['results_visibility'] })}>
              {Object.entries(VISIBILITY).map(([k, v]) => (
                <option key={k} value={k}>
                  {v}
                </option>
              ))}
            </Select>
          </label>
          <div className="flex flex-wrap gap-2">
            <Button type="submit" loading={busy === 'save'}>
              {editingId ? 'Save draft' : 'Create draft'}
            </Button>
            <Button type="button" variant="secondary" onClick={() => { setDraft(null); setEditingId(null); setError(null) }}>
              Cancel
            </Button>
          </div>
        </form>
      ) : null}

      {polls.length === 0 && !draft ? <p className="mt-2 text-sm text-text-muted">No polls in this session yet.</p> : null}
      <ul className="mt-3 space-y-3">
        {polls.map((p) => (
          <li key={p.id} className="rounded-xl border border-border bg-surface p-4">
            <div className="flex flex-wrap items-center gap-2">
              <Badge tone={p.status === 'open' ? 'success' : p.status === 'draft' ? 'neutral' : 'info'}>{p.status === 'open' ? 'Voting open' : p.status === 'draft' ? 'Draft' : 'Closed'}</Badge>
              <span className="text-xs text-text-muted">
                {p.ballots} {p.ballots === 1 ? 'vote' : 'votes'} · {p.allow_multiple ? `multiple choice${p.max_choices ? ` (max ${p.max_choices})` : ''}` : 'one answer'}
                {p.allow_vote_change ? ' · changes allowed' : ''}
              </span>
            </div>
            <p className="mt-1 break-words font-medium text-text">{p.question}</p>
            {p.status === 'draft' ? (
              <ol className="mt-2 list-decimal pl-5 text-sm text-text">
                {p.options.map((o) => (
                  <li key={o.id}>{o.label}</li>
                ))}
              </ol>
            ) : (
              <div className="mt-3">
                <PollResults poll={{ ...p, status: p.status === 'open' ? 'open' : 'closed' }} />
              </div>
            )}
            <div className="mt-3 flex flex-wrap gap-2">
              {p.status === 'draft' ? (
                <>
                  <Button size="sm" loading={busy === `open-${p.id}`} onClick={() => act(`open-${p.id}`, () => api.post(`${base}/${p.id}/open`))}>
                    Open voting
                  </Button>
                  <Button size="sm" variant="secondary" onClick={() => edit(p)}>
                    Edit
                  </Button>
                  <Button size="sm" variant="ghost" iconLeft={<Trash2 size={14} aria-hidden="true" />} onClick={() => setConfirmDelete(p)}>
                    Delete
                  </Button>
                </>
              ) : null}
              {p.status === 'open' ? (
                <Button size="sm" loading={busy === `close-${p.id}`} onClick={() => act(`close-${p.id}`, () => api.post(`${base}/${p.id}/close`))}>
                  Close voting
                </Button>
              ) : null}
              {p.status !== 'draft' ? (
                <>
                  <Select
                    aria-label="Who sees the results"
                    className="w-auto text-sm"
                    value={p.results_visibility}
                    onChange={(e) => act(`vis-${p.id}`, () => api.patch(`${base}/${p.id}/visibility`, { results_visibility: e.target.value }))}
                  >
                    {Object.entries(VISIBILITY).map(([k, v]) => (
                      <option key={k} value={k}>
                        {v}
                      </option>
                    ))}
                  </Select>
                  <a className="inline-flex min-h-9 items-center rounded-lg border border-border px-3 text-sm text-text" href={`${API_BASE}${base}/${p.id}/export.csv`}>
                    Export results
                  </a>
                </>
              ) : null}
            </div>
          </li>
        ))}
      </ul>
      <ConfirmDialog
        open={confirmDelete !== null}
        title="Delete this draft poll?"
        message="Only drafts can be deleted. Opened polls are kept as a record."
        confirmLabel="Delete"
        onConfirm={async () => {
          if (confirmDelete && (await act(`del-${confirmDelete.id}`, () => api.del(`${base}/${confirmDelete.id}`)))) setConfirmDelete(null)
        }}
        onCancel={() => setConfirmDelete(null)}
        busy={busy !== null}
      />
    </section>
  )
}
