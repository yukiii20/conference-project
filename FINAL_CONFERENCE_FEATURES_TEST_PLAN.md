# Final test plan: conference features (one organised verification stage)

Prepared 2026-12-16. **Nothing in this plan has been run yet** unless the "already verified" table says so. Run the
steps in order, one at a time (heavy steps never in parallel). Record every result in CONFERENCE_FEATURES_PROGRESS.md
(command, result, time) and commit after each group. A failure stops the plan at that step: investigate and fix,
then rerun only the failed step and the steps that depend on it. Do not weaken assertions or raise timeouts to pass.

Fixed limits for the whole stage: low-memory guard on (below); Playwright `--workers=1`; at most **250** simulated
users; no 500-user run; synthetic data only (`@example.com`); never the operational database except the read-only
`status` and the approved release; port 3306 (Windows MySQL), XAMPP and SewaSathi are never touched; no e-mail
leaves the computer (console / catcher modes only).

## Already verified (reuse; do not repeat unless the code they cover changes)

| Evidence | Result | Date |
|---|---|---|
| Feature API, security, concurrency, demonstration suite (exact live privileges) | 198/198 | 12-16 |
| Node/PHP contract, 15 changed-module scenarios | 15/15 identical | 12-16 |
| PHPUnit | 101/101 | 12-16 |
| Migration round trip (5 changes), manifest round trip, runner test, privilege-definition check | PASS, PASS, 18/18, PASS | 12-16 |
| Data-preserving rollback | 14/14 | 12-16 |
| 250 concurrent users (lab php -S) | 7/7 checks, 0 deadlocks | 12-15 |
| EXPLAIN ANALYZE at 1k/10k participants | recorded (DATABASE report §3) | 12-15 |
| nginx id-free metric labels; promtool | 14/14 paths; 15 rules OK | 12-16 |
| Read-only schema status of the operational database | 2 of 7 | 12-16 |
| PHPUnit (after the 12-19 review fixes) | 101/101, 381 assertions | 12-19 |
| PHPUnit with `PaginationBoundsTest` (pagination regression, 3 tests) | 104/104, 403 assertions | 12-19 (later) |
| Pinned images: tag → digest checked on the registry; every pinned reference present locally; `docker compose config` (test copy, operational set, production, both monitoring profiles) | 8/9 tags = digest (socket proxy: digest only); 9/9 local; valid; operational set unchanged | 12-19 |
| `bash -n` cms.sh after `monitor`; alert-list parsing (firing, pending, none) | OK | 12-19 |
| Privilege-definition check (`app-privileges-check.sh`) | PASS | 12-19 |
| MANIFEST checksums recomputed; target schema counts recomputed from `current_schema.sql` | 7/7 OK; 79 / 862 / 164 FK / 103 CHECK / 318 indexes / 24 triggers | 12-19 |
| `bash -n` scripts/db-changes.sh, deploy/production/cms.sh | OK | 12-19 |

Code changed after some of that evidence (12-16 evening): `src/lib/useLivePoll.ts`, `CheckInPanel.tsx`, `QaTab.tsx`,
`QaModeratePage.tsx`, `LiveRoutes.php` (comment only), `deploy/production/*`, `scripts/db-changes.sh`,
`playwright.config.ts`, `e2e/conferenceFeatures.spec.ts`, `scripts/test-lab/lab.sh`. Steps 2–5 and 14–17 cover them.

Changed again by the final engineering review (12-19, FINAL_ENGINEERING_REVIEW.md §13): `AttendanceAdmin.php`
(page cap), `src/lib/useLivePoll.ts` (one timer chain), `CheckInPanel.tsx` (latest camera start only),
`scripts/test-lab/feature-api.mjs` (+1 case). Steps 2–5, 7 (new image), 12 (199 API checks) and 14–17 cover them.
Then (12-19, remaining findings): `deploy/scalable/compose.yaml` (7 pinned images, profile `alerts`),
`deploy/production/compose.production.yaml` (storage pin), `deploy/production/cms.sh` (`monitor`, GRAFANA_PASSWORD in
`secrets`), `production.env.example`, `.github/workflows/ci.yml` (Trivy pin), `backend-php/tests/Unit/PaginationBoundsTest.php`,
`AGENTS.md`. Steps 6 (done, 104/104), 7–8, 18b and the Linux checks cover them.
Then (12-20, FINAL_DATABASE_ENGINEERING_REPORT.md §4): `backend-php/app/Modules/Auth/AuthService.php` and
`Invitations/InvitationService.php` (DBE-1 atomic failed-login counter), `Registration/RegistrationAttendanceService.php`
(DBE-2 ticket-code lookup without `UPPER()`), new `backend-php/tests/Unit/FailedLoginCounterTest.php` (4 tests),
`scripts/test-lab/scale-bench.sh` (queries 16–19), new `scripts/test-lab/scale-seed-d.sql`, new (not loaded)
`deploy/scalable/monitoring/alert-rules-database.proposed.yml`. Only `php -l` / `bash -n` / YAML parsing ran (0.64–0.94 GB
free). Steps 6 (now **108** expected), 7, 12, 21, 18c and 24–27 cover them.

