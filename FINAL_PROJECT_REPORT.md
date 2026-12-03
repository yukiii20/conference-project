# Final Project Report — 2026-12-02

Conference Management System: React/Vite frontend, Laravel 12 / PHP 8.3 backend (`backend-php/`), MySQL 8,
XAMPP Apache front door. Branch `php-backend`; nothing pushed. Rollback point: tag
`checkpoint/pre-final-pass-20261202` (= `20ded04`).

Legend — **Implemented**: code/docs committed · **Verified**: a test or live check passed after the change ·
**Partial** · **Not tested** · **Blocked** · **Needs your approval**.

## 0. Final verification, 2026-12-03 (newest; sections 1-20 are the 2026-12-02 report)

The working database, Super Admin, Brevo email, scheduler and email worker are in use. **Local use: verified as listed
below. Production: not ready** (`REMAINING_TASKS.md` section 3).

**Verified**
- Apache stop and start: the email worker, scheduler and servers stop cleanly and come back.
- Backup of the real database, restored on a separate throwaway server: 71 tables identical, 14 triggers.
- No secret, backup or source file was served: 25 addresses on Apache, Vite and the API.
- PHP 86/86, frontend 144/144, lint and types clean, 368/368 API routes present.
- Database integration 63/63 and delivery of 26 test emails to a local catcher (earlier the same day).
- Dependency audits: Composer 0, frontend 0, Node reference 2 moderate (accepted).

**Partly verified** (stopped when the computer ran low on memory)
- Browser tests: 115 of 118 in the last run; the other 3 passed in the previous full run.
- Node/PHP API comparison: 25 of 88 scenarios identical (461 steps), 14 incomplete, 49 not run.

**Found and fixed**
| Problem | Severity |
|---|---|
| Uploads over 2 MB failed on the local server (papers up to 20 MB are allowed) | High |
| Browser and API tests could have been run against the real site and changed real data | High |
| PHP tests inherited the real Brevo key and settings | Medium |
| Backups were saved inside OneDrive | Medium |
| "Feedback", "Watch the demo" and links such as `/#faq` scrolled to the wrong place | Medium |
| False "Discard changes?" warning while a save was finishing | Low |
| Page too wide on 320px phones while the dashboard loads | Low |

**Open risks:** secrets in a OneDrive folder; MySQL and XAMPP HTTPS reachable from the local network; incomplete API
comparison; no production deployment, load test or HTTPS. Not every permission check was tested individually.

## 1. Executive summary

The application is locally operational on the PHP backend with all 368 canonical routes present, and the
work needed to move daily use onto a clean, real database is done — except the two steps that require
you: typing the MySQL admin password (to create `conference_cms_local`) and choosing the Super Admin's
email and password. This pass fixed one High-severity exposure (the dev server handed out private uploads
and logs), two functional breakages in the local runtime (PDF uploads always failed; scheduled jobs and
queued email never ran), an email content bug, five remaining low-severity security items and a 5–6×
request-latency problem. Automated checks pass: PHPUnit 80/80, isolated DB integration 63/63, vitest
144/144, route inventory 368/368, lint/types/build clean, `composer audit` and root `npm audit` clean.

**Not production-ready yet** — and not claimed to be: no deployment, Docker build, HTTPS domain, real
email delivery or load test has been performed (§10).

## 2. Initial condition (verified at start)
Clean tree at `20ded04`; previous hardening Stages 0–8 committed; app on the synthetic migration DB
(`conference_cms_php_test`: 1,157 conferences, 826 users, 1,201 queued test emails); isolated verify DB
already provisioned; new npm advisories (react-router high, cross-spawn critical-dev). Details:
`FINAL_CODEBASE_AUDIT.md` §1.

## 3. Discovered issues (this pass)
F-01 dev-server file exposure (High) · F-02 react-router advisories (High) · F-03 PDF uploads failed: no
qpdf (High) · F-04 no scheduler/email worker locally (High) · F-05 no clean working DB (High) · F-06
certificate email placeholders (Medium) · F-07 ~420 ms per request (Medium) · F-08 dev proxy defaulted to
Node (Medium) · F-09 `start.bat` starts Node silently (Medium) · F-10/F-11 test isolation and DB alias
checks (Low). Full table: `FINAL_CODEBASE_AUDIT.md` §2.

