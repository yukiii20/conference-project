import { useState, memo } from 'react'
import { Link } from 'react-router-dom'
import { ArrowRight, CalendarDays, MapPin, Search, Ticket, X } from 'lucide-react'
import { publicImageUrl } from '../../../lib/storage'
import { DEFAULT_CONFERENCE_COLOR, darken } from '../../../lib/color'
import { formatDateRange } from '../../../lib/datetime'
import { SITE } from '../../../content/site'
import { Reveal } from '../Reveal'
import { ConferenceLogo } from './HomeHero'
import {
  countryName,
  daysUntil,
  placeLabel,
  shortDate,
  STATUS_LABELS,
  todayDateString,
  windowState,
  type Conference,
  type DeadlineWindow,
  type TabId,
} from './homeData'
import { isConferenceEnded } from '../../../lib/conferenceEnded'

type Windows = { abstracts: Map<string, DeadlineWindow>; registration: Map<string, DeadlineWindow> }

function Media({ conference, past }: { conference: Conference; past: boolean }) {
  const accent = conference.primary_color ?? DEFAULT_CONFERENCE_COLOR
  const banner = publicImageUrl(conference.banner_path)
  const [failed, setFailed] = useState(false)
  return (
    // Fills the banner area behind the badges (which set its height: at least h-16, taller only when the badges need it).
    <div className={`absolute inset-0 overflow-hidden ${past ? 'grayscale-[0.55]' : ''}`}>
      {banner && !failed ? (
        <img
          src={banner}
          alt=""
          loading="lazy"
          decoding="async"
          onError={() => setFailed(true)}
          className="h-full w-full object-cover transition-transform duration-700 ease-out group-hover:scale-[1.05]"
        />
      ) : (
        <div
          className="h-full w-full transition-transform duration-700 ease-out group-hover:scale-[1.05]"
          style={{ backgroundImage: `linear-gradient(135deg, ${accent} 0%, ${darken(accent, 0.45)} 100%)` }}
        >
          <div className="absolute inset-0 opacity-[0.18] [background-image:radial-gradient(circle_at_1px_1px,white_1px,transparent_0)] [background-size:16px_16px]" />
          <span className="absolute -bottom-4 right-2 select-none font-display text-[calc(3rem*var(--home-scale,1))] font-semibold leading-none text-white/10" aria-hidden="true">
            {conference.short_name || conference.code}
          </span>
        </div>
      )}
      <div className="absolute inset-0 bg-gradient-to-t from-black/35 via-transparent to-transparent" aria-hidden="true" />
    </div>
  )
}

function AvailabilityLine({ label, window, kind }: { label: string; window: DeadlineWindow | undefined; kind: 'abstracts' | 'registration' }) {
  const state = windowState(window)
  if (state === 'none' || !window) return null
  let text: string
  let tone: string
  if (state === 'open') {
    const left = window.closes_at ? daysUntil(window.closes_at) : null
    text = window.closes_at ? `${label} ${left !== null && left <= 7 ? `· ${left}d left` : `until ${shortDate(window.closes_at)}`}` : `${label} open`
    tone = 'text-success-ink'
  } else if (state === 'upcoming') {
    text = `${label} open ${shortDate(window.opens_at)}`
    tone = 'text-gold-ink'
  } else {
    text = `${label} closed`
    tone = 'text-text-muted'
  }
  return (
    <p className={`flex items-center gap-1.5 text-[13px] font-medium min-[480px]:text-[11px] ${tone}`}>
      {kind === 'abstracts' ? (
        <span className={`h-1.5 w-1.5 shrink-0 rounded-full ${state === 'open' ? 'bg-success' : state === 'upcoming' ? 'bg-gold' : 'bg-border-strong'}`} aria-hidden="true" />
      ) : (
        <Ticket size={12} aria-hidden="true" className="shrink-0" />
      )}
      <span className="min-w-0 break-words">{text}</span>
    </p>
  )
}