Then (12-20, code review coverage audit, CODE_REVIEW_COVERAGE.md): fixes CR-1…CR-24 in 28 backend files and
`src/lib/authContext.tsx`, `src/lib/docxLinks.ts` (new), `src/components/FileViewerModal.tsx`, `src/components/ImageUpload.tsx`,
`src/pages/SessionTimerPage.tsx`; new tests `OwnAvatarGuardTest`, `RasterImagePixelLimitTest`, `src/lib/docxLinks.test.ts`,
`src/lib/forgetSavedTickets.test.ts`. Only `php -l` ran. Steps 2–4 (tsc/lint/Vitest incl. 2 new test files), 6 (111),
7, 12, 14–16, 21 cover them. **Manual additions to step 17:** (a) preview a DOCX whose hyperlink is `javascript:alert(1)` in
the convenor submission viewer: the link must not run (CR-21); (b) upload a 6000×6000 PNG as a profile photo: 400 "25
megapixels" (CR-8); (c) as an admin in View as, try to change a conference logo: 403 (CR-24); (d) sign out on the ticket
page and reopen it offline: no ticket shown (CR-22). **Step 21 note:** contract scenario 100's first step may differ from
Node by design (CR-18, PARITY_REPORT.md). **Residual review** (not a test): 185 frontend pages/components and the
operations scripts were covered by pattern/safety scans only (CODE_REVIEW_COVERAGE.md "Residual").

**Run of 2026-12-20/21** (CONFERENCE_FEATURES_PROGRESS.md checkpoint 17, FINAL_RELEASE_READINESS_REPORT.md): steps 2–10, 11a,
12, 13 and 14 PASS (PHPUnit 111/111, Vitest 164/164, API 199/199, Chromium 25/25 spec files incl. responsive and
responsiveDevices); 15 stopped at 6/25 (memory). Lab notes: the seed conference is dated CURDATE()..+3, so run
`lab.sh reseed` on a new day; host PHPUnit needs `php -d extension=pdo_sqlite`; PITR uses the Windows mysqlbinlog.exe.

## Memory guard (before every heavy step)

```bash
free=$(powershell -NoProfile -c "[int]((Get-CimInstance Win32_OperatingSystem).FreePhysicalMemory/1024)"); echo "free MB: $free"
[ "$free" -ge 4000 ] || echo "STOP: under 4 GB free; close browsers/Office (not VS Code, not the live CMS) and retry"
```

Light steps (1, 6, 11, 22) need ≥ 1.2 GB; everything else ≥ 4 GB. Stop the lab MySQL between groups when it is not
needed (`bash scripts/test-lab/lab.sh down`).

## Sequence

