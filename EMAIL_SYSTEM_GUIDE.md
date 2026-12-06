# Email system guide

How Conference CMS sends email, in XAMPP and in Docker, and how to run, watch, test and switch it over.
Updated 2026-12-06. Configuration details per variable: `EMAIL_SYSTEM_SETUP.md`. Problems: `EMAIL_TROUBLESHOOTING.md`.
Test evidence: `EMAIL_TEST_REPORT.md`. Nothing here contains a key, password or token.

## 1. Where email runs today

| | XAMPP (http://localhost) | Live Docker copy (http://localhost:8080) | Test Docker copy (http://localhost:8090) |
|---|---|---|---|
| Database | `conference_cms_local` (MySQL80) | `conference_cms_local` in its own MySQL container | `conference_cms_scale` (synthetic) |
| Provider | Brevo HTTP API | **console (nothing sent) until the cutover**, then Brevo | local catcher (Mailpit, http://localhost:8026) |
| Worker | starts with Apache when `CMS_EMAIL_WORKER=on`; blocked for good after the cutover | 1 container, **off** until the cutover | 1 container, on |
| Who can receive email | allow-list (`EMAIL_ALLOWED_RECIPIENTS`) | **everyone** (`EMAIL_RECIPIENTS=open`, since 2026-12-06 evening); reserved test domains refused | allow-list `@example.com,@example.test,@test.local` (always) |
| Daily limit | 300 | 300 | 300 |
| Brevo reached over | IPv4 (`BREVO_IP_VERSION=4`, since 2026-12-06) | IPv4 (Docker has no IPv6) | never (no internet) |
| Real delivery | test email 2026-12-03 | **confirmed by you on 2026-12-06** (test email #52 and password reset #54 arrived) | — |
| Settings file | `backend-php\.env` | `%LOCALAPPDATA%\ConferenceCMS\live\live.env` (only you can open it) | `...\scalable\scalable.env` |

**Only one place may send real email.** The live copy refuses to start its worker while an XAMPP worker or scheduler
runs, and after the cutover `cutover.txt` stops XAMPP's worker and scheduler from starting. The Brevo key is read from the
settings file when the containers start; it is not in any image, any Git commit or any log.

## 2. How a message travels

```
business action ──► EmailQueue::queue() ──► email_logs row "queued" (same database transaction as the action)
                                              │
          member invitations,                 │   every other email (welcome, convenor invitation, password reset,
          email verification:                 │   decisions, reviews, registrations, certificates, bulk, ...)
          InlineEmail::sendQueued (right away)│   EmailWorker (batches of 20, FOR UPDATE SKIP LOCKED)
                       └──────────────┬───────┘
                                      ▼
            EmailRenderer (escapes every value; HTML + plain text) ─► EmailSafety (database guard, recipient list)
                                      ▼
                         EmailDelivery ─► Brevo (or SMTP / console)
                                      ▼
   sent (= accepted by Brevo) · failed + retry · failed for good · back to "queued" while Brevo refuses the account
                                      ▼
                     Brevo webhook (optional): delivered · bounced (includes blocked)
```

### Statuses as shown on the email page

| Shown | Stored | Meaning |
|---|---|---|
| Queued | `queued` | Waiting for the worker |
| Waiting for provider | `queued` + reason starting "Waiting for the email provider:" | Brevo refused the whole account (IP address, key, credits, outage). No attempt used; sent automatically once Brevo accepts again |
| Held | `queued`/`failed` queued before `EMAIL_WORKER_NOT_BEFORE` | Never sent automatically (protects old and synthetic rows). A **Retry** on a failed one re-queues it with today's time |
| Sending | `sending` | Being handed to Brevo; rows stuck here over 10 minutes go back to the queue |
| Retrying | `failed`, attempts < 5 | Temporary problem; tried again after 2, 4, 8, 16 minutes |
| Accepted by provider | `sent` | Brevo accepted it. **Not proof of delivery** |
| Delivered | `delivered` | Brevo's webhook reported the recipient's server accepted it |
| Bounced or blocked | `bounced` | Brevo's webhook reported a bounce, block, invalid address or error |
| Blocked | `failed`, reason starts with "Not delivered:" | Refused by the safety rules before contacting Brevo (reserved test domain, test database, or a recipient outside the allow-list where one applies). Never sent |
| Failed | `failed`, attempts = 5 | Not retried automatically; the reason says why; **Retry** is available |

"Scheduled" is not an email state: scheduled announcements wait in their own table and queue email when they are published.

### Failure classes (`EmailDelivery`)

| What happened | Class | Effect |
|---|---|---|
| Brevo 401 unrecognised IP, 401 bad key, 403 permission, 402 no credits, 429 rate limit, 5xx, sender not valid, Brevo unreachable; SMTP connect/login refused | **provider-wide** (new 2026-12-06) | Message back to `queued`, attempts unchanged, reason recorded. The rest of the batch is not tried. The worker pauses 1, 2, 4 … up to 30 minutes between tries (at most 48 requests a day while it lasts) |
| Brevo timeout after the request was sent; SMTP link lost after hand-over | uncertain | `failed` for good: Brevo may have accepted it, so no automatic duplicate |
| SMTP 4xx at recipient or data | transient | Retried after 2, 4, 8, 16 minutes, 5 attempts |
| Brevo other 4xx (invalid recipient, bad payload); SMTP 5xx | permanent | `failed` for good |
| Recipient not on `EMAIL_ALLOWED_RECIPIENTS`; database not allowed to send | permanent | `failed` for good, never contacts Brevo |
| Template missing | permanent | `failed` for good |

Before 2026-12-06 a provider-wide refusal counted as one attempt **per message**: one IP change could use up all five attempts
of every queued message within 30 minutes and leave the whole backlog "failed".

## 3. Worker and scheduler

- **Worker** (`php artisan emails:work`): claims up to 20 due rows at a time (`FOR UPDATE SKIP LOCKED`, so several workers
  never take the same row), stays within the daily limit (it claims at most what is left of 300 per UTC day), sends, then waits
  10 seconds. It opens fresh database connections for every batch, so a MySQL restart needs no action. At start it returns
  rows stuck in `sending` for over 10 minutes to the queue.
- **Heartbeat** (new): every 30 seconds the worker writes its state (`running`, `paused` with the reason and next try,
  `stopped`) to `platform_settings` key `email_worker_status`. No message content, address or key is in it. The email page
  and Grafana read it. The cutover's data comparison ignores it.
- **Stopping**: on `docker stop` (SIGTERM), `stop-cms.bat` (stop file) or Ctrl+C, the worker finishes the message it is
  sending, returns the rest of its batch to the queue, writes `stopped` and exits. *Fixed 2026-12-06 for Docker:* the
  container used to run the worker under `sh -c`, so `docker stop` killed it within 0.3 s mid-message; it now runs
  `php artisan emails:work --wait-when-disabled` directly (exit code 0, heartbeat "stopped", verified).
- **Switched off** (`EMAIL_WORKER_ENABLED` not `true`, or no `EMAIL_WORKER_NOT_BEFORE`): the worker sends nothing. In Docker
  it then waits quietly; in XAMPP it does not start. Outside production it only ever touches rows queued at or after
  `EMAIL_WORKER_NOT_BEFORE`, so historical and synthetic rows are never sent.
- **Scheduler** (`php artisan schedule:work`, one container / one XAMPP process): every minute publishes due announcements;
  every 5 minutes returns stuck rows to the queue and sends schedule-change emails in batches; hourly review reminders and
  overdue notices; daily session clean-up. Several schedulers at once publish a notice only once (tested). The internal tick
  (`POST /api/internal/tick`, `CRON_SECRET`) runs the same jobs for hosts without a scheduler.

## 4. What is sent, and when

| Workflow | Template | Path | Trigger |
|---|---|---|---|
| Sign-up welcome | `account_created` | worker | new account |
| Email confirmation | `email_verification` (built in) | right away | accounts created after `EMAIL_VERIFICATION_ENFORCED_FROM`; resend from the sign-in page |
| Forgot password / password reset | `password_reset` | worker | "Forgot password" (also works for invited accounts that never set a password) |
| Convenor invitation (new account) | `convenor_invitation` | right away (since 2026-12-06; the worker sends it if the provider is busy) | Super Admin > Create convenor; the page shows whether it was sent, queued or blocked |
| Manager, reviewer, session chair, staff, author invitation | `member_invitation` | right away | convenor > Members > Invite; Resend |
| Role requests | `role_request_received/approved/rejected` | worker | role request and decision |
| Paper received | `submission_received` | worker | submission |
| Decisions | `decision_accepted/rejected/revision_required` | worker | decision released |
| Reviews | `review_assigned`, `review_reminder`, `review_overdue` | worker | assignment; hourly scheduler; "remind all" |
| Registration and payment | `registration_confirmed`, `payment_received`, `registration_rejected` (payment receipt not accepted, with the reason), `audience_ticket` | worker | registration confirmed, payment verified, receipt rejected, audience registration |
| Programme | `presentation_scheduled`, `schedule_changed`, `audience_schedule_changed` | worker | scheduling; 5-minute change batches |
| Certificates, feedback, announcements, suggestions | `certificate_available`, `feedback_invitation`, `announcement`, `new_suggestion` | worker | release; feedback invitation; publish; suggestion |
| Bulk email | `bulk_email` (stored body, sanitised) | worker | convenor bulk email (counts against the daily limit) |

**Not part of the system** (not added, by design): a "password changed" notice, administrator (Super Admin) invitations
(created from the server console), review-completed emails (in-app notification only), conference-cancellation emails, and
author deadline reminders. Five templates exist only as reference data and no workflow sends them: `attendance_confirmed`,
`deadline_reminder`, `full_paper_reminder`, `registration_received`, `invitation`. There are no per-person email
preferences in the system: the emails above are transactional and always sent (bulk email only to the chosen audience).

## 5. Invitations and passwords

**Convenor (new account)**: Super Admin creates the invitation → user row without password + one-time token (stored as a
hash, valid 7 days) + queued `convenor_invitation` → worker sends it → the link `APP_URL/set-password?token=…&conference=…`
lets the invitee set a password → signed in to that conference's convenor portal. The link works once; a second use, an
invalid or an expired link is refused. After sending, the link in the log is replaced by `[redacted]`.

**Members (manager, reviewer, …)**: convenor invites → `conference_invitations` row (token hash, 7 days) → email sent at once →
`APP_URL/invitations/accept?token=…` → a new person sets a password, an existing person accepts while signed in → role
granted. A second invitation for the same pending role is refused (use **Resend**, which makes the old link invalid);
**Cancel** makes the link invalid.

**Retry of a failed invitation**: after a final failure the link in the log is replaced by `[redacted]`, so the old email
cannot simply be sent again. For a convenor invitation a platform administrator's **Retry** (email page, or
`php artisan emails:retry --database=conference_cms_local --id=<n>` in the worker container, which asks first) creates a
new link and makes the earlier unused links stop working. Member invitations: use **Resend invitation**. Password resets
and confirmations: the person requests a new one.

**Fallback**: an invited person who lost the email uses "Forgot password" with that address; the reset link sets the
password and the account works with the roles it was given.

**Password reset**: generic answer whatever the address; reset link valid 1 hour, single use; a weak password is refused
without using up the link; a successful reset signs out every other session.

## 6. Links in emails

Every link is `APP_URL` + a path. `APP_URL` is per environment: XAMPP `http://localhost`, live Docker
`http://localhost:8080`, test Docker `http://localhost:8090` (set by `compose.yaml` from the port). A trailing slash in
`APP_URL` is removed automatically (2026-12-06). No email link contains a fixed host or port.

> **Localhost links open only on this computer.** A recipient on another computer who clicks `http://localhost:8080/...`
> reaches their own computer, not this CMS. Real participants need a public HTTPS address (section 9).

## 7. The email page (Super Admin > Email log; convenor > Communication > Email log)

- Status tiles that double as filters; search by recipient or subject; status filter; page numbers with totals.
- **Details** for each email: status explained, attempts, last change, next automatic try, full reason, and a preview of
  the message (HTML or plain text) with sign-in links and tokens hidden. The preview is shown in a sandbox without scripts.
- **Retry** for failed email: one at a time; a second click is refused by the server (409), so nothing is queued twice.
- Refresh button, plus quiet refresh every 30 seconds while anything is queued, sending, retrying or waiting.
- **Super Admin only**: worker state and last heartbeat, provider state with Brevo's reason, daily allowance left, 24-hour
  accepted/failed counts, oldest queued email. Convenors see counts for their own conference only; another conference's
  log, summary or preview is refused (tested).

## 8. Monitoring

Grafana (`start-live.bat -Monitoring`, http://localhost:3000; test copy http://localhost:3001), dashboard "Conference CMS",
row "Email" (from the database data source, like the existing queue panel): waiting now (queued, waiting for provider,
sending, retrying, failed), last 24 hours (accepted vs delivered vs bounced), sent this UTC day against 300, average time
from queued to accepted, and seconds since the worker's heartbeat (red above 120 s). `GET /api/health` still reports
`email_queue.queued` and `failed_24h`.

**Delivery vs acceptance.** Without the Brevo webhook every successful email stays "Accepted by provider"; only the webhook
can mark it Delivered or Bounced. The webhook (`POST /api/webhooks/brevo`, `Authorization: Bearer <BREVO_WEBHOOK_SECRET>`)
is implemented and tested but **not active**: Brevo must reach it over the internet, which needs the public HTTPS address.
Do not expose this computer with a tunnel for it.

## 9. Preparing a public HTTPS address (nothing bought or deployed)

When a domain and server exist (`DEPLOYMENT_GUIDE.md`): set `NODE_ENV=production`, `APP_URL=https://cms.your-domain` and
`CLIENT_ORIGIN` to the same origin; production refuses a non-https `APP_URL`. Verify your own sender domain in Brevo (SPF,
DKIM, DMARC) and set `MAIL_FROM` to it. Add the server's fixed IP in Brevo > Security > Authorised IPs. In production
`EMAIL_ALLOWED_RECIPIENTS` may be empty (everyone) or a staging list. Then set `BREVO_WEBHOOK_SECRET` (24+ characters) and
create the webhook in Brevo (Transactional > Settings > Webhooks: delivered, hard bounce, blocked, invalid email,
error; soft bounces are not recorded because Brevo retries them itself) pointing at `https://cms.your-domain/api/webhooks/brevo` with that bearer token.

## 10. Start, stop, check

| | XAMPP | Live Docker |
|---|---|---|
| Start / stop | starts with Apache; `stop-cms.bat` | `start-live.bat`, `stop-live.bat` (worker finishes its message) |
| Running? | `status-cms.bat` | `status-live.bat`, the email page's worker tile |
| Brevo check (sends nothing) | `cd backend-php` then `php artisan emails:check --provider` | `scripts\scalable.ps1 -Live email-check` |
| One real test email (asks first) | `php artisan emails:test --database=conference_cms_local --to=<approved address>` | after the cutover: `docker exec -it cms-live-worker-1 php artisan emails:test --database=conference_cms_local --to=<approved address>` |

## 11. Testing (never on real data)

| What | Command | Where |
|---|---|---|
| PHP unit/feature tests (no database, no network) | `cd backend-php` then `php vendor/bin/phpunit` | this computer |
| Email verification: invitations, reset, email page, queue reliability, every template | `node scripts/email-verify.mjs` | test Docker copy (refuses anything else) |
| Replicas, shared storage, one delivery per email, daily limit, failures | `node scripts/scalable-test.mjs` | test Docker copy |
| Convenor invitation end to end in a browser | `node scripts/scalable-invite-check.mjs` | test Docker copy |
| Browser tests | `bash scripts/test-lab/lab.sh e2e <spec>` (one worker) | test lab, throwaway MySQL |

After changing PHP code, update the test copy first: `scripts\scalable.ps1 update` (then the live copy with `-Live update`).

## 12. Cutover and rollback

`LIVE_DOCKER.md` sections 4 and 7, summarised in `REMAINING_TASKS.md`. In short: fix the Brevo address check →
`scalable.ps1 -Live cutover-check` → `scalable.ps1 -Live cutover [-NotBefore …]` (asks you to type CUTOVER) → one approved
real test email → watch the email page. Going back: `scripts\restore-xampp-from-live.ps1`.

## 13. Who receives email (recipient policy, 2026-12-06)

| Environment | Setting | Effect |
|---|---|---|
| Operational Docker copy | `EMAIL_RECIPIENTS=open`, `EMAIL_ALLOWED_RECIPIENTS=` (empty) in `live.env` | every real convenor, reviewer, manager, author and participant receives their transactional email; addresses on reserved test domains (`example.com/.net/.org`, `.test`, `.invalid`, `.localhost`, `.local`, `.example`) are refused |
| Production server (future) | `NODE_ENV=production` | the same rules automatically |
| Test copy, test lab, PHPUnit, XAMPP | allow-list | only listed addresses (test copy: synthetic domains); `open` is ignored on any database named `test`, `verify` or `restore` and in test mode, and the test copy's compose file fixes it to `allow-list` |

Unchanged in every environment: Brevo IP authorisation, the 300-per-UTC-day limit, rate limits on every email trigger,
one delivery per email (row claiming), the start time that keeps historical email unsent, and permission checks on every
action that sends email. To narrow the operational copy again (for example while testing with real people), put
addresses in `EMAIL_ALLOWED_RECIPIENTS`; a non-empty list then limits even the `open` policy. `email-live.bat` shows the
policy in force.
