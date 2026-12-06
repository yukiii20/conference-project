# Email troubleshooting

> Public IP addresses in this file are masked with documentation examples (198.51.100.x, 2001:db8::); `email-live.bat` shows the real one.

First step, always (sends nothing; asks Brevo about the key and sender only):

- Live Docker copy: `powershell -ExecutionPolicy Bypass -File scripts\scalable.ps1 -Live email-check`
- XAMPP: `cd backend-php` then `php artisan emails:check --provider`

Then look at the email page (Super Admin > Email log): the worker tile, the provider tile and the reason on each email.
Never paste the Brevo key into a chat, a ticket or a document; the checks never print it.

## 1. "Brevo API error 401 (this computer's IPv4/IPv6 address … is not authorised …)"

Brevo's IP protection refuses requests from addresses that are not on your list. Keep the protection on.

**Why it keeps coming back** (investigated 2026-12-06):

- Windows gives this computer *temporary* IPv6 addresses for privacy and replaces them every day or so. XAMPP reached
  Brevo over IPv6, so every new temporary address was refused (on 2026-12-06: `2001:db8:1306:4a9c:18ae:1143:b67f:799d`,
  different from the one authorised the day before).
- Docker containers have no IPv6; they always reach Brevo through the router's public **IPv4** address
  (`198.51.100.17` on 2026-12-05 and 2026-12-06).
- Since 2026-12-06 both XAMPP and Docker use IPv4 only (`BREVO_IP_VERSION=4` in `backend-php\.env` and `live.env`), so
  **one address** needs authorising. Tested: with the setting, XAMPP's check names the same IPv4 address as Docker's.
- On 2026-12-06 at 08:00 UTC Brevo still refused `198.51.100.17` from both. If you authorised addresses before that,
  they were different ones (an earlier IPv6, or an IPv4 your provider has since changed).

**It changes:** on 2026-12-06 the provider moved this computer from `198.51.100.17` (authorised in the morning) to
`198.51.100.28` (refused at 17:36 Nepal time). A home connection's IPv4 is dynamic; expect this after router restarts or
provider maintenance. Until a server with a fixed address exists (`DEPLOYMENT_GUIDE.md` section 8), re-authorise the new
address each time. While refused, email waits safely ("Waiting for provider", no attempts used) and goes out by itself
once Brevo accepts again.

**Recovery when the address changes:**

1. Run the check above. The FAIL line names the address Brevo saw, e.g. `IPv4 address 198.51.100.17`.
2. In Brevo: *Security > Authorised IPs* > add exactly that address. Do not switch the protection off. Remove addresses you
   no longer use.
3. Run the check again until it says `ok  Brevo key  accepted`.
4. Nothing else is needed. Email that arrived meanwhile is **Waiting for provider**: it used no attempts and is sent
   automatically. The worker asks Brevo again after 1, 2, 4 … at most 30 minutes; to send at once, restart it
   (`restart-live.bat`, or `docker restart cms-live-worker-1`).

The application never adds IP addresses to Brevo by itself and never creates or replaces API keys.

## 2. Other Brevo refusals

| The reason says | Meaning | Fix |
|---|---|---|
| `401 (the API key was rejected …)` | key wrong, deleted or deactivated | Brevo > SMTP & API > API keys; enter a key with `backend-php\scripts\local-db\configure-email.ps1` (XAMPP) or edit `BREVO_API_KEY` in `live.env`, then `restart-live.bat`. Only you create or replace keys |
| `403 (… lacks permission or the account is not activated …)` | key without transactional permission, or account under review | Brevo account and key settings; contact Brevo |
| `402 (… no email credits left)` | plan exhausted | wait for the next day/plan period |
| `429 (rate limit …)` | too many requests | nothing; it slows down by itself |
| `5xx (Brevo is having a problem …)` | Brevo outage | nothing; status.brevo.com |
| `400 (the sender (MAIL_FROM) is not valid …)` | sender removed or not verified | Brevo > Senders; `MAIL_FROM` must match exactly |
| `Brevo could not be reached (network, DNS or firewall)` | no internet, DNS or firewall | check the internet; for Docker `docker exec cms-live-worker-1 php -r "echo gethostbyname('api.brevo.com');"` |
| `HTTPS certificate could not be verified` | antivirus or proxy intercepting HTTPS | fix that; certificate checks are never switched off |
| `Brevo delivery outcome unknown; automatic retry suppressed` | timeout after sending | look in Brevo > Transactional > Logs; **Retry** only if it is not there |

