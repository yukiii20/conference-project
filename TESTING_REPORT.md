# Testing Report — 2026-12-02

All results below were produced on this machine on 2026-12-02 against the commits listed in
`FINAL_PROJECT_REPORT.md` (final run at `7830263`). Nothing listed as "not run" is counted as passed.

## 1. Executed suites

| Suite | Command (from) | Tests | Passed | Failed | Skipped | Duration |
|---|---|---|---|---|---|---|
| PHP syntax | `php -l` over app, bootstrap, config, routes, scripts, tests (`backend-php`) | 294 files | 294 | 0 | 0 | 16 s |
| PHPUnit (unit + feature, no DB) | `php vendor/bin/phpunit` (`backend-php`) | 80 (272 assertions) | 80 | 0 | 0 | 8 s |
| DB integration on isolated DB | `php scripts/verify-db/run-integration.php` (`backend-php`) against `conference_cms_php_verify` | 63 | 63 | 0 | 0 | 9 s |
| Route inventory | `php scripts/check-route-inventory.php` | 368 canonical + 2 PHP-only | 370 | 0 | — | <1 s |
| Composer | `composer validate`, `composer audit` | — | valid; 0 advisories | — | — | — |
| Frontend lint | `npm run lint` (root) | — | exit 0 | — | — | — |
| Frontend unit | `npx vitest run` (root) | 144 in 22 files | 144 | 0 | 0 | 0.8 s |
| Frontend types + build | `npx tsc -b`, `npm run build` | — | clean; built | — | — | ~6 s |
| npm audit | root / `server` | — | 0 / 2 moderate (accepted, see SECURITY_AUDIT) | — | — | — |
| Node reference static | `server`: `tsc --noEmit`, eslint, build | — | clean | — | — | — |
| Headless browser smoke | Playwright Chromium, `/`, `/login`, `/signup`, `/forgot-password`, `/verify-email`, `/privacy`, 404 page; desktop 1366×900 and mobile 390×844 | 14 page loads | 14 (HTTP 200, h1 rendered, no horizontal overflow, 0 console errors) | 0 | — | ~30 s |
| Live stack checks (`start-cms`) | health + DB, frontend, Vite→API proxy, dev-server file refusal, 3 approved origins accepted, unlisted origin 403, qpdf located | 8 checks | 8 | 0 | — | ~6 s |
| Background-jobs harness | scratch harness against `conference_cms_php_verify` (start, idempotent sync, restart after kill, disable, stop, orphans) | 7 checks | 7 | 0 | — | ~20 s |
| Dev-server exposure probes | 13 sensitive paths incl. encoded and dot-segment variants | 13 | 13 (403) | 0 | — | — |
| Backup rehearsal | `backup.ps1` copy pointed at `conference_cms_php_verify` | dump (71 tables, 14 triggers), manifest, option file removed | pass | — | — | ~3 s |

### Integration suite sections (63 checks)
1. Password-reset token race (4) — two concurrent processes, exactly one wins.
2. Email verification (16).
3. Conference isolation (3).
4. Email worker, guards and classification against the loopback SMTP sink (8).
5. HTTP through the approved origins (10).
6. **New:** Super Admin provisioning and recovery (19) — weak and >72-byte passwords refused, nothing
   written on refusal, account created verified with bcrypt, exactly `admin`+`super_admin`, audited without
   the password, second Super Admin needs `--additional`, existing address not overwritten, admin sign-in
   over HTTP, session reports `isSuperAdmin`, recovery refuses non-admins, clears lockout, revokes sessions,
   old password refused/new accepted, artisan refuses missing or mismatched `--database`.
7. **New:** email content completeness (3) — certificate email carries type and number; rendered with no
   unresolved placeholder.

### Failures found and fixed during this pass
| Failure | Cause | Fix | Rerun |
|---|---|---|---|
| Section 6 aborted, suite hung | missing `use` import; orphaned test server held the output pipe | import added; shutdown handler always stops the test server | 60/60 |
| 429 on admin sign-in in section 6 | integration server shared the real app's rate-limit file in the system temp dir | private temp dir for the test server (limits still on) | 60/60 |
| Section 7 (mutation check) | certificate emails lacked type/number (product bug) | `ae84476` | 63/63 (fails 61/63 with the fix reverted) |
| Restart failed once | OPcache detection used double quotes in a native argument (PowerShell 5.1) | quoting fixed before commit | start-cms all checks OK |

## 2. Not run, and why

| Suite | Reason | What is needed |
|---|---|---|
| Contract suite (Node vs PHP, `tests/contract`) | Needs both backends on an isolated DB with fresh fixtures; the Node reference is wired to `conference_cms_test`, which must not be used. Last full reconciliation (368/368) is recorded in `MIGRATION_PROGRESS.md` / `FINAL_MIGRATION_REPORT.md` (2026-11-30). | A provisioned isolated DB for both backends; then `node backend-php/tests/contract/run.mjs` per `DEPLOY_PHP.md`. |
| Original Playwright e2e suite (118 tests) | Writes fixtures; its seeder hard-codes `conference_cms_test`; the shared `e2e-conf` fixture in the migration DB is not idempotent (see `PHP_PRODUCTION_READINESS_BACKLOG.md`). Last run recorded 2026-11-30. | A resettable isolated fixture DB. |
| Node test suite (`server/npm test`) | Hard-wired to `conference_cms_test` (forbidden). | — |
| Authenticated browser workflows (Super Admin, convenor, author, reviewer, audience) on the **working** DB | `conference_cms_local` does not exist yet (needs the MySQL admin password). Creating test records there also needs your approval. | After provisioning: sign in as the Super Admin and create one real conference (checklist in `FINAL_PROJECT_REPORT.md` §8). |
| Real SMTP delivery | No provider, credentials or approved recipient. | `EMAIL_SYSTEM_SETUP.md` §8.2. |
| XAMPP Apache path (http://localhost) after this pass's changes | Apache was stopped all session; starting it is your action. All changes are in the processes behind Apache, and the monitor was reloaded. | Start Apache in XAMPP, then `status-cms.bat`. |
| Monitor supervision of background jobs while Apache runs | Runs only with Apache up and the working DB pinned. The same functions passed the harness. | After the switch: start Apache, check `status-cms.bat` shows `scheduler RUNNING`. |
| Docker image build | Docker is not installed. | `docker build backend-php` on a machine with Docker. |
| k6 load test | Needs a production-like deployment. | `load/README.md`. |
| `deploy/backup.sh` execution | No Linux host. | Run on the deployment host. |
| Windows reboot / MySQL cold start | Not authorized. | Optional manual test. |

## 3. Performance measurements (local stack, migration test DB, 5 requests each after warm-up)

| Request | Before (no OPcache) | After (`7830263`) |
|---|---|---|
| `GET /api/health` | 425 ms | 67 ms |
| `GET /api/conferences/public-stats` | 451 ms | 93 ms |
| `GET /api/platform-settings` | 460 ms | 94 ms |
| `GET /api/conferences/public` (327 KB) | 496 ms | ~160 ms |
| Health email counts (SQL only) | 1.01 ms (full index scan) | 0.77 ms (ref/range) |

Largest frontend chunks (minified, pre-gzip): CheckInPanel 484 kB (ZXing), ChartPrimitives 388 kB
(Recharts), entry 352 kB, ConvenorPage 284 kB — all lazy-loaded except the entry; unchanged.
