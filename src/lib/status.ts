/**
 * One status→colour map for the whole app. Every page that shows a status chip
 * (submissions, reviews, registrations, certificates, role requests, accounts,
 * rooms, email log, ...) should look up its tone here instead of hard-coding
 * bg-x-100/text-x-700 classes locally — see docs/archive/ui-audit.md.
 */
export type StatusTone = 'neutral' | 'info' | 'warning' | 'success' | 'danger'

// Navy/ivory/indigo palette — withdrawn/inactive/draft-style statuses use 'neutral'. The colours are theme tokens
// (--color-tone-* in src/index.css), so chips and banners switch with the light/dark theme.
const TONE_CLASSES: Record<StatusTone, string> = {
  neutral: 'bg-tone-neutral-bg text-tone-neutral-fg ring-1 ring-inset ring-tone-neutral-fg/10',
  info: 'bg-tone-info-bg text-tone-info-fg ring-1 ring-inset ring-tone-info-fg/15',
  warning: 'bg-tone-warning-bg text-tone-warning-fg ring-1 ring-inset ring-tone-warning-fg/15',
  success: 'bg-tone-success-bg text-tone-success-fg ring-1 ring-inset ring-tone-success-fg/15',
  danger: 'bg-tone-danger-bg text-tone-danger-fg ring-1 ring-inset ring-tone-danger-fg/15',
}

// Same tones, plus a border — for banners (Alert, Toast) rather than small pill chips.
const TONE_BANNER_CLASSES: Record<StatusTone, string> = {
  neutral: 'border-tone-neutral-banner-border bg-tone-neutral-banner text-tone-neutral-banner-fg',
  info: 'border-tone-info-banner-border bg-tone-info-banner text-tone-info-banner-fg',
  warning: 'border-tone-warning-banner-border bg-tone-warning-banner text-tone-warning-banner-fg',
  success: 'border-tone-success-banner-border bg-tone-success-banner text-tone-success-banner-fg',
  danger: 'border-tone-danger-banner-border bg-tone-danger-banner text-tone-danger-banner-fg',
}

/**
 * Every status string used anywhere in the app, mapped to its semantic tone.
 * draft/pending = neutral or warning, submitted/under review = info,
 * accepted/approved/checked in/valid = success, rejected/revoked/cancelled =
 * danger, withdrawn = neutral.
 */
const STATUS_TONE: Record<string, StatusTone> = {
  // submissions
  draft: 'neutral',
  submitted: 'info',
  under_review: 'info',
  full_paper_submitted: 'info',
  full_paper_pending: 'warning',
  revision_required: 'warning',
  accepted: 'success',
  final_approved: 'success',
  scheduled: 'success',
  presented: 'success',
  completed: 'success',
  rejected: 'danger',
  withdrawn: 'neutral',
  // reviews
  assigned: 'info',
  in_progress: 'info',
  declined: 'danger',
  published: 'success',
  // conferences (the conferences.status column itself, not a submission/review status)
  registration_open: 'info',
  submission_open: 'info',
  scheduling: 'warning',
  ongoing: 'success',
  closed: 'neutral',
  // registrations
  pending: 'warning',
  waitlisted: 'warning',
  confirmed: 'success',
  cancelled: 'danger',
  checked_in: 'success',
  // certificates
  issued: 'success',
  revoked: 'danger',
  valid: 'success',
  invalid: 'danger',
  // role requests
  approved: 'success',
  // rooms / misc active-inactive
  active: 'success',
  inactive: 'neutral',
  removed: 'neutral',
  // accounts
  suspended: 'danger',
  deactivated: 'neutral',
  locked: 'danger',
  // email log
  sent: 'success',
  delivered: 'success',
  failed: 'danger',
  bounced: 'danger',
  queued: 'info',
  sending: 'info',
  // payments
  successful: 'success',
  voided: 'neutral',
  refunded: 'neutral',
  // suggestions (home page suggestion box, triaged from /super-admin)
  new: 'warning',
  read: 'neutral',
  resolved: 'success',
  archived: 'neutral',
}

export function statusTone(status: string): StatusTone {
  return STATUS_TONE[status] ?? 'neutral'
}

export function statusBadgeClasses(status: string): string {
  return TONE_CLASSES[statusTone(status)]
}

export function toneBadgeClasses(tone: StatusTone): string {
  return TONE_CLASSES[tone]
}

/** Same tones as a bordered banner (Alert, Toast) instead of a small pill chip. */
export function toneBannerClasses(tone: StatusTone): string {
  return TONE_BANNER_CLASSES[tone]
}

/** Human label for a status key, falling back to a title-cased version of the key itself. */
export function statusLabel(status: string, labels?: Record<string, string>): string {
  if (labels?.[status]) return labels[status]
  return status
    .split('_')
    .map((w) => w.charAt(0).toUpperCase() + w.slice(1))
    .join(' ')
}
