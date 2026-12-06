# Email test report, 2026-12-06

> Public IP addresses in this file are masked with documentation examples (198.51.100.x, 2001:db8::); `email-live.bat` shows the real one.

All automated tests ran on synthetic data: the Docker **test** copy (http://localhost:8090, database
`conference_cms_scale`, email caught by Mailpit), the test lab (throwaway MySQL on port 3399, loopback mail sink) or PHPUnit
(no database, no network). No test used `conference_cms_local`, and **no real email was sent**. Raw output of each batch:
`logs\email-verification-2026-12-06\` (local, not in Git).

**Cutover done 2026-12-06 09:13 UTC.** One approved real test email to x***@gmail.com (the second approved address) was **accepted by
Brevo** at 09:14:29 UTC (email #52). **Real delivery verified:** it and a password reset to the owner's address (#54,
11:19 UTC) were received (confirmed by the owner, 2026-12-06).

## 1. Results

| # | Batch | Result |
|---|---|---|
| 1 | PHPUnit, `backend-php` (incl. 4 new Brevo classification tests) | **91 tests, 345 assertions, all pass** |
| 2 | `scripts/scalable-test.mjs` on the test copy (replicas, shared storage, one delivery per email with 3 workers, daily limit with 4 workers, outages) | **22 of 22** (first and final image) |
| 3 | `scripts/scalable-invite-check.mjs` (convenor invitation in a real browser) | **6 of 6** (first and final image) |
| 4 | `scripts/email-verify.mjs` (new) | **101 of 101** on the final image |
| 5 | Frontend unit tests (Vitest) | **152 of 152** |
| 6 | ESLint, TypeScript, production build | clean |
| 7 | Browser tests in the lab, one worker: notifications, convenorPortal, adminPortal, responsive, main | **74 tests pass**; one cold-start flake (sign-up form not yet shown, first test of the run) passed on retry, unrelated to email |
| 8 | Browser tests again on the final email page: notifications, convenorPortal, adminPortal | **13 of 13**, no flake |
| 9 | Grafana email panels: every query run against the test database | all 5 return data |
| 10 | Live copy updated to the tested code | data checksums identical before and after; email still off |
| 11 | `scalable.ps1 -Live cutover-check` (changes nothing) | every step passes except Brevo (IP not authorised) |

## 2. What `email-verify.mjs` checks (101 checks)

**Convenor invitation and password setup (17):** Super Admin creates a conference and invites a new convenor; the worker
delivers exactly one email; the link uses this environment's `APP_URL` and names the conference; after sending, the stored
link is `[redacted]`; an invalid token is refused; *forgot password* for the invited account (no password yet) delivers one
reset email; a weak password is refused without using up the link; the password is set; the reset link cannot be reused;
the convenor signs in, but not as convenor of another conference; no sent email keeps a token; an expired invitation is
refused.

**Member invitations (16):** a new conference manager is invited (sent at once); a duplicate pending invitation is refused
(409); a malformed address is refused; the link opens; **Resend** sends a new email and invalidates the old link; the new
manager accepts, is signed in and has the role; the link cannot be used again; the manager signs in later; the manager
cannot read another conference's email log; an existing account is invited as reviewer and accepts while signed in; a
revoked invitation is refused.

**Email page (15):** anonymous and convenor are refused the platform summary; Super Admin sees worker, provider and daily
limit; worker reports "running"; convenor summary has counts only; another conference's summary, preview and log are
refused (403/404); author refused; preview renders the HTML and hides sign-in links and tokens; search finds exactly one
person; `%_%` is searched literally; an unknown filter is refused.

**Queue reliability (21):** recipient outside the allowed list fails for good at once and nothing is sent; missing
template fails for good; a cleanly stopped worker records "stopped"; **provider outage** (mail server unreachable): all
messages stay queued, no attempt used, the first records the reason, the others are not tried; a long-running worker
pauses and the email page shows "Refusing" with the reason and counts the waiting message; after the outage all three are
delivered exactly once and the reason is cleared; a row stuck in "sending" by a crashed worker is recovered at restart and
sent once; after a **MySQL restart** the worker sends new email by itself; a failed email queued before the worker's
start time is marked held, two simultaneous Retry clicks give one 200 and one 409, it is then sent, and the audit log
keeps its original time.

**Templates (32):** all 31 active templates plus `email_verification`, each queued through the application's own
`EmailQueue`, rendered and delivered by the real worker with hostile values (`Tëst <b>&"'</b> नेपाल`): exactly one message,
no unfilled `{{placeholder}}` in subject, HTML or text, values HTML-escaped, a plain-text part with the value shown
literally and no tags, Unicode intact, no external images or scripts, every link under `APP_URL`, viewport present.

