import { Fragment, useCallback, useEffect, useState } from 'react'
import { History, PenLine, Send, Trash2 } from 'lucide-react'
import { api, ApiError } from '../../../lib/api'
import { formatKathmandu } from '../../../lib/datetime'
import { Alert, Button, ConfirmDialog, EmptyState, FormField, Input, SkeletonText, StatusChip, TableContainer } from '../../../components/ui'
import { Icon } from '../../../components/ui/Icon'
import { useToast } from '../../../components/ui/Toast'
import { TYPE_LABELS, type Certificate } from './shared'

type CertificateHistory = {
  versions: {
    id: string
    certificate_number: string
    version: number
    status: 'issued' | 'revoked'
    issued_at: string
    revoked_at: string | null
    revoked_reason: string | null
    issuance_basis: 'eligibility' | 'manual_override'
    has_hash: boolean
    issued_by: string | null
    revoked_by: string | null
  }[]
}

export function IssuedListSection({ conferenceId, refreshKey }: { conferenceId: string; refreshKey: number }) {
  const [certificates, setCertificates] = useState<Certificate[]>([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [releasing, setReleasing] = useState(false)
  const [revokeTarget, setRevokeTarget] = useState<Certificate | null>(null)
  const [revokeReason, setRevokeReason] = useState('')
  const [revoking, setRevoking] = useState(false)
  const { showToast } = useToast()
  const [reissueTarget, setReissueTarget] = useState<Certificate | null>(null)
  const [reissueReason, setReissueReason] = useState('')
  const [reissueName, setReissueName] = useState('')
  const [reissuing, setReissuing] = useState(false)
  const [history, setHistory] = useState<{ id: string; data: CertificateHistory } | null>(null)

  async function confirmReissue() {
    if (!reissueTarget || reissueReason.trim().length < 3) return
    setReissuing(true)
    try {
      await api.post(`/conferences/${conferenceId}/certificates/${reissueTarget.id}/reissue`, {
        reason: reissueReason.trim(),
        ...(reissueName.trim() && reissueName.trim() !== reissueTarget.recipient_name ? { recipient_name: reissueName.trim() } : {}),
      })
      showToast('Corrected certificate issued. The old one now verifies as revoked.', 'success')
      setReissueTarget(null)
      await load()
    } catch (err) {
      const message = err instanceof ApiError ? err.message : 'Could not reissue this certificate.'
      setError(message)
      showToast(message, 'error')
    } finally {
      setReissuing(false)
    }
  }

  async function toggleHistory(c: Certificate) {
    if (history?.id === c.id) return setHistory(null)
    try {
      setHistory({ id: c.id, data: await api.get<CertificateHistory>(`/conferences/${conferenceId}/certificates/${c.id}/history`, undefined, { fresh: true }) })
    } catch (err) {
      setError(err instanceof ApiError ? err.message : 'Could not load the history.')
    }
  }

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const data = await api.get<{ certificates: Certificate[] }>(`/conferences/${conferenceId}/certificates`, undefined, { fresh: true })
      setCertificates(data.certificates)
      setError(null)
    } catch (err) {
      setError(err instanceof ApiError ? err.message : 'Could not load certificates.')
    } finally {
      setLoading(false)
    }
  }, [conferenceId])

  useEffect(() => {
    load()
  }, [load, refreshKey])

  async function confirmRevoke() {
    if (!revokeTarget || !revokeReason.trim()) return
    setRevoking(true)
    try {
      await api.patch(`/conferences/${conferenceId}/certificates/${revokeTarget.id}/revoke`, { reason: revokeReason.trim() })
      showToast('Certificate revoked.', 'success')
      setRevokeTarget(null)
      setRevokeReason('')
      await load()
    } catch (err) {
      const message = err instanceof ApiError ? err.message : 'Could not revoke this certificate.'
      setError(message)
      showToast(message, 'error')
    } finally {
      setRevoking(false)
    }
  }

  async function releaseNow() {
    setReleasing(true)
    try {
      const res = await api.post<{ released: number }>(`/conferences/${conferenceId}/certificates/release-now`)
      showToast(res.released > 0 ? `Released ${res.released} certificate(s) — recipients can now download them.` : 'Nothing new to release.', 'success')
      await load()
    } catch (err) {
      const message = err instanceof ApiError ? err.message : 'Could not release certificates.'
      setError(message)
      showToast(message, 'error')
    } finally {
      setReleasing(false)
    }
  }

  return (
    <div className="mt-10">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h2 className="font-display text-xl font-semibold text-brand-ink">Issued certificates</h2>
          <p className="text-sm text-text-muted">
            Issuing a certificate doesn't send it — "Release now" makes every issued-but-unreleased certificate downloadable and
            emails the recipient.
          </p>
        </div>
        <Button
          type="button"
          variant="secondary"
          size="sm"
          onClick={releaseNow}
          disabled={releasing}
          loading={releasing}
          iconLeft={<Icon icon={Send} size={16} />}
        >
          {releasing ? 'Releasing…' : 'Release now'}
        </Button>
      </div>
      {error ? <Alert variant="danger">{error}</Alert> : null}

      {loading ? (
        <SkeletonText lines={3} className="mt-3" />
      ) : certificates.length === 0 ? (
        <div className="mt-3 rounded-lg border border-dashed border-border bg-surface">
          <EmptyState title="No certificates issued yet." />
        </div>
      ) : (
        <div className="mt-3">
          <TableContainer minWidth={700}>
            <thead>
              <tr className="border-b border-border bg-surface-muted text-text-muted">
                <th className="px-4 py-2 font-medium">Number</th>
                <th className="px-4 py-2 font-medium">Recipient</th>
                <th className="px-4 py-2 font-medium">Type</th>
                <th className="px-4 py-2 font-medium">Issued</th>
                <th className="px-4 py-2 font-medium">Status</th>
                <th className="px-4 py-2 font-medium"></th>
              </tr>
            </thead>
            <tbody className="divide-y divide-border">
              {certificates.map((c) => (
                <Fragment key={c.id}>
                <tr>
                  <td className="px-4 py-2 font-mono text-xs">{c.certificate_number}</td>
                  <td className="px-4 py-2">{c.recipient_name}</td>
                  <td className="px-4 py-2">{TYPE_LABELS[c.certificate_type] ?? c.certificate_type}</td>
                  <td className="px-4 py-2 whitespace-nowrap">{formatKathmandu(c.issued_at)}</td>
                  <td className="px-4 py-2">
                    <StatusChip status={c.status} />
                  </td>
                  <td className="px-4 py-2">
                    <div className="flex flex-wrap gap-1">
                    <Button type="button" variant="ghost" size="sm" onClick={() => toggleHistory(c)} iconLeft={<Icon icon={History} size={16} />} aria-expanded={history?.id === c.id}>
                      History
                    </Button>
                    {c.status === 'issued' ? (
                      <Button
                        type="button"
                        variant="secondary"
                        size="sm"
                        onClick={() => {
                          setReissueTarget(c)
                          setReissueReason('')
                          setReissueName(c.recipient_name)
                        }}
                        iconLeft={<Icon icon={PenLine} size={16} />}
                      >
                        Correct
                      </Button>
                    ) : null}
                    {c.status === 'issued' ? (
                      <Button
                        type="button"
                        variant="danger"
                        size="sm"
                        onClick={() => {
                          setRevokeTarget(c)
                          setRevokeReason('')
                        }}
                        iconLeft={<Icon icon={Trash2} size={16} />}
                      >
                        Revoke
                      </Button>
                    ) : null}
                    </div>
                  </td>
                </tr>
                {history?.id === c.id ? (
                  <tr>
                    <td colSpan={6} className="bg-surface-muted px-4 py-3 text-xs text-text">
                      <ol className="space-y-1">
                        {history.data.versions.map((v) => (
                          <li key={v.id}>
                            <span className="font-mono">{v.certificate_number}</span> · version {v.version} · {v.status === 'issued' ? 'valid' : 'revoked'} · issued{' '}
                            {formatKathmandu(v.issued_at)}
                            {v.issued_by ? ` by ${v.issued_by}` : ''}
                            {v.issuance_basis === 'manual_override' ? ' · manual exception' : ''}
                            {v.revoked_at ? ` · revoked ${formatKathmandu(v.revoked_at)}${v.revoked_by ? ` by ${v.revoked_by}` : ''}${v.revoked_reason ? ` (${v.revoked_reason})` : ''}` : ''}
                            {v.has_hash ? '' : ' · file fingerprint not recorded (issued before 15 Dec 2026)'}
                          </li>
                        ))}
                      </ol>
                    </td>
                  </tr>
                ) : null}
                </Fragment>
              ))}
            </tbody>
          </TableContainer>
        </div>
      )}

      <ConfirmDialog
        open={reissueTarget !== null}
        title="Correct this certificate?"
        message={
          <div className="space-y-3">
            <p>
              A corrected certificate with a new number and verification ID is issued to the same person. The current one is revoked: its QR code
              will show "revoked, replaced".
            </p>
            <FormField label="Name on the corrected certificate" htmlFor="reissue-name">
              <Input id="reissue-name" value={reissueName} onChange={(e) => setReissueName(e.target.value)} />
            </FormField>
            <FormField label="Reason (required, kept in the activity log)" htmlFor="reissue-reason">
              <Input id="reissue-reason" value={reissueReason} onChange={(e) => setReissueReason(e.target.value)} placeholder="e.g. Name misspelt" autoFocus />
            </FormField>
          </div>
        }
        confirmLabel="Issue corrected certificate"
        confirmVariant="primary"
        busy={reissuing}
        onConfirm={confirmReissue}
        onCancel={() => setReissueTarget(null)}
      />
      <ConfirmDialog
        open={revokeTarget !== null}
        title="Revoke this certificate?"
        message={
          <div className="space-y-3">
            <p>
              {revokeTarget?.recipient_name} will no longer be able to download their {revokeTarget ? (TYPE_LABELS[revokeTarget.certificate_type] ?? revokeTarget.certificate_type) : ''} certificate, and anyone verifying it will see it as revoked. This can't be undone.
            </p>
            <FormField label="Reason (shown in the activity log)" htmlFor="revoke-reason">
              <Input
                id="revoke-reason"
                value={revokeReason}
                onChange={(e) => setRevokeReason(e.target.value)}
                placeholder="e.g. Issued to the wrong person"
                autoFocus
              />
            </FormField>
          </div>
        }
        confirmLabel="Revoke"
        confirmVariant="danger"
        busy={revoking}
        onConfirm={confirmRevoke}
        onCancel={() => setRevokeTarget(null)}
      />
    </div>
  )
}
