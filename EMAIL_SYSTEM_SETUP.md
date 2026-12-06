# Email System Setup (PHP backend)

> Updated 2026-12-06: overview, statuses and operations are in `EMAIL_SYSTEM_GUIDE.md`; problems in
> `EMAIL_TROUBLESHOOTING.md`. This file keeps the per-variable reference.

How application email works in `backend-php/`, how to run it safely in development, and what production needs. All settings are environment variables; production SMTP or Brevo needs **no code changes**.

## 1. Architecture

```
business write ──► EmailQueue::queue() ──► email_logs row (status=queued), same DB transaction
                                               │
            ┌──────────────────────────────────┤
            ▼                                  ▼
  InlineEmail::sendQueued(id)          EmailWorker::run()  (batches of 20, FOR UPDATE SKIP LOCKED)
  (member invitations, verification;     started by: artisan emails:work · POST /api/internal/tick
   only the row the request created)                 · Docker supervisor "email-worker"
            │                                  │
            └──────────────► InlineEmail::processClaimed() ──► EmailRenderer (escapes every value)
                                               │
                                               ▼
                         EmailDelivery::send()  ── EmailSafety recipient guard (smtp/brevo) ──► provider
                                               │
                          status: sent │ failed (attempts+1, retried) │ failed (final)
```

- **Atomic claim:** a row moves `queued` → `sending` with a conditional update or `SKIP LOCKED`, so two workers never send the same row.
- **Recovery:** `EmailWorker::recover()`, run by the scheduler every 5 minutes and by the tick, returns rows stuck in `sending` for more than 10 minutes to `queued`.
- **Retries:** transient failures are retried after 2^attempts minutes (2, 4, 8, 16), up to 5 attempts. Final failures are set straight to 5 attempts and never retried automatically. An administrator can re-queue a failed row with `POST …/email-log/:id/retry` (a row queued before `EMAIL_WORKER_NOT_BEFORE` is re-queued with the current time; the original time goes to the audit log).
- **Provider-wide refusals (2026-12-06):** when Brevo refuses the whole account (IP not authorised, key, permission, credits, rate limit, outage, sender) or the SMTP server refuses the connection or login, the row goes back to `queued` with the reason and **no attempt used**; the rest of the batch is not tried and the worker pauses 1, 2, 4 … 30 minutes.
- **Privacy:** after a final outcome, `*_url`, `*_link` and `*token` values in `template_data` are redacted, and one-time links are never logged.
- **Delivery tracking:** the Brevo webhook (`POST /api/webhooks/brevo`, header `Authorization: Bearer <BREVO_WEBHOOK_SECRET>`) records `delivered` and `bounced`.

### How failures are classified (`EmailDelivery`)
| Situation | Class | Effect |
|---|---|---|
| SMTP connect, TLS or login failure (nothing handed over) | provider-wide | waits, no attempt used |
| SMTP explicit 4xx reply | transient | retried |
| SMTP explicit 5xx reply | permanent | failed, not retried |
| SMTP link lost after the message was handed over | uncertain | failed, **not** retried (avoids duplicates) |
| Brevo: cannot connect | provider-wide | waits, no attempt used |
| Brevo: timeout after sending the request | uncertain | not retried |
| Brevo: HTTP 402 (no credits left), 429, 5xx, 401 (key or IP), 403, 400 about the sender | provider-wide | waits, no attempt used; the reason names the cause (e.g. the IP address to authorise) |
| Brevo: other 4xx (bad address or payload) | permanent | not retried |
| Recipient blocked by the safety guard | permanent | not retried; never connects |
| Missing template | permanent | not retried |

SMTP messages carry a stable `Message-ID: <cms-email-<email_logs.id>@<sender domain>>`, so a manually retried copy is recognisable as the same message.

## 2. Safety guards (all environments)

**Database guard (added 2026-12-03):** real email can leave only from `conference_cms_local` (or, in production, the production database). Any database whose name contains `test`, `verify` or `restore` can never send, and the worker and scheduler never touch its queue, whatever else is configured. The loopback mail catcher is exempt because it relays nothing.

