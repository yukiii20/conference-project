import { useEffect, useState } from 'react'
import { useNavigate, useParams } from 'react-router-dom'
import { api, API_BASE, ApiError } from '../lib/api'
import { formatKathmandu } from '../lib/datetime'
import { Alert, Button, buttonClasses, Card, Input, Spinner } from '../components/ui'

export type PublicVerification = {
  status: 'valid' | 'revoked' | 'unrecognized'
  local_demo: boolean
  downloadable?: boolean
  certificate?: {
    certificate_number: string
    certificate_type: string
    recipient_name: string
    conference_name: string
    issued_by: string
    conference_dates: { start: string; end: string }
    issued_at: string
    version: number
    revoked_at: string | null
    superseded: boolean
    file_fingerprint_recorded: boolean
  }
}

const TYPE_LABELS: Record<string, string> = {
  participation: 'Participation',
  presentation: 'Presentation',
  speaker: 'Speaker',
  reviewer: 'Reviewer',
  session_chair: 'Session chair',
  staff: 'Staff',
  best_paper: 'Best paper',
}

/** Accepts a bare verification ID or a pasted verification link (…/verify/<id>); returns the ID or ''. */
export function verificationIdFrom(input: string): string {
  const text = input.trim()
  const match = text.match(/\/verify\/([A-Za-z0-9_-]+)\/?(?:[?#].*)?$/)
  const id = match ? match[1]! : text
  return /^[A-Za-z0-9_-]{16,64}$/.test(id) ? id : ''
}

/** Keeps verification pages out of search engines (the server also sends X-Robots-Tag on the lookup). */
function useNoIndex() {
  useEffect(() => {
    const meta = document.createElement('meta')
    meta.name = 'robots'
    meta.content = 'noindex, nofollow'
    document.head.appendChild(meta)
    return () => meta.remove()
  }, [])
}

/**
 * Public certificate verification: anyone can check a certificate by its QR code or by typing its verification ID.
 * Shows only what is needed to check it (no e-mail, account or payment data). The QR code is a link to this
 * check, not a cryptographic digital signature.
 */
export function VerifyCertificatePage() {
  const { token } = useParams<{ token: string }>()
  const navigate = useNavigate()
  useNoIndex()
  const [result, setResult] = useState<PublicVerification | null>(null)
  const [loading, setLoading] = useState(Boolean(token))
  const [error, setError] = useState<string | null>(null)
  const [input, setInput] = useState('')
  const [inputError, setInputError] = useState<string | null>(null)

  useEffect(() => {
    if (!token) {
      setResult(null)
      setLoading(false)
      return
    }
    let cancelled = false
    setLoading(true)
    setError(null)
    api
      .get<PublicVerification>(`/certificates/verify/${encodeURIComponent(token)}`, undefined, { fresh: true })
      .then((data) => {
        if (!cancelled) setResult(data)
      })
      .catch((err) => {
        if (!cancelled) setError(err instanceof ApiError ? err.message : 'Could not check this certificate. Please try again.')
      })
      .finally(() => {
        if (!cancelled) setLoading(false)
      })
    return () => {
      cancelled = true
    }
  }, [token])

  function submit(e: React.FormEvent) {
    e.preventDefault()
    const id = verificationIdFrom(input)
    if (!id) return setInputError('Enter the verification ID printed on the certificate (letters, digits, - and _).')
    setInputError(null)
    navigate(`/verify/${id}`)
  }

  const c = result?.certificate
  return (
    <div className="flex min-h-screen items-center justify-center bg-page-bg px-4 py-10">
      <Card className="w-full max-w-md">
        <h1 className="text-xl font-semibold text-text">Certificate verification</h1>
        <p className="mt-1 text-sm text-text-muted">Scan the QR code on a certificate, or type its verification ID.</p>

        <form onSubmit={submit} className="mt-4 flex gap-2" noValidate>
          <label htmlFor="verification-id" className="sr-only">
            Verification ID
          </label>
          <Input
            id="verification-id"
            value={input}
            onChange={(e) => setInput(e.target.value)}
            placeholder="Verification ID"
            autoComplete="off"
            spellCheck={false}
            aria-invalid={inputError ? true : undefined}
            aria-describedby={inputError ? 'verification-id-error' : undefined}
          />
          <Button type="submit">Verify</Button>
        </form>
        {inputError ? (
          <p id="verification-id-error" className="mt-1 text-sm text-danger">
            {inputError}
          </p>
        ) : null}

        <div aria-live="polite">
          {!token ? null : loading ? (
            <div className="mt-6 flex items-center gap-2 text-sm text-text-muted">
              <Spinner size="sm" />
              Checking…
            </div>
          ) : error ? (
            <div className="mt-6">
              <Alert variant="danger">{error}</Alert>
            </div>
          ) : !result || result.status === 'unrecognized' || !c ? (
            <div className="mt-6">
              <Alert variant="danger">
                <p className="font-medium">Not recognised</p>
                <p className="mt-1">No certificate with this verification ID was issued through this system. Check the ID for typing mistakes.</p>
              </Alert>
            </div>
          ) : (
            <div className="mt-6">
              <Alert variant={result.status === 'valid' ? 'success' : 'danger'}>
                <p className="text-lg font-semibold">{result.status === 'valid' ? 'Valid certificate' : 'Revoked certificate'}</p>
                {result.status === 'revoked' ? (
                  <p className="mt-1 text-sm">
                    {c.superseded
                      ? 'This certificate was replaced by a corrected one and is no longer valid. Ask the holder for the current certificate.'
                      : 'The organisers have withdrawn this certificate. It is no longer valid.'}
                  </p>
                ) : null}
                <dl className="mt-3 space-y-1 text-sm">
                  <Row label="Name" value={c.recipient_name} />
                  <Row label="Type" value={TYPE_LABELS[c.certificate_type] ?? c.certificate_type} />
                  <Row label="Certificate no." value={c.certificate_number} mono />
                  <Row label="Conference" value={c.conference_name} />
                  <Row label="Issued by" value={c.issued_by} />
                  <Row label="Issued" value={formatKathmandu(c.issued_at)} />
                  {c.revoked_at ? <Row label="Revoked" value={formatKathmandu(c.revoked_at)} /> : null}
                  {c.version > 1 ? <Row label="Version" value={`${c.version} (corrected)`} /> : null}
                </dl>
              </Alert>
              {result.local_demo ? (
                <div className="mt-3">
                  <Alert variant="warning">This is a local demonstration system. Its certificates cannot be checked by anyone outside it.</Alert>
                </div>
              ) : null}
              {result.downloadable && token ? (
                <a href={`${API_BASE}/verify/${encodeURIComponent(token)}/pdf`} className={buttonClasses('primary', 'md', 'mt-4 w-full justify-center')}>
                  Download certificate (PDF)
                </a>
              ) : null}
            </div>
          )}
        </div>
        <p className="mt-6 text-xs text-text-muted">
          This check confirms that the certificate was issued through this conference system and has not been withdrawn. The QR code is a link to this
          page; it is not a cryptographic digital signature.
        </p>
      </Card>
    </div>
  )
}

function Row({ label, value, mono }: { label: string; value: string; mono?: boolean }) {
  return (
    <div>
      <dt className="inline font-medium">{label}: </dt>
      <dd className={`inline break-words ${mono ? 'font-mono' : ''}`}>{value}</dd>
    </div>
  )
}
