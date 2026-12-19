# Final engineering review (2026-12-19)

Branch `conference-features` (local only; ahead of `php-backend` fa80de4 by the 26 feature commits plus this review's 3). Feature
development is **frozen**: this review fixed defects only; the next stage is FINAL_CONFERENCE_FEATURES_TEST_PLAN.md.

**This is not a production-readiness statement.** The heavy verification (type check, lint, unit tests, production
build, fresh images, scans, Redis integration, migration rehearsal, backup/PITR, three browser engines, visual, PDF,
phone camera, lifecycle, contract and branch integration) has **not** been run. During the whole review the computer
had 1.2–2.4 GB free memory (4 GB needed), so only light checks were run (section 14).

Severity scale: **Critical** (data loss, security breach, release impossible), **High** (blocks release or a core
workflow), **Medium** (a real defect with limited reach, or an operational risk), **Low** (minor defect or hardening),
**Informational** (by design / worth knowing).

## 1. Executive summary

- The new modules (QR attendance, certificate verification, live Q&A and polls) were reviewed line by line on the
  backend, and the riskiest frontend parts (live polling hook, camera scanner, moderation/poll forms). Access control,
  conference/session scoping, duplicate prevention, hidden poll results and privacy rules hold as designed.
- **3 defects found and fixed** (1 Medium, 2 Low), committed in bb73eff. **No Critical or High code defect found.**
- Database target structure independently recomputed from `database-schema/current_schema.sql`: **79 tables, 862
  columns, 79 PK, 164 FK, 71 UNIQUE, 103 CHECK, 318 indexes (79 + 71 + 168), 24 triggers**. These equal the
  previously reported figures. All 7 MANIFEST checksums match the change files.
- No secret pattern found in tracked files or anywhere in the Git history (all branches); only placeholders in
  templates.
- The release is **blocked** by verification that has not run yet (memory), not by a known code defect. The remaining
  operational risk worth noting is that the live monitoring stack is stopped (finding O-1).

## 2. Current architecture (as operated)

Docker Compose project `cms-live` on Windows (Docker Desktop/WSL 2): nginx gateway (127.0.0.1/::1:8080 only) →
2 PHP-FPM replicas (`conference-cms:local` 4f067f48b594, OPcache) → MySQL 8.0 (binlog ROW, 14 days) + Redis 7 (shared
rate limits, LiveCache) + S3-compatible object storage (versitygw) + e-mail worker + scheduler. Internal networks are
`internal: true`. The Docker socket is reached only through a read-only socket proxy. Prometheus, Grafana and the
exporters exist as a profile (currently stopped, see O-1). The PHP backend (`backend-php/`, a custom HTTP pipeline on
Laravel 12) is the operational API. `server/` (Node) is kept only as the contract reference. `AGENTS.md` still
describes Node as active (finding T-1).

Real time works by bounded adaptive polling (`src/lib/useLivePoll.ts`: one request at a time, paused when hidden, back-off,
stop on 401/403/404). There are no WebSockets and no extra infrastructure. Nothing in this review justifies Kubernetes,
queues, search engines or microservices.

## 3. Database findings

| # | Severity | Finding |
|---|---|---|
| DB-1 | Informational | Counts above verified from the schema file (not from documentation). They describe the **target**. The operational database has 2 of the 7 tracked changes (12-07, 12-08; read-only status 12-16). The other 5 are pending approval. |
| DB-2 | Informational | MANIFEST order puts `2026-12-16_schema_changes` (tracking table) before the four 12-15 changes, deliberately, so every later change is recorded. Checksums 7/7 OK (CR removed, as the runner does). |
| DB-3 | Informational | `2026-12-15_archive.sql` has no rollback and is not in MANIFEST **by design**: it copies feature data into `conference_feature_archive` before any rollback (DATABASE_MIGRATIONS.md "Rollback"). |
| DB-4 | Informational | MySQL DDL commits implicitly. `scripts/db-changes.sh` detects applied and partial states from the structure, not from a transaction, and the documentation says a failed DDL is not rolled back (DATABASE_MIGRATIONS.md "MySQL DDL is not transactional"). Behaviour under real lock waits is part of plan step 10/13b. |
| DB-5 | Informational | Duplicate prevention is enforced by keys: `conference_attendance` (registration + local day), `session_attendance` (session + user), `session_poll_ballots` (poll + user), `session_question_votes` (question + user). The application only maps 1062 to friendly answers. Votes avoid gap-lock deadlocks (insert first, PK decides). Deadlock/lock-wait retries (`Db::txRetry`) wrap only database-only callbacks (checked: no file, e-mail or HTTP effects inside them). |
| DB-6 | Informational | Every new list query is bounded (LIMIT/page size). The attendee list uses a deferred join (sort/page over ids). Exports are capped at 20,000 rows. The only N+1 is `PollService::forModerator` (≤ 100 polls, one cached results query each), acceptable per session. |
| DB-7 | Informational | Least privilege: `database-schema/app-privileges.txt` is the one definition, read by `deploy/production/cms.sh grants`. `app-privileges-check.sh` PASS (= db-hardening.ps1 keep-list and feature-grants = lab). DELETE stays narrow (24 tables). There is no UPDATE on history, poll options or votes. |
| DB-8 | Pending verification | PITR, backup round trip, migration durations and locking, and the `AudienceQuestions::history` EXPLAIN on 10k rows are in plan steps 10–13b (not run). |

No index was added; none was justified by a new measurement.

## 4. Backend findings

Reviewed: `Live/LiveRoutes`, `Live/PollService`, `Live/SessionLiveSettings` (callbacks), `Audience/AudienceQuestions`,
`Registration/AttendanceTickets`, `Registration/RegistrationAttendanceService`, `Registration/AttendanceAdmin`,
certificate routes and rate limits, `Db::txRetry`, `RateLimit`, `RateLimitStore`, `LiveCache` error paths,
`Email/EmailSafety`, `Storage::assertSafeKey`. The rest of the 24k-line backend (auth, submissions, reviews, schedule,
reports and others) was **not re-reviewed line by line**. For it this review relies on the earlier audits (SECURITY_AUDIT.md,
FINAL_SECURITY_REPORT.md), the 368-route contract inventory and PHPUnit, plus the repository-wide sweeps in section 6.

| # | Severity | Finding | Status |
|---|---|---|---|
| B-1 | Low | `AttendanceAdmin` (attendees, session attendance, corrections lists): `?page=99999999999999999999` made `OFFSET` the float `2.3058430092137E+20` → SQL syntax error → HTTP 500. Not injectable (always numeric), but a staff-reachable crash. | **Fixed** (page ≤ 100,000); API case added |
| B-2 | Low (pending verification) | The same unbounded `(page-1)*n` pattern exists in older admin-only code (`ActivityLogService`, `AdminUserRoutes`, `AdminAuditLog`, `EmailLogService`, `RegistrationDirectory`, `SuggestionService`). There the value is a bound parameter. Whether MySQL rejects the float there was not tested, so nothing was changed (no speculative edits). | **Resolved, not a defect** (addendum A-1): the route validator refuses pages above 2^53−1, so the offset stays an int; regression tests added |
| B-3 | Low | `AudienceQuestions::moderate` reads the question outside its transaction. Two moderators acting at once give a last-writer-wins status and an audit `old_values` that may be stale. Highlight, polls and tickets lock correctly. | Open (accepted) |
| B-4 | Informational | A *retired* token from another conference is answered "replaced" (410) before the conference comparison. It reveals only that a 48-character random token once existed, and only to signed-in staff. | Accepted |
| B-5 | Informational | Attendance summary cache (15 s): corrections clear today's key only, so another day's summary can be up to 15 s old. | Accepted |
| B-6 | Informational | Desk check-in accepts an optional `date` (unchanged pre-existing contract). It is audited and staff-only. | Unchanged |
| B-7 | Informational | Wrong-conference tickets: every check-in, lookup and correction compares `conference_id` before writing. Session chairs are limited to their own session, and a session from another conference is 404. | OK |
| B-8 | Informational | Polls: drafts are 404 to voters. Hidden results are applied after the shared cache (moderators always see totals; the audience and projector only when `live`, or `after_close` once closed). Votes are scoped by conference + poll + option ids. Open/close are serialised (session row / poll row `FOR UPDATE`, vote `FOR SHARE`). | OK |
| B-9 | Informational | Q&A: the shared cache holds approved questions only. The viewer's own pending/hidden questions and votes come from MySQL. The projector never shows names. Moderators see the asker even for anonymous questions (users are told). | OK |
| B-10 | Informational | Public certificate verification: both routes are rate-limited (60 per 10 min per client). The privacy-minimal route sends `no-store` + `noindex`. The PDF route has the public-download limit. | OK |

## 5. Frontend findings

| # | Severity | Finding | Status |
|---|---|---|---|
| F-1 | Medium | `CheckInPanel`: **Stop camera, then Start camera** while the first camera was still starting: both starts counted as active, the second overwrote the controls, and the first stream stayed on with nothing to stop it (camera light on, a privacy and battery issue on the staff device). | **Fixed** (start attempt number; only the latest start keeps its camera; an older start's error is ignored) |
| F-2 | Low | `useLivePoll`: `refresh()` during the first request of a path/query started a second timer chain, so polling ran at double rate for the page's lifetime. Reachable: moderator action right after a sort change (`QaModeratePage`), `AttendanceInsights` `refreshKey` bump while loading. | **Fixed** (the first request counts as a running chain) |
| F-3 | Informational | No hook-level test was added: the project has no React testing library, and adding a dependency for this is not justified. Covered by browser specs (plan 14–16) and manual checks (plan 17). | — |
| F-4 | Informational | Double submissions: every new action button uses `Button loading`, which disables it. Poll, moderation and reissue actions have confirmations. The server's unique keys are the real guard. | OK |
| F-5 | Informational | XSS sinks: the only `dangerouslySetInnerHTML` is the JSON-LD script, serialised with `<`, `>`, `&`, U+2028/9 escaped (`src/lib/jsonLd.ts`). Markdown renders as React elements. | OK |
| F-6 | Pending verification | Responsive layout (360–1920 px), keyboard, contrast and projector readability: plan step 17 (manual). `src/index.css` is restored and identical to HEAD. | Not run |

Colours, branding, page structure and navigation were not changed.

## 6. Security findings

| # | Severity | Finding |
|---|---|---|
| S-1 | Informational | Repository-wide sweeps found no SQL built from request values (the only interpolated `ORDER BY` uses fixed strings), no shell execution, no `unserialize`/`eval` of input (the one `eval` is a fixed Redis Lua script), and no outbound HTTP except the e-mail provider and S3 driver (fixed hosts from configuration, so no SSRF surface). Storage keys reject `..`, absolute paths and backslashes. No log line contains tokens, passwords or cookies. |
| S-2 | Informational | Secrets: tracked env templates hold placeholders only. A pattern scan of the **whole history** (Brevo, AWS, GitHub keys, private keys) found nothing. The earlier history clean-up is documented in GIT_HISTORY_AUDIT.md. |
| S-3 | Informational | Containers: published ports are bound to 127.0.0.1/::1 only. `no-new-privileges` is set, there are internal networks, and the socket proxy is read-only. Production template: Caddy only on 80/443, other ports reset. |
| S-4 | Low | 8 monitoring/support images in the compose files use `:latest`, so builds are not reproducible. Pin versions or digests before public deployment. **Resolved** (addendum A-2). |
| S-5 | Informational | Redis outage: rate limits fall back to per-replica APCu counting (an effective limit × number of replicas), logged as an error. LiveCache falls back to MySQL. Both are by design. Plan step 9 verifies this. |
| S-6 | — | Automated scans passing would not prove the system secure. Dependency audit and Trivy (plan step 8) have not been run in this review. |

## 7. Performance findings

No new bottleneck found by inspection. Measured evidence is unchanged and reused: 250 concurrent users 7/7, 0 deadlocks
(12-15), EXPLAIN ANALYZE at 1k/10k (12-15). The review found one inefficiency (F-2, double polling) and fixed it.
Live views are one JSON request per refresh, with 2 s shared caching of the approved questions and poll totals.
No new measurement was made.

## 8. Email system findings

`EmailSafety::assertDeliverable` runs before every non-console transport. Databases named `*test*`, `*verify*` or
`*restore*` can never deliver externally. Outside production only `EMAIL_ALLOWED_RECIPIENTS` can receive, and reserved
domains are refused. Every refusal is *permanent*, so it is not retried. PHPUnit forces `EMAIL_MODE=console` and blanks
the provider keys. The daily quota defaults to 300. Final failures redact template data. **No e-mail was sent and none
was resent.** Brevo IP authorisation and the public sender domain are deployment items (section 19).

## 9. Docker and DevOps findings

| # | Severity | Finding |
|---|---|---|
| O-1 | Medium | The operational copy's monitoring profile (Prometheus, Grafana, exporters) has been **stopped for 13 days**. Alert rules (15, promtool OK) therefore do not fire on the operational CMS. The application itself is healthy (`/api/health` ok). Decision for the owner: start the profile when memory allows, or accept it until hosting. **Re-examined** (addendum A-4): stopped by design (on demand, Restart CMS stops it), not a failure; a 528 MB `alerts` profile prepared. |
| O-2 | Informational | Existing `:candidate` images (ffac9c868e81 / ec627d28a1fa) predate all 12-15…12-19 commits and must not be reused. `:local`, `:previous` and `:pre-release-20261211` are kept for rollback. |
| O-3 | Informational | `bash -n` OK for `scripts/db-changes.sh` and `deploy/production/cms.sh`. The new `cms.sh` commands remain **prepared, not verified** (no Linux run). WSL `Ubuntu` exists (stopped) as a possible isolated rehearsal host. |
| O-4 | Informational | CI (`.github/workflows/ci.yml`): frontend lint/types/tests/build, Node reference, PHPUnit + PHP lint + route inventory + advisories, production image start, fixable-vulnerability scan, compose validation. It runs only after a push (not approved yet). |

## 10. Feature verification status

| Feature | Implemented | Verified earlier (reused) | Still to verify |
|---|---|---|---|
| QR attendance (desk, session, revoke/reissue, windows, corrections, dashboard, export) | yes | API suite 198/198 (12-16), concurrency | browsers 14–16, scanner 19, phone 20 |
| Certificate verification (IDs, QR, reissue/history, hash, rate limit, demo band) | yes | API suite, PHPUnit | PDF inspection 18, browsers |
| Live Q&A (pre-moderation, highlight, open/close, history, export) | yes | API suite, contract 15/15 | browsers, visual |
| Polls (single/multiple, vote change, visibility, projector) | yes | API suite, 250-user test | browsers, Redis 9, visual |
| Schema-change management | yes | runner 18/18, round trips | rehearsal on backup copy 10/13b |

## 11. Defects discovered

B-1, F-1 and F-2 (fixed); B-2 and B-3 (open, Low); O-1 (operational, Medium); S-4 (Low); T-1 (Low).

## 12. Defects fixed

| Defect | Fix | Verification |
|---|---|---|
| B-1 page overflow → 500 | `AttendanceAdmin::page()` caps at 100,000 | `php -l`; PHPUnit 101/101; new API case (runs in plan step 12) |
| F-1 camera left on | `startRef` attempt number in `CheckInPanel` | pending tsc/lint/Vitest/browser (plan 2–4, 14–16) |
| F-2 double polling | `running = true` before the first request in `useLivePoll` | pending tsc/lint/Vitest (plan 2–4) |

## 13. Changes made (all local, nothing pushed or merged)

| Commit | Files | Why |
|---|---|---|
| e6a6e7c | CONFERENCE_FEATURES_PROGRESS.md | checkpoint 9: state recovered (11th commit 5ee11fe), memory blocker |
| bb73eff | `backend-php/app/Modules/Registration/AttendanceAdmin.php`, `src/lib/useLivePoll.ts`, `src/components/attendance/CheckInPanel.tsx`, `scripts/test-lab/feature-api.mjs` | B-1, F-2, F-1 and a regression case for B-1 |
| (docs commit) | this file, FINAL_CONFERENCE_FEATURES_TEST_PLAN.md (changed files, 199 API checks, reused 12-19 evidence), CONFERENCE_FEATURES_PROGRESS.md (checkpoint 10–11) | record |

Not changed: the owner's `PRODUCTION_READINESS_PROGRESS.md`, `docs/university-submission/` (no university document
needed a change for three small fixes; no Word/PDF rebuild), `AGENTS.md`, the operational database, containers and
images.

## 14. Tests actually executed (2026-12-19)

| Test | Result |
|---|---|
| PHPUnit (`backend-php`, after the fixes) | **101/101 passed**, 381 assertions |
| `scripts/test-lab/app-privileges-check.sh` | **PASS** (3/3 checks) |
| MANIFEST checksum recomputation | **7/7 OK** |
| Schema object counts from `current_schema.sql` | equal to targets (section 1) |
| `bash -n` db-changes.sh, cms.sh | OK |
| `php -l AttendanceAdmin.php`; `node --check feature-api.mjs` | OK |
| Secret pattern scan: tracked files; full history | none found |
| Operational health (read-only `GET /api/health`) | ok (database ok, storage s3) |
| Reproduction of B-1's OFFSET arithmetic (`php -r`) | `OFFSET 2.3058430092137E+20` confirmed |

Total executed: 101 automated tests + 8 static or consistency checks. Failed: 0.

## 15. Tests deferred (not executed)

Every step of FINAL_CONFERENCE_FEATURES_TEST_PLAN.md except 6 and the light part of 11: 2 tsc, 3 ESLint, 4 Vitest,
5 production build, 7 candidate images, 8 composer/npm audit + Trivy, 9 Redis integration, 10 rehearsal on a backup
copy, 11 feature grants on the test copy, 12 backup/restore (199 API checks), 13 PITR, 13b runner on the test copy,
14 Chromium, 15 Firefox, 16 WebKit, 17 responsive/visual, 18 PDF, 19 simulated scanner, 20 physical phone camera
(owner), 21 lifecycle + contract, 22 isolated branch integration, Linux `cms.sh` rehearsal.

## 16. Remaining risks

1. Two fixes are not compiled yet (F-1, F-2). A type or lint error would surface in plan step 2/3.
2. Large parts of the older backend were not re-read in this review (section 4). Assurance rests on earlier audits and tests.
3. The operational CMS runs on a 16 GB development computer that is usually short of memory. It is not a hosting platform.
4. Monitoring is not running on the operational copy (O-1).
5. Certificates carry the local demonstration band until a public HTTPS `APP_URL` exists. Real certificates must not
   be issued before that.
6. The Linux operations scripts have never been executed on Linux.

## 17. Required approvals (none was requested or used in this review)

1. Push `conference-features`. Merge into `php-backend` (later `main`).
2. A fresh operational backup and its isolated restore check.
3. Each of the five schema changes on the operational database (one approval each, in MANIFEST order:
   `2026-12-16_schema_changes`, `2026-12-15_attendance`, `2026-12-15_certificates`, `2026-12-15_live_qa_polls`,
   `2026-12-15_feature_indexes`).
4. `scripts\db-hardening.ps1 -Live feature-grants -Apply`.
5. The live application update with the verified candidate image.
6. Starting the monitoring profile on the operational copy (O-1), if wanted.
7. Public deployment (server, domain, DNS, Brevo domain), and setting `APP_URL` to the public HTTPS address.

## 18. Release acceptance criteria

All of these must be true. None is true yet except where marked.

- Plan steps 2–5: 0 type errors, 0 lint errors/warnings, all unit tests pass, the build succeeds.
- Step 6: PHPUnit all pass — **met (101/101, 12-19)**.
- Step 7: fresh images built from the final commit, ids recorded. Step 8: 0 advisories, 0 fixable HIGH/CRITICAL.
- Step 9: every Redis line PASS, including Redis down and recovery.
- Steps 10–13b: rows preserved, schema equals the target, rollback byte-identical, PITR checksums equal, runner verify OK.
- Step 12: 199/199 API checks. Step 21: contract identical except the known certificate-PDF layout difference.
- Steps 14–16: every relevant spec passes on Chromium, Firefox and WebKit (engine limits documented, not hidden).
- Steps 17–18: no visual regression; the PDF checklist 7/7. Step 20: the phone test performed and recorded by the owner.
- Step 22: the combined `php-backend` + `conference-features` state builds and passes, with nothing merged in the real branches.
- Written approvals for every item in section 17.

## 19. Public hosting requirements

A Linux server (≥ 4 GB RAM recommended for this stack), a domain with HTTPS (Caddy in
`deploy/production/compose.production.yaml`), a verified Brevo sender domain (and webhook), `APP_URL` set to that
HTTPS address before real certificates are issued, durable object storage, off-site backups with one restore test
there, monitoring with the restricted exporter/Grafana accounts (required by the production compose), pinned image
versions (S-4), and the Linux `cms.sh` rehearsal (O-3). Costs and steps: DEPLOYMENT_GUIDE.md, FINAL_HANDOVER.md §3–5.
Nothing was purchased, configured or deployed.

## 20. Exact next commands (when ≥ 4 GB is free)

```bash
# memory guard (repeat before every heavy step)
free=$(powershell -NoProfile -c "[int]((Get-CimInstance Win32_OperatingSystem).FreePhysicalMemory/1024)"); echo "free MB: $free"
npx tsc -b                      # plan step 2
npm run lint                    # step 3
npm test                        # step 4
npm run build                   # step 5
# then FINAL_CONFERENCE_FEATURES_TEST_PLAN.md steps 7 → 22 in order, one at a time (step 6 done 12-19).
```

### Team collaboration (Phase 11)

TEAM_SETUP.md and CONTRIBUTING.md are correct for `php-backend`: clone, `git switch php-backend`, independent lab
database from `database-schema/current_schema.sql` (it already holds all 79 target tables), synthetic `@example.com`
accounts, `lab.sh` tests, feature branches and pull requests. `conference-features` is local, so team members see the
new features only after the approved push and merge. **T-1 (Low):** `AGENTS.md` still names the Node API as the active
backend and the PHP port as incomplete. It is the owner's instruction file and was not edited. Update it when you
decide, so new team members and agents are not misled. **Resolved** at the owner's request (addendum A-3).

## Addendum (2026-12-19, later): remaining findings resolved

Requested by the owner before the final test stage. Memory 2.1–2.4 GB free throughout: light work only. No live
container, database, grant or e-mail was touched. Nothing was pushed or merged.

| # | Finding | Result |
|---|---|---|
| A-1 | B-2 pagination in older admin pages | **Not a defect.** All six older paged lists (activity log, admin users, admin audit log, e-mail log, registration directory, suggestions) take `page` through `Z::coerceNumber()->int()->min(1)` (or `JsNumber` plus an overflow guard). Tested: `9007199254740992` and `99999999999999999999` are refused (400), and the largest accepted page (2^53−1) gives an int offset for every page size (at most 4.5×10^17 with their page sizes of 20–50, far below `PHP_INT_MAX` 9.2×10^18), bound as an int. `AttendanceAdmin` was the only list that parsed `page` itself (fixed in bb73eff). The only other request-supplied `limit` (public announcements) accepts finite whole numbers only and caps them at 20. Regression: `backend-php/tests/Unit/PaginationBoundsTest.php` (3 tests, 22 assertions: validator bounds, int offsets for each list's real page size read by reflection, the AttendanceAdmin cap). |
| A-2 | S-4 `:latest` images | **Pinned** to the exact local builds: 7 in `deploy/scalable/compose.yaml`, storage in `deploy/production/compose.production.yaml`, Trivy in CI and the test plan. 8 of 9 version tags were checked against the registry (same digest); the socket proxy has no version tag for its build (digest only). The registry's `:latest` had already moved for 3 of them. Live is unchanged: the operational copy's service set still resolves to the images it runs now (storage stays `:latest` in compose.yaml until the approved release; reason and step in MONITORING_AND_ALERTING.md §7). |
| A-3 | T-1 `AGENTS.md` | Rewritten facts: PHP backend active (368/368 parity), Node `server/` as the contract reference, Docker architecture, PHP repository map, PHP equivalents for every rule (`Db::tx`, `Timezone.php`, `Routes.php`, `Kernel.php`, `RateLimit`, scheduler and worker containers, `TickRoutes.php`), `db-changes.sh`, lab and PHPUnit commands. **Every existing instruction is kept.** The migration guardrails remain in force for their test database. The rule "never push the migration branch" now reads "never push a branch without the owner's explicit approval" (php-backend was published with approval). Every path and command named was checked to exist. |
| A-4 | O-1 monitoring stopped | **Cause:** on-demand by design. On 2026-12-06 13:42:04 all seven started and stopped 14 s later, cleanly (exit 0/143/137, not OOM): `Restart CMS` stops the profile. Not restarted since because of memory (~1 GB). **Prepared:** profile `alerts` = every collector + Prometheus, no Grafana (limit sum 528 MB instead of 848 MB; each collector feeds at least one of the 15 rules). Not started anywhere (approval and memory). |
| A-5 | **New, Medium (fixed):** on the server nothing set `METRICS_LOG` | With monitoring started by hand, the four web alerts (ServerErrors, SlowResponses, their High variants, LiveFeatureServerErrors) would never fire. Setting it by hand without the exporter running stops the gateway. **Fix:** `cms.sh monitor alerts|full|off|status` does both steps in the safe order. `off` removes the containers so `cms.sh health` stays correct. `production.env.example` documents it. |
| A-6 | **New, Medium (fixed):** empty Grafana admin password on the server | `production.env.example` had `GRAFANA_PASSWORD=` and `cms.sh secrets` did not fill it (Windows does), so Grafana would have kept its default admin password (loopback only, but still). **Fix:** `cms.sh secrets` fills it, and `cms.sh monitor full` refuses an empty one. |

Verification (all light): PHPUnit **104/104** (403 assertions); `php -l`; `bash -n` cms.sh; the alert-list parser tested
on firing, pending and empty answers; `wget` present in the pinned Prometheus image (`--network none`); `docker compose
config` valid for the test copy, the operational set, production and both monitoring profiles (placeholder env file,
deleted afterwards). Not verified: `cms.sh monitor` on Linux and the `alerts` profile running (test plan step 18b and
the Linux checks).

Open findings after this addendum: B-3 (Low, accepted), B-4…B-6 (Informational), O-1/A-4 (owner's decision: monitoring
on the operational copy), and the verification of the whole test plan. **Development is frozen** pending the final test
stage.