| Variable | Meaning |
|---|---|
| `EMAIL_MODE` | `console` (default; sends nothing and logs only an acknowledgement), `smtp` or `brevo` |
| `EMAIL_ALLOWED_RECIPIENTS` | Comma-separated exact addresses and/or `@domain` entries. No wildcards; validated at startup. **Outside production, smtp/brevo deliver only to these. Empty = nobody.** In production it is optional (useful for staging). |
| `EMAIL_WORKER_ENABLED` | Production: worker on unless `false`. Elsewhere: off unless `true` **and** `EMAIL_WORKER_NOT_BEFORE` is set. |
| `EMAIL_WORKER_NOT_BEFORE` | ISO-8601 with zone. Outside production, the worker only claims or recovers rows queued at or after this time. Older rows are never touched. |
| `EMAIL_DAILY_LIMIT` | Platform-wide daily budget (default 300) checked by bulk email, feedback invitations and review "remind all". The worker also stops at this number of sent messages per UTC day and leaves the rest queued. Invitations and verification links are sent immediately and are not held back by it. |

**Other protections:**
- In production, reserved non-deliverable domains are always refused (`example.com/.net/.org`, `.test`, `.example`, `.invalid`, `.localhost`, `.local`).
- `NODE_ENV=production` refuses a database whose name contains a `test` segment.
- When disabled, `artisan emails:work` exits 0 with a warning. Supervisor is set to `autorestart=unexpected`, so it stays stopped rather than looping.
- The internal tick reports gated jobs as `"skipped"`.

> **The existing 1,200 queued rows in `conference_cms_php_test` are synthetic** (all on `example.test`, `example.com` or `example.invalid`). With the defaults above, nothing will process them. Do **not** enable the worker against that database without a `EMAIL_WORKER_NOT_BEFORE` later than its newest row, and do not edit those rows.

## 3. Local development and testing with the mail catcher

`backend-php/scripts/dev/smtp-sink.php` is a loopback-only SMTP catcher. It writes every message to `.eml` files and never relays anything.

```powershell
# Terminal A: the catcher (Ctrl+C to stop). Messages land in backend-php/storage/mail-sink/
cd backend-php
php scripts/dev/smtp-sink.php --port=1025

# Backend environment (in addition to your usual local settings)
$env:EMAIL_MODE = 'smtp'
$env:SMTP_HOST = '127.0.0.1'
$env:SMTP_PORT = '1025'
$env:SMTP_SECURE = 'false'
$env:SMTP_REQUIRE_TLS = 'false'
$env:MAIL_FROM = 'Conference CMS <cms@mail.localhost>'
$env:EMAIL_ALLOWED_RECIPIENTS = '@mail.localhost'   # only addresses you create for testing
```

- **Transactional flows:** invitations and email-verification links are sent right away (after the response), so they appear in the catcher immediately.
- **Queued flows:** to watch the worker deliver queued mail (sign-up welcome, decisions, reminders and so on) without touching old rows, set the following and run `php artisan emails:work --once`:
  - `EMAIL_WORKER_ENABLED=true`
  - `EMAIL_WORKER_NOT_BEFORE=<now, e.g. 2026-12-01T09:00:00Z>`
- **Failure injection:** `--mode=tempfail-rcpt | reject-rcpt | tempfail-data | drop-after-data` exercises each classification in the table above.
- **Automated coverage:** `tests/Feature/SmtpDeliveryTest.php` runs these modes against the sink, and `tests/Feature/EmailSafetyTest.php` covers the guards.

## 4. Email verification

- **Who must verify:** accounts created at or after `EMAIL_VERIFICATION_ENFORCED_FROM` (default `2026-12-01T00:00:00Z`; production refuses a future value). Older accounts and platform administrators are never blocked. Following an invitation, password-reset or verification link marks the address verified.
- **Links:** `APP_URL/verify-email?token=…[&conference=slug]`. Tokens are 32 random bytes, stored hashed, valid 24 h, single-use, and replaced by any newer link.
- **Endpoints:**
  - `POST /api/auth/verify-email {token}`
  - `POST /api/auth/resend-verification {email, conference?}`. The response is always generic. There is a 60 s per-account cooldown, plus rate limits of 5 per 15 min per IP and 3 per 15 min per email.
- **Template:** `email_verification` uses a built-in body unless an active `email_templates` row with that key exists. Placeholders are `{{full_name}}`, `{{platform_name}}` and `{{verify_url}}`.

## 5. Templates and workflows (reviewed 2026-11-30)

- **Template key resolution:** every template key the code queues resolves to a global template row, with two exceptions:
  - `bulk_email` uses the stored bulk body.
  - `email_verification` uses the built-in default.
- **Keys built dynamically:** `review_reminder`/`review_overdue`, `decision_accepted|rejected|revision_required` and `role_request_approved|rejected`.
- **Unused templates:** four global templates exist in the database but are used by neither backend: `attendance_confirmed`, `deadline_reminder`, `full_paper_reminder` and `registration_received`. Keep them as reference data; they are candidates for future features.
- **Escaping:** placeholder values are HTML-escaped by `EmailRenderer`. Bulk-email HTML is sanitised (http, https and mailto links only).

