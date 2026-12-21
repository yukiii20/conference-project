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

## Public address (before real certificates)

Each PDF prints the verification link `APP_URL/verify/<ID>` and its QR code **permanently** (the file is stored
once, with its SHA-256). On a non-HTTPS, `localhost`, `.local`/`.test` or private address the PDF also carries a
"demonstration" band. So:
- issue real certificates only after `APP_URL` is the public HTTPS address (on the server `APP_URL = https://SITE`;
  `cms.sh up/update` refuse a placeholder, local or IP SITE);
- the current operational copy keeps its local `APP_URL`, and nothing changes it;
- certificates are **not** regenerated automatically. A certificate issued on the local copy that must become public
  is corrected (reissued) on the server, which gives a new ID and keeps the history.

## PDF inspection checklist (final test stage; automated part done 2026-12-21, see below)

For one participation, one presentation and one reviewer certificate, plus one corrected (version 2) certificate:
1. Opens in two PDF readers (browser and Acrobat or another); A4 landscape; nothing cut off at the edges.
2. Name (also long names and names with accents), conference name, dates, type and signatories are correct; the
   background and logo are sharp.
3. The verification ID is printed in full and matches the History entry; the QR code decodes (phone camera) to
   `<APP_URL>/verify/<ID>`.
4. On the local or UAT copy the demonstration band is present; on the HTTPS server it is absent.
5. The corrected certificate has a new number and ID; the old ID verifies as "revoked, replaced".
6. The SHA-256 shown in History equals `sha256sum` of the downloaded file.
7. Printing at 100 % on A4 keeps the QR scannable.

**Result of 2026-12-21** (lab, synthetic accounts; images in `docs/evidence/certificates/`). Inspected: participation v1
(FEAT-C0006), participation v2 correcting FEAT-C0002 (FEAT-C0007), presentation (FEAT-C0010), reviewer v2 with a long
accented name (FEAT-C0012), rendered in Chromium's PDF viewer.

| Point | Result |
|---|---|
| 1 | A4 landscape, nothing cut off, in Chromium's PDF viewer. A **second reader** (Acrobat or another) not checked: manual |
| 2 | Type wording correct for all three types ("of participation / presentation / appreciation"; "has participated in / presented a paper at / served as a reviewer for"); conference name correct; long name fits on one line (size reduced automatically). **FAIL for names with letters outside Windows-1252** (fixed the same day, see "Unicode names" below): "Ānanda Śrī …" printed as "?nanda ?r? …" (ñ, ü correct). The base-14 PDF fonts cover Windows-1252 only, so every other letter (ā ī ū ś ṣ ṇ ṭ ḍ …, and Devanagari) prints as "?"; the Node version had the same limit (PARITY_REPORT.md). No signatories or logo were configured in the fixture: not checked |
| 3 | Verification ID printed in full = the database token; the QR decodes (`scripts/test-lab/pdf-qr.mjs`, ZXing) to `<APP_URL>/verify/<ID>` for all four. Phone-camera decoding: manual |
| 4 | Band "LOCAL DEMONSTRATION CERTIFICATE - NOT PUBLICLY VERIFIABLE" present on the lab address; `isLocalBase`: band for http, localhost, .local, private IPs; no band for public `https://` hosts |
| 5 | The correction has a new number and ID; the old certificate is revoked "Replaced by a corrected certificate: …" |
| 6 | SHA-256 of each file = `content_sha256` (all four) |
| 7 | Printing at 100 %: manual |


## Unicode names (2026-12-21, FV-8)

Text that fits Windows-1252 keeps Times/Helvetica (existing certificates look the same). Any other text — Latin
Extended (Ā ī Ś ṣ), Vietnamese, Greek, Cyrillic, Devanagari (Nepali, Hindi) — is drawn in the bundled Noto fonts
(`backend-php/resources/fonts/noto/README.md`, SIL OFL 1.1); Devanagari is shaped by HarfBuzz (`hb-shape`, in the
application image) so conjuncts and vowel signs are correct. Copying the name from the PDF gives the original letters.
A name too long for one line at 20 pt is split over two lines.

**Scripts without a bundled font are refused, never printed as "?"** (2026-12-21). Supported: Latin (with accented,
Latin Extended and Vietnamese letters), Greek, Cyrillic and Devanagari. Bengali, Tamil, Telugu, Gujarati, Gurmukhi,
Arabic, Hebrew, Thai, Chinese, Japanese, Korean and other scripts are not. A certificate whose recipient name,
conference name, template text or signatory has such characters is never issued:
- manual issue, reissue and the preview answer **400** naming the field and the characters;
- bulk generation (participation, reviewers, best paper) leaves those recipients out, issues everyone else, and lists
  them as `unprintable` (the convenor page shows "Not issued, because their name has characters certificates cannot
  print: …"); nothing is stored for them and no certificate number is used;
- an unprintable conference name, template text or signatory stops the whole request with a 400.

**Other PDFs still use the base-14 fonts (Windows-1252):** attendee badges, the abstract book, programme and analytics
reports. Names outside Windows-1252 print there as "?" (unchanged; documented limit). Synthetic samples: `php scripts/certificate-samples.php <folder>` (inside the image for
Devanagari shaping); regression tests: `tests/Unit/CertificateUnicodeTest.php`.
