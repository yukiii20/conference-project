# Certificate verification guide

## What a certificate carries

Each issued certificate (PDF) has its certificate number, a **verification ID** (32 random characters, not guessable,
not a database number), a "scan to verify" QR code that opens `<site>/verify/<ID>`, and the line "Verification ID …
verify at <site>/verify". The site address comes from the server's `APP_URL` setting.

**Local demonstrations:** if `APP_URL` is not a public HTTPS address (for example `http://localhost`), every
certificate carries a band "LOCAL DEMONSTRATION CERTIFICATE – NOT PUBLICLY VERIFIABLE", and the verification page
says the system is a local demonstration. Set `APP_URL` to the public HTTPS address before issuing real certificates.

**Not a digital signature.** The QR code is a link to an online check against this system's records. It is not a
legally recognised cryptographic signature, and the PDF itself is not signed. What the system records is a SHA-256
fingerprint of each PDF it issues (from 15 December 2026 on), so the organisers can tell whether a file is the one
they issued.

## Verifying (anyone, no account)

Open the QR link, or go to `/verify` and type or paste the verification ID (a pasted link works too). Results:

| Result | Meaning |
|---|---|
| Valid certificate | issued through this system and not withdrawn; shows name, type, number, conference, issuer, issue date |
| Revoked certificate | withdrawn by the organisers; if it was replaced by a corrected one, the page says so (the replacement has its own ID — ask the holder for it) |
| Not recognised | no certificate with this ID was issued here; check for typing mistakes |

The page shows only what is needed to check a certificate: never e-mail, phone, account, payment data, internal notes
or the revocation reason. It is not indexed by search engines and not cached. Each address can make 60 checks per
10 minutes, which is ample for people and stops anyone guessing IDs in bulk.

## Organisers (Certificates tab; convenor and manager)

- **Participation rule** (automatic issue): confirmed registration + checked in at least once + the existing minimum
  number of sessions (if set) + every session marked "Required for the participation certificate" (Attendance tab;
  none by default, so existing conferences are unchanged). Removed (voided) check-ins do not count. Presentation,
  reviewer, session chair, staff, speaker and best-paper certificates keep their own rules.
- **Check eligibility or issue an exception**: find a participant to see each condition met or not. If an exception
  is justified, issue manually with a **reason**; it is stored with the certificate ("manual exception") and in the
  activity log. Duplicates are refused.
- **Correct** a certificate (e.g. misspelt name): a corrected certificate with a new number and new verification ID
  is issued and the old one is revoked as "replaced", in one step. The old QR then shows "revoked, replaced" and never
  validates the new certificate.
- **Revoke**: with a reason (kept in the activity log, not shown publicly). The holder is notified in the app.
- **History**: every version of a certificate, who issued or revoked it, when and why.
- Bulk **Generate** never re-creates a certificate you revoked; use Correct or a manual exception for that.
- Simultaneous issue requests cannot create two valid certificates for the same person and purpose (database rule).

## Existing certificates

Certificates issued before 15 December 2026 keep their number, verification ID and file; they are not regenerated or
invalidated. They show "version 1" and have no recorded file fingerprint. On 15 December 2026 the operational
database had no issued certificates, so nothing needed a backfill.
