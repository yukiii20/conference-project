# Personal data, retention and privacy requests (draft for public operation, 2026-12-11)

Builds on RETENTION_AND_ERASURE.md (tool and tested erasure procedure) and PRIVACY_NOTICE_DRAFT.md (text for users).
**Nothing here has been applied: no record was deleted, archived or changed.** Items marked ⚖ need confirmation by
the responsible organisation (university / legal / finance office); no legal retention period is assumed here.

## 1. Data inventory (from the schema, 71 tables)

| Category | Where (tables / storage) | Purpose | Who can see it (enforced server-side) | Third parties |
|---|---|---|---|---|
| Identity and contact: name, email, phone, institution, department, position, country, ORCID, bio, photo | `users`; photo in private storage | accounts, communication | the person; organisers of conferences they belong to; platform admins | email address and name to Brevo when an email is sent |
| Credentials | `users.password_hash` (bcrypt), `auth_sessions` (hashed token, IP, browser), `auth_tokens` (hashed reset/verification tokens) | sign-in, security | nobody reads hashes; sessions: the person (list) and admins | none |
| Roles and membership | `platform_user_roles`, `conference_members`, `role_requests`, `conference_invitations` (email, token hash) | authorisation | organisers, admins | invitation email via Brevo |
| Research submissions | `submissions`, `submission_authors` (co-authors' names, emails, affiliations, ORCID), `submission_files` (private storage), `submission_status_history`, `submission_decisions`, `submission_publications` | peer review, programme, proceedings | authors of the paper; organisers; assigned reviewers (no author identity under blind review); public only after publication | none |
| Reviews | `reviews`, `review_assignments`, `review_bids`, `conflicts_of_interest`, `reviewer_tracks` | peer review | organisers; the reviewer; authors see only comments-to-author | none |
| Registration and payments | `registrations`, `payments` (amount, method, reference, recorder), `registration_fees/categories`, receipts generated on demand, `payment_webhook_events` (no PHP code writes it; table kept from the Node version) | attendance, finance | the person; organisers; check-in staff (registration only) | none (payments are recorded by organisers; no card data is ever stored) |
| Attendance | `conference_attendance`, `session_attendance`, QR ticket (derived) | entry, certificates | organisers, staff | none |
| Certificates | `certificates` (name, verification code); PDF in storage | proof | the person; anyone with the code (verification page shows name and type) | none |
| Feedback, Q&A, suggestions | `conference_feedback`, `feedback_*`, `session_questions/votes/ratings`, `suggestions` (optional name/email) | quality, programme | organisers; admins (suggestions) | none |
| Email history | `email_logs` (recipient, subject, template values, status), `bulk_email_recipients` | delivery, support | organisers (their conference), admins | Brevo (content and address) |
| Security log | `audit_logs` (actor, action, entity, old/new values, IP, browser) — **append-only** (triggers) | accountability | platform admins; convenors (their conference's activity log) | none |
| Notifications | `notifications` | in-app messages | the person | none |
| Speakers, committees | `conference_speakers`, `committee_members` (public profiles) | public programme | public | none |
| Backups | full copies of all of the above | recovery | owner only (protected folder / encrypted off-site) | off-site storage provider (encrypted; the provider cannot read it) |
| Server logs | gateway access log (path area, status, IP), container logs | operation | administrator | none |

## 2. Retention: recommendation per category

"Approval" = who must decide. No automatic deletion exists or is proposed except where it already runs.

| Category | Sensitivity | Growth (measured / expected) | Recommended | Archive? | Delete? | Approval | Recovery implication |
|---|---|---|---|---|---|---|---|
| Expired sessions, used/expired reset and verification tokens | high (security) | small | **already purged daily** (`SessionCleanup`) | no | yes (automatic, existing) | none (existing) | none |
| Expired invitations | medium | small | keep record, token unusable after expiry | no | optional after 12 months | owner | none |
| Email log | medium (addresses, subjects) | ~1 row per email; 300/day max | **12 months**, then pseudonymise address/subject (keep status/counts) | no | pseudonymise | owner | old delivery questions unanswerable |
| Audit log | high (IP, old/new values) | ~1 row per change; live: 18 rows in 8 days | **24 months**, then redact values/IP/browser, keep action+time+entity; never delete rows | no | redact only (procedure, triggers restored) | owner ⚖ | accountability trail kept in reduced form |
| Server/container logs | medium (IPs) | rotated (5 MB × 2 per container) | as now (days) | no | rotation | none | — |
| Uploaded temp/failed uploads | low | none found: uploads stream to storage after validation; no temp table | — | — | — | — | — |
| Background job history | low | email worker state is one settings row; no job table | — | — | — | — | — |
| Conference records (programme, tracks, sessions) | low | per conference | keep with the conference archive | **yes** (archive status exists) | no | organisers | — |
| Research submissions and files, reviews, decisions | high (unpublished research, reviewer opinions) | ~1–100 MB per conference (files) | keep while the conference archive is kept; then delete rejected papers' files, keep accepted/published | yes | rejected files only, after the period | organisers ⚖ (academic integrity / publisher rules) | deleted files are gone after backups rotate |
| Registrations and payments | high (financial) | per participant | **keep for the finance-record period** ⚖ (often several years; not assumed here) | yes | no (until the period ends; never via the app) | finance office ⚖ | — |
| Certificates | medium | per participant | keep while verification must work | no | no | organisers | revoking breaks verification links |
| Backups | everything | 14 local + off-site 14 daily/8 weekly/6 monthly | as stated | — | rotation | owner | erased people persist until rotation (≤ 6 months off-site) |

**Protection of financial and audit records (prepared, tested on the test copy):** the audit log is append-only by
trigger. Payments, registrations, certificates, decisions, reviews and submissions are changed only by status in the
code (never deleted); `scripts\db-hardening.ps1 -Live delete-narrow` removes the application account's DELETE right on
those tables (DELETE remains on the 21 tables the code deletes from). Then neither a bug nor a stolen application
password can destroy them; only the database owner (root, inside the container) can.

## 3. Procedures for privacy requests (draft)

**Common steps for every request**
1. Record it: date, requester, channel, request type, in a request register (a simple spreadsheet kept by the owner,
   outside the CMS). Answer within the period stated in the privacy notice (⚖, e.g. 30 days).
2. **Verify identity:** the request must come from the account's email address (reply to the request from the
   platform address and ask for confirmation), or the person signs in and confirms from their profile. Never act on a
   request that only *names* someone. For co-authors without an account: confirm through the address stored on the
   paper.
3. Check holds ⚖: open financial records (payments), papers accepted for publication, issued certificates, an open
   dispute. Record the decision and the reason.
4. Act (below), then record completion and what was not done and why.

| Request | How (today's tools) | Notes |
|---|---|---|
| **Access / export** | admin reads: profile (Super Admin → Users), submissions, reviews written, registrations/payments, certificates, emails sent (Email log, filtered by address); `db-hardening.ps1 -Live erasure-report -Email <addr>` lists where the person appears (counts, read-only) | a self-service export does not exist (future improvement); deliver as a PDF/CSV by email to the verified address |
| **Correction** | the person edits **My profile**; organisers correct registration names; co-author details are edited by the submitting author | audit log keeps the old value (by design) |
| **Account deletion** | Super Admin → Users → **Anonymise** (name, email, phone, photo replaced; signed out everywhere) | history (submissions, reviews, payments) stays, attributed to "Anonymised user" |
| **Full erasure** | RETENTION_AND_ERASURE.md §2: backup → `erasure-report` → dry run → `erase-person -Apply` (anonymises everywhere, redacts the person's audit entries with the triggers suspended and **always restored**, adds a value-free `user.erase` entry) → delete photo files by hand → withdraw certificates if requested | tested on the test copy (0 rows keep the address; 14/14 triggers restored); Windows tool today — port to the server script before public launch |
| **Backups** | not edited; the person disappears when backups rotate (≤ 14 days local, ≤ 6 months off-site); say so in the answer; remove from `KEEP` backups only as a separate, approved step | restoring an old backup would bring the person back: keep the request register and re-apply erasures after any restore |

**Audit integrity:** erasure redacts *values* (name, email, IP) in the person's audit entries but never deletes rows
or changes action/time/entity, and records the erasure itself. The append-only triggers are suspended only inside
that one procedure and restored with their original owner; the script stops loudly if they are not.

## 4. Items needing legal or institutional confirmation ⚖

Responsible organisation and contact; applicable law / jurisdiction (e.g. Nepal's Individual Privacy Act 2018 and
any rules of participants' countries — not assessed here); finance-record retention period; research-record and
publication retention; whether IP addresses in the audit log are needed for 24 months; answer period for requests;
whether a data-protection contact must be named; hosting region (EU/India/Singapore) and Brevo (France) as processors.

## 5. Recommended retention periods, with reasoning and storage (2026-12-11 evening)

Measured on the live copy today (read-only): audit_logs 18 rows / 96 KiB, email_logs 6 rows / 80 KiB, sessions 11,
tokens 3; personal payload ≈ 140 bytes per audit row and ≈ 160 bytes per email row (plus indexes). Estimate for a
300-participant conference year: ≈ 20,000 audit rows and ≈ 3,000 emails ≈ **10–20 MB**. Storage is therefore not a
reason to delete anything; the periods below are chosen for **privacy and usefulness**. Nothing is deleted
automatically except what already is (sessions, tokens). Each period is a recommendation awaiting the owner's and,
where marked ⚖, the institution's confirmation.

| Data | Recommended | Reasoning | Storage implication |
|---|---|---|---|
| Audit log | keep rows; **redact** values, IP and browser after **24 months** ⚖ | covers two conference cycles for disputes ("who changed this decision?"); the action/time/entity trail stays for accountability; IPs are personal data with no use after a security incident window | negligible (≈ 1 MB per 1,000 rows incl. indexes) |
| Email log | **pseudonymise** address, subject and template values after **12 months** | support questions ("did my invitation arrive?") come within weeks; counts and statuses stay for statistics | negligible |
| Expired sessions | **deleted daily** (existing `SessionCleanup`) | no purpose after expiry; holds IP and browser | none |
| Used / expired reset, verification and invitation tokens | **deleted daily** (existing) | single-use secrets; stored only as SHA-256 hashes | none |
| Temporary files | none exist (uploads are validated in memory and written once to storage) | — | — |
| Application and container logs | **as now**: rotated at 5 MB × 2 per container (days to weeks); gateway logs only the path area, never tokens | troubleshooting only; contain IP addresses | ≤ 10 MB per container |
| Backups (this computer) | **newest 14 complete** + `KEEP.txt` folders (as now) | two weeks of daily restore points; KEEP folders are the pre-automation and UAT baselines — review them once a year, since an erased person stays in them | ≈ 0.5 MB per backup today |
| Backups (future off-site) | 14 daily, 8 weekly, 6 monthly | longer history for late-noticed mistakes; erased data disappears after ≤ 6 months | small (de-duplicated, compressed) |
| Conference, research, registration and payment records | **keep; no automatic deletion** ⚖ | the conference archive, academic integrity and financial records; periods must come from the institution and finance office | — |

How to apply (when decided): `scripts\db-hardening.ps1 -Live retention-report` shows what would qualify; redaction
and pseudonymisation would be one reviewed, tested procedure per year (like `erase-person`), never a background job.
