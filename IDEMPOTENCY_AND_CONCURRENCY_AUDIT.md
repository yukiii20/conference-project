# Idempotency, duplicate-prevention and concurrency audit

Date: 2026-12-29 · Branch: `final-hosting` (local, not pushed) · Baseline: `ffc89db`
Scope: the active PHP API (`backend-php/`) that production runs (2 PHP-FPM copies, 1 email worker, 1 scheduler,
MySQL 8, Redis; `deploy/production/compose.production.yaml`) and the React client that calls it. The legacy Node
server in `server/` is not deployed and was not changed.

## Summary

The application already handles most retries and races well. MySQL unique keys, row locks (`SELECT … FOR UPDATE`),
checked state transitions, `INSERT IGNORE` / duplicate-key handling, `FOR UPDATE SKIP LOCKED` queue claims, single-use
token hashes and an existing request-id replay for desk check-in cover almost every endpoint in scope.
Before production, three defects were **demonstrated** against the baseline code and fixed:

| # | Defect (baseline `ffc89db`) | Evidence before the fix | Fix |
|---|---|---|---|
| D1 | **Manual payment recording had no duplicate protection.** A double-click, a double-tap or a retry after a lost answer recorded the money twice. That inflated `amount_paid` and could auto-confirm an unpaid registration. | 8 simultaneous identical requests → **8 payments**. 6 HTTP requests split over 2 replicas → **6 payments**. A retry after a lost answer → a 2nd payment. | Formal idempotency key, stored in the **existing** unique column `payments.idempotency_key` (it was in the schema but unused). No new table, index or middleware. |
| D2 | **A repeated "create submission" made duplicate drafts**, which also count toward `max_submissions_per_author`. | 5 simultaneous identical creates → **5 drafts**. | An identical draft (same author, conference, track, title and abstract) created by the same author in the last 10 minutes is returned instead of a new one. The check runs after the existing per-author row lock. |
| D3 | **Two sign-ups racing with one address got the wrong answer.** The loser got a generic `409 "This already exists."` without the `account_exists` code that the sign-up form uses for "sign in instead". | 6 simultaneous sign-ups → 1 account (no duplicate) + **5 × raw duplicate-key error** (HTTP: generic 409, no code). | The duplicate-key error on `users.email` is mapped to the same `409 account_exists` answer a later sign-up gets. |

No database schema, index, table, middleware, dependency or architecture change was made. Nothing was deployed or
pushed. The system is **not** exactly-once end to end: email delivery is at-least-once after a worker crash (see E1).

## How it was tested

`scripts/test-lab/idempotency-audit.sh` (harness: `idempotency-audit.php`) runs only against the throwaway lab
MySQL (`127.0.0.1:3399`):

- It builds a fresh database `conference_cms_php_idem` from the lab's `verify.sql`, applies the remaining reviewed
  schema changes in `MANIFEST` order, adds synthetic `@example.com` data, and drops the database afterwards.
- Every concurrent scenario starts **separate PHP processes** that wait for one shared start instant and then call
  the real application code. Each process has its own connections and memory, like separate replicas sharing MySQL.
- The HTTP scenarios go through **two independent `php -S` servers** (ports 4311/4312) with real session cookies and
  the origin guard.
- Email-worker probes are delivered to the lab's local SMTP catcher and counted per message.

Nothing ran against `conference_cms_local`, the Docker live or UAT copies, Brevo or the Node server. The UAT data is
untouched. Peak use was one mysqld (96 MB buffer pool), two `php -S` and at most 8 short PHP processes, run with
about 0.8 GB of RAM free.

```bash
bash scripts/test-lab/idempotency-audit.sh                        # the fixed code: 36/36 PASS
IDEM_BASELINE=ffc89db bash scripts/test-lab/idempotency-audit.sh  # the same checks on the old code: 15 FAIL (D1-D3)
```

Other checks run on the changed code: contract scenarios `10*` (auth/sign-up), `70`, `71` (submissions) and `120`
(payments) against PHP: all pass. PHP unit suite: 53 pass and 1 is skipped. 4 errors come from tests that need `pdo_sqlite`, which
this machine's PHP lacks; they are unrelated to these changes. Frontend: `tsc` clean, ESLint clean, Vitest 345/345.
No browser run of the payments dialog was made; there was not enough free memory for Playwright next to the other
servers.