function ConferenceCard({ conference: c, windows, featured }: { conference: Conference; windows: Windows; featured?: boolean }) {
  const past = c.end_date < todayDateString()
  const place = placeLabel(c)
  const where = [c.venue_name, place].filter(Boolean).join(' · ')
  const abstractsOpen = windowState(windows.abstracts.get(c.id)) === 'open'
  // Part 2 (changes-nov2): an ended conference (end date over in Nepal time) shows "Ended" in the status badge.
  const ended = isConferenceEnded(c.end_date)
  const statusLabel = ended ? 'Ended' : past ? 'Past conference' : abstractsOpen ? 'Open for abstracts' : (STATUS_LABELS[c.status] ?? c.status)
  const chipTone = past || ended ? 'bg-white/85 text-text-muted' : abstractsOpen ? 'bg-success text-white' : 'bg-white/90 text-brand'

  return (
    <Link
      to={`/c/${c.slug}`}
      aria-label={`${c.name} — view conference`}
      className="group flex h-full flex-col overflow-hidden rounded-2xl border border-border-soft bg-surface shadow-card transition duration-300 ease-out hover:-translate-y-1 hover:border-border hover:shadow-[0_24px_48px_-24px_rgb(16_28_50/0.35)]"
    >
      {/* The two badges share one row: on a narrow card or with enlarged browser text the status badge wraps inside
          its own width and the code moves below it, instead of the two overlapping (UAT, Samsung Internet). */}
      <div className="relative min-h-20 min-[480px]:min-h-16">
        <Media conference={c} past={past} />
        <div className="relative flex flex-wrap items-start justify-between gap-1 p-2 pb-5">
          <span data-card-chip data-theme="light" className={`min-w-0 max-w-full break-words rounded-full px-2 py-0.5 text-[11px] font-semibold tracking-wide shadow-sm backdrop-blur min-[480px]:px-1.5 min-[480px]:py-px min-[480px]:text-[9.5px] ${chipTone}`}>
            {featured ? 'Featured · ' : ''}
            {statusLabel}
          </span>
          {c.code ? (
            <span data-card-chip className="ml-auto max-w-full shrink-0 break-all rounded bg-black/25 px-1.5 py-0.5 font-mono text-[11px] font-medium min-[480px]:px-1 min-[480px]:py-px min-[480px]:text-[9.5px] tracking-wide text-white/90 backdrop-blur-sm">
              {c.code}
            </span>
          ) : null}
        </div>
      </div>

      <div className="relative flex flex-1 flex-col px-4 pb-4 min-[480px]:px-3 min-[480px]:pb-3">
        <ConferenceLogo
          conference={c}
          className="relative z-10 -mt-5 h-10 w-10 rounded-lg border-2 border-surface text-[11px] shadow-sm min-[480px]:-mt-4 min-[480px]:h-8 min-[480px]:w-8 min-[480px]:text-[10px]"
        />
        <h3 className="mt-1.5 break-words font-display text-base font-semibold leading-snug text-text min-[480px]:text-sm">{c.name}</h3>

        <dl className="mt-2 space-y-1 text-[13px] text-text-muted min-[480px]:space-y-0.5 min-[480px]:text-[11px]">
          <div className="flex items-center gap-1.5">
            <dt className="sr-only">Dates</dt>
            <CalendarDays size={12} aria-hidden="true" className="shrink-0 text-brand-ink/70" />
            <dd className="min-w-0">{formatDateRange(c.start_date, c.end_date)}</dd>
          </div>
          {where ? (
            <div className="flex items-center gap-1.5">
              <dt className="sr-only">Location</dt>
              <MapPin size={12} aria-hidden="true" className="shrink-0 text-brand-ink/70" />
              <dd className="min-w-0 break-words">{where}</dd>
            </div>
          ) : null}
        </dl>

        {!past ? (
          <div className="mt-2 space-y-0.5 border-t border-border-soft pt-2">
            <AvailabilityLine label="Abstracts" window={windows.abstracts.get(c.id)} kind="abstracts" />
            <AvailabilityLine label="Registration" window={windows.registration.get(c.id)} kind="registration" />
          </div>
        ) : null}

        <span className="mt-auto inline-flex items-center gap-1 pt-3 text-sm font-semibold text-brand-ink min-[480px]:pt-2 min-[480px]:text-xs">
          View
          <ArrowRight size={13} aria-hidden="true" className="transition-transform duration-300 group-hover:translate-x-1" />
        </span>
      </div>
    </Link>
  )
}

