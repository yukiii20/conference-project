import { useEffect } from 'react'
import { useParams } from 'react-router-dom'
import { Star } from 'lucide-react'
import { useLivePoll } from '../lib/useLivePoll'
import { publicImageUrl } from '../lib/storage'
import { ErrorState, SkeletonText } from '../components/ui'
import { PollResults, type LivePoll } from './portal/audience/PollCard'

type DisplayQuestion = { id: string; body: string; vote_count: number; is_highlighted: boolean; status: string }
type Data = {
  conference: { name: string; short_name: string | null; primary_color: string | null; logo_path: string | null }
  session: { id: string; title: string }
  room: { open: boolean }
  questions: DisplayQuestion[]
  poll: LivePoll | null
}

/**
 * /display/:conferenceId/:sessionId - read-only projector view for a session: the open (or just closed) poll with
 * its totals when the organisers show them, and the approved questions, highlighted first. No names are sent to
 * this page at all, so nothing private can appear on the screen. Opened by a chair or organiser (server-checked).
 */
export function LiveDisplayPage() {
  const { conferenceId = '', sessionId = '' } = useParams()
  const live = useLivePoll<Data>(`/conferences/${conferenceId}/sessions/${sessionId}/live/display`, { intervalMs: 4_000, maxIntervalMs: 30_000 })
  const data = live.data

  useEffect(() => {
    if (data) document.title = `${data.session.title} · ${data.conference.short_name ?? data.conference.name}`
  }, [data])

  if (live.error && !data) {
    return (
      <div className="flex min-h-dvh items-center justify-center bg-page-bg p-8">
        <ErrorState message={live.error.status === 401 ? 'Sign in as the session chair or an organiser, then reload this page.' : live.error.message} onRetry={live.refresh} />
      </div>
    )
  }
  if (!data) {
    return (
      <div className="min-h-dvh bg-page-bg p-10">
        <SkeletonText lines={8} />
      </div>
    )
  }
  const accent = data.conference.primary_color ?? undefined
  const logo = publicImageUrl(data.conference.logo_path)
  const poll = data.poll

  return (
    <div className="min-h-dvh bg-page-bg text-text">
      <header className="flex items-center gap-5 border-b-4 px-10 py-6" style={{ borderColor: accent }}>
        {logo ? <img src={logo} alt="" className="h-16 w-auto" /> : null}
        <div className="min-w-0">
          <p className="text-xl text-text-muted">{data.conference.name}</p>
          <h1 className="font-display text-4xl font-semibold leading-tight">{data.session.title}</h1>
        </div>
        {live.error ? <span className="ml-auto text-base text-text-muted">Reconnecting…</span> : null}
      </header>
      <main className={`grid gap-10 px-10 py-8 ${poll ? 'lg:grid-cols-2' : ''}`}>
        {poll ? (
          <section aria-labelledby="display-poll">
            <p className="text-xl text-text-muted">{poll.status === 'open' ? 'Poll · voting open' : 'Poll · final results'}</p>
            <h2 id="display-poll" className="mt-1 font-display text-4xl font-semibold leading-tight">
              {poll.question}
            </h2>
            <p className="mt-2 text-2xl text-text-muted">
              {poll.ballots} {poll.ballots === 1 ? 'response' : 'responses'}
            </p>
            <div className="mt-6">
              {poll.results_visible ? (
                <PollResults poll={poll} large />
              ) : (
                <ul className="space-y-3 text-3xl">
                  {poll.options.map((o) => (
                    <li key={o.id} className="rounded-xl bg-surface px-5 py-3">
                      {o.label}
                    </li>
                  ))}
                </ul>
              )}
            </div>
          </section>
        ) : null}
        <section aria-labelledby="display-questions">
          <h2 id="display-questions" className="font-display text-3xl font-semibold">
            Questions {data.room.open ? '' : '(closed)'}
          </h2>
          {data.questions.length === 0 ? (
            <p className="mt-4 text-2xl text-text-muted">No questions yet.</p>
          ) : (
            <ol className="mt-4 space-y-4">
              {data.questions.map((q) => (
                <li key={q.id} className={`flex gap-5 rounded-2xl bg-surface p-5 ${q.is_highlighted ? 'ring-4' : ''}`} style={q.is_highlighted ? { ['--tw-ring-color' as string]: accent } : undefined}>
                  <span className="flex w-20 shrink-0 flex-col items-center justify-center rounded-xl bg-indigo-soft text-button-ink">
                    <span className="text-3xl font-semibold leading-none">{q.vote_count}</span>
                    <span className="text-sm">votes</span>
                  </span>
                  <p className="min-w-0 flex-1 whitespace-pre-line break-words text-3xl leading-snug">
                    {q.is_highlighted ? <Star className="mr-2 inline" size={28} aria-label="Highlighted" /> : null}
                    {q.body}
                  </p>
                </li>
              ))}
            </ol>
          )}
        </section>
      </main>
    </div>
  )
}
