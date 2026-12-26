import { useState, type ReactNode } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { api, ApiError } from '../lib/api'
import { Alert, Button } from '../components/ui'
import { AuthShell } from '../components/auth/AuthShell'
import { BrandedOrPlainShell, ConferenceAuthShell, type BrandedConference } from '../components/auth/ConferenceAuthShell'

/**
 * Landed on from the link in the confirmation email: /verify-email?token=...[&conference=slug].
 * Confirmation needs a click (not automatic on load) so link scanners that open emailed URLs
 * cannot spend the one-time token.
 */
export function VerifyEmailPage() {
  const [searchParams] = useSearchParams()
  const conferenceSlug = searchParams.get('conference')?.trim() || null

  return (
    <BrandedOrPlainShell
      slug={conferenceSlug}
      plain={() => <VerifyEmailContent slug={conferenceSlug} />}
      branded={(conference) => <VerifyEmailContent slug={conference.slug} conference={conference} />}
    />
  )
}

function VerifyEmailContent({ slug, conference }: { slug: string | null; conference?: BrandedConference }) {
  const [searchParams] = useSearchParams()
  const token = searchParams.get('token') ?? ''
  const [error, setError] = useState<string | null>(null)
  const [submitting, setSubmitting] = useState(false)
  const [confirmed, setConfirmed] = useState(false)

  const signInHref = slug ? `/c/${encodeURIComponent(slug)}/login` : '/login'
  const shell = (props: { title: ReactNode; centered?: boolean; children: ReactNode }) =>
    conference ? <ConferenceAuthShell conference={conference} {...props} /> : <AuthShell {...props} />

  async function confirm() {
    setError(null)
    setSubmitting(true)
    try {
      await api.post('/auth/verify-email', { token })
      setConfirmed(true)
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Can't reach the server. Check your connection.")
    } finally {
      setSubmitting(false)
    }
  }

  const signInLink = (
    <div className="mt-6 text-center">
      <Link
        to={signInHref}
        className="inline-flex min-h-10 items-center justify-center rounded-lg bg-button px-4 text-sm font-medium text-white hover:bg-button-hover"
      >
        {conference ? `Sign in to ${conference.name}` : 'Go to sign in'}
      </Link>
    </div>
  )

  if (!token) {
    return shell({
      title: 'Link expired or invalid',
      centered: true,
      children: (
        <>
          <p className="text-center text-sm text-text-muted">
            This confirmation link is incomplete. Try signing in: you can ask for a new link from there.
          </p>
          {signInLink}
        </>
      ),
    })
  }

  if (confirmed) {
    return shell({
      title: 'Email address confirmed',
      centered: true,
      children: (
        <>
          <p className="text-center text-sm text-text-muted">Thank you. You can now sign in.</p>
          {signInLink}
        </>
      ),
    })
  }

  return shell({
    title: 'Confirm your email address',
    centered: true,
    children: (
      <>
        {error ? (
          <div className="mb-4">
            <Alert variant="danger">{error}</Alert>
          </div>
        ) : null}
        <p className="text-center text-sm text-text-muted">Select the button below to confirm this email address for your account.</p>
        <div className="mt-6">
          <Button type="button" onClick={confirm} loading={submitting} className="w-full">
            {submitting ? 'Confirming…' : 'Confirm my email address'}
          </Button>
        </div>
        {error ? (
          <p className="mt-4 text-center text-sm">
            <Link to={signInHref} className="conference-link text-brand-ink underline">
              Sign in to ask for a new link
            </Link>
          </p>
        ) : null}
      </>
    ),
  })
}