All of these except the last two keep the email **Waiting for provider** without using attempts; the worker tile shows
"Paused: provider refused" with the next try.

## 3. An email stays "Queued" with 0 attempts and no reason

This was the convenor invitation for conference A (queued 2026-12-05 13:36 UTC in the live Docker copy). The actual cause, from its row
and the worker's log: **the live copy's worker is switched off until the cutover** (`EMAIL_MODE=console`,
`EMAIL_WORKER_ENABLED=false`; the worker logs "Email worker is disabled in this environment"), and convenor invitations are
sent by the worker, not right away like member invitations. The invitee *is* on the allowed list; database, time zone (every
connection uses UTC), claiming and Brevo played no part, because nothing ever tried to send it.

Check in this order:

1. **Worker running?** Email page worker tile: *Not seen yet / Stopped / Not responding* means no worker. XAMPP:
   `status-cms.bat` must show `email-worker RUNNING` (needs `CMS_EMAIL_WORKER=on` and a provider). Docker:
   `docker logs --tail 5 cms-live-worker-1`.
2. **Switched on?** Outside production the worker needs `EMAIL_WORKER_ENABLED=true` **and** `EMAIL_WORKER_NOT_BEFORE`.
3. **Held?** The email page marks email queued before `EMAIL_WORKER_NOT_BEFORE` as *Held*: it is never sent automatically.
   Failed ones can be retried (the retry re-queues it with the current time). For the conference A invitation, use the cutover's
   `-NotBefore 2026-12-05T13:36:55Z` (`LIVE_DOCKER.md` section 5).
4. **Daily limit used up?** Worker tile and "Daily limit" tile; the rest waits until 00:00 UTC.
5. **Provider refusing?** Then it says *Waiting for provider* with the reason (section 1–2), not plain *Queued*.
6. **Right database?** `emails:check` first line: `conference_cms_local may send real email`. Databases with `test`,
   `verify` or `restore` in the name can never send.

Never mark an unsent email as sent by hand.

## 4. "Blocked" / "Not delivered: ..."

- **Operational copy** (`EMAIL_RECIPIENTS=open` since 2026-12-06 evening): only reserved test domains are refused. If an
  email to a real address says `EMAIL_ALLOWED_RECIPIENTS`, it was created before the change (email #53), or the list in
  `live.env` is not empty.
- **Test copy, lab, XAMPP:** only listed addresses receive email, on purpose.
- **To send a blocked email again:** fix the cause, then **Retry** on the email page (a convenor invitation gets a new
  link, `EMAIL_SYSTEM_GUIDE.md` section 5). Nothing is ever resent automatically.

## 5. Accepted, but not in the inbox

"Accepted by provider" means Brevo took it, not that it arrived. Check the spam folder, then Brevo > Transactional > Logs.
A gmail.com sender is often filtered; use your own verified domain for real events. Without the Brevo webhook the CMS cannot
see deliveries or bounces (`EMAIL_SYSTEM_GUIDE.md` section 8).

## 6. A link in an email does not open

Links use `APP_URL`. `http://localhost…` opens only on this computer; other people need the public HTTPS address. A link
opened in another browser profile may meet a different sign-in. Invitation links last 7 days, reset links 1 hour, and each
works once: send a new one (Resend invitation, or Forgot password).

## 7. Worker problems

| Symptom | Fix |
|---|---|
| Worker tile *Not responding* (no heartbeat for 2 minutes) | `restart-live.bat`; `docker logs cms-live-worker-1` |
| Many emails *Sending* for over 10 minutes | they return to the queue by themselves within 5 minutes (scheduler) or at the next worker start |
| After a MySQL restart | nothing; the worker reconnects for every batch (tested) |
| Two places sending | impossible by design after the cutover; before it, the live copy refuses to start its worker while XAMPP's runs |