## 3. Notification inventory

| Requested | In the system | Tested |
|---|---|---|
| Account verification | `email_verification` | template; enforced-from rule unchanged |
| Welcome | `account_created` | template |
| Forgot password / password reset | `password_reset` | full flow (request, worker, link, weak password, reset, reuse) |
| Password changed notice | **not part of the system** (not added) | — |
| Convenor invitation | `convenor_invitation` (worker) | full flow incl. expiry and fallback |
| Conference manager / reviewer invitations | `member_invitation` | full flow incl. duplicate, resend, revoke, existing account |
| Administrator invitations | **not part of the system** (Super Admins are created from the server console) | — |
| Reviewer assignment | `review_assigned` | template |
| Registration confirmation / approval | `registration_confirmed`, `audience_ticket` (audience) | template |
| Registration rejection | no separate email: a registration is "rejected" through its payment receipt (next rows) | — |
| Payment confirmation | `payment_received` | template |
| Payment rejection | `registration_rejected` ("Your payment receipt needs attention", with the reason) | template |
| Paper submission confirmation | `submission_received` | template |
| Revision / acceptance / rejection | `decision_revision_required/accepted/rejected` | template |
| Review completion | **not an email** (in-app notification only) | — |
| Submission deadline reminders | template `deadline_reminder` exists, **no workflow sends it** (Node never did either) | template only |
| Reviewer deadline reminders | `review_reminder`, `review_overdue` (hourly) | template |
| Announcements | `announcement` (scheduled ones published every minute) | template |
| Schedule notifications | `presentation_scheduled`, `schedule_changed`, `audience_schedule_changed` | template |
| Conference cancellation | **not part of the system** | — |
| Certificates | `certificate_available` | template |
| Bulk email | `bulk_email` | quota covered by `scalable-test.mjs`; sanitiser by contract tests |

The triggers themselves were verified end to end on 2026-12-03 (26 notification types through the real queue and worker,
`EMAIL_SYSTEM_SETUP.md` section 8.4) and are covered by the contract scenarios; today's changes did not touch any trigger.
No missing or broken trigger was found; no new email type was added.

## 4. Brevo connectivity (read-only checks; nothing sent)

| When (UTC) | From | Result |
|---|---|---|
| 2026-12-06 07:55 | live Docker copy | key **refused**: `unrecognised IP address 198.51.100.17` (IPv4) |
| 2026-12-06 07:56 | XAMPP | key **refused**: `unrecognised IP address 2001:db8:1306:4a9c:18ae:1143:b67f:799d` (temporary IPv6) |
| 2026-12-06 08:22 | XAMPP with `BREVO_IP_VERSION=4` | refused with the **same IPv4** as Docker: one address now covers both |
| 2026-12-06 08:24 | cutover rehearsal | refused (IPv4) |
| 2026-12-06 08:40 | cutover rehearsal, after you reported authorising the IPv4 address | refused (`198.51.100.17`); data, Super Admin, files, code and queue all ready |
| 2026-12-06 08:57 | live Docker copy | refused (`198.51.100.17`) |
| 2026-12-06 09:06 | live Docker copy and XAMPP | **key accepted, sender verified**; full `cutover-check` passes (exit 0) |
| 2026-12-06 09:13 | cutover | XAMPP stopped, data rechecked (XAMPP unchanged), live backup restore-tested identical, worker on (Brevo) |
| 2026-12-06 09:14 | live worker, `emails:test` (approved) | **accepted by Brevo**; conference A invitation still held |