## Results (fixed code)

| ID | Scenario (test types 1-10 from the brief) | Result |
|---|---|---|
| P1 | Payment **without** a key, double-click (1, 2): still records twice. This is kept for old clients and documents D1. | PASS (2 payments) |
| P2 | 8 simultaneous processes, same key (2, 3) → 1 payment, every answer names it; 1 email, 1 notification, 1 audit entry | PASS |
| P3 | Committed, answer discarded, retried (4, 5) → replayed (`replayed: true`), still 1 payment | PASS |
| P4 | Same key with a different amount / organiser / registration / conference (10) → `409 idempotency_key_reused`, nothing recorded, nothing disclosed | PASS ×4 |
| P5 | Transaction failure *after* the payment row was written (test-only trigger) (8) → nothing kept, key still free, retry records once and confirms | PASS |
| P6 | Process killed inside its transaction (6) → nothing committed; retry records once | PASS |
| P7 | HTTP: 6 simultaneous requests, same key, alternating between 2 replicas (3) → all 201, 1 payment | PASS |
| P8 | HTTP: client gives up while the server is blocked; the server then commits; retry on the **other** replica (4) → replayed, 1 payment | PASS |
| P9 | HTTP: another organiser of the same conference sends someone else's key (10) → 409, no ids leaked | PASS |
| P10 | HTTP: malformed key → 400 | PASS |
| P11 | A deliberate second payment (new key, same amount) → recorded (legitimate repeat kept) | PASS |
| R1 | 6 simultaneous approvals of one receipt (9) → 1 confirmed, 5 × 409, 1 confirmation email | PASS |
| R2 | 4 simultaneous rejections → 1 rejected, 3 × 409, 1 email | PASS |
| R3 | Approval after a rejection → still possible once (controlled transition) | PASS |
| S1 | 5 simultaneous identical submission creates → 1 draft, all answers name it | PASS |
| S2 | A different paper by the same author → created | PASS |
| U1 | 6 simultaneous sign-ups with one address → 1 account, 5 × `409 account_exists` | PASS |
| C1 | 4 simultaneous bulk certificate generations (9) → exactly 1 certificate per eligible person | PASS |
| C2 | Repeated generation → `issued 0, skipped 1` | PASS |
| C3 | 3 simultaneous reissues of one certificate → 1 replacement, 2 × 400 | PASS |
| C4 | A deliberate later reissue → works (version 3) | PASS |
| A1 | 5 simultaneous desk check-ins with one `request_id` → all ok (replay), 1 attendance row | PASS |
| A2 | Two different scans of one ticket → 1 ok, 1 "already checked in" | PASS |
| A3 | Another staff member reusing the `request_id` → 409, not a silent replay (10) | PASS |
| A4 | The `request_id` replayed against another conference → refused (10) | PASS |
| A5 | 3 simultaneous ticket revocations → 1 ok, 2 × 409 | PASS |
| A6 | 2 simultaneous ticket reissues → serialised; both deliberate rotations recorded, old tokens retired | PASS |
| L1 | 6 simultaneous poll votes by one person → 1 ballot | PASS |
| L2 | 6 simultaneous upvotes by one person → `vote_count = 1` | PASS |
| E1 | 3 email workers in parallel, plus recovery of 2 claims left by a crashed worker (6) → 32 messages delivered, none twice | PASS |
| E2 | A claim younger than 10 minutes is not taken from a worker that may still be sending | PASS |
| E3 | 3 replicas publish one scheduled announcement at once → fanned out once (19 emails for 19 members) | PASS |

Test type 7 (**Redis outage**) was not run live: this machine's PHP has no Redis extension, and the Docker copies
were off-limits (UAT data, RAM). It is covered by code review and the existing unit tests: `LiveCache` and the
rate-limit and scheduler tests, 13/13 pass. Redis is **not part of any duplicate-prevention path**. It holds only:

- rate-limit counters (on a Redis error each server counts by itself via APCu, so during an outage the limits apply
  per replica, about 2× looser), and
- the live Q&A/poll read cache (on error the value is computed from MySQL).

So a Redis outage or recovery cannot cause or hide a duplicate write.

## Endpoint-level matrix

