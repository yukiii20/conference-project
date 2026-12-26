import { useEffect, useState } from 'react'
import { BarChart3 } from 'lucide-react'
import { api, ApiError } from '../../../lib/api'
import { Alert, Badge, Button } from '../../../components/ui'

export type LivePoll = {
  id: string
  question: string
  status: 'open' | 'closed'
  allow_multiple: boolean
  max_choices: number | null
  allow_vote_change: boolean
  results_visibility: 'live' | 'after_close' | 'hidden'
  results_visible: boolean
  ballots: number
  options: { id: string; label: string; votes?: number }[]
  my_choices?: string[]
}

/** Share of ballots for one option, as a whole percentage (0 when nobody voted). */
export function share(votes: number | undefined, ballots: number): number {
  if (!votes || ballots <= 0) return 0
  return Math.round((votes * 100) / ballots)
}

/** Results as horizontal bars: readable on a phone and on a projector, with text for screen readers. */
export function PollResults({ poll, large = false }: { poll: LivePoll; large?: boolean }) {
  return (
    <ul className={`space-y-2 ${large ? 'text-2xl' : 'text-sm'}`} aria-label="Results">
      {poll.options.map((o) => {
        const pct = share(o.votes, poll.ballots)
        const mine = poll.my_choices?.includes(o.id)
        return (
          <li key={o.id}>
            <div className="flex items-baseline justify-between gap-2">
              <span className="min-w-0 break-words text-text">
                {o.label}
                {mine ? <span className="ml-2 text-xs text-text-muted">(your answer)</span> : null}
              </span>
              <span className="shrink-0 font-semibold tabular-nums text-text">
                {o.votes ?? 0} · {pct}%
              </span>
            </div>
            <div className={`mt-1 overflow-hidden rounded-full bg-surface-muted ${large ? 'h-5' : 'h-2.5'}`} aria-hidden="true">
              <div className="h-full rounded-full bg-button transition-[width] duration-500" style={{ width: `${pct}%` }} />
            </div>
          </li>
        )
      })}
    </ul>
  )
}

/**
 * The session's current poll for a participant: choose, submit (one request at a time; the server enforces one
 * ballot), clear confirmation, change only when allowed, results only as the organisers decided. Nobody else's
 * vote is ever shown.
 */
export function PollCard({ conferenceId, poll, canVote, onVoted }: { conferenceId: string; poll: LivePoll; canVote: boolean; onVoted: () => void }) {
  const [selected, setSelected] = useState<string[]>(poll.my_choices ?? [])
  const [busy, setBusy] = useState(false)
  const [message, setMessage] = useState<{ text: string; error: boolean } | null>(null)
  const voted = (poll.my_choices?.length ?? 0) > 0
  const [editing, setEditing] = useState(!voted)

  // A new poll (or my choices arriving from the server) resets the form.
  useEffect(() => {
    setSelected(poll.my_choices ?? [])
    setEditing((poll.my_choices?.length ?? 0) === 0)
    setMessage(null)
  }, [poll.id]) // eslint-disable-line react-hooks/exhaustive-deps

  const limit = poll.allow_multiple ? (poll.max_choices ?? poll.options.length) : 1
  const open = poll.status === 'open'
  const inputType = poll.allow_multiple ? 'checkbox' : 'radio'

  function toggle(id: string) {
    setMessage(null)
    if (!poll.allow_multiple) return setSelected([id])
    setSelected((current) => (current.includes(id) ? current.filter((x) => x !== id) : current.length >= limit ? current : [...current, id]))
  }

  async function submit(e: React.FormEvent) {
    e.preventDefault()
    if (busy) return
    if (selected.length === 0) return setMessage({ text: 'Choose an answer first.', error: true })
    setBusy(true)
    setMessage(null)
    try {
      await api.put(`/conferences/${conferenceId}/audience/polls/${poll.id}/vote`, { option_ids: selected })
      setMessage({ text: 'Your vote has been recorded.', error: false })
      setEditing(false)
      onVoted()
    } catch (err) {
      const text = err instanceof ApiError ? (err.status === 0 ? `${err.message} Your vote was not recorded.` : err.message) : 'Could not record your vote.'
      setMessage({ text, error: true })
      if (err instanceof ApiError && (err.code === 'already_voted' || err.code === 'poll_closed')) onVoted()
    } finally {
      setBusy(false)
    }
  }

  return (
    <section className="mt-4 rounded-xl border border-border bg-surface p-4" aria-labelledby={`poll-${poll.id}`}>
      <div className="flex items-start gap-2">
        <BarChart3 size={18} aria-hidden="true" className="mt-0.5 shrink-0 text-button-ink" />
        <div className="min-w-0 flex-1">
          <p className="text-xs text-text-muted">
            Poll · {open ? <span className="font-medium text-success-ink">voting open</span> : 'voting closed'} · {poll.ballots} {poll.ballots === 1 ? 'vote' : 'votes'}
          </p>
          <h2 id={`poll-${poll.id}`} className="mt-0.5 break-words font-display text-base font-semibold text-text">
            {poll.question}
          </h2>
        </div>
      </div>

      {open && canVote && editing ? (
        <form onSubmit={submit} className="mt-3">
          <fieldset>
            <legend className="text-xs text-text-muted">{poll.allow_multiple ? `Choose up to ${limit}.` : 'Choose one.'}</legend>
            <div className="mt-2 space-y-2">
              {poll.options.map((o) => (
                <label key={o.id} className={`flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border px-3 py-2 text-sm ${selected.includes(o.id) ? 'border-button bg-indigo-soft' : 'border-border'}`}>
                  <input type={inputType} name={`poll-${poll.id}`} value={o.id} checked={selected.includes(o.id)} onChange={() => toggle(o.id)} className="h-4 w-4" />
                  <span className="break-words text-text">{o.label}</span>
                </label>
              ))}
            </div>
          </fieldset>
          <Button type="submit" className="mt-3 w-full sm:w-auto" loading={busy} disabled={busy || selected.length === 0}>
            {voted ? 'Change my vote' : 'Submit vote'}
          </Button>
        </form>
      ) : null}

      {open && canVote && !editing ? (
        <div className="mt-3 flex flex-wrap items-center gap-2">
          <Badge tone="success">You voted</Badge>
          {poll.allow_vote_change ? (
            <Button variant="secondary" size="sm" onClick={() => setEditing(true)}>
              Change my vote
            </Button>
          ) : (
            <span className="text-xs text-text-muted">Votes in this poll cannot be changed.</span>
          )}
        </div>
      ) : null}

      {open && !canVote ? (
        <div className="mt-3">
          <Alert variant="info">Voting needs a confirmed registration for this conference.</Alert>
        </div>
      ) : null}

      {message ? (
        <p className={`mt-2 text-sm ${message.error ? 'text-danger-ink' : 'text-success-ink'}`} role={message.error ? 'alert' : 'status'}>
          {message.text}
        </p>
      ) : null}

      <div className="mt-4">
        {poll.results_visible ? (
          <PollResults poll={poll} />
        ) : (
          <p className="text-xs text-text-muted">
            {poll.results_visibility === 'after_close' ? 'Results are shown when voting closes.' : 'The organisers are not showing results for this poll.'}
          </p>
        )}
      </div>
    </section>
  )
}
