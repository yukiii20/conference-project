# Live Docker copy: your CMS on Docker

> Public IP addresses in this file are masked with documentation examples (198.51.100.x, 2001:db8::); `email-live.bat` shows the real one.

**CUTOVER DONE 2026-12-06 09:13 UTC (14:58 Nepal time). The live Docker copy, http://localhost:8080, is your CMS.**
XAMPP is stopped. Its database `conference_cms_local` (MySQL80) and files are unchanged and kept for going back (section 7).
Email: Brevo, one worker, start time 2026-12-06T09:13:21.106Z, **every real recipient**
(`EMAIL_RECIPIENTS=open` since the evening of 2026-12-06; reserved test domains refused), 300 a day, IPv4. Real delivery
confirmed: the test email (#52) and a password reset (#54) arrived. The convenor invitation for conference A (#51) is
**held on purpose** (its link is `http://localhost:8080`, which the invitee cannot open). Backups made at the cutover: XAMPP
`backups\20261206-145724`, live copy `live\backups\20261206-145803` (restore-tested: identical).

Status 2026-12-06: **prepared and checked; not switched over. One thing blocks the cutover: Brevo still refuses this
computer's IPv4 address `198.51.100.17` (checked 2026-12-06 08:00 UTC; section 6).** Email system review of 2026-12-06:
`EMAIL_SYSTEM_GUIDE.md`, `EMAIL_TEST_REPORT.md`. XAMPP (http://localhost) is still officially your CMS, but **your newest work is in the
live copy**: the first real conference ("conference A") and its convenor invitation were created at http://localhost:8080
(section 5). The cutover keeps them.

## 1. What is where

| | XAMPP (today) | Live Docker copy | Test Docker copy |
|---|---|---|---|
| Address | http://localhost | http://localhost:8080 | http://localhost:8090 |
| Data | `conference_cms_local` (MySQL80) | its own MySQL container | synthetic only |
| Files | `backend-php\storage-local` | its own S3 storage | its own |
| Email | Brevo, approved address only | **off** until the cutover, then Brevo with the same rules | caught at http://localhost:8026 |
| Email catcher | none | **none** (never started) | yes |
| Monitoring | none | http://localhost:3000 (optional) | http://localhost:3001 (optional) |
| Start / stop | starts with XAMPP Apache | `start-live.bat`, `stop-live.bat`, `restart-live.bat` | `start-scalable.bat`, `stop-scalable.bat` |
| Settings and passwords | `backend-php\.env` | `%LOCALAPPDATA%\ConferenceCMS\live\live.env` (only you can open it) | `...\scalable\scalable.env` |

The live and test copies share nothing but the program image: separate databases, files, Redis, networks, ports and
passwords. Configuration: `deploy\scalable\compose.yaml` for both, plus `deploy\scalable\live.yaml` for the live copy (internet
access for email, no email catcher). The test tools refuse to run against anything that lacks the synthetic test conference.

Both copies keep the full design: nginx load balancer, two PHP-FPM application copies, Redis (sessions, shared rate limits),
S3 file storage, one email worker, one scheduler, and optional Prometheus and Grafana (`start-live.bat -Monitoring`).

## 2. What was checked on 2026-12-05 (evening)

| Check | Result |
|---|---|
| Fresh backup of `conference_cms_local` (read-only account) | made, checksum in `manifest.json` |
| XAMPP since the copy was made (10:59) | **nothing new** except your sign-in session |
| Live copy since then | your new conference, its convenor and invitation (8 tables) |
| `-Live cutover-check` (changes nothing) | decides "keep the live copy's data"; stops only because of Brevo |
| `-Live migrate` while the live copy has its own work | **refuses**; nothing replaced |
| Backup of the live copy | made, restored into a separate MySQL, identical |
| Super Admin | the same stored password as in XAMPP: your password is unchanged |
| Roles, permissions, triggers, constraints | 71 tables and 14 triggers, copied by checksum in the morning |
| Uploaded files | none exist in XAMPP; the copy step checks every file it copies |
| XAMPP blocked after the cutover | its email worker and scheduler refuse to start (tested in a temporary folder) |
| Live worker blocked while XAMPP's runs | the live copy refuses to start with email on while an XAMPP worker or scheduler runs |
| Browser tests, current code | 124 of 124 in the test lab and 124 of 124 on the Docker test copy (22 files each) |
| Invitation, end to end (Docker test copy) | `scripts\scalable-invite-check.mjs`: invite, delivered exactly once, set password in the browser, lands in the convenor portal, link refused a second time, signs in again: 6 of 6 |
| Shared storage, replicas, Redis limits, one delivery per email, daily limit, failures | `scripts\scalable-test.mjs` on the current image: 22 of 22 |
| Live copy updated to the current, tested code | done. The first rolling update ended with "does not answer" (a restart fixed it); the second switched with 150 of 150 requests answered. Data identical before and after both, and after a full restart |
| Email catcher in the live copy | removed; only the test copy has one |
| Live copy email settings (2026-12-06) | come only from `live.env`; an empty start time keeps the worker off (it used to fall back to the test copy's 2020 start time and allowed-recipient list) |
| Live and test copies separate | own networks, volumes, ports (8080 / 8090), passwords; the tests refuse the live copy |
| Start with Windows | task ran once (when it was installed, 11:01) and ended "Ready". **Not yet seen after a real sign-in** |
| Brevo from Docker | **refused**: IPv4 address not authorised (section 6) |
| Brevo from XAMPP | **refused** too: Windows changed the IPv6 address you authorised |

## 3. Using it before the cutover

You already work in it, and that is fine: the cutover keeps the live copy's data when XAMPP has nothing new. **Do not do
work in XAMPP as well.** If both sides change, the cutover stops and the two must be merged by hand.

`scripts\scalable.ps1 -Live migrate` (copy XAMPP over the live copy) now refuses while the live copy has its own work.

## 4. The cutover (only when you decide)

1. Fix the Brevo address check (section 6).
2. Rehearse, changing nothing: `powershell -ExecutionPolicy Bypass -File scripts\scalable.ps1 -Live cutover-check`.
   It shows whether Brevo accepts the key, which data would be kept, which unsent email exists, and what XAMPP runs.
3. Run `powershell -ExecutionPolicy Bypass -File scripts\scalable.ps1 -Live cutover`. It repeats the checks, asks you to
   type `CUTOVER`, and then:
   - pauses the XAMPP monitor and stops XAMPP (its database and files are not changed), and **goes no further unless the
     XAMPP email worker, scheduler and API have really stopped**;
   - checks the data again with XAMPP stopped: keeps the live copy's data if XAMPP has nothing new; copies XAMPP if only
     XAMPP changed; stops if both changed;
   - backs up the live copy and proves the backup restores identically;
   - switches email on: Brevo, the same approved recipients, the same daily limit (300). **Only email queued from that
     moment on is sent**: nothing older is sent, so nothing copied from XAMPP is sent again;
   - writes `cutover.txt`, which from then on stops XAMPP's email worker and scheduler from starting;
   - starts everything and checks the Brevo connection.
4. Sign in at http://localhost:8080. Your CMS is now the Docker copy.

**Only one email worker and one scheduler** process real data at any time: the live copy has exactly one of each, XAMPP's
are blocked after the cutover, and the live copy refuses to start its worker while XAMPP's runs.

## 5. The convenor invitation

The invitation for the convenor of conference A is in the **live Docker copy** (queued 2026-12-05 13:36 UTC, unsent because email is off
there). XAMPP has no invitation; its only email ever was the test message of 2026-12-03 (sent). The invitation link stays valid
until 2026-12-12 13:36 UTC.

Why it is still "Queued" with 0 attempts (verified 2026-12-06): the live copy's worker is off until the cutover, and
convenor invitations are sent by the worker. The invitee's address **is** in `EMAIL_ALLOWED_RECIPIENTS` (checked against
the stored row), so the only thing that decides whether it goes out is the cutover time.

The cutover will **not** send it by itself: it is older than the cutover moment, so it stays *Held*. To send it, with your
approval, run the cutover with `-NotBefore 2026-12-05T13:36:55Z`. The invitation is the only waiting email newer than that
time, so it is the only older email that gets sent (the check lists the waiting email first). The worker then sends it
within about 10 seconds.

Otherwise leave it unsent. The convenor can use "Forgot password" on the sign-in page with that address to set a password.

## 6. Email: the Brevo address check

Brevo only accepts requests from addresses listed in your Brevo account (*Security > Authorised IPs*). Keep that protection
on. On 2026-12-06 at 08:00 UTC Brevo still refused both copies:
- **Docker**: this computer's IPv4 address, `198.51.100.17` (named in Brevo's reply). **Add this one.**
- **XAMPP**: a new temporary IPv6 address (Windows replaces these about daily). Since 2026-12-06 XAMPP also uses IPv4
  (`BREVO_IP_VERSION=4`), so authorising `198.51.100.17` fixes both. Details: `EMAIL_TROUBLESHOOTING.md` section 1.

Check without sending anything: `powershell -ExecutionPolicy Bypass -File scripts\scalable.ps1 -Live email-check`
(the cutover does the same). If your internet provider changes your IPv4 address, Brevo refuses again and the check names
the new address.

## 7. Going back

- **Before the cutover:** nothing to do for XAMPP. But the live copy holds work XAMPP lacks (section 3).
- **After the cutover:** `powershell -ExecutionPolicy Bypass -File scripts\restore-xampp-from-live.ps1` and type `RESTORE`. It
  backs up the XAMPP database first, switches the live copy's email off, backs it up, replaces `conference_cms_local` with
  it (MySQL asks for its root password), checks the result, lifts the `cutover.txt` block and starts XAMPP again. The
  restore step was rehearsed on a separate MySQL server, not on your real database.

## 8. Daily use after the cutover (no XAMPP)

1. **Open** http://localhost:8080 (Super Admin: http://localhost:8080/super-admin/login, with your usual email and password).
   Bookmark it; http://localhost no longer answers once XAMPP is stopped.
2. **It starts by itself** one minute after you sign in to Windows (task `ConferenceCMS-DockerLive`, if you keep it; it also
   opens Docker Desktop). Without the task: double-click `start-live.bat`.
3. **Is it running?** `status-live.bat`. It lists every part and ends with `/api/health: {"ok":true...}`.
4. **Shutting down Windows** needs nothing special: the database is crash-safe and everything comes back at the next sign-in.
   Running `stop-live.bat` first is the cleanest way (the email worker finishes the message it is sending). To restart after
   a problem: `restart-live.bat`.
5. **Back up** at least weekly, and before any update: `backup-live.bat` (it proves each backup restores). Copy the newest
   folder of `%LOCALAPPDATA%\ConferenceCMS\live\backups` to an external disk.
6. **Email** goes out through Brevo by itself (one worker, at most 300 a day, only to `EMAIL_ALLOWED_RECIPIENTS`). If email
   stops: `scripts\scalable.ps1 -Live email-check`; usually your internet address changed and Brevo names the new one to
   authorise.
7. **Do not start XAMPP's CMS** (`start-cms.bat`) for daily work: its data is no longer current. Its email worker and scheduler
   are blocked anyway. XAMPP's MySQL may keep running; it holds the rollback data.
8. **Problems**: `restart-live.bat`; if the data itself is wrong, `scripts\scalable.ps1 -Live restore` (newest backup, asks
   first); to give up Docker entirely, section 7.

## 9. Everyday commands (verified 2026-12-06)

All commands are in the project folder `C:\Users\ADMIN\Projects\conference-project`. Everything with `-live` or `-Live`
acts on the **operational** copy (http://localhost:8080); the same commands without it act on the **test** copy
(http://localhost:8090). Test scripts (`scripts\*-test.mjs`, `email-verify.mjs`, `security-probe.mjs`) refuse to run
against the operational copy.

| Task | Command |
|---|---|
| **Desktop folder "Conference CMS"** | Start CMS (checks Docker, starts, opens the browser when healthy), Stop CMS, Restart CMS, Open CMS, CMS Status, Check Email, Backup CMS, View Logs, Open Grafana. Re-create with `scripts\install-desktop-shortcuts.ps1` |
| Start / stop / restart | `start-live.bat`, `stop-live.bat` (the worker finishes the email it is sending), `restart-live.bat` |
| Is it running? | `status-live.bat` (every container, CPU, memory, and `/api/health`) |
| Logs | `logs-live.bat` (last 200 lines of everything) or `scripts\scalable.ps1 -Live logs -Service worker` (`app`, `worker`, `scheduler`, `gateway`, `mysql`, `redis`, `storage`) |
| Email: Brevo connection + queue (sends nothing) | `email-live.bat` |
| Email: queue health only | `scripts\scalable.ps1 -Live queue` (queued, stuck, failed, daily limit, worker heartbeat) |
| Email page | http://localhost:8080 → Super Admin → Email log |
| Monitoring | `start-live.bat -Monitoring`, then http://localhost:3000 (user `admin`, password `GRAFANA_PASSWORD` in `live.env`) |
| Backup now | `backup-live.bat` (restore-tested; newest 14 kept); with a second copy: `scripts\scalable.ps1 -Live backup -CopyTo E:\cms-backups` |
| Restore a backup (asks first) | `powershell -ExecutionPolicy Bypass -File scripts\scalable.ps1 -Live restore [-Backup <folder>]` |
| Update after a code change | test first (`scripts\scalable.ps1 update` + tests), then `scripts\scalable.ps1 -Live update`; undo with `-Live rollback` |
| Test copy | `start-scalable.bat` / `stop-scalable.bat`, http://localhost:8090, caught email http://localhost:8026 |
| Start with Windows | task `ConferenceCMS-DockerLive` is installed (since 2026-12-05). Remove with `scripts\install-live-autostart.ps1 -Remove` |
| Daily automatic backup | **installed** (task `ConferenceCMS-LiveBackup`, 13:00 daily; result in `status-live.bat`); details `DISASTER_RECOVERY.md` section 0 |

Backups are in `%LOCALAPPDATA%\ConferenceCMS\live\backups`, on the same disk. Copy them to an external disk.

Both XAMPP and the Docker copies are on `localhost`. Browsers share sign-in cookies between them, so signing in to one can
sign you out of another. That is harmless.