Protection key: **UQ** unique key · **LOCK** row lock + re-check inside the transaction · **ST** checked state
transition · **ATOM** atomic conditional update / `INSERT IGNORE` · **SKIP** `FOR UPDATE SKIP LOCKED` claim ·
**TOK** single-use token hash · **IK** idempotency key · **RID** request-id replay (audit log) · **TX** one transaction
(all or nothing). "Retry answer" means what a client gets when it repeats a request that already succeeded.

| Area | Endpoint (PHP) | Protection | Retry answer | Verdict |
|---|---|---|---|---|
| Conference creation | `POST /api/admin/conferences` | UQ `conferences_slug_live_uq`, `code_live_uq`; TX | 409 "This already exists." | Protected |
| Convenor invite / assign | `POST /admin/conferences/:id/convenor(-invite)` | LOCK conference row; UQ `conference_members_one_convenor_uq`; old invitation tokens expired in the TX | 409 | Protected |
| Manager/reviewer invitation | `POST /conferences/:id/members/invite`, `…/invitations/:iid/resend` | LOCK pending invitation; UQ `conference_invitations_one_pending_uq`; UQ `users_email_uq` | 409 `invitation_pending` | Protected |
| Invitation acceptance | `POST /invitations/:token/accept`, `/auth/accept-invitation` | TOK + LOCK (`FOR UPDATE` on `token_hash`); existing contract test `concurrent-invitation.mjs` (1 × 200, 1 × 410 `invitation_used`) | 410 `invitation_used` | Protected |
| User registration (sign-up) | `POST /api/auth/register` | UQ `users_email_uq`; TX | 409 `account_exists` | **Fixed (D3)** |
| Role requests | `POST /auth/request-role`, `/role-requests` | UQ `role_requests_one_pending_uq` → 409 | 409 `role_request_pending` | Protected |
| Conference registration | `POST /conferences/:id/register`, registration at sign-up | UQ `registrations_one_active_uq`; LOCK counter (numbers stay unique and in sequence; existing `concurrency-race.sh`) | 409 "already have an active registration" | Protected |
| Self-cancel / admin cancel | `DELETE /my-registration`, `DELETE /registrations/:id` | LOCK + ST | 404 / 409 | Protected |
| Abstract / paper creation | `POST /conferences/:id/submissions` | LOCK user row (per-author limit) + identical-draft replay | 201 + the same draft id | **Fixed (D2)** |
| Submit | `POST /submissions/:sid/submit` | LOCK + ST (`draft`/`revision_required` only); number counter LOCK | 409 | Protected |
| Withdraw / delete | `POST …/withdraw`, `DELETE …/:sid` | LOCK + ST | 409 | Protected |
| Revision / file upload | `POST /submissions/:sid/files/:kind` | LOCK on `MAX(version)`; UQ `submission_files_version_uq`, `one_final_uq`; file removed if the TX fails | A **new version** each time (intended: a new revision is a legitimate repeat) | By design |
| Review draft / submit | `PUT/POST /reviews/assignments/:id…` | LOCK assignment + ST (`in_progress`); UQ `reviews_assignment_uq` (upsert) | 409 "Accept this assignment…" | Protected |
| Assignment / bids / conflicts | `POST /reviews/…` | UQ `review_assignments_uq`, `review_bids_uq`, `conflicts_of_interest_uq` | 409 / upsert | Protected |
| Decisions | `POST …/decision` | LOCK submission + ST; UQ `submission_decisions_uq` | 409 | Protected |
| Receipt upload / re-upload | `POST /conferences/:id/my-registration/receipt` | LOCK + ST (`pending` only); the newest file replaces the older one | 201 (a replacement is a legitimate repeat) | By design |
| Receipt approval | `PATCH …/registrations/:id/confirm`, `POST …/bulk-confirm` | LOCK + ST (`pending` only); 1 confirmation email | 409 | Protected |
| Receipt rejection | `POST …/registrations/:id/reject` | LOCK + ST (not already rejected) | 409 | Protected |
| Manual payment | `POST …/registrations/:id/payments` | **IK** (`payments.idempotency_key`, UQ) + LOCK registration; `txRetry` | 201 + the same payment, `replayed: true` | **Fixed (D1)** |
| Void / waive | `POST …/payments/:pid/void`, `…/waive` | LOCK + ST (`successful` only / already waived) | 409 / 400 | Protected |
| QR ticket generation | on registration / confirm | UQ `registrations_qr_uq`; the token is generated once per registration | – | Protected |
| Ticket revocation | `POST …/registrations/:rid/ticket/revoke` | LOCK + ST | 409 `ticket_revoked` | Protected |
| Ticket reissue | `POST …/registrations/:rid/ticket/reissue` | LOCK; each call rotates the token (old hash in UQ `attendance_ticket_events_old_token_uq`) | Rotates again (deliberate operation; older tokens report "replaced") | By design |
| Desk check-in (QR / manual) | `POST /conferences/:id/checkin`, `/checkin/manual` | UQ `conference_attendance_once_per_day_uq` + **RID** (same staff member, 10 min) | 200 replay with RID; 409 without | Protected |
| Session attendance | `POST …/sessions/:sid/checkin(/manual)` | UQ `session_attendance_once_uq` + RID; voided rows revived | 200 replay / 409 | Protected |
| Check-out | `POST …/checkin/:rid/checkout` | LOCK open row | 404 | Protected |
| Certificate bulk generation | `POST …/certificates/generate` | LOCK counter (serialises a conference's issuance); dedupe check + UQ `certificates_one_active_uq` | `issued 0, skipped n` | Protected |
| Best paper / speaker / manual | `POST …/certificates/…` | Same as above; manual → 409 when a valid one exists | 409 / skipped | Protected |
| Certificate reissue | `POST …/certificates/:cid/reissue` | LOCK + ST (`issued` only); revoke and new issue in one TX; UQ `certificates_replaces_uq` | 400 "Only a valid certificate…" | Protected |
| Live Q&A ask | `POST …/audience/sessions/:sid/questions` | LOCK user row; same-text check; 15 s spacing; max 5 per session | 409 / 429 | Protected |
| Upvote | `…/audience/questions/:qid/vote` (vote / unvote) | PK `(question_id,user_id)` + ATOM; counter changed only when a row changed | 200, unchanged count | Protected |
| Poll vote | `PUT …/audience/polls/:pid/vote` | PK on the ballot; triggers; LOCK ballot for permitted changes | 409 `already_voted` (or the change is applied) | Protected |
| Poll open / close / edit | `POST …/sessions/:sid/polls/:pid/open`/`close`, `PUT …/polls/:pid` | LOCK + ST | 409 | Protected |
| Bulk email send | `POST …/bulk-email/:id/send` | LOCK + ST (`draft` only); UQ `bulk_email_recipients_uq` | 400 "already been sent" | Protected |
| Announcement publish | `POST …/announcements…`, scheduled publish | LOCK + ST (`scheduled` only), fan-out in the same TX | – (E3) | Protected |
| Email queue claim | worker `emails:work`, `/api/internal/tick` | SKIP + serialised quota lock; per-row `queued→sending` ATOM; final status by id | – | Protected (at-least-once, see below) |
| Email retries | `failed` rows with `attempts < MAX`, exponential backoff | Retries only failures classified as safe; "handed over, link lost" is never retried; SMTP Message-ID derived from the row id | – | Protected |
| Stuck claims | `EmailWorker::recover()` | Only `sending` rows older than 10 minutes go back to `queued` | – | At-least-once |
| Review reminders job | tick / scheduler | UQ `review_reminders_uq` + `INSERT IGNORE` before queueing | – | Protected |
| Schedule-change emails job | tick / scheduler | SKIP + `emailed_at` set in the same TX | – | Protected |
| Internal tick | `POST /api/internal/tick` | Bearer secret (`hash_equals`); per-instance `flock`; every job above is safe across instances by itself | 202 "already running" | Protected |

## Idempotency-key design (D1)

- **Where:** optional body field `idempotency_key` (UUID) on `POST /api/conferences/:id/registrations/:rid/payments`.
  It uses the body, like desk check-in's existing `request_id`, so the shared API client and the CORS/origin rules
  are unchanged. The value is stored in `payments.idempotency_key`, which already existed with a unique index and a
  UUID default.
- **Client:** `src/components/attendance/PaymentsModal.tsx` keeps one key per payment entered. Submitting the same
  details again (for example after a lost answer) reuses it. A key is cleared after a success, and changing the
  amount, method, reference or registration makes a new one. The UUID falls back to `getRandomValues` on plain-http
  pages.
- **Ownership:** a stored key is honoured only for the same organiser (`recorded_by`), conference and registration.
  Anything else gets `409 idempotency_key_reused`, without saying what the key belongs to (P4, P9).
- **Payload consistency:** amount (to 2 decimals), method, reference and, when given, `paid_at` must match. Otherwise
  409 (P4).
- **Concurrency:** the registration row lock serialises requests for one registration. A `FOR SHARE` read of the key
  waits for a request that is still running and then sees its row. A first-use deadlock between two different
  registrations sharing a key is retried (`Db::txRetry`; every effect is inside MySQL) and then refused (P2, P7).
- **Response replay:** 201 with the original payment `id`, the **current** `amount_paid`, `confirmed` (the
  registration's current status) and `replayed: true`. The client only reloads the list afterwards.
- **Failure recovery:** the key is written in the same transaction as the payment, email, notification and audit
  entry. A failed or killed request keeps nothing, so the retry records once (P5, P6).
- **Expiration:** none is needed. The key lives exactly as long as the payment row, payments are never deleted
  (voids keep the row), and keys are random UUIDs that the client never reuses for a different payment. There is no
  separate record to clean up.
- **Compatibility:** a request without a key behaves as before (P1). The contract scenario 120 is unchanged and
  passes.

## Residual risks and observations (not changed)

These were reviewed. None is a demonstrated duplicate defect, so per the brief they were left as they are:

1. **Email after a worker crash is at-least-once.** If a worker dies after the provider accepted a message but
   before the row is marked `sent`, recovery re-sends it after 10 minutes. SMTP copies share a stable Message-ID;
   Brevo copies do not. Exactly-once delivery is not claimed.
2. **Retries of already-applied state transitions get 409, not the original success.** This applies to approval,
   rejection, conference registration, submit, review submit, poll vote without vote change, and certificate
   reissue. No duplicate is created; the UI reloads and shows the final state.
3. **Ticket reissue double-click** rotates the token twice and sends two notifications (A6). Reissue is a deliberate
   operation, and both rotations are audited.
4. **Bulk-email `createDraft`** finds its new id with `ORDER BY created_at DESC` in the conference. Two organisers
   saving drafts in the same millisecond could be told each other's id. Not demonstrated; worth a follow-up
   (`SELECT id … WHERE created_by = ?`, or generating the id in PHP).
5. **Certificate numbers** can skip a value when a duplicate is detected after a number was taken. This is the
   documented, intended numbering behaviour (`CertificateIssuanceService::issue`).
6. **Clients other than the web app** (scripts calling the payments API directly) are protected only if they send
   `idempotency_key`.
7. **The Node server** (`server/`, not deployed) does not implement the payment key, the draft replay or the
   sign-up mapping. `AGENTS.md` still calls Node authoritative, but the operational deployment is the PHP stack.

## Files changed

- `backend-php/app/Modules/Registration/RegistrationPaymentService.php`: idempotent `record()` and `replay()`.
- `backend-php/app/Modules/Registration/RegistrationPaymentRoutes.php`: optional `idempotency_key` (UUID).
- `backend-php/app/Modules/Submissions/SubmissionService.php`: identical-draft replay in `create()`.
- `backend-php/app/Modules/Auth/AuthService.php`: duplicate-key → `409 account_exists` in `registerUser()`.
- `src/components/attendance/PaymentsModal.tsx`: sends one key per payment entered.
- `scripts/test-lab/idempotency-audit.sh`, `scripts/test-lab/idempotency-audit.php`: the regression run above.

The client/server schema parity test (`server/tests/schemaParity.test.ts`) leaves payments out on purpose (its
comment explains why), and the client `paymentSchema` is unchanged. The key is added after validation.

Deployment needs a new release image (PHP + frontend) through the normal release procedure. **Not done, awaiting
approval.**

### Follow-up superseding the legacy P1 compatibility exception
Manual payment creation requires a UUID idempotency_key. Reuse that UUID for retries of the same transaction, including a lost response. Use a new UUID for a distinct payment even when the amounts match. Clients without a key must refresh before recording money. The existing unique index enforces this without a migration.
Desk retries within the replay window use the staff member, registration, attendance date and request ID. The scan transaction locks the registration before establishing its read snapshot. A different scan of an already checked-in registration still returns 409.
