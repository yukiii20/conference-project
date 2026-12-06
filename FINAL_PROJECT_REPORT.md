# Final project report, 2026-12-05 (email section updated 2026-12-06)

> Public IP addresses in this file are masked with documentation examples (198.51.100.x, 2001:db8::); `email-live.bat` shows the real one.

**Cutover done 2026-12-06 09:13 UTC: your CMS is the live Docker copy, http://localhost:8080** (`LIVE_DOCKER.md`).
Brevo accepts this computer; one approved test email was accepted by Brevo (arrival to be confirmed). XAMPP is stopped and
kept for going back.

**Earlier (2026-12-06):** the email system was reviewed, hardened and tested end to end on the Docker test copy
(`EMAIL_SYSTEM_GUIDE.md`, `EMAIL_TEST_REPORT.md`, section 12 below). The live Docker copy of your real data
(http://localhost:8080) runs the tested code and waits for your approval to become your CMS (`LIVE_DOCKER.md`). XAMPP is
unchanged and still your CMS. **Brevo still refuses this computer's IPv4 address `198.51.100.17`**, for both copies; it
is the only thing blocking the cutover. No real email has been sent since the test message of 2026-12-03.

## 1. Summary
The Conference Management System runs on this computer in two separate forms. The **daily application** at http://localhost
uses XAMPP, your real database and Brevo email. The **scalable version** at http://localhost:8080 runs in Docker: two copies of
the application behind a load balancer, with a shared database, Redis, file storage and a mail catcher.

All automated tests pass on the final build. The scalable version is verified on this one computer. It is **not deployed and
not ready for public use** (`REMAINING_TASKS.md`). Nothing was bought, published or pushed, and tests never used the real
database or sent real email.

## 2. Status of each part

| Part | Status |
|---|---|
| Daily application (XAMPP, real data, Brevo) | Implemented and verified; restarted by you on 2026-12-05 |
| Production image: PHP 8.3 FPM, nginx, React build, worker, scheduler | Implemented and verified, also over https |
| Load balancer with 2 copies (3 or 4 possible), rolling update, rollback | Implemented and verified |
| Redis: shared rate limits | Implemented and verified |
| Redis: copy of the public pages | Implemented, measured; off by default because it did not raise throughput here |
| MySQL shared by all copies, 71 tables, 14 triggers, restricted account | Implemented and verified |
| Email worker and scheduler, duplicate protection, daily limit | Implemented and verified |
| S3 file storage (local server, private bucket) | Implemented and verified |
| Monitoring: Prometheus, Grafana, per-container CPU and memory | Implemented and verified; optional |
| Backup and restore of both systems | Verified; **no off-site copy** |
| Live Docker copy of your real data, automatic start, cutover and return procedures | Implemented and verified; cutover waits for your approval |
| GitHub Actions, Render blueprint, single-server https setup | Prepared; the https setup tested here, the others not run |
| High availability, public domain, CDN | Future production requirement |

## 3. Architecture
`SCALABLE_ARCHITECTURE.md`. Diagrams 1-15 (including before and after) as Mermaid, SVG and PNG:
`docs/ARCHITECTURE_DIAGRAMS.md` and `docs/images/diagrams`.

![Before and after](docs/images/diagrams/15-before-and-after.svg)

| Container | Purpose |
|---|---|
| gateway | nginx: React files, load balancing, tries a read request once more if a copy disappears |
| app x 2 | PHP-FPM, up to 8 requests each, run as `www-data` |
| worker, scheduler | Email and timed jobs |
| mysql, redis, storage | Database, shared limits, private files |
| mail-catcher | Every email, at http://localhost:8025 |
| Monitoring (optional) | Prometheus, Grafana, exporters, read-only Docker view |

Images: `conference-cms` 1.07 GB, `conference-cms-gateway` 129 MB. PHP-FPM: dynamic, 8 processes per copy, recycled after
500 requests, 130-second limit, OPcache on, uploads up to 101 MB (papers are limited to 20 MB by the application).

## 4. Performance (`LOAD_TEST_REPORT.md`)

![Requests answered per second](docs/images/load-throughput.svg)

| | XAMPP-style server | 1 copy | 2 copies |
|---|---|---|---|
| Highest rate measured | 21 requests/s | 246 requests/s | 398 requests/s |
| 100 people: median / p95 / p99 | 3,141 / 3,877 / 3,975 ms | 10 / 43 / 55 ms | 10 / 43 / 58 ms |
| 500 people: average / p95 / p99 | not tested | 1,241 / 1,990 / 2,067 ms | 615 / 887 / 947 ms |

Largest workload: 500 simulated people with pauses between pages, 0% errors. At that load the application used 6.3 processor
cores and 187 MB of memory, and MySQL 3.8 cores of its 4-core limit. A third copy gave nothing, because MySQL is the limit.
Database time for the same load fell from 41.6 s to 13.0 s after the query improvements. These figures do not show support
for thousands of people at once.

## 5. Verification

| Test | Result |
|---|---|
| Browser tests, PHP server and final Docker build | 118 of 118 each |
| Node and PHP comparison | 87 of 88 identical; the other is a Node fault (deadlock) that PHP does not have |
| Scalable environment checks | 22 of 22 (`docs/evidence/2026-12-05-scalable-checks.txt`) |
| Database integration / PHP unit / frontend unit | 63 / 87 / 144, all passed |
| Emails from the browser tests | 50 checked, no problems |
| Restore after deliberate damage | Identical content, 24 seconds |

Evidence: requests split 51/49 between the copies; sign-in attempt 21 refused whichever copy answered; Redis keys hashed and
expiring with the window; killing a copy lost 0 of 3,774 requests in 6 attempts. With Redis stopped, the site still worked
and limits stayed on. With MySQL stopped, users got a clear error and the site recovered within 1-3 seconds.

## 6. Security (`SECURITY_AUDIT.md` section 5)
Both images have no known high or critical weaknesses that have a fix, and no secrets. Only ports on 127.0.0.1 are
published. The application network has no internet access. Private files need sign-in. Firewall: unchanged, the 10 rules stay
disabled. One earlier mistake was corrected: the first monitoring setup gave a container full Docker control; it now has a
read-only view on a separate network.

## 7. Problems found and fixed

| Problem | Severity |
|---|---|
| A clean installation could not create any PDF | Critical for deployment |
| The production image's email worker and scheduler could not start | Critical for deployment |
| Email stopped after a database restart until the worker was restarted | High; also affected the daily application |
| Several email workers could pass the daily limit | Medium |
| Slow queries: author papers, registrations, audit log, session updates | Medium |
| Backups of the file storage lost file types | Medium |
| An author's open tab was reset when the page finished loading | Medium |

## 8. Costs
So far: 0. Hosting estimates (`DEPLOYMENT_GUIDE.md`): one server about 6-20 EUR a month, Render about 30-45 USD, several
servers 150 USD or more, domain about 10-15 USD a year.

## 9. Commands
| | |
|---|---|
| Live copy (real data, :8080) | `start-live.bat` / `stop-live.bat` / `status-live.bat` |
| Test copy (synthetic, :8090) | `start-scalable.bat` / `stop-scalable.bat` (keeps data) / `status-scalable.bat` |
| Copies | `powershell -ExecutionPolicy Bypass -File scripts\scale-app.ps1 2` |
| Monitoring | `start-scalable.bat -Monitoring`, then http://localhost:3000 |
| Update / undo | `scripts\scalable.ps1 update` / `scripts\scalable.ps1 rollback` |
| Backup / restore | `scripts\backup-scalable.ps1` / `scripts\restore-scalable.ps1` |

## 10. Local commits since 2026-12-03
`0d20352` `f43f191` `7200fcf` `da1ffd8` `96ae0af` `69c4096` `3915a90` `1c96310` `1938192` `48683a5` `383b4e4` and the commit
containing this report. No new npm or Composer packages; the image adds the PHP `redis` extension.

## 11. What is left for you
`REMAINING_TASKS.md`: copy a backup to an external disk, delete the old OneDrive copy, check onedrive.com, export any free
Aiven database, then a server, domain and verified email domain before public use.

## 12. Email system, 2026-12-06

| | |
|---|---|
| Stuck conference A convenor invitation | Cause found from evidence: the live copy's worker is off until the cutover, and convenor invitations are sent by the worker. Recipient, database, time zone, claiming and Brevo ruled out. It goes out at the cutover with `-NotBefore 2026-12-05T13:36:55Z` |
| Provider refusals | IP-not-authorised, bad key, no credits, outage: email now waits without using attempts, the worker pauses (1–30 min), and the reason names the exact IP address. Before, one IP change could fail the whole backlog in 30 minutes |
| IP changes | XAMPP used rotating temporary IPv6 addresses; both copies now use IPv4 only (`BREVO_IP_VERSION=4`), one address to authorise. Tested |
| Docker worker stop | `docker stop` used to kill the worker mid-message (0.3 s, exit 143); now it finishes the message and exits 0 |
| Live copy settings | no longer inherit the test copy's 2020 start time and recipient list |
| Retry of old email | used to wait forever behind the start time; now re-queued, original time in the audit log |
| Email page | worker, provider and daily-limit status; counts as filters; search; details with safe preview; "Accepted by provider" vs "Delivered"; double clicks refused |
| Monitoring | Grafana "Email" row: waiting, 24 h accepted/delivered/bounced, sent today, queue-to-accepted time, worker heartbeat |
| Tests | PHPUnit 91/91, email verification 101/101, Docker 22/22, invitation 6/6, Vitest 152/152, browser 74 + 13 (`EMAIL_TEST_REPORT.md`) |
| Not verified | real delivery through Brevo (IP not authorised; needs your approval and recipient), Brevo webhooks (need a public address) |

Commits: `4ff1254` (queue, diagnostics, Docker worker), `50b801f` (email page), `83a5fb1` (monitoring, verification
script) and the commit containing this report.

## 13. Stabilisation and final verification, 2026-12-06 (evening)

**Status words:** *implemented* = in the code; *tested* = an automated test exercised it; *verified* = checked on the
real operational copy or by you; *pending* = waits for your decision; *recommended* = not done.

| Area | Result |
|---|---|
| Operational cutover | **Verified.** Docker (http://localhost:8080) is the CMS since 09:13 UTC; XAMPP stopped, its database untouched (rollback). Super Admin, conference A conference and all records kept (checksums identical across two rolling updates). Worker and scheduler running; Brevo accepted 2 real emails (#52 test, #54 password reset); **arrival pending your confirmation**. conference A invitation held. A new convenor invitation (#53) was correctly blocked by the recipient list |
| Browser tests (22 files, 1 worker, lab) | **Tested: all 22 pass** after one fix (sign-up race) and one timing allowance (longest flow ~47 s); two server stalls in the lab were environmental (the lab's PHP opcache is blocked by Windows Application Control) |
| Contract suite (88, PHP vs Node) | **87/88**; the remaining one is a race in the frozen Node reference; PHP correct (`PARITY_REPORT.md`) |
| Unit tests | PHPUnit 91/91, Vitest 152/152, lint and build clean |
| Docker test copy | resilience 22/22, email 101/101 (earlier today), security probe 38/38 |
| Bugs fixed | sign-up picker race (stale state); landing page "finished" by visitor time zone; 200 ms per new `localhost` connection (gateway now also on IPv6 loopback: 207 → 0.4 ms); XAMPP backup rotation deleted old backups (now never automatic); `emails:check` said "worker off" in Docker; damaged paths in docs |
| Security | npm and Composer: 0 known vulnerabilities; no key ever committed; containers non-root, no capabilities; only loopback ports; database account cannot change tables, audit log append-only; Redis password; runtime probe 38/38 (access control, cross-conference, CSRF incl. Fetch Metadata, SQL injection, mass assignment, sessions, headers, traversal, rate limits). **Open:** Low — non-browser requests without `Origin` are accepted by design (browsers always send `Origin` or `Sec-Fetch-Site`); Info — a team member's address in local commit history (not pushed) |
| Performance | operational copy idle: ~480 MB RAM, <1 % CPU; API ~10 ms per request locally; load results unchanged (`LOAD_TEST_REPORT.md`) |
| Backup and recovery | **Verified:** live backup + restore into separate MySQL identical; `-CopyTo` copy verified by checksum; all test-copy containers deleted and recreated in 25 s with identical data. **Not verified:** real Windows restart with autostart, Docker Desktop restart. Daily backup task **prepared, not installed** (pending) |
| Daily operation | `LIVE_DOCKER.md` section 9; new `logs-live.bat`, `email-live.bat`, `scalable.ps1 queue/logs` |
| Team readiness | `TEAM_SETUP.md`, `CONTRIBUTING.md`; fresh clone in an isolated folder: install, build, lint, all unit tests pass without any secret. **Pending:** how members get the schema package |
| Public deployment | plan only (`DEPLOYMENT_GUIDE.md` section 8): mandatory vs optional; nothing bought or exposed |
| Documentation | `docs/ARCHITECTURE.md` rewritten for the current system; `SUPERVISOR_DEMO_GUIDE.md`, `VIVA_QUESTIONS.md`, `DISASTER_RECOVERY.md` section 0 |

**Not production-ready:** it runs on one computer; email links point to localhost; the sender is a gmail.com address; no
off-site backup, external monitoring or Brevo webhook yet. It is ready for the university demonstration (on the test copy)
and for team collaboration once the schema-package decision is made.

## 14. Email for everyone, team readiness, history audit (2026-12-06, late evening)

| Area | Status |
|---|---|
| Real email delivery | **Verified** (owner received #52 and #54) |
| Recipient policy | **Implemented, tested, active on the operational copy:** `EMAIL_RECIPIENTS=open`, empty allow-list; reserved test domains refused; ignored on test databases and in test mode (PHPUnit 93/93, email-verify 111/111). Quota, Brevo IP protection, rate limits, duplicate prevention unchanged |
| Convenor invitations | **Implemented, tested:** sent at once; the page reports sent / queued / blocked instead of always "sent" |
| Retry of invitations whose link was redacted | **Implemented, tested:** new link for convenor invitations (platform administrators); clear refusal otherwise; `artisan emails:retry` |
| Email #53 | **Pending your approval** (and Brevo re-authorisation of `198.51.100.28`) |
| Docker independent of XAMPP; operational/test isolation | **Verified** (own database container, no XAMPP processes or ports; the test copy cannot resolve the live database) |
| Automatic start | **Active** (kept, as requested) |
| Daily backup | **Prepared, not installed** (pending approval) |
| Schema in Git | **Implemented:** `database-schema/` (structure + reference rows, no personal data); **verified** from a fresh clone: database built, browser test 19/19 |
| Git history | **Audited** (`GIT_HISTORY_AUDIT.md`): one pushed secret pair to rotate (H-1), a team member's address in four unpushed commits (M-1); cleanup plan prepared, **nothing rewritten** |
| Team documents | `TEAM_SETUP.md`, `CONTRIBUTING.md` completed |
| Public HTTPS | **Prepared** (`DEPLOYMENT_GUIDE.md` section 8, `EMAIL_SYSTEM_GUIDE.md` section 9); localhost link limitation documented |

Commits this round: `e512f75` (email policy, invitations, retry), `1bb6b44` (Docker setting), `e7425c7` (schema), `2b5efef`
(team setup), `d147bbd`/`48d946d` (history audit), and the commit containing this section.

## 15. Final tasks (2026-12-06, late)

| Area | Status |
|---|---|
| Brevo | **Verified**: key accepted from the new IPv4; recipient policy `open` in force on the operational copy only |
| Email #53 | details verified (convenor invitation, conference B); **retry awaits your approval** |
| Leaked credentials (H-1) | **Rotated and verified**: only reuse was `server/.env` (project and old OneDrive copy); old password refused by MySQL; Docker and XAMPP unaffected. Render/Aiven: your check (`GIT_HISTORY_AUDIT.md` section 4) |
| Git privacy | **Done**: protected recovery bundle; 22 unpushed commits rewritten; final code identical; no object contains the address; re-audit clean except H-1 (rotated) and public IPs in older unpushed commits (masked in current files) |
| Automatic backups | **Installed and verified** (daily 13:00; database and files verified on every run; retention 14 plus KEEP; recovery info; failure recorded) |
| `AGENTS.md` | updated: sanitized schema and reference rows allowed; real data, contacts, credentials, hashes, private documents and dumps forbidden |
| Operational services | **Verified**: 8 containers healthy, health OK, pages and sign-in answer, worker heartbeat current, scheduler running, database connected; PHPUnit 93/93 |

**Not production-ready** (unchanged): one computer, localhost email links, gmail.com sender, dynamic home IP for Brevo, no
off-site backup or external monitoring yet.

## 16. Completion (2026-12-06)

| Item | Status |
|---|---|
| Brevo | verified (key accepted, sender verified) |
| Email #53 | recipient verified as the appointed convenor; **not sent**: its conference was archived (retry refused by design) |
| New recipients without whitelisting | verified without sending: live copy accepts new real addresses and refuses test domains; the test copy still blocks real addresses |
| Credential rotation | re-verified: leaked password refused, current one works, old session secret gone |
| Render/Aiven | not modified; hidden-value comparison documented (`GIT_HISTORY_AUDIT.md` section 6) |
| Public IPs in unpushed history | removed (33 commits); final code identical; no object contains them |
| Recovery bundles | kept (two, verified, protected) |
| Daily backup at 13:00 | enabled, last run OK |
| Desktop folder "Conference CMS" | 9 shortcuts; targets verified; Start CMS checks Docker and health before opening the browser |
| Final privacy/security scan | no current secret or private data in any Git object; published history keeps the rotated pair and the owner's address in two early README versions |