## 5. The stuck convenor invitation (root cause, from evidence)

Row 51 in the live copy: `convenor_invitation`, `queued`, 0 attempts, no error, queued 2026-12-05 13:36:55 UTC.

- Convenor invitations are queued for the worker (`AdminConvenors::invite`); member invitations are sent at once.
- The live copy runs with `EMAIL_MODE=console` and `EMAIL_WORKER_ENABLED=false` until the cutover. Its worker log repeats
  "Email worker is disabled in this environment … Nothing was processed."
- Ruled out with evidence: database (the row is in the live copy's `conference_cms_local`, which may send); time zone (every
  connection sets UTC; database and container clocks agree); recipient list (the address matches the allowed entry); Brevo
  and IP (never contacted); claiming (no row in `sending`; nothing tried to claim it).
- Found on the way: the live copy's containers got `EMAIL_WORKER_NOT_BEFORE=2020-01-01` from the test copy's fallback when
  `live.env` left it empty. Harmless while the worker was off, but it would have let a manually enabled worker send old
  rows; fixed (`live.yaml`).
- A second way to get the same symptom existed: **Retry** on a failed email older than the start time re-queued it where
  the worker never looks. Fixed; tested.

## 6. Not tested, and why

- Real delivery through Brevo, Brevo webhooks (delivered/bounced) from Brevo itself: need the IP authorisation, your
  approval and, for webhooks, a public address. Webhook handling is covered by the contract scenario 97 and PHPUnit.
- Redis failure during sending: email does not use Redis (only sessions and rate limits); the Redis-stop checks in
  `scalable-test.mjs` pass.
- The full 124-test browser suite was not re-run; the 5 specs that touch email, sign-up, invitations, the admin and convenor
  portals and responsive layouts were (sections 1.7–1.8).

## 7. Second round, 2026-12-06 evening (recipient policy, convenor invitations, retry with a new link)

| Check | Result |
|---|---|
| Real delivery | #52 and #54 received (owner's confirmation) |
| Email #53 (convenor invitation, conference "conference B") | cause: blocked by the allow-list that applied then; its link had been redacted after the final failure, so a plain retry would have sent a dead link. Now a platform administrator's Retry issues a new link. **Not resent: waits for approval** |
| PHPUnit | 93/93 (2 new: open policy on the working database; ignored in test mode and on test, verify and restore databases) |
| `scripts/email-verify.mjs` on the test copy | **111/111** (10 new: invite answer reports sent or blocked; the test copy keeps its allow-list for a real Gmail address and nothing reaches the catcher; Retry of a redacted convenor invitation delivers a new link, the old link is refused, the new one works, the audit log holds no link, a second retry is refused; a member invitation retry is refused with "Resend invitation") |
| `scripts/scalable-invite-check.mjs` (browser) | 6/6 |
| Contract scenarios on email and invitations (20, 34, 50, 55, 148, 153) | all pass |
| Browser tests adminPortal, notifications, convenorPortal | 13/13 |
| Operational copy after the update | `recipients: open`, worker running, quota 298/300; #51 held, #53 not resent; Brevo refuses the provider's new IPv4 `198.51.100.28`: **waiting for re-authorisation** |

## 8. After the provider changed the IPv4 address (2026-12-06, 13:04 UTC)

Brevo key **accepted** and sender verified again from the operational copy (you authorised `198.51.100.28`). Recipient
policy `open` confirmed in force (any real address; reserved test domains refused; test environments unchanged). The worker
is running; the conference A invitation (#51) is still held and #53 still waits for your approval. No email was sent in this step.
