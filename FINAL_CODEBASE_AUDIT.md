# Final Codebase Audit — 2026-12-02

Follows `CODEBASE_AUDIT.md` (Phase 1, 2026-11-30) and `HARDENING_PROGRESS.md` (Stages 0–8). This file
records (a) the status of every earlier finding and (b) what this pass found. Security detail is in
`SECURITY_AUDIT.md`, tests in `TESTING_REPORT.md`, cleanup in `FINAL_CLEANUP_REPORT.md`.

## 1. State at the start of this pass (verified, not assumed)
- Branch `php-backend`, clean tree, HEAD `20ded04`; checkpoint tag `checkpoint/pre-final-pass-20261202`.
- Baseline: PHPUnit 68/68, isolated integration 41/41, route inventory 368/368 + 2, composer audit clean,
  vitest 138/138, lint clean. **New** npm advisories: react-router (2 high), cross-spawn (critical, dev).
- App ran on `conference_cms_php_test` (826 users, 1,157 conferences, 1,201 queued synthetic emails).
  `conference_cms_php_verify` existed (provisioned earlier). `conference_cms_local` did not exist and neither
  app principal may create databases.
- Apache stopped; MySQL80 running; monitor task active.

## 2. New findings in this pass

| ID | Sev | Area | Finding | Evidence | Resolution |
|---|---|---|---|---|---|
| F-01 | High | Security | Vite dev server (behind Apache) served every project file incl. private uploads, logs, schema dump, source | `curl` 200 for `/backend-php/storage-files/private/…pdf`, `/backend-php/storage/logs/laravel.log`, `/current_schema.sql` | Fixed `9fd969f`; startup regression check |
| F-02 | High | Dependencies | react-router 7.18.4 advisories (shipped) | `npm audit` | Fixed `00b7b27` |
| F-03 | High | Function | PDF submission uploads always failed on the local stack: qpdf not on the API's PATH | `DocumentMetadata::pdf` requires qpdf; `which qpdf` empty | Fixed `6d14a29`; metadata strip verified |
| F-04 | High | Operations | No scheduler and no email worker on the local stack: scheduled announcements, review reminders, schedule-change mail, session cleanup and queued mail (incl. password reset) never ran | `start-cms` started only PHP + Vite | Fixed `1767800` (only on the pinned working DB; worker opt-in) |
| F-05 | High | Data | No path to a clean working database; app ran on synthetic data | §1 | Tooling `0425634`; **provisioning blocked on the MySQL admin password** |
| F-06 | Medium | Email | `certificate_available` emails showed raw `{{certificate_type}}`/`{{certificate_number}}` (also in Node) | all 49 such rows in the test DB lacked both keys | Fixed `ae84476`; renderer now logs unresolved placeholder names |
| F-07 | Medium | Performance | ~420 ms floor per API request (built-in server without OPcache) | timings in `TESTING_REPORT.md` §3 | Fixed `7830263` (5–6× faster) |
| F-08 | Medium | Config | Hand-started `npm run dev` proxied `/api` to the Node reference (:4000) | `vite.config.ts` default | Fixed `d35d1c0` |
| F-09 | Medium | Operations | `start.bat` silently starts the Node reference against `server/.env` | file content | Confirmation prompt `e2df507` |
| F-10 | Low | Test isolation | Integration server shared the real app's rate-limit file | 429 during runs | Fixed `0425634` |
| F-11 | Low | Data | Startup accepted inconsistent `DB_NAME`/`DB_DATABASE` aliases and any DB name | `start-cms` | Alias check + database pin `0425634` |

## 3. Status of the 2026-11-30 findings

| ID | Status |
|---|---|
| EML-01, SEC-01, SEC-02, INT-01, SEC-04, SEC-03, EML-02, EML-04, DEP-01, QA-02, SEC-07 | Fixed in Stages 1–6 (re-verified this pass) |
| SEC-06, SEC-08, SEC-09, SEC-11, SEC-12 | **Fixed this pass** (`6e026f4`, `8f4e660`, `38b1649`, `8d96286`, `51634f3`) |
| EML-03 (console mode marks rows sent) | Mitigated: the worker never runs on test DBs and refuses to run in console mode on the working DB |
| DB-01 (601 conferences without settings) | Not a code defect: the only creation path (`AdminConferenceLifecycle`) inserts `conference_settings` in the same transaction; settings writers upsert. The gaps came from fixture seeders; the working DB starts clean. |
| DB-02 (saturated test DB) | Resolved for daily use by `conference_cms_local`; the test DB is kept unchanged as required |
| DB-03 (stale `@app_reason`, Node) | Node-only; PHP resets it per transaction. Open upstream. |
| DB-04 (`session_chairs` overlap trigger INSERT-only) | Unchanged: schema changes are out of scope without a reviewed migration; recorded as a product question |
| DEP-02 (Node-oriented configs) | Partly: local runtime is PHP-only; `vercel.json`/`render.yaml` still Node by design until cutover (`DEPLOYMENT_GUIDE.md`) |
| QA-01 (no CI) | CI workflow exists (`2bf3570`, not pushed) |
| MNT-01 (dense one-line PHP) | Not refactored: large speculative churn across migrated modules without behaviour benefit; recommended as gradual work |
| MNT-02 (unused Laravel scaffolding config) | Kept: harmless, framework expects the files |
| PERF-01 (large chunks) | Unchanged; the large chunks are lazy-loaded feature code |
| SEC-10, SEC-13 | Accepted (Node reference only) |

## 4. Reviewed and found sound (no change)
- Every route definition is guarded or intentionally public (static sweep of 364 definitions + manual
  review of the public file-serving ones).
- Sign-in shows the server's specific message and refusal codes (not a blanket "incorrect password").
- Conference creation initializes settings atomically.
- Email architecture: atomic claims, bounded retries, failure classification, safety guards.
- Public pages render on desktop and mobile without console errors or horizontal overflow.

## 5. Not audited in depth
Line-by-line review of all ~20k lines of migrated module services; every handler's object-level checks
(sampled); frontend page-by-page UX beyond the public pages; payment flows beyond the existing contract
results (payments here are manual receipts/QR, no card gateway).
