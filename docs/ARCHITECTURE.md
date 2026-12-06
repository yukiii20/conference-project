# Architecture (current, 2026-12-06)

Checked against the code on branch `php-backend`. The previous version of this file (1 November 2026, Node/Express on
Render + Vercel) is in Git history; that Node backend now lives in `server/` only as a frozen reference.
Diagrams: `ARCHITECTURE_DIAGRAMS.md`. Scaling: `../SCALABLE_ARCHITECTURE.md`. Email: `../EMAIL_SYSTEM_GUIDE.md`.

## 1. Overview

A **modular monolith**: one PHP application with 38 feature modules, one MySQL database, one React single-page frontend.
It scales by running identical copies behind a load balancer, not by splitting into services.

| Layer | Technology | Responsibility |
|---|---|---|
| Browser | React 19, TypeScript, React Router, Tailwind, Zod, Recharts, ZXing | all pages; calls `/api` through `src/lib/api.ts` (cookies, errors, 20 s GET cache, uploads) |
| Load balancer | nginx (unprivileged) `gateway` | serves the built frontend, spreads `/api` and `/files` over the PHP copies, re-resolves copies every 5 s, retries a failed copy once |
| Application | PHP 8.3-FPM with Laravel 12's console and scheduler; its own small HTTP kernel (`app/Http/Kernel.php`, `Router`) | validation (`Z` schemas), permissions, business rules, SQL, files, email queue |
| Background | `emails:work` (1 container), `schedule:work` (1 container) | email delivery; announcements, reminders, recovery, clean-up |
| Database | MySQL 8 (InnoDB, utf8mb4, UTC sessions) | the source of truth: 71 tables, 14 triggers, foreign keys, checks |
| Shared state | Redis 7 (password, nothing on disk) | rate-limit counters shared by all copies; optional public-page cache (off) |
| Files | S3-compatible store (versitygw) in Docker; local folder in XAMPP | uploads, private and public areas |
| Email | Brevo HTTP API (operational), Mailpit (test copy), console (default) | `../EMAIL_SYSTEM_GUIDE.md` |
| Monitoring (optional) | Prometheus, Grafana, nginx-log/MySQL/Redis exporters, read-only Docker stats | `monitoring.md` |

## 2. Deployment today (one Windows computer)

| Environment | Address | Data | Purpose |
|---|---|---|---|
| **Operational (live Docker copy)** | http://localhost:8080 | `conference_cms_local` in its own MySQL container | the CMS in daily use since 2026-12-06 |
| Test Docker copy | http://localhost:8090 | `conference_cms_scale`, synthetic | integration, resilience, email and security tests |
| Test lab | ports 3399/4300/5273 | throwaway MySQL, synthetic | browser and contract tests |
| XAMPP | http://localhost | `conference_cms_local` (MySQL80) | stopped; rollback copy (`../LIVE_DOCKER.md` section 7) |

Docker networks: `edge` (only the gateway, Mailpit and Grafana publish ports, all on 127.0.0.1), `private` (no internet:
MySQL, Redis, storage, exporters), `internet` (operational copy only: app, worker and scheduler, for Brevo).

## 3. Request lifecycle

```
Browser ─► gateway (nginx :8080) ─┬─ /assets, pages ─► built React files (index.html for every page route)
                                  └─ /api, /files ─► an app copy (PHP-FPM :9000), chosen per request
   app: public/index.php ─► Kernel::handle
        1. security headers (strict CSP on API answers, nosniff, frame-ancestors)
        2. origin check for every state-changing request (exact allow-list; other origins 403)
        3. session: cookie `cms_session` ─► SHA-256 ─► auth_sessions row + user (admin idle limit 30 min)
        4. admin "view as" is read-only (writes refused)
        5. Router ─► module route ─► rate limit (Redis) ─► Validate (Z schema) ─► Guards (role/permission/conference)
        6. service: SQL with ? parameters inside Db::tx (audit row, notification and queued email in the same transaction)
        7. JSON answer in the API's response/error shapes; AfterResponse jobs (e.g. inline invitation email)
```

## 4. Database architecture

- One schema (`current_schema.sql`, shared privately; `../TEAM_SETUP.md` section 4), reference rows in `reference-export/`.
- UUID (`char(36)`) keys for people, conferences and most records; `bigint` for logs. Every connection sets
  `time_zone = '+00:00'`; times are stored in UTC and shown in the conference's time zone (`Timezone`,
  `src/lib/datetime.ts`).
- Integrity in the database: foreign keys, unique keys (one registration per person and conference, one active
  convenor, …), checks and 14 triggers (e.g. submission status history).