## 4. Security improvements (all Implemented + Verified unless noted)
Dev-server allow-list with startup regression check; react-router/cross-spawn/minimatch patches;
72-byte password maximum (client+server); webhook secret header-only; rate-limited and cheaper health
probe; JSON-LD escaping; backup script password no longer on the command line (Linux script: syntax only);
least-privilege working-DB accounts (no DDL, append-only audit log, locked trigger owner); CLI-only Super
Admin provisioning; test mode refused on the working DB; database pin; background jobs never on test DBs.
Full list, evidence and residual risks: `SECURITY_AUDIT.md`.

## 5. Deleted files and reclaimed storage
≈11.7 MB of regenerable, untracked output (`dist/`, `server/dist/`, PHPUnit cache, stale browser results).
Kept-with-reason list and candidates you may delete (27 MB qpdf zip, 200 MB `demo-video/work`):
`FINAL_CLEANUP_REPORT.md`.

## 6. Repaired / refactored code
`certificate_available` data (`CertificateService`, `CertificateIssuanceService`); unresolved-placeholder
warning (`EmailRenderer`); `AuthValidation` max length; webhook auth; health route; JSON-LD helper;
startup scripts (pin, alias check, qpdf, OPcache, background jobs, dev-server check); `vite.config.ts`;
`start.bat`; `deploy/backup.sh`; importer and schema-preparer options; integration suite sections 6–7.

## 7. Completed functionality
- Working-database tooling: provision, verify, Super Admin create/recover, switch/rollback, backup,
  restore test — **Implemented; Verified on the isolated DB; provisioning itself Blocked** (password).
- Scheduler + opt-in email worker under the XAMPP monitor — **Implemented; Verified by harness**;
  live-with-Apache supervision **Not tested** (needs the working DB + Apache).
- PDF submission uploads on the local stack — **Verified** (metadata stripped).

## 8. Real database configuration — **Blocked (needs you)**
Run, in a normal PowerShell window in `backend-php` (`DATABASE_SETUP.md` §3):
1. `powershell -ExecutionPolicy Bypass -File scripts\local-db\provision.ps1` — MySQL asks for the root password.
2. `powershell -ExecutionPolicy Bypass -File scripts\local-db\create-super-admin.ps1` — your email, name, password.
3. `powershell -ExecutionPolicy Bypass -File scripts\local-db\switch-database.ps1`

Then check: home page shows no E2E headline and no conferences; administrator sign-in works; create one
conference (it appears with default key dates and settings); `status-cms.bat` shows `Database name PINNED`
and `scheduler RUNNING`. Undo with `switch-database.ps1 -Rollback`.

## 9. Administrator setup status — **Blocked (needs your email and password)**
No account was created in any real database. Mechanism verified on the isolated DB (19 checks).

## 10. Email delivery status
- Architecture, guards, retries, classification: **Verified** (PHPUnit + integration against a loopback
  SMTP sink). Template data completeness: **Verified** for every exercised template (25 keys).
- Local catcher rehearsal on the working DB: **Not tested** (DB not provisioned).
- Real provider delivery: **Blocked / needs your approval** — provider choice, credentials, one approved
  test recipient (`EMAIL_SYSTEM_SETUP.md` §8.2). No email was sent anywhere. The 1,201 synthetic queued
  rows were never touched.

## 11. API verification
368/368 canonical routes mounted + 2 documented PHP-only routes (inventory, today). Static guard sweep:
every route guarded or intentionally public. Node-vs-PHP contract suite **Not run** today (needs isolated
fixtures for both backends; last full reconciliation 2026-11-30, `MIGRATION_PROGRESS.md`). Intentional
differences: `HARDENING_PROGRESS.md` table + Stage 9.