| # | Step | Command (repository root, Git Bash unless noted) | Expected | Resources |
|---|---|---|---|---|
| 1 | Memory and disk | guard above; `df -h /c` | ≥ 4 GB RAM free, ≥ 20 GB disk | none |
| 2 | Frontend type check | `npx tsc -b` | 0 errors | ~1 GB, 1–2 min |
| 3 | Frontend lint | `npm run lint` | 0 errors, 0 warnings | ~1 GB |
| 4 | Frontend unit tests | `npm test` | all pass (162 + any new) | ~1 GB |
| 5 | Production frontend build | `npm run build` | build succeeds; `src/index.css` used; no size jump > 10 % per chunk vs. the 12-09 build | ~1.5 GB |
| 6 | PHP regression | `cd backend-php && php vendor/bin/phpunit` | **111/111** (104 + `FailedLoginCounterTest` 4 + `OwnAvatarGuardTest` 1 + `RasterImagePixelLimitTest` 2, added 12-20) | light |
| 7 | Candidate images | `docker build -t conference-cms:candidate .` and `docker build --target gateway -t conference-cms-gateway:candidate .`; record `docker image inspect --format '{{.Id}}'` for both and `git rev-parse HEAD` | both build; ids recorded; `:local` untouched | ~3 GB, 10–20 min |
| 8 | Dependency and image scans | `cd backend-php && composer audit`; `npm audit --omit=dev`; `docker run --rm -v //var/run/docker.sock:/var/run/docker.sock aquasec/trivy:0.77.0@sha256:6c905f47039ccead7e05e9c452b9a880e02d5a410d7eb6b70fa71fd9f7f54a36 image --severity HIGH,CRITICAL --ignore-unfixed conference-cms:candidate` (and the gateway image) | 0 advisories; 0 fixable HIGH/CRITICAL | ~1 GB, network |
| 9 | Redis integration (LiveCache) | `docker network create cms-lc-$$ --internal`; `docker run -d --rm --name lab-redis --network cms-lc-$$ redis:7-alpine`; `docker run --rm --network cms-lc-$$ -e REDIS_HOST=lab-redis -v "$(cygpath -w "$PWD/backend-php/tests/cache"):/var/www/html/tests/cache:ro" --entrypoint php conference-cms:candidate tests/cache/redis-integration.php up` (tests are not in the image: mounted read-only; the image has pcntl and redis), then stop `lab-redis` and run `… redis-integration.php down`; remove the network | every line PASS (miss/hit, expiry, forget, lock released, stampede: 1 of 20 computes; Redis down → computed, no error) | ~300 MB |
| 10 | Rehearsal of the final schema changes on a copy of a live backup | newest verified live backup (do not create a new one for this): `bash scripts/test-lab/feature-rehearsal.sh "<backup>/database.sql.gz"` | existing rows unchanged (row hashes), new tables empty, schema == current_schema.sql, CHECK TABLE all OK, rollback byte-identical, re-apply identical, backup round trip identical; durations recorded | ~1 GB container, network-less |
| 11 | Database permissions | `bash scripts/test-lab/app-privileges-check.sh`; on the test copy after step 13's migration: `powershell -File scripts\db-hardening.ps1 feature-grants -Apply` then `… status` | PASS; UPDATE 73 / DELETE 24; no privilege error in step 14 | light |
| 12 | Backup and restore with the new tables | first fill the lab feature database: `bash scripts/test-lab/feature-env.sh db && bash scripts/test-lab/feature-env.sh api` (do not pipe `api`), `node scripts/test-lab/feature-api.mjs` (**199** expected: 198 + the 12-19 huge-page case), `bash scripts/test-lab/feature-env.sh stop`; then `bash scripts/test-lab/feature-backup.sh` | database and certificate files restored; SHA-256 of every certificate equals `content_sha256` | ~1 GB |
| 13 | Point-in-time recovery drill | `bash scripts/test-lab/feature-pitr.sh` (source: the lab database filled in step 12) | every table's checksum after restore + binlog replay equals the state just before the accident; triggers, FKs, indexes present | 600 MB container |
| 13b | Test copy migrated with the runner | test copy (`cms-scalable`) backup, then 5 × `CMS_CHANGE_APPROVED=<id> bash scripts/db-changes.sh --container <test-copy mysql> <db> apply next --backup <folder>`, `adopt`, `verify` | each "applied … structure verified"; verify OK; durations recorded | test copy running |
| 14 | Chromium browser suite | `LAB_SCHEMA_CHANGES="2026-12-16_schema_changes 2026-12-15_attendance 2026-12-15_certificates 2026-12-15_live_qa_polls 2026-12-15_feature_indexes" bash scripts/test-lab/lab.sh build && … lab.sh e2e` | every spec PASS incl. `conferenceFeatures`, `checkinMethods`, `unsavedChanges`, `responsive` | ~3 GB, ~1 h |
| 15 | Firefox | once: `npx playwright install firefox`; `E2E_BROWSERS=firefox LAB_SCHEMA_CHANGES="…" bash scripts/test-lab/lab.sh e2e` | same as 14 (own progress file `e2e-passed-firefox.txt`) | ~3 GB |
| 16 | WebKit | `npx playwright install webkit`; `E2E_BROWSERS=webkit … lab.sh e2e` | same as 14 | ~3 GB |
| 17 | Responsive and visual inspection | candidate on the test copy; widths 360, 768, 1280 px: My ticket, Check-in desk (3 tabs), Attendance insights, Corrections, Certificates (History, Correct), /verify (3 states), Q&A tab, moderation page, projector at 1920×1080 | colours, fonts, sidebar and navigation unchanged; no horizontal scroll; focus visible; text readable on the projector from 5 m | manual |
| 18 | Certificate PDF inspection | CERTIFICATE_VERIFICATION_GUIDE.md "PDF inspection checklist" | all 7 points | manual |
| 18b | Monitoring profile `alerts` on the **test copy** (never live without approval) | `docker compose -p cms-scalable … --profile alerts up -d` the way `cms.sh monitor alerts` orders it (log-exporter first, then METRICS_LOG, then the rest); `docker stats --no-stream`; Prometheus targets and rules; then remove the profile and clear METRICS_LOG | targets up, 15 rules loaded, measured memory recorded next to the 528 MB limit sum; gateway healthy throughout | ~600 MB |
| 18c | Proposed database alert rules (12-20) on the **test copy** | `docker run --rm --network none -v "$(cygpath -w "$PWD/deploy/scalable/monitoring"):/r:ro" --entrypoint promtool <pinned prometheus image> check rules /r/alert-rules-database.proposed.yml`; then, during 18b, add `--collect.info_schema.innodb_metrics --collect.binlog_size` to the test copy's mysql-exporter and query `/api/v1/series` for `mysql_info_schema_innodb_metrics_lock_lock_deadlocks_total`, `mysql_binlog_size_bytes`, `mysql_global_status_aborted_connects`, `mysql_global_status_created_tmp_disk_tables` | promtool SUCCESS (7 rules); every metric name exists (rename any rule whose metric differs); then one reviewed change appends them to `alert-rules.yml` (15 → 22). Live untouched | in 18b |
| 19 | Simulated QR scanner | `checkinMethods` spec (upload of the ticket PNG, code entry, verify-only) + `conferenceFeatures` (unknown code) in 14–16; plus the API suite's revoked/replaced/outside-window cases (already 198/198) | pass | in 14 |
| 20 | Physical phone camera | QR_ATTENDANCE_GUIDE.md "Physical phone-camera test" (adb reverse or local-CA HTTPS; never a public tunnel) | 8 checklist points; result recorded in UAT_TRACKER.xlsx C-2 / Q-2 by the person who did it | owner + phone |
| 21 | Full conference lifecycle regression | `main`, `portal`, `convenorPortal`, `submissions`, `registration`, `programme`, `notifications` specs in 14; contract suite: `LAB_SCHEMA_CHANGES="…" bash scripts/test-lab/lab.sh contract` (all scenarios; the 15 changed ones are already verified) | all PASS / identical (known intentional difference: certificate PDF layout) | ~2 GB, ~1 h |
| 22 | Isolated branch integration | `git worktree add ../cms-integration php-backend`; `cd ../cms-integration && git merge --no-ff --no-commit conference-features` (worktree only; expected: fast-forward, no conflicts); `npm ci && npm run build`; `cd backend-php && composer install && php vendor/bin/phpunit`; then `git merge --abort` / `git worktree remove ../cms-integration` | builds and tests pass in the combined state; nothing merged in the real branches | ~2 GB |
| 24 | Database benchmarks at 10k / 50k / 100k users (FINAL_DATABASE_ENGINEERING_REPORT.md §9; run before 23; numbered after the existing steps so earlier references stay valid) | test copy (B, 10k): `bash scripts/test-lab/scale-bench.sh cms-scalable-mysql-1 "<root pw>" B`; restore a test-copy backup into a container with `--network none`, run `scale-seed-c.sql` → `scale-bench.sh <c> … C`; then `scale-seed-d.sql` in the same container → `scale-bench.sh <c> … D`; for queries 02, 09, 10, 16, 17, 18, 19 also `EXPLAIN ANALYZE` (same SQL, `@` variables set as in the script); then the 250-user k6 profile on the test copy with the candidate image (`deploy/scalable/load.js`, never 500) with `docker stats` sampling | ms/call, rows, access path per scenario recorded; **16 and 17 return the same row** (proves DBE-2 is equivalent), 17 by `registrations_number_uq` (const/1 row), 16 rows ≈ conference size; 18 and 19 rows recorded against DBE-5/6 thresholds; k6: req/s, mean, p95, p99, error rate 0 %, MySQL/app CPU and memory, deadlocks (`SHOW ENGINE INNODB STATUS`) recorded. No user count is claimed from it | ~2 GB (C/D container 1 GB), 1–2 h, one at a time |
| 25 | Unused-index evaluation (DBE-3) on the C/D container only | `ALTER TABLE submission_authors ALTER INDEX submission_authors_email_idx INVISIBLE;` and the same for `submissions_title_ft` (if MySQL refuses INVISIBLE for FULLTEXT, note it and use `DROP INDEX` in this throwaway copy only); re-run `scale-bench.sh` (all) and the 250-user profile against a test copy restored from it; restart that copy with `--performance-schema=ON` and read `sys.schema_unused_indexes` after the profile | no query slower than noise, no plan change, both indexes reported unused → a removal proposal (new change file + rollback, owner's approval); otherwise keep and record why. Never on live | with 24 |
| 26 | Report export memory (DBE-4) | lab feature database at 10k participants (`node scripts/test-lab/feature-scale.mjs` dataset); call each conference report CSV (registrations, attendance, members, reviews) as the convenor and record time and the PHP process's peak memory (`/proc/<pid>/status` VmHWM or `memory_get_peak_usage` in a temporary lab-only log line, removed afterwards) | peak < 50 % of `memory_limit` (256 MB) → keep; else streaming proposal (one reviewed change) | ~1 GB |
| 27 | Operational MySQL configuration snapshot (read-only) | `docker exec cms-live-mysql-1 sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot -N -e "SELECT @@innodb_buffer_pool_size,@@max_connections,@@performance_schema,@@log_bin,@@binlog_format,@@binlog_expire_logs_seconds,@@sync_binlog,@@innodb_flush_log_at_trx_commit,@@innodb_lock_wait_timeout,@@innodb_redo_log_capacity,@@tmp_table_size,@@transaction_isolation,@@slow_query_log,@@long_query_time"'` (SELECT of variables only; no SET, no restart) | equals FINAL_DATABASE_ENGINEERING_REPORT.md §7 "current"; any difference recorded, nothing changed | light |
| 28 | Responsive and cross-device pass (RESPONSIVE_COMPATIBILITY_REPORT.md; numbered after the existing steps) | after 2–4 pass: `lab.sh e2e responsive responsiveDevices` once per engine, one at a time (Chromium, then `E2E_BROWSERS=firefox`, then `E2E_BROWSERS=webkit`), one worker; then the report's manual emulated checks (dialogs at 667×375, keyboard over forms, 200 % zoom, projector 1920×1080/2560×1440, reduced motion) with before/after screenshots into `docs/evidence/responsive/`; then the report's physical-device checklist by a tester with the devices | `responsive` 54 + `responsiveDevices` 44 (14 viewports × 3 + 2; the drawer test skips where the sidebar is always shown) PASS per engine; screenshots saved; physical results recorded by device, never inferred from emulation | ~3 GB per engine; manual |
| 23 | Final release acceptance review | owner reads: this plan's results, CONFERENCE_FEATURES_PROGRESS.md, UAT results (filled in by testers), the release plan (ARCHITECTURE §8) and rollback (§9) | written approval for each item in "Approvals" below | owner |

Extra database check during step 10 or 13b: `EXPLAIN ANALYZE` of the moderation-history query
(`AudienceQuestions::history`) on the 10k scale database (`node scripts/test-lab/feature-scale.mjs` already creates
it). Expected plan: from session questions to `audit_logs_entity_idx`, with no full scan of `audit_logs`.

Linux checks (on a Linux machine or VM, rehearsal only, `CMS_REHEARSAL=1`): `cms.sh health`, `cms.sh email`,
`cms.sh grants` (dry run, then `--apply` on the rehearsal database), `cms.sh monitor-accounts`, `cms.sh monitor alerts` → `monitor status` → `monitor full` → `monitor off` (gateway stays healthy at every step; `cms.sh health` OK after `off`), `cms.sh schema
status|precheck`, `cms.sh schedule` (inspect /etc/cron.d/conference-cms). Until this runs, every new `cms.sh` command
counts as **prepared, not verified**.

## Approvals (nothing is done without them)

1. Push `conference-features`; merge into `php-backend` (and later `main`).
2. Fresh operational backup + isolated restore check.
3. The five schema changes on the operational database (`scripts/db-changes.sh … apply next`, one approval each).
4. `scripts\db-hardening.ps1 -Live feature-grants -Apply`.
5. The live application update with the verified candidate image.
6. Public deployment (domain, server, Brevo domain authentication) and setting `APP_URL` to the public HTTPS address
   before real certificates are issued.