| Workflow | Template | Path |
|---|---|---|
| Sign-up welcome | `account_created` | queue → worker |
| Email confirmation | `email_verification` | inline (after response) |
| Password reset | `password_reset` | queue → worker |
| Member invitations | `member_invitation` | inline |
| Convenor invitations (new account) | `convenor_invitation` | queue → worker (corrected 2026-12-06; it was listed as inline) |
| Role requests | `role_request_received/approved/rejected` | queue |
| Submissions and decisions | `submission_received`, `decision_*` | queue |
| Reviews | `review_assigned`, `review_reminder`, `review_overdue` (hourly scheduler) | queue |
| Registration and payment | `registration_confirmed`, `registration_rejected`, `payment_received`, `audience_ticket` | queue |
| Programme | `presentation_scheduled`, `schedule_changed`, `audience_schedule_changed` (5-min batch) | queue |
| Certificates, feedback, announcements, suggestions | `certificate_available`, `feedback_invitation`, `announcement`, `new_suggestion` | queue |
| Bulk email | `bulk_email` | queue (quota-checked) |

> **Password reset waits on the worker.** It is queued and delivered by the worker, so in development it only arrives when the worker is enabled with a cutoff (section 3).

## 6. Production configuration

**SMTP:**
```
NODE_ENV=production
EMAIL_MODE=smtp
SMTP_HOST=smtp.your-provider.example
SMTP_PORT=587            # 465 with SMTP_SECURE=true for implicit TLS
SMTP_SECURE=false        # true only for port 465
SMTP_REQUIRE_TLS=true    # default in production; refuses plaintext/downgraded sessions
SMTP_USER=…              # required in production
SMTP_PASS=…              # required in production; never commit
MAIL_FROM="Conference CMS <no-reply@your-domain>"
EMAIL_DAILY_LIMIT=…      # your provider's daily cap
```

**Brevo (HTTP API):**
```
EMAIL_MODE=brevo
BREVO_API_KEY=…          # never commit
MAIL_FROM="Conference CMS <verified-sender@your-domain>"
BREVO_WEBHOOK_SECRET=…   # 24+ chars; configure Brevo to send it as "Authorization: Bearer …"
```

**Worker and scheduler:**
- `php artisan emails:work`: long-running; in the image, supervisord program `email-worker`.
- `php artisan schedule:work` (or `schedule:run` every minute): recovery, announcements, review reminders, schedule-change emails, session cleanup.
- **Alternative:** an external cron calling `POST /api/internal/tick` with `Authorization: Bearer <CRON_SECRET>`.

**Sender domain:** configure SPF, DKIM and DMARC at your DNS provider for the `MAIL_FROM` domain before going live.

**Monitoring:** `GET /api/health` reports `email_queue.queued` and `failed_24h`. The email log in the admin UI lists failures with their classified reason.

## 7. Operational checklist

- [ ] Real SMTP or Brevo credentials only in the deployment's secret store
- [ ] `EMAIL_ALLOWED_RECIPIENTS` empty in production (or a staging list), never a wildcard
- [ ] Fresh production database (not the synthetic test data)
- [ ] Worker and scheduler running (`supervisorctl status` or platform equivalent)
- [ ] Send one test email to an address you control and confirm `status=sent`
- [ ] SPF, DKIM and DMARC pass for the sender domain

## 8. Email on the local working database (`conference_cms_local`, added 2026-12-02)

After the switch described in `DATABASE_SETUP.md`, the XAMPP stack runs the **scheduler** automatically
and the **email worker** only when you opt in. Until then queued mail (sign-up welcome, password reset,
decisions, reminders…) stays `queued`; invitations and verification links are attempted immediately but,
in `console` mode, nothing leaves the machine.

### 8.1 Rehearse with the local mail catcher (no real email)
1. Start the catcher in a terminal: `cd backend-php` then `php scripts/dev/smtp-sink.php --port=1025`
   (messages appear as `.eml` files in `backend-php/storage/mail-sink/`).
2. Add to `backend-php\.env`:
   ```
   EMAIL_MODE=smtp
   SMTP_HOST=127.0.0.1
   SMTP_PORT=1025
   SMTP_SECURE=false
   SMTP_REQUIRE_TLS=false
   MAIL_FROM="Conference CMS <cms@mail.localhost>"
   EMAIL_ALLOWED_RECIPIENTS=@mail.localhost
   CMS_EMAIL_WORKER=on
   ```