function SkeletonCard() {
  return (
    <div className="animate-pulse overflow-hidden rounded-2xl border border-border-soft bg-surface">
      <div className="h-20 bg-surface-muted min-[480px]:h-16" />
      <div className="px-3 pb-3">
        <div className="relative -mt-4 h-8 w-8 rounded-lg border-2 border-surface bg-surface-muted" />
        <div className="mt-4 h-5 w-3/4 rounded bg-surface-muted" />
        <div className="mt-2 h-3 w-1/2 rounded bg-surface-muted" />
        <div className="mt-6 h-3 w-2/3 rounded bg-surface-muted" />
        <div className="mt-2 h-3 w-1/3 rounded bg-surface-muted" />
      </div>
    </div>
  )
}

export const ConferenceDiscovery = memo(function ConferenceDiscovery({
  conferences,
  windows,
  featuredId,
  loading,
  error,
  onRetry,
  onContact,
}: {
  conferences: Conference[]
  windows: Windows
  featuredId: string | null
  loading: boolean
  error: string | null
  onRetry: () => void
  onContact: () => void
}) {
  const [query, setQuery] = useState('')
  const [tab, setTab] = useState<TabId>('all')
  const today = todayDateString()

  const matchesTab = (c: Conference, t: TabId) => {
    if (t === 'upcoming') return c.end_date >= today
    if (t === 'past') return c.end_date < today
    if (t === 'open') return windowState(windows.abstracts.get(c.id)) === 'open'
    return true
  }
  const term = query.trim().toLowerCase()
  const matchesQuery = (c: Conference) =>
    !term ||
    [c.name, c.code, c.short_name, c.city, countryName(c.country), c.venue_name, c.theme, c.tagline]
      .filter(Boolean)
      .some((v) => String(v).toLowerCase().includes(term))

  const filtered = conferences.filter((c) => matchesTab(c, tab) && matchesQuery(c))
  // Spotlight the featured conference only on the unfiltered view, and only when there's more than one card.
  const spotlight = tab === 'all' && !term && filtered.length > 1 ? featuredId : null
  const ordered = spotlight ? [...filtered.filter((c) => c.id === spotlight), ...filtered.filter((c) => c.id !== spotlight)] : filtered

  const emptyMessage = term && conferences.length > 0 ? SITE.conferences.emptyStates.search : SITE.conferences.emptyStates[tab]

  return (
    <div className="mx-auto max-w-[1240px] px-4 py-14 sm:py-20 sm:px-6 lg:py-28">
      <Reveal>
        <div className="grid gap-8 lg:grid-cols-[1fr_auto] lg:items-end">
          <div className="max-w-2xl">
            <p className="text-xs font-semibold uppercase tracking-[0.2em] text-gold-ink">Discover</p>
            <h2 className="mt-3 font-display text-4xl font-semibold tracking-[-0.015em] text-brand-ink sm:text-5xl">{SITE.conferences.heading}</h2>
            <p className="mt-4 text-lg leading-relaxed text-text-muted">{SITE.conferences.description}</p>
          </div>
          <div className="relative w-full lg:w-[22rem]">
            <Search size={18} aria-hidden="true" className="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-text-muted" />
            <input
              value={query}
              onChange={(e) => setQuery(e.target.value)}
              placeholder={SITE.conferences.searchPlaceholder}
              aria-label="Search conferences"
              type="search"
              className="w-full rounded-full border border-border bg-surface py-3.5 pl-11 pr-11 text-sm shadow-sm transition placeholder:text-text-muted/80 focus:border-indigo focus:outline-none focus:ring-4 focus:ring-indigo/15 [&::-webkit-search-cancel-button]:hidden"
            />
            {query ? (
              <button
                type="button"
                onClick={() => setQuery('')}
                aria-label="Clear search"
                className="absolute right-2 top-1/2 flex h-9 w-9 -translate-y-1/2 items-center justify-center rounded-full text-text-muted hover:bg-surface-muted hover:text-text"
              >
                <X size={16} aria-hidden="true" />
              </button>
            ) : null}
          </div>
        </div>

        <div className="-mx-4 mt-10 overflow-x-auto px-4 pb-1 sm:mx-0 sm:px-0">
          <div className="inline-flex gap-1.5" role="group" aria-label="Filter conferences">
            {SITE.conferences.tabs.map((t) => {
              const active = tab === t.id
              const count = loading ? null : conferences.filter((c) => matchesTab(c, t.id as TabId)).length
              return (
                <button
                  key={t.id}
                  type="button"
                  onClick={() => setTab(t.id as TabId)}
                  aria-pressed={active}
                  className={`inline-flex items-center gap-2 whitespace-nowrap rounded-full border px-4 py-2 text-sm font-medium transition duration-200 ${
                    active ? 'border-brand bg-brand text-on-brand shadow-sm' : 'border-border-soft bg-surface text-text-muted hover:border-border hover:text-text'
                  }`}
                >
                  {t.label}
                  {count !== null ? (
                    <span className={`rounded-full px-1.5 text-[11px] tabular-nums ${active ? 'bg-white/15 text-white' : 'bg-surface-muted text-text-muted'}`}>{count}</span>
                  ) : null}
                </button>
              )
            })}
          </div>
        </div>
      </Reveal>

      {error ? (
        <div className="mt-10 rounded-[22px] border border-dashed border-border bg-surface px-4 py-14 text-center">
          <p className="text-sm text-text-muted">{SITE.conferences.loadError}</p>
          <button type="button" onClick={onRetry} className="mt-4 rounded-full bg-brand px-5 py-2.5 text-sm font-medium text-on-brand hover:bg-brand-hover">
            {SITE.conferences.retry}
          </button>
        </div>
      ) : loading ? (
        <div className="mt-8 grid grid-cols-1 gap-3 min-[480px]:grid-cols-2 sm:gap-4 md:grid-cols-3 lg:grid-cols-4">
          {[0, 1, 2, 3].map((i) => (
            <SkeletonCard key={i} />
          ))}
        </div>
      ) : ordered.length === 0 ? (
        <div className="relative mt-10 overflow-hidden rounded-[28px] border border-border-soft bg-surface">
          <div className="grid items-center md:grid-cols-[1fr_1.1fr]">
            <img
              src="/images/home/audience-notes-800.webp"
              alt="Conference attendees taking notes during a session"
              loading="lazy"
              width={800}
              height={533}
              className="h-56 w-full object-cover md:h-full"
            />
            <div className="p-8 sm:p-10">
              <p className="font-display text-2xl font-semibold text-brand-ink">{emptyMessage}</p>
              <p className="mt-2 text-sm leading-relaxed text-text-muted">
                {term || tab !== 'all'
                  ? 'Try a different search or filter — or see everything that is listed.'
                  : 'New conferences appear here as soon as their organisers publish them.'}
              </p>
              <div className="mt-6 flex flex-wrap gap-3">
                {term || tab !== 'all' ? (
                  <button
                    type="button"
                    onClick={() => {
                      setQuery('')
                      setTab('all')
                    }}
                    className="rounded-full bg-brand px-5 py-2.5 text-sm font-medium text-on-brand hover:bg-brand-hover"
                  >
                    Show all conferences
                  </button>
                ) : null}
                <button type="button" onClick={onContact} className="rounded-full border border-border px-5 py-2.5 text-sm font-medium text-text hover:bg-surface-muted/60">
                  Organise a conference
                </button>
              </div>
            </div>
          </div>
        </div>
      ) : (
        <div className="mt-8 grid grid-cols-1 gap-3 min-[480px]:grid-cols-2 sm:gap-4 md:grid-cols-3 lg:grid-cols-4">
          {ordered.map((c, i) => (
            <Reveal key={c.id} delay={Math.min(i, 5) * 70} className="h-full">
              <ConferenceCard conference={c} windows={windows} featured={c.id === spotlight} />
            </Reveal>
          ))}
        </div>
      )}
    </div>
  )
})
