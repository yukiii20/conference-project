# Conference CMS: project handover (2026-12-06)

One page to start from. Details are in the linked documents; nothing here contains a password, key or token.

## 1. What it is

A conference management system: public conference pages, sign-up and invitations, paper submission and review, decisions,
programme and rooms, registration and payment receipts, QR tickets and check-in, certificates with public verification,
announcements and bulk email, feedback, reports and exports, audit log. Roles: Super Admin, convenor, manager, reviewer,
session chair, staff, author, attendee (`docs/role-matrix.md`).

## 2. Architecture (`docs/ARCHITECTURE.md`)

A **modular monolith**: one PHP 8.3 application (Laravel 12 console and scheduler, its own HTTP kernel, 38 modules), one
MySQL 8 database (71 tables, 14 triggers), one React 19 + TypeScript frontend. In Docker: an nginx load balancer, two
PHP-FPM application copies, one email worker, one scheduler, MySQL, Redis (shared rate limits), S3-compatible file
storage; optional Prometheus and Grafana. Email through Brevo with a database queue (`EMAIL_SYSTEM_GUIDE.md`).

| Environment | Address | Data |
|---|---|---|
| **Operational CMS** (Docker "live copy") | http://localhost:8080 | real data, real email |
| Test copy (Docker) | http://localhost:8090, caught email http://localhost:8026 | synthetic only |
| Test lab (browser and contract tests) | temporary ports | synthetic, throwaway MySQL |
| XAMPP (old) | stopped | kept as the rollback copy |

## 3. Daily operation (`LIVE_DOCKER.md` section 9)

Desktop folder **Conference CMS** (re-create with `scripts\install-desktop-shortcuts.ps1`):

| Shortcut | What it does |
|---|---|
| Start CMS | checks Docker (opens Docker Desktop if needed), starts the CMS, opens it when the health check passes |
| Open CMS | http://localhost:8080 (Super Admin: http://localhost:8080/super-admin/login) |
| Stop CMS / Restart CMS | stops (data kept; the email worker finishes its message) / restarts everything |
| CMS Status | containers, memory, health and the last backup result |
| Check Email | Brevo connection, recipient policy, queue and worker; sends nothing |
| Backup CMS | a backup now, proven to restore |
| View Logs | the last 200 log lines of every part |
| Open Grafana | starts monitoring (about 1 GB of memory) and opens it; Restart CMS turns monitoring off |

The CMS also starts by itself one minute after you sign in to Windows (task `ConferenceCMS-DockerLive`).

## 4. Backups (`DISASTER_RECOVERY.md` section 0)

- **Automatic** every day at 13:00 (task `ConferenceCMS-LiveBackup`; a missed run runs later) into
  `%LOCALAPPDATA%\ConferenceCMS\live\backups` (only your account, SYSTEM and administrators can open it).
- Each backup: database, uploaded files, settings, restore instructions (`RECOVERY.txt`); every run restores the database
  into a separate MySQL and unpacks the files to prove they match. Newest 14 kept; folders with `KEEP.txt` never removed.
- Result in **CMS Status** ("Last backup: … OK"); log `live\backup-task.log`.
- **Restore** (asks first): `powershell -ExecutionPolicy Bypass -File scripts\scalable.ps1 -Live restore [-Backup <folder>]`.
- **Go back to XAMPP**: `scripts\restore-xampp-from-live.ps1` (`LIVE_DOCKER.md` section 7).
- **Not yet**: a copy on another disk. When you have one:
  `powershell -ExecutionPolicy Bypass -File scripts\install-live-backup-task.ps1 -At 13:00 -CopyTo E:\cms-backups`.

## 5. Troubleshooting

| Problem | What to do |
|---|---|
| Email stops ("Waiting for provider", Check Email shows FAIL with an IP address) | your internet provider changed your public address: add the address it names in Brevo > Security > Authorised IPs. Waiting email then goes out by itself (`EMAIL_TROUBLESHOOTING.md` section 1) |
| An email says "Blocked" | refused by the safety rules (e.g. a test domain); fix the cause, then Retry on the email page |
| Start CMS says Docker is not running | start Docker Desktop, wait for "Engine running", try again |
| The CMS does not answer | Restart CMS; then View Logs |
| Data is wrong or lost | restore the newest backup (section 4) |
| Sign-in "too many attempts" | wait 15 minutes (the limit protects accounts) |
| More | `EMAIL_TROUBLESHOOTING.md`, `DISASTER_RECOVERY.md`, `LIVE_DOCKER.md` |

## 6. Testing results (all on synthetic data; `EMAIL_TEST_REPORT.md`, `FINAL_PROJECT_REPORT.md`)

| Suite | Result |
|---|---|
| PHP unit/feature tests | 93/93 |
| Frontend unit tests (Vitest) | 152/152; lint and build clean |
| Browser tests (Playwright, 22 files, one worker) | all pass |
| Contract tests, PHP vs the old Node reference (88 scenarios) | 87; the remaining one is a defect in the old Node reference (PHP correct) |
| Email verification (invitations, reset, outages, isolation, every template) | 111/111 |
| Docker resilience (replicas, storage, one delivery per email, daily limit, failures) | 22/22 |
| Security probe (access control, cross-conference, CSRF, injection, sessions, headers, rate limits) | 38/38 |
| Invitation in a real browser | 6/6 |
| Fresh clone on an empty folder: install, database, browser test | works (19/19) |
| Load (`LOAD_TEST_REPORT.md`) | 2 copies: 398 requests/s at p95 887 ms with 500 simulated people, 0 % errors |
| Real email | received (test email and a password reset, 2026-12-06) |

## 7. Known limitations

- Runs on **one computer**: not deployed, not highly available. Email links point to `http://localhost:8080` and open
  only on this computer. Public deployment plan: `DEPLOYMENT_GUIDE.md` section 8.
- Brevo checks the sender's IP address and a home connection's address changes: re-authorise when Check Email says so.
- The sender is a gmail.com address (may land in spam); delivered/bounced status needs the Brevo webhook and a public
  address; today the email page shows "Accepted by provider".
- No off-site backup or external monitoring yet.
- PDF certificates and badges lack Devanagari (Nepali) fonts; the members list loads everyone at once.
- Email #53 (convenor invitation for an archived conference ("conference B")) is intentionally left unsent; the conference A
  invitation (#51) stays held.

## 8. For the team and for GitHub

`TEAM_SETUP.md` (install, run, test), `CONTRIBUTING.md` (branches, pull requests, database changes, rules), `AGENTS.md`
(coding and data rules). Privacy audit and the steps before publishing: `GIT_HISTORY_AUDIT.md`. University demonstration:
`DEMO_CHECKLIST.md`, `SUPERVISOR_DEMO_GUIDE.md`, `VIVA_QUESTIONS.md`.
