// Search-engine classification of every address in App.tsx. The server answers the first page load with the same
// titles, status codes and robots rules (backend-php/app/Modules/Seo/SeoRouteTable.php); this copy keeps them right
// during client-side navigation. seoRoutes.test.ts checks that every route in App.tsx is classified.

export const SITE_NAME = 'Conference Management System'
export const NOINDEX = 'noindex, nofollow'
export const INDEX = 'index, follow, max-image-preview:large'

export const HOME_TITLE = 'Conference Management System | Academic Conferences'
export const HOME_DESCRIPTION =
  'Discover academic conferences, submit research, take part in double-blind peer review, register and receive your certificate — every stage of the conference journey in one place.'

/** Indexable static pages: canonical path → title and description (same text as SeoRouteTable::PAGES). */
export const INDEXABLE_PAGES: Record<string, { title: string; description: string }> = {
  '/': { title: HOME_TITLE, description: HOME_DESCRIPTION },
  '/privacy': {
    title: 'Privacy policy | Conference Management System',
    description:
      'How the Conference Management System collects, uses, shares and protects the personal information of authors, reviewers, organisers and attendees.',
  },
  '/terms': {
    title: 'Terms of use | Conference Management System',
    description:
      'The terms that apply when you create an account, submit research, review or organise a conference on the Conference Management System.',
  },
  '/SYPN': {
    title: 'SYPN | The team behind Conference Management System',
    description: 'Meet SYPN, the team that designed and built the Conference Management System.',
  },
}

const PRIVATE_EXACT: Record<string, string> = {
  '/signup': 'Create an account',
  '/login': 'Sign in',
  '/forgot-password': 'Forgot password',
  '/reset-password': 'Reset password',
  '/verify-email': 'Verify your email',
  '/invitations/accept': 'Accept invitation',
  '/change-password': 'Change password',
  '/set-password': 'Set your password',
  '/profile': 'Your profile',
  '/super-admin': 'Administrator',
  '/super-admin/login': 'Administrator sign in',
  '/convenor': 'Convenor',
  '/manager': 'Conference manager',
  '/portal': 'Your portal',
  '/verify': 'Verify a certificate',
  // Old single-role addresses: the server answers 301; the client redirects.
  '/author': 'Your portal',
  '/reviewer': 'Your portal',
  '/staff': 'Your portal',
  '/session-chair': 'Your portal',
}

const PRIVATE_PATTERNS: Array<[RegExp, string]> = [
  [/^\/c\/[^/]+\/ticket$/i, 'Your ticket'],
  [/^\/c\/[^/]+\/login$/i, 'Sign in'],
  [/^\/c\/[^/]+\/signup$/i, 'Create an account'],
  [/^\/c\/[^/]+\/forgot-password$/i, 'Forgot password'],
  [/^\/c\/[^/]+\/reset-password$/i, 'Reset password'],
  [/^\/super-admin\/view-as\/[^/]+(\/.*)?$/i, 'Administrator'],
  [/^\/convenor\/.+$/i, 'Convenor'],
  [/^\/manager\/.+$/i, 'Conference manager'],
  [/^\/portal\/.+$/i, 'Your portal'],
  [/^\/moderate\/[^/]+\/[^/]+$/i, 'Moderate questions'],
  [/^\/display\/[^/]+\/[^/]+$/i, 'Live display'],
  [/^\/timer\/[^/]+\/[^/]+$/i, 'Session timer'],
  [/^\/verify\/[^/]+$/i, 'Verify a certificate'],
]

export type RouteClass =
  | { kind: 'index'; path: string; title: string; description: string }
  | { kind: 'conference'; path: string; slug: string }
  | { kind: 'private'; path: string; title: string }
  | { kind: 'notfound'; path: string }

export function classifyRoute(pathname: string): RouteClass {
  const path = pathname.length > 1 ? pathname.replace(/\/+$/, '') || '/' : pathname || '/'
  for (const [canonical, meta] of Object.entries(INDEXABLE_PAGES)) {
    if (canonical.toLowerCase() === path.toLowerCase()) return { kind: 'index', path: canonical, ...meta }
  }
  const conference = /^\/c\/([^/]+)$/i.exec(path)
  if (conference) return { kind: 'conference', path, slug: safeDecode(conference[1]!) }
  const exact = PRIVATE_EXACT[path.toLowerCase()]
  if (exact) return { kind: 'private', path, title: exact }
  for (const [pattern, title] of PRIVATE_PATTERNS) {
    if (pattern.test(path)) return { kind: 'private', path, title }
  }
  return { kind: 'notfound', path }
}

function safeDecode(s: string): string {
  try {
    return decodeURIComponent(s)
  } catch {
    return s
  }
}