## 12. Test results
`TESTING_REPORT.md`: PHPUnit 80/80 (272 assertions); integration 63/63; php -l 294 files; vitest 144/144;
eslint, tsc, build clean; headless smoke 14/14 page loads; startup checks 8/8; dev-server probes 13/13.
Not run: contract suite, Playwright e2e, Node tests, Docker, k6 — reasons listed there.

## 13. Performance
OPcache for the local API: health 425→67 ms, public-stats 451→93 ms, platform-settings 460→94 ms,
conferences/public 496→~160 ms. Health SQL: full index scan → ref/range. Production performance: not
measured (needs PHP-FPM deployment).

## 14. Dependency audit
`composer audit`: 0. Root `npm audit`: 0 (after patch). `server/` (frozen Node reference): 2 moderate
(`exceljs→uuid`; only fix is a semver-major downgrade; accepted).

## 15. Startup verification
`start-cms` full run passes all checks (health, DB, frontend, proxy, dev-server refusal, 3 origins accepted,
unlisted origin 403, qpdf). Monitor task reloaded with the new code and watching Apache. Pin refusal and
alias checks **Verified** (simulated pin). Through Apache (http://localhost) after these changes: **Not
tested** — Apache stayed stopped; please start it once and run `status-cms.bat`.

## 16. Backup and recovery
`backup.ps1` (consistent dump + uploads + checksums, password via temp option file) **Verified** by
rehearsal on the isolated DB; `restore-test.ps1` (restores only into a new disposable DB) **Implemented,
Not tested** (needs root password); real restore procedure documented (`DATABASE_SETUP.md` §7).

## 17. Deployment readiness
Prepared, not verified: `DEPLOYMENT_GUIDE.md` (env, steps, edge headers, workers, backups, open gates).
`vercel.json`/`render.yaml` still point to Node by design until you decide on cutover.

## 18. Remaining risks
- Local stack is HTTP and single-threaded; safe only because it is loopback-bound.
- Authorization inside handlers sampled, not exhaustively proven; no dynamic scanning.
- `register` still reveals existing accounts (409) — documented trade-off.
- Backups hold personal data and hashes; default backup folder is on the same disk.
- `DB-04` (chair-overlap trigger on INSERT only) and Node-side `@app_reason` issue remain open.
- Contract and e2e suites not re-run since 2026-11-30.

## 19. Actions that need you
1. **Create the working DB** (`provision.ps1`; MySQL root password at MySQL's prompt).
2. **Create the Super Admin** (`create-super-admin.ps1`; your email + password).
3. **Switch** (`switch-database.ps1`), then start Apache in XAMPP and run `status-cms.bat`.
4. **Back up once and test the restore** (`backup.ps1`, `restore-test.ps1`; root password).
5. **Email:** choose a provider, put credentials in `backend-php\.env`, set `CMS_EMAIL_WORKER=on` and
   `EMAIL_ALLOWED_RECIPIENTS=<one approved address>`; tell me when to send the single test.
6. Optional: delete `backend-php/.env.before-origin-fix`, the qpdf zip, `demo-video/work/`; decide when
   `server/` can be archived; decide on production cutover.

## 20. Local commits (this pass, oldest first)
`00b7b27` react-router/cross-spawn patches · `b6740ca` Node reference dev patches · `9fd969f` dev-server
file exposure · `0425634` working DB tooling · `1767800` scheduler/email worker · `ae84476` certificate
email · `6e026f4` SEC-06 · `8f4e660` SEC-08 · `38b1649` SEC-09 · `51634f3` SEC-12 · `8d96286` SEC-11 ·
`6d14a29` qpdf · `e2df507` start.bat guard · `d35d1c0` proxy default · `57d7fc4` email docs · `7830263`
OPcache · (this documentation commit follows).

## Assessment
All work that could be done without your credentials is implemented and verified to the extent this
machine allows. Local operation on a **real** database is one ~5-minute, three-command step away and
blocked only on your MySQL root password and admin details. Real email is blocked on a provider and an
approved recipient. Production readiness remains a separate, unverified track (§17).