- Accounts: the application account may `SELECT/INSERT` everywhere and `UPDATE/DELETE` everywhere except `audit_logs`
  (append-only); it cannot change tables. A locked owner account owns the triggers.
- Concurrency: row locks (`FOR UPDATE`), `SKIP LOCKED` for queue claims, unique keys as the last line against duplicates.

## 5. Authentication and authorisation

- **Sessions in the database**, not in browser storage: a random token in an `HttpOnly`, `SameSite=Lax` cookie (`Secure`
  in production); only its SHA-256 hash is stored. 12 h by default, 30 days with "remember me", 30 min idle for
  administrators. A password change or reset ends the other sessions.
- **Passwords**: bcrypt; 12+ characters with upper, lower, number and symbol; at most 72 bytes; equal-time sign-in for
  unknown accounts; lock-out and shared rate limits.
- **Roles**: platform roles (`admin`, `super_admin`) and conference roles (convenor, manager, reviewer, session chair,
  staff, author, attendee) with permissions from `role_permissions` (`role-matrix.md`). Every route checks in the
  backend; the frontend only hides what the user cannot use.
- **Conference isolation**: conference routes check the permission *in that conference*; records loaded by id are
  checked against the conference in the path.
- **One-time tokens** (invitation 7 days, password reset 1 hour, email verification 24 h): 32 random bytes, stored
  hashed, consumed atomically, single use.

## 6. Conference workflow

```
Super Admin creates the conference ─► appoints/invites the convenor ─► convenor sets dates, tracks, committees, fees,
templates ─► invites managers/reviewers ─► call for papers ─► authors submit (files private) ─► convenor assigns reviewers
(bids, load limits) ─► reviews, reminders ─► decisions emailed ─► revisions ─► programme (rooms, sessions, presentations;
change emails) ─► registration and payment receipts ─► QR tickets, check-in ─► certificates (public verification) ─►
feedback, archive and publication; reports and exports throughout; every change in the audit log
```

## 7. Email

Transactional queue in `email_logs`, one worker, Brevo; guards on database, recipients, daily limit and start time;
provider-wide refusals wait without using attempts. Full description: `../EMAIL_SYSTEM_GUIDE.md`.

## 8. Security architecture (summary; findings in `../SECURITY_AUDIT.md`)

Defence in depth: CSP and security headers; exact-origin CSRF check; parameterised SQL only; output escaping (React,
email renderer, sanitised bulk HTML); private files only through permission-checked routes with content sniffing; signed
S3 requests; rate limits in Redis (sign-in, reset, uploads, email triggers, public downloads); containers non-root
without capabilities; internal networks without internet; secrets only in environment files outside Git and images.

## 9. Backup and recovery

`backup-live.bat`: database dump and file archive with checksums, last 7 kept, each backup restored into a separate MySQL
and compared. `scripts\scalable.ps1 -Live restore` restores (asks first). Going back to XAMPP:
`scripts\restore-xampp-from-live.ps1`. Schedule and offsite copies: `../DISASTER_RECOVERY.md`.

## 10. Testing strategy

| Level | Tool | Runs on |
|---|---|---|
| Unit/feature (PHP) | PHPUnit, 91 tests | no database |
| Frontend unit | Vitest, 152 tests | — |
| Contract (PHP vs frozen Node) | 88 scenarios (`lab.sh contract`) | test lab |
| Browser end to end | Playwright, 22 files, one worker (`lab.sh e2e`) | test lab |
| Integration and resilience | `scalable-test.mjs` (22), `email-verify.mjs` (101), `security-probe.mjs`, `scalable-invite-check.mjs` | Docker test copy |
| Load | k6 (`load/`, `../LOAD_TEST_REPORT.md`) | test lab / Docker test copy |

## 11. Performance (measured on this computer, `../LOAD_TEST_REPORT.md`)

| Simulated people | XAMPP-style single server | 1 Docker copy | 2 Docker copies |
|---|---|---|---|
| 100 | 21 req/s, p95 3,877 ms | 196 req/s, p95 43 ms | 196 req/s, p95 43 ms |
| 500 | — | 246 req/s, p95 1,990 ms | **398 req/s, p95 887 ms**, 0 % errors |

Beyond two copies MySQL's CPU is the limit on this machine. All copies share one computer: this is scaling, not high
availability.

## 12. Known limitations

`../REMAINING_TASKS.md` sections 2–4: not deployed publicly; email links point to localhost; the Brevo sender is a
gmail.com address; no Brevo webhook (no delivered/bounced) until a public address exists; backups are on the same disk;
PDF certificates lack Devanagari fonts; the members list loads everyone at once.