3. `restart-cms.bat`. `status-cms.bat` shows `email-worker RUNNING`. Sign up a test account with an
   `@mail.localhost` address and use "Forgot password": both emails land in the catcher.
   Links point to `APP_URL` (`http://localhost`), which is right for this machine only.

### 8.2 Brevo (the provider the original system used)

**What the original system used:** the Brevo **HTTP API** (`EMAIL_MODE=brevo`) on the Render deployment, with
`BREVO_API_KEY` and `MAIL_FROM` typed into Render's dashboard. The key was never stored in this project. The local
Node backend (`server\.env`) used Gmail SMTP, with the sender name "Conference CMS".

**Status (2026-12-03):** Brevo support is tested locally, but the key has not been entered and **no real email has
been sent**.

1. **Get the key.** Render → the backend service → Environment → `BREVO_API_KEY` → reveal and copy. If it is gone,
   sign in to the same Brevo account → Settings → SMTP & API → API Keys → generate a new key. No new account is needed.
   Also note `MAIL_FROM` in Render: it is the sender Brevo already knows.
2. **Enter it** (hidden prompt; the script checks it with Brevo and restores the old settings if it is refused):
   ```powershell
   cd "C:\Users\ADMIN\OneDrive\Desktop\conference project\backend-php"
   powershell -ExecutionPolicy Bypass -File scripts\local-db\configure-email.ps1
   ```
3. **Send one test email** to an approved recipient (asks before sending):
   `php artisan emails:test --database=conference_cms_local --to=<approved address>`
4. **When it has arrived, turn on automatic sending:**
   `powershell -ExecutionPolicy Bypass -File scripts\local-db\configure-email.ps1 -EnableWorker`

From then on the worker starts and stops with Apache. When stopping, it finishes the message it is sending first, so
nothing is sent twice. `-DisableWorker` turns automatic sending off; `-Off` stops all email.

- **Only approved recipients get mail on this computer** (`EMAIL_ALLOWED_RECIPIENTS`). A message to anyone else fails
  for good ("Not delivered"), so add an address before the system needs to write to it.
- **Links point to `http://localhost`** and open only on this computer. Emailing real participants needs the public
  deployment (`DEPLOYMENT_GUIDE.md`) with an HTTPS `APP_URL`.
- **Sender:** Brevo may replace a free-mail sender (such as gmail.com), and such mail often lands in spam. For a real
  event, verify your own domain in Brevo (SPF, DKIM, DMARC).
- **HTTPS:** PHP uses the Windows certificate store. Certificate checks are always on.
- **Crash limit:** if the computer loses power in the middle of a send, that one message may be sent again.

### 8.3 Health check and troubleshooting

`php artisan emails:check` (add `--provider` to ask Brevo about the key and sender; it never sends anything).

| What you see | Meaning and fix |
|---|---|
| `mode  console: nothing is sent` | Email is off. Run `configure-email.ps1` |
| `Brevo key ... Key not found` | Wrong or deleted key. Copy it again or generate a new one |
| `Brevo key ... 401` mentioning an IP address | Brevo blocks unknown IPs. Allow this one in Brevo → Security → Authorised IPs |
| `not a sender in this Brevo account` / `not verified` | Add or verify the sender in Brevo → Senders |
| `HTTPS certificate could not be verified` | Antivirus or proxy is intercepting HTTPS. Fix that; never turn the check off |
| `Not delivered: ... EMAIL_ALLOWED_RECIPIENTS` | Add the address in `backend-php\.env`, then `restart-cms.bat` |
| `Not delivered: this database is not allowed` | The app is not on `conference_cms_local`. That is the guard working |
| Password reset never arrives | The worker is off. `status-cms.bat` should say `email-worker RUNNING` |
| Daily limit 0 left | The rest waits until the next UTC day |
| `outcome unknown; automatic retry suppressed` | Brevo may have accepted it. Check Brevo's log before retrying from the admin email log |
| Accepted but not in the inbox | Check spam, then Brevo → Transactional → Logs |

### 8.4 Verified locally on 2026-12-03

All 24 notification types in use, plus email verification and password reset, went through the real queue and worker
into the loopback catcher: 26 queued, 26 received once, no empty placeholders, links match existing pages, dates in the
conference's time zone. There are no emails for author deadlines: `deadline_reminder` and `full_paper_reminder` exist as
templates, but neither the Node nor the PHP system sends them. Reminders exist for reviewers.

