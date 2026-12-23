# Conference features progress (QR attendance, certificate verification, live Q&A and polls)

Started 2026-12-15. Branch `conference-features` (local only, created from `php-backend` at fa80de4). Nothing is pushed,
nothing is released, and no migration is applied to the operational database.

## Phase 0: inspection (2026-12-15)

**Release state.** `php-backend` is at fa80de4. Live (`cms-live`, 8 containers) runs `conference-cms:local`
4f067f48b594, built 2026-12-11 15:01 UTC, the same build as `conference-cms:candidate`. So the fa80de4 candidate was
released on 12-11 evening; `:previous` / `:pre-release-20261211` (7602f81ef3a0) is kept for rollback. The release record
is only in the owner's uncommitted `PRODUCTION_READINESS_PROGRESS.md` edit, which this work leaves alone. This branch
is kept apart from that release.

**Working tree, not mine, left untouched:** `PRODUCTION_READINESS_PROGRESS.md` (modified), `src/index.css` (deleted
2026-12-14; `src/main.tsx` still imports it, so `vite build` fails until it is restored), `docs/university-submission/`
(untracked, private). None of these is staged by this work.

**Environment.** 15.7 GB RAM, **0.9 GB free** at the start (another project's Supabase stack, VS Code, the live CMS).
Docker image builds and browser runs need ≥ 4 GB (PRODUCTION_READINESS_REPORT.md part E), so they wait. The isolated
test lab (MySQL 8.0.46 on 127.0.0.1:3399, `scripts/test-lab/lab.sh`) is used for database and API tests; it never touches
port 3306 or the live Docker MySQL.

**Stack actually in use.** The operational backend is the PHP port (`backend-php/`, custom HTTP pipeline on Laravel 12)
behind nginx/PHP-FPM in Docker; `server/` (Node) is the old reference used by the contract suite. New work goes into
`backend-php/app/Modules/*` and `src/`.

### What already exists (extend, do not duplicate)

| Area | Existing implementation |
|---|---|
| QR ticket | `registrations.qr_token` (48-char random secret, unique); `Audience/Ticket.php` renders the QR (chillerlan/php-qrcode) on the fly for confirmed registrations only; `/c/:slug/ticket`, portal "My ticket"; ticket email (`audience_ticket`, 3/hour limit) |
| Eligibility | `registrations.status` pending → confirmed via the existing payment/receipt/waiver workflow (`RegistrationPayment*`, `RegistrationLifecycle*`); free conferences confirm without payment |
| Desk check-in | `POST /conferences/:id/checkin` (qr_token), lookup by QR or ticket code, checkout, dashboard, recent; `conference_attendance` unique per registration per conference-local day; permission `attendance.record` (convenor, manager, staff) |
| Session check-in | `POST /conferences/:id/sessions/:sid/checkin[/manual]`, `session_attendance` unique per session+user; conference-level switch `conference_settings.session_attendance_enabled`; chairs and schedule managers may record |
| Scanner UI | `src/components/attendance/CheckInPanel.tsx` with @zxing/browser (Apache-2.0), image fallback `qrImageDecode.ts`, manual code entry |
| Certificates | `certificates` with 32-char random `verification_token` (unique), `certificate_number`, status issued/revoked, revoke reason; templates, signatories, TCPDF renderer with "scan to verify" QR from `APP_URL`; automatic eligibility for participation (confirmed + checked in + `certificate_min_sessions`), presentation, reviewer, session chair, staff; best paper, speaker; release deadline; public `/verify/:token` |
| Q&A | `session_questions` (visible/answered/hidden/deleted, anonymous display, vote_count) and `session_question_votes` (PK question+user); time window from session times + `qa_minutes_after_end`; 5 questions per session, 15 s spacing, rate limits; chair / `audience.moderate` moderation; `/moderate/:conf/:session` page |
| Polls | **nothing** |
| Real time | plain 5–10 s `setInterval` polling, paused when hidden; no Redis use for this; no WebSocket |
| Notifications | `Notifications::notifyUser` (in-app), `EmailQueue::queue` (worker, quota, allow-list, console/SMTP/Brevo) |
| Exports | `Support/Csv` (formula-injection escape), PhpSpreadsheet with explicit string cells |

### Gaps found (what this task adds or fixes)

1. Tickets cannot be revoked or reissued; a retired token cannot be recognised as revoked.
2. No attendance corrections (the app account has no DELETE on attendance tables, by design); no per-session
   attendance switch, no check-in time window, no mandatory sessions for certificates.
3. Dashboard lacks not-checked-in, percentage, category breakdown, searchable/paginated list, CSV/Excel export.
4. **Certificates cannot be reissued after revocation**: `certificates_no_duplicates_uq` also covers revoked rows.
5. **`GET /api/verify/:token` has no rate limit** and no `noindex` / `no-store` headers (only the PDF route is limited).
6. No manual eligibility override, no eligibility explanation, no version / replacement link, no file integrity hash;
   local certificates are not marked as non-public.
7. Q&A has no pre-moderation, highlight, manual open/close, moderation history or moderator export.
8. Polls do not exist.
9. Both live screens poll through the 20-second GET cache in `src/lib/api.ts`, so "every 5 s" shows data up to 20 s old.
10. No projector display mode.

### Decisions

- Reuse permissions: scanning `attendance.record`; corrections, ticket revocation/reissue `registration.manage`
  (convenor, manager); Q&A and poll moderation = existing Q&A rule (`audience.moderate` or the session's chair);
  voting = `audience.ask_question` + confirmed registration. No new permission rows.
- Corrections void rows (`voided_at`) instead of deleting them; every voiding is recorded in `attendance_corrections`.
- Real time: bounded adaptive polling (no WebSocket, no new service). Redis not needed: the per-poll aggregate is one
  indexed `GROUP BY` over at most a few hundred rows.
- New tables need table-level UPDATE (and for polls DELETE) grants for the app account: prepared as a reviewed SQL
  file, **not applied**.

## Phases 1, 8, 13, 16: database design (2026-12-15)

Files (database-schema/changes/, each with a `.rollback.sql`), applied in this order:

| File | Adds |
|---|---|
| `2026-12-15_attendance.sql` | `registrations.ticket_revoked_at/_reason/ticket_issued_at`; `conference_attendance.voided_at`, `session_attendance.voided_at`; tables `attendance_ticket_events` (revocations/reissues, retired tokens only as SHA-256), `attendance_corrections` (mandatory reason, scope check), `session_live_settings` (per-session attendance switch, server-side check-in window, mandatory-for-certificate) |
| `2026-12-15_certificates.sql` | `version`, `replaces_certificate_id` (unique, FK), `revoked_by` (FK), `issuance_basis`, `eligibility_evidence` (JSON), `content_sha256`, virtual `active_flag`; duplicate guard `certificates_no_duplicates_uq` → `certificates_one_active_uq` (one *issued* certificate per key, so revoked rows stay and a correction can be issued). No backfill: every existing certificate already has a random 32-char token |
| `2026-12-15_live_qa_polls.sql` | `session_questions.status` + 'pending' (appended), `is_highlighted`, `answered_at`; `session_live_settings.qa_state`, `qa_premoderation`; tables `session_polls`, `session_poll_options`, `session_poll_ballots` (PK poll+user = duplicate-vote guard), `session_poll_votes` (FK option must belong to the same poll); 5 triggers (options frozen after opening, poll not editable/reopenable, votes only while open, single choice, max choices) |

All column additions are `ALGORITHM=INSTANT`, index changes `INPLACE, LOCK=NONE`; the two new foreign keys are added
in place with `foreign_key_checks=0` on all-NULL columns. Only the polls rollback needs a copy (enum shrink).

Privileges: `scripts/db-hardening.ps1 [-Live] feature-grants [-Apply]` (dry run without `-Apply`) grants UPDATE on 9
tables and DELETE on `session_polls`, `session_poll_options`, `session_poll_votes` only; `feature-revoke` reverses it;
the `delete-narrow` keep-list includes those three. **Not applied anywhere operational.**

**Migration test** (`scripts/test-lab/feature-migrations.sh`, lab MySQL 8.0.46 on :3399, scratch database
`conference_cms_php_migr` = lab seed + `scripts/test-lab/feature-fixture.sql` with historical certificate, attendance,
session attendance and question rows): forward → rollback → **structure identical, CHECKSUM TABLE identical for all 71
tables** → forward again (same structure as the first run). Differences forward vs. before: 160 added structure lines,
3 removed (the enum, and the old unique key). PASS, 2026-12-15.

## Phases 2–5, 7–9, 11–13, 15–17 backend (2026-12-15)

| Commit | Content | Lab API tests |
|---|---|---|
| c0bfb9a | Attendance: ticket revoke/reissue (old token → "replaced", only its SHA-256 kept), idempotent scans (`request_id`), audited corrections (void, never delete), per-session switch + server-side window, required sessions, summary / attendee list / CSV+Excel export | 65/65 |
| b1501e1 | Certificates: printed verification ID + local-demo band, SHA-256 of each PDF, eligibility explanation, manual override with reason, reissue (old ID → revoked + superseded), history, `/api/certificates/verify/:token` (minimal, no-store, noindex, 60/10 min), `/api/verify` rate limited | 40/40 (QR decoded from the PDF) |
| f98b1a0 | Q&A: pre-moderation, highlight, manual open/close, history, CSV; polls: draft→open→closed, single/multiple(max), optional vote change, result visibility, aggregate export; live endpoints for audience/moderator/projector | 73/73 |

Full run on a fresh lab database: **178/178** (`bash scripts/test-lab/feature-env.sh db && bash scripts/test-lab/feature-env.sh api && node scripts/test-lab/feature-api.mjs`).
The lab application account had the live account's restricted rights (UPDATE all but audit_logs, DELETE only on the
keep-list + the three poll tables): no privilege error in any test.

Compatibility decisions: existing endpoints keep their response bodies and error bodies (the Node/PHP contract suite
diffs them); new data is in new endpoints, or in keys that appear only in situations that could not exist before
(revoked/reissued ticket, missing required session). Known intended contract difference: certificate PDFs now carry
the verification line (and, on non-HTTPS lab addresses, the demonstration band), so the PDF-layout comparison of
scenarios 140/143 against the old Node renderer will differ.

## Phases 6, 14, 15, 18–22 frontend (2026-12-15) — af820ea

Attendance insights (totals, categories, days, sessions + settings, attendee list with search/filters/pagination,
CSV/Excel, corrections, ticket revoke/reissue); scanner states (revoked, old ticket, outside window, wrong conference,
no connection), `request_id` + one retry, camera permission / HTTPS messages; revoked/reissued ticket views; QR images
refused (410) while revoked; participant Q&A + poll card on one live endpoint; moderator page (approval queue,
highlight, room state, pre-moderation, history, export, polls); projector page `/display/:c/:s`; verification page
`/verify[/:token]` (manual entry, three states, local-demo warning, noindex); certificate Correct / History / manual
exception. `src/lib/useLivePoll.ts`: bounded adaptive polling (fresh reads, paused when hidden, back-off).
Navigation unchanged (new screens open from the existing tabs and the chair's moderation page).

## Phases 23–28: verification (2026-12-15)

| Item | Result |
|---|---|
| Feature API / security / concurrency / demo tests | 198/198 (fresh lab DB) |
| Contract regression (changed modules, migrated DB) | 14/15 identical; 115 date-only (seed conference ended 12-14); certificate-numbering regression found and fixed (605317d) |
| Rehearsal on a copy of live backup 20261215-171632 | PASS; charset finding fixed (5165613) |
| Lab backup/restore incl. certificate files | PASS |
| PHPUnit / Vitest / tsc / ESLint / audits | 93/93 · 162/162 · 0 · 0 · 0 vulnerabilities |
| Browser tests, candidate image, phone camera, visual PDF review | **not run** (memory 0.5–0.9 GB free; `src/index.css` deleted in the working tree) |

## Phase 29: documentation

QR_ATTENDANCE_GUIDE.md, CERTIFICATE_VERIFICATION_GUIDE.md, LIVE_QA_AND_POLLS_GUIDE.md,
CONFERENCE_FEATURES_ARCHITECTURE.md (incl. release plan and rollback), CONFERENCE_FEATURES_TEST_REPORT.md,
CONFERENCE_FEATURES_SECURITY_REPORT.md. University folder (untracked, not committed, not published): Evidence Register
E45–E49 with logs, Project Development Story addendum; Word/PDF not rebuilt.

## Commits on `conference-features` (local, not pushed)

c9eca10 schema + grants · c0bfb9a attendance backend · b1501e1 certificates backend · f98b1a0 Q&A + polls backend ·
af820ea frontend · 605317d numbering fix + lab hooks · 86f53b5 demo + backup check · 5165613 schema file + rehearsal ·
(this commit) documentation.

## Phase 30: release status — candidate NOT ready for approval yet

Blockers (in order):
1. **`src/index.css` is deleted in the working tree** (2026-12-14, not by this work); `vite build` fails without it.
   Owner decision: restore it (`git checkout -- src/index.css`) or explain the deletion.
2. **Memory**: ≥ 4 GB free needed for the image build and browser tests (0.5–0.9 GB all day; another project's
   Supabase stack is running).

Exact next actions once both are resolved:
1. `bash scripts/test-lab/lab.sh up`, then `LAB_SCHEMA_CHANGES="2026-12-15_attendance 2026-12-15_certificates 2026-12-15_live_qa_polls" bash scripts/test-lab/lab.sh build` and `… lab.sh e2e` (one worker); add Playwright specs for scanner (simulated camera / image upload), verification page, Q&A + poll flows.
2. Release plan steps 1–2 (CONFERENCE_FEATURES_ARCHITECTURE.md §8): candidate images, test copy with migrations + `feature-grants`, browser suite on the candidate, physical phone scan, visual PDF check.
3. Then ask the owner for approval of: the three migrations on the operational database, `db-hardening.ps1 -Live feature-grants -Apply`, the live update, and the push of `conference-features`.

Approvals still required (nothing done without them): operational migrations; privilege change; live release;
push to GitHub; merge into `php-backend`/`main`; setting `APP_URL` to a public HTTPS address before real certificates.

---

# Session 2026-12-16: database optimisation and final verification (resumed)

## Checkpoint recovered (2026-12-16, start of session)

The 2026-12-15 session stopped at about 19:25 (+0545) **without committing or recording** its database-optimisation
work. Last commit: 769790a. Reconstructed from file times, the lab output folder
(`%LOCALAPPDATA%\ConferenceCMS\test-lab`) and the diff:

| Work (uncommitted on 12-15, 18:38–19:25) | Evidence found | Status |
|---|---|---|
| `2026-12-15_feature_indexes.sql` (+rollback): attendance indexes extended with `voided_at`; old ones dropped | `feature-scale/{baseline,before,after,final}-{1k,10k}.md` (EXPLAIN ANALYZE at 10k participants) | implemented, measured |
| Schema edits: ticket-event / session-settings / poll indexes merged into FK indexes; `session_poll_votes_tally_idx` dropped (`no-tally.sql` experiment: no slower); `session_poll_ballots.choices` counter + vote triggers without range reads (deadlock fix); `session_questions_bu`, `certificates_lifecycle_bi/bu` triggers | `load-250.json` (19:22): 7/7 checks, **0 deadlocks**, 82 row-lock waits (107 ms total) | implemented, verified under load |
| Data-preserving rollbacks + `2026-12-15_archive.sql` (archive before rollback, guard procedure) | `archive-manifest.txt` (18:54); `feature-rollback-test.sh` written; no saved PASS output | implemented, **result unrecorded** |
| Forward/rollback round trip with the 4th file | `feature-migrations/` 18:51: checksums of 71 tables identical, structure identical, forward repeatable | verified for the 18:51 files; **`live_qa_polls.sql` changed again at 19:09** → rerun needed |
| Query rewrites: attendee list deferred join (252→36 ms), certificate evidence in 4 grouped queries (no N+1), `SELECT c.*` removed, audience Q&A split into shared + own | 198/198 feature API run at 19:25 (after every code edit) | verified |
| `Db::txRetry` (1213/1205, 3 attempts) on DB-only transactions | reviewed 12-16: no file/mail/external call inside any retried callback | verified (review + load) |
| `LiveCache` (Redis, 2 s live / 15 s dashboard, SET NX stampede lock, fail-open) + unit test + `tests/cache/redis-integration.php` | PHPUnit 12-16: **101/101** | unit-verified; Redis integration **not run** |
| `feature-pitr.sh` (PITR drill in a throw-away container) | written 19:23, no output | **not run / unrecorded** |
| `feature-load.mjs`, `feature-scale.mjs`, `feature-scale-data.sql` | synthetic only (checked 12-16: generated accounts `@example.com`, lab database `conference_cms_php_scale` on :3399; no operational target) | created by the 12-15 session |

Environment 12-16 start: **0.64 GB free RAM** of 15.69 GB (Chrome ≈ 2 GB, Word, Photos, VS Code open; vmmemWSL 1.2 GB
for the live CMS containers). Disk 57.9 GB free. Live CMS: 8 containers healthy on :8080 (untouched). Windows MySQL
on :3306 untouched. Heavy work (image build, browsers, PITR container) waits for ≥ 4 GB.

Next action: rerun `feature-migrations.sh` and `feature-rollback-test.sh` on the lab MySQL (small: 96 MB buffer pool).

## Checkpoint 1 (2026-12-16): the 12-15 optimisation work re-verified and committed

| Check (lab MySQL 8.0.46 :3399, 96 MB buffer pool) | Command | Result |
|---|---|---|
| Forward → rollback → forward, 4 change files, scratch DB = lab seed + feature-fixture.sql | `bash scripts/test-lab/feature-migrations.sh conference_cms_php_migr` (16.8 s) | **PASS**: structure identical, CHECKSUM identical for 71 tables, second forward identical; 166 added / 8 removed structure lines |
| Data-preserving rollback on the 198/198 dataset | `bash scripts/test-lab/feature-rollback-test.sh` (6.3 s) | **14/14 PASS** (saved: test-lab/rollback-test-20261216.txt) |
| PHPUnit (incl. new LiveCacheTest) | `php vendor/bin/phpunit` in backend-php | **101/101** (381 assertions) |
| PHP syntax of every changed file | `php -l` | clean |

Note: the first `feature-migrations.sh` call refused (scratch DB already migrated) after overwriting
`feature-migrations/before.structure`; the 12-15 18:51 copies were replaced by today's PASS run.

`database-schema/current_schema.sql` regenerated from the forward-migrated scratch database (`mysqldump --no-data
--triggers --routines`, AUTO_INCREMENT stripped, definers normalised to root@localhost, header database
`conference_cms`): the diff against the 12-15 file is exactly the uncommitted changes (merged/extended indexes,
`session_poll_ballots.choices` + check, 5 new trigger bodies).

Schema counts (information_schema; before = lab `conference_cms_php_verify` built from the pre-feature canonical schema):

| | tables | columns | PK | FK | UNIQUE | CHECK | indexes | triggers |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| before | 71 | 783 | 71 | 148 | 67 | 89 | 292 | 14 |
| after the 4 changes | 78 | 855 | 78 | 164 | 71 | 101 | 317 | 24 |

All tables InnoDB, utf8mb4 / utf8mb4_0900_ai_ci, no column with another collation.

Next: commit; then Phase 15 fixture fix (contract scenario 115), database report, Redis/PITR when memory allows.

## Checkpoint 2 (2026-12-16): Phase 15 compatibility fixed — 15/15 identical

Cause of the 12-15 "14/15": scenario 115 step 17 expects 403; Node answered **409 `conference_ended`**
(`server/src/middleware/conferenceEnded.ts`) because the lab seed's e2e-conf runs 2026-12-11..14. A **test fixture
problem**, not an application difference (no business rule changed). Fix: `scripts/test-lab/contract.mjs` recipe
`'115-'` first sets e2e-conf to yesterday..tomorrow (UTC dates, so "today" is inside in every time zone).

Run (lab, migrated schema, current code): `LAB_SCHEMA_CHANGES="2026-12-15_attendance 2026-12-15_certificates
2026-12-15_live_qa_polls 2026-12-15_feature_indexes" bash scripts/test-lab/lab.sh contract 115 116 119 121 130 132 133
138 140 141 142 143 144 146 149` → **15/15 PASS** (115 20/20, 116 27/27, 119 22/22, 121 34/34, 130 8/8, 132 20/20,
133 11/11, 138 11/11, 140 2/2, 141 10/10, 142 8/8, 143 6/6, 144 18/18, 146 22/22, 149 19/19). Genuine unexpected
differences: none. Intentional new PHP functionality: new endpoints/keys only (see Phase 2–5 notes); the PDF layout
difference (verification line) does not show in 140/143, which compare status/headers.

## Checkpoint 3 (2026-12-16): least-privilege feature grants verified

Review of every UPDATE/DELETE statement in `backend-php/app` on the feature tables: `session_poll_options` is never
updated (options are inserted, or deleted and re-inserted while the poll is a draft). **Removed UPDATE on
`session_poll_options` from `db-hardening.ps1 feature-grants` / `feature-revoke`** (not applied anywhere).
Proposed live grants now: UPDATE on session_live_settings, session_polls, session_poll_ballots (plus existing tables,
already held); DELETE on session_polls, session_poll_options, session_poll_votes. No UPDATE/DELETE on
attendance_ticket_events, attendance_corrections (insert-only history); none on audit_logs.

The lab account previously had UPDATE on every table (broader than live will be). `feature-env.sh grants` now gives
exactly the post-`feature-grants` live shape: UPDATE on 73 tables (70 pre-existing + 3), DELETE on 24.
Run: `bash scripts/test-lab/feature-env.sh db && bash scripts/test-lab/feature-env.sh api` (do not pipe `api` through
`tail`: the background PHP keeps the pipe open) then `node scripts/test-lab/feature-api.mjs` → **198/198** (81 s),
0 privilege errors (1142/1143) in the API log.

## Checkpoint 4 (2026-12-16, end of session): status and exact next actions

Commits today (local, not pushed): 26cfa79 optimisation batch · a20e721 contract fixture (15/15) · 4f09dba least-privilege
grants (198/198) · 2dab633 CONFERENCE_FEATURES_DATABASE_REPORT.md · 667722d architecture/test/security/remaining tasks ·
(this commit) progress.

Branch integration (Phase 20, read-only git): `php-backend` = fa80de4 = merge base; `conference-features` is 15 commits
ahead with nothing missing (fast-forward, `git merge-tree`: no conflicts). No lockfile, Dockerfile, compose, deploy,
monitoring or `scalable.ps1` change, so patched dependencies, accessibility fixes, hardening, backups and
monitoring from `php-backend` are carried unchanged. Not merged.

University folder (untracked, not published): Evidence Register E50–E52 + logs added.

| Task | Status |
|---|---|
| Indexes, plans, query rewrites, normalisation/constraints, concurrency, privileges, migration + rollback, contract compatibility, database documentation | completed and verified |
| Redis integration (`tests/cache/redis-integration.php`), PITR drill (`feature-pitr.sh`), live-backup rehearsal of the final 4 files | implemented, not run (memory) |
| Frontend tsc/ESLint/Vitest/build, candidate images + scan, browser suite, visual PDF check | not started (memory) |
| Phone-camera scan | needs the owner |
| Migrations, feature grants, live update, push, merge | awaiting operational approval |

Blocker: free RAM 0.6–1.1 GB all session (Chrome ≈ 2 GB, Word, Photos open); ≥ 4 GB needed.

Exact next commands once ≥ 4 GB is free, one at a time:
1. `npx tsc -b && npm run lint && npm test && npm run build` (repository root).
2. `bash scripts/test-lab/feature-pitr.sh`
3. `bash scripts/test-lab/feature-rehearsal.sh <latest live backup .sql.gz>` (copy only, network-less container).
4. `docker build -t conference-cms:candidate .` and `docker build --target gateway -t conference-cms-gateway:candidate .`;
   record `docker image inspect` ids + `git rev-parse HEAD`; run the image vulnerability scan; inside the candidate with a
   throw-away Redis: `php tests/cache/redis-integration.php up` / `down`.
5. `bash scripts/test-lab/lab.sh up`, then `LAB_SCHEMA_CHANGES="2026-12-15_attendance 2026-12-15_certificates 2026-12-15_live_qa_polls 2026-12-15_feature_indexes" bash scripts/test-lab/lab.sh build` and `… lab.sh e2e` (one worker; Chromium, then Firefox, then WebKit).

---

# Session 2026-12-16 (evening): remaining development and production preparation; heavy tests deferred

Heavy tests are collected in FINAL_CONFERENCE_FEATURES_TEST_PLAN.md and run once at the end.

## Checkpoint 5: feature monitoring (Phase 15)

- `backend-php/docker/gateway.conf.template`: the `$area` log label (already reduced to the first path segment, so
  tokens never reach metrics) now gives 8 fixed names for feature endpoints (check-in, session check-in, vote,
  question upvote, audience live view, moderator/projector view, certificate generation, certificate verification);
  every id and token becomes ":id". Low cardinality, no personal data.
- `deploy/scalable/monitoring/alert-rules.yml`: `LiveFeatureServerErrors` (5xx on those endpoints > 0.02/s for 5 min;
  409/4xx are normal answers). Lock waits (`DatabaseLockWaits`), Redis (`RedisDown`), error rate and latency alerts
  already existed and cover the rest.
- Verified (light, throw-away containers from existing images, `--network none`): nginx loads the map and returns the
  expected label for 14 sample paths (`/api/certificates/verify/<token>` → `/api/certificates/verify`);
  `promtool check rules` → SUCCESS, 15 rules. Takes effect only with a new gateway image (final stage).

## Checkpoint 6: schema-change management (Phase 3) and Linux operations (Phase 10)

- New reviewed change `2026-12-16_schema_changes.sql` (+rollback): table `schema_changes` (record of applied changes).
  Target schema now **79 tables, 862 columns, 79 PK, 164 FK, 71 UNIQUE, 103 CHECK, 318 indexes, 24 triggers**;
  `current_schema.sql` regenerated (only this table added).
- `scripts/db-changes.sh` (runner), `database-schema/changes/MANIFEST` + `STATES` (generated by
  `scripts/test-lab/schema-manifest.sh`), `DATABASE_MIGRATIONS.md`. Lab results: manifest round trip PASS (every
  rollback restores the previous structure); `scripts/test-lab/db-changes-test.sh` **18/18**; feature-migrations.sh with
  the tracker: 71 tables identical. Read-only `status` on the operational database: 2 of 7 (12-07, 12-08 present).
- `database-schema/app-privileges.txt`: one definition of the application account's rights;
  `scripts/test-lab/app-privileges-check.sh` PASS (= db-hardening.ps1 keep-list and feature-grants, = lab).
- **Defect fixed** in `deploy/production/cms.sh migrate`: it granted UPDATE **and DELETE on every table** (prepared
  12-11 before the delete-narrow hardening), which would have undone it on the Linux server. Now `cms.sh grants --apply`.
- **Gap fixed**: production template had no restricted monitoring accounts, so the exporter and Grafana would have used
  the application account. `production.env.example` + `cms.sh secrets/monitor-accounts`; `compose.production.yaml`
  requires them (verified with `docker compose config`: exporter = monitor account, Grafana = grafana account; a
  missing password stops the configuration).
- `cms.sh` new commands: stop, restart, health, email, grants, monitor-accounts, schema, schedule (cron + logrotate).
  `bash -n` clean; **not run on Linux** (final test plan).

## Checkpoint 7: backend and frontend code review (Phases 4–8, 12)

Backend (inspection; 198 API tests already cover behaviour): votes scoped to conference (poll) and poll (options),
duplicates removed, poll row FOR SHARE vs. close FOR UPDATE; moderator rule checks the session belongs to the
conference; every list query bounded (LIMIT / page size) except the pre-existing moderator list (contract parity,
≤ 5 questions per person per session); no logging in the new modules; no interpolated SQL except fixed fragments,
integer casts and placeholder lists. Certificate links come only from APP_URL (no hard-coded host); a non-HTTPS,
local or private APP_URL adds the demonstration band. Hard-coded localhost: only env defaults and messages.
Fixed: LiveRoutes comment ("nothing is cached") now matches LiveCache.

Frontend defects fixed (not yet compiled: tsc/ESLint/Vitest/build are in the final test plan):
- `src/lib/useLivePoll.ts`: (1) switching session while a request was in flight blocked the new session's first
  request and showed the old session's answer for up to one interval → generations, stale answers ignored;
  (2) after 401/403/404, `refresh()` fetched once but polling never resumed → restartable schedule; loading reset.
- `src/components/attendance/CheckInPanel.tsx`: leaving the tab or pressing "Stop camera" while the camera was still
  starting left the camera running unseen → `activeRef`; a camera that arrives after a stop is switched off at once.
- `src/pages/portal/audience/QaTab.tsx`: one upvote request per question at a time (double tap raced PUT vs DELETE).
- `src/pages/QaModeratePage.tsx`: unsaved-changes protection (DirtyGuardProvider, as in the organiser portal) for
  poll drafts; "Back to my sessions" is a GuardedLink.
- Server side for production: `cms.sh up/update` refuse a placeholder/local/IP SITE (logic tested on 7 values).
Reviewed and fine: PollCard busy guard, ask-question guard, moderator action guards, camera error messages
(permission refused, no camera, camera busy, not HTTPS), one decode per camera start.

## Checkpoint 8 (end of session 2026-12-16 evening): preparation complete; final test stage next

Done this session (commits 17c559c … this one): monitoring labels + alert; schema-change tracking table, manifest,
runner, docs; Linux `cms.sh` extensions and two server-config defects fixed (DELETE everywhere in `migrate`;
monitoring falling back to the app account); SITE guard; backend review (comment fix); frontend fixes (4); UAT 31
scenarios; browser spec + cross-browser selection; documentation (architecture §8 release plan rewritten, §10
diagrams + role matrix; security threat review with exact feature-grants SQL; database report §13; deployment
guide §9; guides: scanner answers, phone test, PDF checklist, freshness); FINAL_CONFERENCE_FEATURES_TEST_PLAN.md;
university addenda + E53–E55 (untracked, unpublished, no Word/PDF rebuild).

Exact next action: when ≥ 4 GB is free, start FINAL_CONFERENCE_FEATURES_TEST_PLAN.md at step 1 and record each step
here. Blockers: memory only (0.6–1.1 GB free all day). Nothing operational was changed: no migration, no grant, no
container change, no e-mail; read-only schema status of the live copy only.

---

# Session 2026-12-19: final verification stage (FINAL_CONFERENCE_FEATURES_TEST_PLAN.md)

## Checkpoint 9: state recovered; step 1 (memory guard) BLOCKED

**Recovered state (read-only checks).** Branch `conference-features` at 5d78b11, 26 commits ahead of `php-backend`
(fa80de4); nothing pushed. The 2026-12-16 evening session made **11** commits, 5ee11fe … 5d78b11; checkpoint 8 listed
only the 10 from 17c559c on. The unrecorded one is **5ee11fe** "Progress: 2026-12-16 checkpoint, branch integration
check, exact next commands" (20:46). Working tree: only the owner's `PRODUCTION_READINESS_PROGRESS.md` (modified,
+26 lines, untouched) and `docs/university-submission/` (untracked, private, untouched). `src/index.css` is tracked,
present, and identical to HEAD (restored 12-15), so step 5 is no longer blocked by it.

**Environment (2026-12-19).** RAM 15.7 GB, free **0.24–1.34 GB** over four readings (available ≈ 1.05–1.22 GB);
top users: WSL/Docker VM 1.3 GB, VS Code ≈ 1.9 GB, Chrome ≈ 1.6 GB, Malwarebytes, Defender. Disk C: 62 GB free.
Operational CMS: 8 `cms-live` containers up/healthy, `/api/health` ok (database ok, storage s3), ~250 MB total container
memory. No Supabase container is running and its ports are not listening (isolated). Port 3306 is Windows MySQL
(not touched). WSL `Ubuntu` exists (stopped): a possible isolated Linux rehearsal target for step "Linux checks".
Existing images: `conference-cms:candidate` ffac9c868e81 / gateway ec627d28a1fa are **7 days old and predate the
12-15/12-16 commits**, so they must not be reused (step 7 builds fresh ones). `:local` 4f067f48b594, `:previous` /
`:pre-release-20261211` 7602f81ef3a0 are kept.

**Result:** plan step 1 **BLOCKED** (needs ≥ 4000 MB free; light steps need ≥ 1200 MB and are borderline). No test,
build, container, database, grant or e-mail action was run. Nothing operational changed.

**Exact next action:** free memory (close Chrome windows / other apps; not VS Code, not the live CMS), rerun the guard
in the plan's "Memory guard" section, and start at **step 2** (`npx tsc -b`) when it prints ≥ 4000.

## Checkpoint 10 (2026-12-19): final engineering review in progress (FINAL_ENGINEERING_REVIEW.md)

Memory 2.0–2.1 GB free: light work only (no build, browser or container work). Reviewed so far: Live (LiveRoutes,
PollService), AudienceQuestions, AttendanceTickets, RegistrationAttendanceService, AttendanceAdmin (parts), certificate
routes, RateLimit, Db::txRetry callbacks (database-only effects), useLivePoll, CheckInPanel camera code; security greps
(SQL interpolation, XSS sinks, shell, SSRF, unsafe storage keys, secrets in tracked files and full history: none);
schema counts recomputed from current_schema.sql (79/862/164 FK/103 CHECK/318 indexes/24 triggers: all equal the
targets); MANIFEST checksums 7/7 OK; `bash -n` db-changes.sh, cms.sh OK.

Fixes (uncompiled: tsc/Vitest are plan steps 2–4):
1. AttendanceAdmin: a huge `page` made OFFSET a float (`2.3E+20`), an SQL syntax error and a 500; page capped at
   100000 (`php -l` OK).
2. useLivePoll: refresh() while the first request was in flight started a second timer chain (double polling for the
   page's lifetime; reachable from moderator actions after a sort change and AttendanceInsights' refreshKey).
3. CheckInPanel: Stop then Start while the first camera was still starting left the first camera stream running;
   an attempt number lets only the latest start keep its camera.
Next: PHPUnit (light), privilege-definition check (light), remaining review sweeps, FINAL_ENGINEERING_REVIEW.md.

## Checkpoint 11 (2026-12-19): final engineering review complete; feature freeze

FINAL_ENGINEERING_REVIEW.md written (20 sections, every finding classified). Fixes committed in bb73eff (B-1 page cap,
F-1 camera, F-2 polling). Light tests run: PHPUnit 101/101, app-privileges-check PASS, MANIFEST 7/7, schema counts =
targets, bash -n ×2, secret scans (tracked + full history) clean. New operational finding O-1: the live monitoring
profile has been stopped for 13 days (not started: memory, and it needs the owner's decision). FINAL_CONFERENCE_FEATURES_TEST_PLAN.md
updated (files changed 12-19; 199 API checks in step 12; reused 12-19 evidence).
Nothing operational changed; nothing pushed or merged; no e-mail.
**Exact next action:** memory guard ≥ 4000 MB, then plan step 2 (`npx tsc -b`), and continue in order (step 6 done).

## Checkpoint 12 (2026-12-19, later): remaining review findings resolved; development frozen

Memory 2.1–2.4 GB free (light work only). Details: FINAL_ENGINEERING_REVIEW.md addendum A-1…A-6.
- Pagination (B-2): older lists are not affected (validator caps page at 2^53−1, offsets stay int); regression test
  `backend-php/tests/Unit/PaginationBoundsTest.php`; PHPUnit **104/104**.
- Images: 7 pinned in compose.yaml, storage in compose.production.yaml (live keeps its reference until the approved
  release), Trivy in CI and the plan; 8/9 tags verified = digest; `docker compose config` valid; live set unchanged.
- AGENTS.md: PHP backend described as active; all instructions kept; paths and commands verified to exist.
- Monitoring: stopped by design (on demand; Restart CMS stops it; 2026-12-06 13:42, clean exits). Profile `alerts`
  (528 MB limits, no Grafana) prepared; `cms.sh monitor` (safe METRICS_LOG order) and GRAFANA_PASSWORD in `secrets`
  fixed two new server-side gaps (A-5, A-6). Nothing started.
- Test plan: Trivy pin, step 18b (alerts profile on the test copy), Linux `cms.sh monitor` checks, reused evidence.
Nothing operational changed; nothing pushed or merged; no e-mail.
**Exact next action:** memory guard ≥ 4000 MB, then FINAL_CONFERENCE_FEATURES_TEST_PLAN.md step 2 (`npx tsc -b`).

## Checkpoint 13 (2026-12-20): final database engineering review; database development frozen

Memory 0.64–0.94 GB free throughout (below the 1.2 GB light-work floor): static review and file-level checks only; no
database, container, PHPUnit, EXPLAIN or benchmark was started. Report: FINAL_DATABASE_ENGINEERING_REPORT.md.
- **DBE-1 (Medium, fixed):** failed sign-in counter lost updates under simultaneous wrong passwords (lockout leaked about
  5 × parallelism guesses); now one atomic UPDATE. Regression test `FailedLoginCounterTest` (4 tests, SQLite).
- **DBE-2 (Low, fixed):** desk ticket-code lookup used `UPPER(registration_number)` (scanned the conference); now the
  unique index. Same rows (case-insensitive collation). Parity note in PARITY_REPORT.md for both.
- DBE-3…DBE-10 recorded with thresholds, nothing changed (2 statically unused indexes kept pending evidence; report
  exports uncapped; worker claim; session clean-up; wildcard searches; publishDue; connect timeout; performance_schema).
- Prepared, not run: `scale-seed-d.sql` (100k users), `scale-bench.sh` queries 16–19, 7 proposed alert rules (not loaded).
- Checks: schema 79/862/164/103/318/24 = targets; MANIFEST 7/7; app-privileges-check PASS; `php -l` ×4; `bash -n`;
  rule files parse (7 + 15). No schema, index, grant, configuration, live container or e-mail change. Nothing pushed.
- Test plan: step 6 now expects 108; new steps 18c, 24–27 (benchmarks 10k/50k/100k, invisible indexes, report memory,
  read-only live configuration snapshot).
**Exact next action:** memory guard ≥ 4000 MB, then FINAL_CONFERENCE_FEATURES_TEST_PLAN.md step 2; step 6 (PHPUnit,
light) as soon as ≥ 1.2 GB is free.

## Checkpoint 14 (2026-12-20, in progress): code review coverage audit

State is in `docs/code-review/coverage.tsv` (one row per file; regenerate CODE_REVIEW_COVERAGE.md with
`python scripts/docs/code-review-coverage.py render`). Backend complete (243/243 files directly reviewed). Fixes so far
CR-1…CR-20 (php -l only; PHPUnit/contract pending, plan steps 6 and 21), one commit per batch (9b5bff0 … 3a4b25e).
**Resume:** frontend `src/` (lib, components, pages), then configuration, infrastructure, automation, then the final
summary in docs/code-review/header.md and the test-plan update. Memory stayed below 1.2 GB: no tests were run.

## Checkpoint 15 (2026-12-20): code review coverage audit complete; development frozen

CODE_REVIEW_COVERAGE.md (generated from docs/code-review/coverage.tsv). Active scope 584 files / 80,981 lines:
**341 files (58.4 %) directly reviewed, 44,512 lines (55.0 %)**; 27,932 lines read in full. Backend 243/243 (100 %),
frontend 72/261, infrastructure 21/27, configuration 4/8, database 1/19 (change files: automated evidence only),
automation 0/26 (safety scan). 327 test files listed separately. Residual: 185 frontend pages/components and the
operations scripts (pattern/safety scans only).
24 findings: 6 Medium (CR-2, 3, 8, 18, 19, 21), 2 Low–Medium (CR-10, 17), 12 Low, 4 Informational; **20 fixed**
(commits 9b5bff0 … final). Only `php -l` ran (memory 0.6–0.9 GB). Test plan updated (step 6 → 111, manual checks in 17).
Nothing operational changed; nothing pushed or merged; no e-mail.
**Exact next action:** memory guard ≥ 4000 MB, then FINAL_CONFERENCE_FEATURES_TEST_PLAN.md step 2 (`npx tsc -b`);
step 6 (PHPUnit) as soon as ≥ 1.2 GB is free.

## Checkpoint 16 (2026-12-20): responsive and cross-device audit (source review)

RESPONSIVE_COMPATIBILITY_REPORT.md. Memory 1.14–1.16 GB, so no browser, tsc, lint or unit run; source review plus a
syntax check (`ts.transpileModule`) of the changed files. Fixed: R-1 (Medium) phone dialogs use `dvh` so the title and ×
stay on screen with the browser toolbar shown; R-2 minimum widths capped to the row in Speakers, Supporters,
Certificates → Issue and Session panels; R-3 long email wraps on Profile; R-4 **Switch camera** on the check-in
scanner. New spec `e2e/responsiveDevices.spec.ts` (9 extra widths, 5 landscape/zoom viewports, touch, stubbed camera;
44 tests per engine, not run). Test plan step 28 added (all three engines one at a time, manual emulated checks,
screenshots, physical-device checklist). No physical-device claim. Nothing pushed or merged; no e-mail.
**Exact next action:** unchanged: memory guard ≥ 4000 MB, then step 2; step 6 at ≥ 1.2 GB; step 28 after 14–16.

## Checkpoint 17 (2026-12-20, in progress): final verification run (FINAL_CONFERENCE_FEATURES_TEST_PLAN.md)

Resources at start: 4,973 MB free RAM, 69 GB free disk. HEAD 9c43651.

| Step | Command | Result |
|---|---|---|
| 2 | `npx tsc -b --force` (+ `tsc --noEmit --strict` on e2e/responsiveDevices.spec.ts) | PASS, 0 errors |
| 3 | `npm run lint` | PASS, 0 errors / 0 warnings |
| 4 | `npm test` | PASS, 26 files / 164 tests |
| 5 | `npm run build` | PASS; largest change ConvenorPage 291,034 → 312,926 B (+7.5 %), others < 2 % vs 12-09 |
| 6 | `php -l` (261 files); `php -d extension=pdo_sqlite vendor/bin/phpunit` | 0 syntax errors; **111/111, 424 assertions**. Without `-d` 4 errors in FailedLoginCounterTest: the host php.ini does not enable pdo_sqlite (the DLL is present; CI setup-php and the php image include it). Environment note, not a code defect |
| 8a | `npm audit --omit=dev`; `npm audit`; `composer audit` | prod 0; **dev: 1 critical (Vite dev server, GHSA-p4f5-76q4-ffq7)**; **composer: 32 advisories** (Symfony 7.4.24–26 html-sanitizer, http-foundation, http-kernel, mime, mailer, routing, error-handler; guzzle 7.18) published 12-10..17 → fixed by patch/minor updates, commit 86ef230; after: 0 / 0 / 0; tsc, lint, build, Vitest 164/164, PHPUnit 111/111 re-run PASS |
| 7 | `docker build -t conference-cms:candidate .` (rebuilt after 86ef230, 48 s with cache; first build 18 min); gateway `--no-cache-filter gateway` | HEAD 86ef230; `conference-cms:candidate` sha256:218b82e22c47…, Symfony 7.4.27 inside; `conference-cms-gateway:candidate` sha256:63d843a5ee4c…; `:local`/`:previous` untouched |
| 8b | Trivy 0.77.0 (pinned), HIGH/CRITICAL fixable | app candidate **0**; gateway candidate first 6 HIGH (busybox CVE-2026-124747, CVE-2026-38754: cached `apk upgrade` layer) → rebuilt uncached → **0**. Live images (read-only scan): `:local` 7 HIGH (debian), gateway `:local` 6 HIGH (busybox): fixed by releasing the candidate |
| 9 | Redis integration (internal network, throwaway Redis) | up: 6/6 PASS (miss/hit, TTL 1999/2000 ms, lock released, forget, stampede 20 → 1 computation, no secrets in keys); down: 2/2 PASS (database value in 4 ms, forget does not throw) — needed dummy DB/SESSION/origin env vars because the image's production config validation runs first (harness note) |
| — | Memory | after builds/scans the WSL VM held 5.0 GB (page cache), free 0.55 GB → `drop_caches` inside the Docker VM (no container or service stopped) → 3.8–4.3 GB free |
| 10 | `feature-rehearsal.sh` on a copy of live backup 20261220-155918 (verified by the 15:59 task), network-less container | first run FAIL at "schema == current_schema.sql": only the **position** of `registrations_conf_registered_idx` differed (live got it from 2026-12-07 after its FK indexes; MySQL lists non-unique keys in creation order). Test-script defect: comparison made order-insensitive for index lines (as its rollback check already was); `db-changes.sh verify` was already set-based. Re-run **PASS** in 94 s: 71 tables restored, 5 changes 0.6–1.3 s each, existing data unchanged (row hashes), new tables empty, schema == file, CHECK TABLE 79/79, rollback → original definitions and CHECKSUM of all 71 tables identical, re-apply identical, backup round trip identical. Live has 0 registrations/certificates/questions |
| 11a | `app-privileges-check.sh`; MANIFEST checksums recomputed | PASS; 7/7 OK |
| 12 | `feature-env.sh db/api`; `node scripts/test-lab/feature-api.mjs`; `feature-backup.sh` | **199/199** in 218 s (restricted account: UPDATE 73 / DELETE 24); backup/restore PASS (78 tables, 24 triggers, feature rows and 4 certificate files vs `content_sha256`, frozen-options trigger enforced after restore) |
| 13 | `feature-pitr.sh` | first run FAIL: `mysqlbinlog` is not in mysql:8.0 (8.0.46), nothing was replayed. Script defect (first run of this script; the documented procedure and pitr-test.sh already use the Windows 8.0.46 `mysqlbinlog.exe`): fixed the same way, plus decode/replay errors now stop the drill. Re-run **PASS**: 78 tables' checksums == state before the accident, 24 triggers / 164 FK / 317 indexes / 101 checks, restore + replay 11.2 s |
| 14 (attempt 1, invalid) | `lab.sh e2e` with LAB_SCHEMA_CHANGES | **stopped, results discarded** (archived as `test-lab/archive-20261220/invalid-run`): analytics and audience failed with `Unknown column 'voided_at'`. Cause (test lab): `feature-drop-new.sql` did not drop the 12-16 `schema_changes` table, so re-applying 2026-12-16_schema_changes failed and `restore_db` silently skipped the four feature changes; `lab.sh e2e` also ignored restore failures (a deadlock on a restore while stale processes from the stopped run were connected went unnoticed). Every browser run since 12-16 would have been affected (earlier browser evidence is from 12-11, before that table). Fix: table added to the drop list; `restore_db` and `e2e` stop on any restore/change failure. TaskStop left the lab processes running: killed by command line (lab only) |
| 14 (attempt 2, stopped) | same | 4/5 passed (analytics now PASS), audience FAIL 400 "session must fall within the conference dates": the lab's seed dumps were from 12-11 (fixture conference CURDATE()..+3 = 12-11..14). `lab.sh reseed` then failed: import-reference-data.php refused `cms_php_verify` because other lab scripts had granted it ALL on 5 other lab databases (its safety check). Fix: `seed_db` recreates the account with its own database only. Reseeded 12-20 22:15 (conference 12-20..12-23); old dumps archived |
| 14 | Chromium, `lab.sh e2e` (fresh seed 12-20, full feature schema, 1 worker) | **25/25 spec files PASS** after reruns: 23 PASS first time (incl. responsive 54/54, responsiveDevices 36 passed + 8 skipped by design, checkinMethods 3/3, unsavedChanges 4/4, main 19/19, portal 13/13). conferenceFeatures 2 failed: **test defect** (spec written 12-16, never run, expected the pages' own 401 message although both routes have required sign-in since 12-15; corrected to assert the redirect to sign-in and the API's 401) → 6/6. notifications: twice the lab servers did not answer (guard "not a seeded test site"; "Could not reach the server" + ERR_CONNECTION_REFUSED on retry), then PASS 3 times in a row incl. the same ordering twice → lab flake (php -S / vite preview), recorded |
| 15 (partial) | Firefox, `E2E_BROWSERS=firefox lab.sh e2e` | 6/25 spec files PASS (abstractBook, adminPortal, agenda, analytics, audience, badges); **stopped**: Claude Code ended the run for critically low system memory after the computer had slept ~7 h; bulkEmail's worker exited 0xC0000142 (no resources), not a result. Lab processes ended, lab database stopped |

**Stop point (2026-12-21):** free memory 3.2–3.8 GB (< 4 GB). FINAL_RELEASE_READINESS_REPORT.md written: decision
**BLOCKED** (Firefox/WebKit, contract, test copy on the candidate incl. 13b/11b/18b/18c, load, benchmarks 24–27,
branch integration 22, PDF inspection 18, Linux rehearsal, physical devices, UAT).
**Exact next commands** (≥ 4 GB free): `export LAB_SCHEMA_CHANGES="…5 changes…"`; `bash scripts/test-lab/lab.sh reseed`
(the seed conference is dated CURDATE()..+3 from 12-20; after a reseed delete `e2e-passed-firefox.txt`);
`E2E_BROWSERS=firefox bash scripts/test-lab/lab.sh e2e`; then `E2E_BROWSERS=webkit …`; then `lab.sh contract`.

## Checkpoint 18 (2026-12-21): resumed final verification

Start: 2,631 MB free (owner's Chrome ~0.7 GB, Windows Update TiWorker ~0.5 GB), below 4 GB: light stages first.

| Step | Command | Result |
|---|---|---|
| R1 | `lab.sh reseed` | PASS in 16 s; seed conference 2026-12-21..24; Firefox progress archived (its 6 files rerun on the new seed). Chromium results kept: only the seed's dates moved, code unchanged |
| 18 | PDF inspection: lab feature API, `/certificates/manual` (presentation, reviewer) + `/reissue` (long accented name); Chromium PDF viewer screenshots; `pdf-qr.mjs`; `sha256sum` | points 3, 4, 5, 6 PASS; 1 PASS in one reader; **2 FAIL for letters outside Windows-1252** ("Ānanda Śrī" → "?nanda ?r?"): base-14 fonts; same as Node; documented limit was "Devanagari" only and is wider. Not fixed: needs a bundled Unicode font (licence, appearance): owner decision (release issue FV-8). 7 and the second reader: manual. PyMuPDF was blocked by Application Control (not bypassed) |
| 16 | Acceptance pack | ACCEPTANCE_TEST_PACK.md (device table, phone camera 9 points incl. new Switch camera point in QR_ATTENDANCE_GUIDE.md, certificate manual points + FV-8, team UAT, sign-off). Prepared, **not run** (testers) |
| 15 (probe) | `wsl -l -v` | Ubuntu (WSL 2, stopped) available; its Docker would be the same Docker Desktop engine as live → rehearsal only with its own project names and ≥ 4 GB |
| 22 | worktree `../cms-integration` on php-backend (fa80de4); `git merge --no-ff --no-commit conference-features` | merge clean (168 files, 0 conflicts; php-backend is an ancestor: fast-forward possible); `npm ci` 266 packages, tsc, lint, build, Vitest 164/164; `composer install`, `composer validate`, PHPUnit 111/111, `php -l` all of app/bootstrap/config/routes/scripts/tests 0 errors, composer audit 0; compose files valid (scalable + monitoring, vps). **CI defect found:** `scripts/check-route-inventory.php` (CI step "Route inventory") failed with 34 "Unexpected" routes: the 2026-12-15 feature routes were never added to its documented PHP-only list. All 34 are in CONFERENCE_FEATURES_ARCHITECTURE.md §3 → added; check exit 0 (368 canonical + 40 PHP-only) in the main tree and the merged worktree. Merge aborted, worktree removed; php-backend unchanged (fa80de4). Not run locally: the Node reference CI job (server/node_modules), and CI's image start/compose jobs (images built and scanned in step 7) |
| — | server/ (Node reference CI job) `npx tsc -p tsconfig.json --noEmit`, `npm run lint` | PASS / PASS |

**Stop point (2026-12-21 ~07:20):** free memory 2.3–2.7 GB all morning (owner's Chrome ≈ 1.4 GB, VS Code ≈ 1.7 GB,
WSL VM 1.4 GB): heavy stages (Firefox, WebKit, contract, Docker test copy: replicas, failover, Redis, migration 13b/11b,
monitoring 18b/18c, benchmarks 24–27, load, Linux rehearsal in WSL Ubuntu) not started. Report updated (FV-8 open, FV-9
fixed; requirements 23, 30, 31 updated). **Exact next command when ≥ 4 GB is free:** see FINAL_RELEASE_READINESS_REPORT.md
"Stop point" (reseed if a new day, then `E2E_BROWSERS=firefox bash scripts/test-lab/lab.sh e2e`).

## Checkpoint 19 (2026-12-21): owner approvals; Unicode certificate text (FV-8 fixed)

Owner approved closing Chrome (closed with window-close requests, no force-kill: 2.6 → 3.9 GB free) and bundling a
Unicode font. **Library finding:** TCPDF 7 / tc-lib renders Unicode and embeds TrueType, but does not shape
Devanagari (only reorders pre-base vowel signs; no conjuncts, reph, half forms). Fix:
- `UnicodePdf` (extends TCPDF): text outside Windows-1252 in Noto (OFL 1.1, 10 fonts, 3.2 MB definitions + 4 Devanagari
  TTFs in `backend-php/resources/fonts/noto/` with licences and checksums); Devanagari shaped by HarfBuzz `hb-shape`
  (argument vector, code points, 10 s limit; glyphs written via tc-lib's GID encoding with fixed per-glyph ToUnicode,
  logical order, ActualText); Windows-1252 text keeps Times/Helvetica (existing certificates unchanged); names too long
  at 20 pt wrap to two lines; one font for all lines of a name. Image: `libharfbuzz0b` + `hb-shape` copied from a
  bookworm stage (not the cairo/X11 renderer); CI: `libharfbuzz-bin`, `pdo_sqlite`.
- Verified: PHPUnit host 117/117 (1 skip: no hb-shape on Windows) and in the image 7/7 certificate tests incl. shaping;
  11 synthetic samples rendered in the image (`scripts/certificate-samples.php`): text extraction pypdf + pdfminer 11/11
  (all characters; extractors may add a space after a pre-base vowel, ActualText carries the exact text), fingerprints
  11/11, A4 landscape 841.89 × 595.28 pt, 1 page, QR → `/verify/<ID>`: php-qrcode reader 11/11, ZXing-js 10/11 (one
  token's pattern not detected by ZXing-js; valid code); visual check in Chromium (PDFium) and Firefox (pdf.js): English,
  romanised Nepali, Nepali and Hindi Devanagari (conjuncts, reph, matras correct), Spanish, Vietnamese, German, Greek and
  Cyrillic, long name (two lines), mixed script, sans layout. Feature API 199/199 again; manual + reissue with a
  Unicode name through the API: file SHA-256 = `content_sha256` for v1 and v2, PDF text correct.
- Still manual: printing at 100 % on paper, a phone scan, Acrobat. Not covered: Bengali, Tamil, Arabic, CJK (print "?").
| 15 | Firefox (Playwright 1555), `E2E_BROWSERS=firefox lab.sh e2e` after the 12-21 reseed and the FV-8 code | **25/25 spec files** after one rerun: 24 first time (incl. responsive 54/54, responsiveDevices 36 + 8 skipped by design, checkinMethods 3/3, conferenceFeatures 6/6, unsavedChanges 4/4, main 19/19, portal 13/13, uxResilience 5 + 1 skipped); **feedback** failed once (login page did not load in 45 s, then the preview server refused connections on the retry), then **3/3 PASS** in isolation. Second occurrence of this pattern (Chromium notifications 12-20). Investigated: no Application/System crash or resource-exhaustion event, no Firefox process left over, no application error; not reproduced in 6 isolated reruns. **Cause not determined** (lab servers php -S / vite preview vanish without an error). Diagnostics added: `lab.sh` keeps per-spec server logs with the exit status (`logs/servers<tag>/`). Available memory during the run 2.0–3.6 GB |

**Stop point (2026-12-21 ~08:00):** available memory 3.4–3.7 GB for 15 min after the Firefox run (VS Code ≈ 2.5 GB,
WSL VM 1.5 GB, lab MySQL 0.3 GB); WebKit, contract, Docker test copy, load, benchmarks, monitoring and the Linux
rehearsal not started. Report updated (requirements 3, 4, 16, 21, 24, 26, 27; FV-10). Next: FINAL_RELEASE_READINESS_REPORT.md "Stop point".

## Checkpoint 20 (2026-12-21): resumed (0fd9ff4); light stages while memory < 4 GB

Start: 2,673 MB available (owner's Chrome ≈ 1.3 GB and Edge ≈ 0.7 GB open again: not closed, approval was for the earlier
session). Light stages first.

| Item | Command | Result |
|---|---|---|
| 13 | read-only `SELECT … FROM mysql.user`, `SHOW GRANTS`, `SELECT @@…` in cms-live-mysql-1 | **PASS, unchanged since 12-11:** app SELECT+INSERT, UPDATE 70 / DELETE 21 tables (73/24 after the approved feature grants), monitor PROCESS + REPLICATION CLIENT, grafana 8 columns, no root@'%', owner account locked; binlog ON / ROW / 14 d / sync 1 / flush 1. Nothing changed |
| guard | "never issue a corrupted name" | `UnicodePdf::unprintable()` (coverage read from the bundled fonts' own tables, serif ∩ sans), `UnprintableTextError` (400), check in `CertificatePdf::render` and before `issue()` takes a number; bulk generate and best paper skip and report `unprintable` (key only when non-empty); convenor page shows the names. Tests: PHPUnit 119/119 (1 skip), new cases supported/unsupported scripts, refusal, conference name; API suite +2 (manual issue 400 with no row and no number used; bulk generation reports the person, issues the others) → **201/201**; Vitest note 3 tests |
| FV-11 | QR decoding | the API suite's certificate QR check failed once (random token). Investigation: the embedded QR is valid (php-qrcode reader exact; ZBar `zbarimg` 400/400 of 200 server ticket + 200 certificate codes), but **ZXing-JS 0.23 (the app's own check-in decoder) read only 192/200 server ticket PNGs and 184/200 certificate codes** (finder not found 22, checksum 1, format 1); its PURE_BARCODE mode reads all. Application defect in "Upload QR image" check-in (about 1 in 25 downloaded ticket PNGs). Fix: `qrDecode.ts` retries in pure-barcode mode → app decoder **200/200 and 200/200**; 3 failing server tickets kept as Vitest fixtures; `pdf-qr.mjs` same fallback (samples 11/11). The **live camera path** cannot use pure mode (frames are not pure images): physical test with many tickets (ACCEPTANCE_TEST_PACK.md §2) |
| docs | CERTIFICATE_VERIFICATION_GUIDE.md "Unicode names" | supported scripts; refused scripts and how each path answers; badges, abstract book and reports still base-14 |

## Checkpoint 21 (2026-12-21): owner closed-browser approval; heavy stages

Chrome closed (window close), Edge windows and its 9 background processes closed (owner-approved; msedgewebview2 of
other apps untouched): available 3.85 → **4.28 GB**.

| Step | Command | Result |
|---|---|---|
| 1 | `docker build -t conference-cms:candidate .`; `docker build --target gateway --no-cache-filter gateway -t conference-cms-gateway:candidate .` (HEAD 4d2a106) | app sha256:4bbb28695c94…, gateway sha256:ecff521e5ccc…; both contain the 12-21 code (UnprintableTextError, hb-shape 6.0.0; convenor bundle with the "cannot print" note) |
| 2 | Trivy 0.77.0 HIGH/CRITICAL fixable | **0 / 0** |
| 3 | certificate tests and samples inside the app image | CertificateUnicodeTest + PdfFontsTest **9/9** (incl. Devanagari shaping, refusals); 11 samples: text extraction 11/11, QR 11/11; visual identical to the verified rendering |
| 4 | Affected specs after the QR decoder / certificate changes: `checkinMethods`, `conferenceFeatures`, `convenorPortal` in Chromium and Firefox | **all PASS** (3/3, 6/6, 7/7 in each) |
| 5 | WebKit (Playwright 2370, Windows), `E2E_BROWSERS=webkit lab.sh e2e` | first run 23/25; **after fixes 25/25**: `responsive` 54/54, `responsiveDevices` 35 passed + 9 skipped (8 drawer cases at desktop widths, 1 camera: WebKit on Windows has no MediaStream / captureStream / mediaDevices, checked) |
| FV-10 | **root cause found** with the per-spec logs | WebKit `responsive`: preview exited with status 0 at 12:45:10 while the spec and the API ran until 12:50:27 (in the 24 other specs both stop together at spec end). Vite stops its server when its standard input ends (`process.stdin.on('end')`, off only with `CI=true`); the background preview inherited the shell's input. Fix: `CI=true` for the lab preview only. Not an application defect (production: nginx + PHP-FPM). Explains Chromium notifications, Firefox feedback and WebKit responsive |
| FV-13 | test defect in `responsiveDevices.spec.ts` (written 12-20) | `goToSection` checked the menu toggle with `isVisible()` once and clicked an off-screen drawer link (WebKit timing) → viewport-based check like `responsive.spec.ts`; camera case skipped on Windows WebKit with the reason. Re-run: Chromium 36 + 8 skipped, Firefox 36 + 8 skipped, WebKit 35 + 9 skipped |
| 6 / 21 | Node/PHP contract, `lab.sh contract` (all 88 scenarios, full feature schema) | **87/88 identical**; 71 differs as documented (concurrent upload: Node 500 deadlock, PHP 201; step #14 follows from the version numbers); 100 (CR-18) identical with these fixtures |
| 7 / 13b | test copy (cms-scalable): `scalable.ps1 backup` (20261221-134612); `db-changes.sh … precheck` OK; 5 × `CMS_CHANGE_APPROVED=<id> … apply next --backup` | 2026-12-16_schema_changes 5 s, attendance 5 s, certificates 4 s, live_qa_polls 3 s, feature_indexes 2 s, each "structure verified"; `verify`: expected state, CHECK TABLE 18/18; `adopt` (approval token) recorded 12-07 and 12-08; status **7 of 7** (structure and record) |
| 8 / 11b | `db-hardening.ps1 feature-grants -Apply` then `status` (test copy) | app account **UPDATE 73 / DELETE 24** tables (= app-privileges.txt); binlog ON 14 d, sync 1, flush 1; monitor account max 3 connections |
| — | candidate on the test copy: compose override (gateway, app, worker, scheduler → `:candidate`; scratch file, never live.yaml) | 9 containers up, app ×2 and gateway healthy, `/api/health` 200; email to the local mail catcher only (EMAIL_MODE smtp → mail-catcher, recipients @example.com/@example.test/@test.local) |
| 9 | 20 requests through the gateway with `X-Served-By` | 10 / 10 split across both replicas |
| 10 | `docker stop` app-9 during 40 requests; restart; PHP-FPM master killed (`kill -9`) in app-10 during 60 requests | **40/40 and 60/60 HTTP 200** during the failures; stopped replica healthy ~8 s after start; crashed replica restarted automatically by Docker (restart count 0 → 1, `unless-stopped`) and healthy within seconds; even split afterwards. (`docker kill` is a deliberate stop for Docker and is not restarted: documented Docker behaviour, not a defect) |
| 11 / 18 | shared rate limit through both replicas; Redis stopped and started | public verification (60 / 10 min / IP, Redis): 70 requests → **60 × 200 (29 + 31 by replica), first 429 at request 61** (one shared counter); Redis down: public pages 20/20 200 (≤ 0.06 s), verification served, each replica logs once "Redis is unavailable; this server is counting rate limits by itself"; Redis back healthy, 10/10 200. LiveCache up/down already PASS 12-20 (code unchanged) |
| 12 | worker: stopped, password reset requested for a synthetic account, worker started; scheduler restarted | email `password_reset` stayed **queued** while the worker was down (catcher 0); **sent ~4 s after the worker started**, catcher 1 message to e2e-author@example.com "Reset your password" (local catcher only); scheduler: 11 jobs in 30 min, 0 failures; after `docker restart` the next minute's jobs ran (08:11:00 DONE) |

**Stop point (2026-12-21 ~14:45):** available memory 3.7–3.8 GB with the test copy running (worker, scheduler and mail
catcher paused for the load test: still < 4 GB after 15 min). Load test, monitoring, benchmarks and the Linux rehearsal
not started. Test copy stopped (volumes kept: migrated 7/7, grants 73/24); `deploy/scalable/candidate.yaml` added (test
copy only) so the same setup restarts with one command. Exact next commands: FINAL_RELEASE_READINESS_REPORT.md "Stop point".

## Checkpoint 22 (2026-12-21): load, resilience

Available 4,175 MB at start; candidate images reused (no app/image change since 4d2a106); test copy started with
`deploy/scalable/candidate.yaml` (still 7/7, CHECK TABLE OK).

| Step | Command | Result |
|---|---|---|
| 13 / 19 | `& .\scripts\run-load-tests.ps1 -Label candidate-20261221 -Levels 10,25,50,100,250` (adds the 10k data set) | run 1: 20 / 51 / 103 / 205 / 507 req/s, p95 34–38 ms, but **1.4–1.6 % errors at every level** → investigated: all failures were `POST …/submissions` 409 `conference_ended` (gateway log 536 × 409; reproduced): the test copy's synthetic e2e-conf ran 12-11..14. Correct guard behaviour, stale fixture, not a regression. Fixture made current (12-21..24, test copy only) |
| 13 / 19 | rerun `-Label candidate-20261221-current` + `-repeat 250,250` | **0 % errors at every level**: 10: 20.4 req/s p95 36 / p99 47 ms; 25: 51.6, 34 / 44; 50: 101.9, 24 / 31; 100: 210, 26 / 34; 250: 484.1, 121 / 175 (repeats 499.7 req/s p95 116 / p99 185 and 505.6, 65 / 120). App CPU 129–616 %, app memory 106–155 MB, MySQL CPU 14–365 %, host free ≥ 2.5 GB. vs 12-09 candidate: equal throughput and errors; p95/p99 ≤ 100 users equal or better; at 250 the tail varies 65–121 ms (12-09: 48–59 ms; baseline repeat 234 ms). Server-side per type at 250: slowdown spread over all request types (reads p95 86–107 ms), not the CR-9 author lock (draft p95 123 ms). Recorded as variance under host CPU contention (k6, VS Code, stack on one machine); durable binlog (sync 1, enabled 12-11 after the 12-09 baseline) is a likely contributor. No functional regression |
| R-MySQL | test-copy MySQL stopped and started | pages fast generic 500 (≤ 0.03 s, no internals), health 503, no container crash; MySQL healthy ~8 s, **10/10 200 immediately**; registrations 8000 / submissions 3295 / email_logs 50002 unchanged, CHECK TABLE 5/5 OK, no new or duplicate email or registration; worker logged 2 batch errors during the outage, heartbeat and batches resumed after (11:16:43). A new email stayed queued because the daily limit (300) was used by the 50,000 synthetic "sent" rows of the load data set (correct quota stop; sending verified before the load data) |
| R-storage | test-copy object storage stopped and started | upload during the outage: generic 500 in 0.1 s, **no partial record** (photo_path unchanged), pages 200; after restart the same upload succeeded and `/files/public/…` served 200 image/png; log names the S3 PutObject failure |
| 14 / 18b | test copy stopped → 4,043 MB available → started with `--profile monitoring` (log-exporter first; METRICS_LOG given only in the shell environment, scalable.env not edited) | 16 containers up, health 200; Prometheus: **6/6 targets up** (web log, php ×2 via fpm-status, mysql, redis, containers), **15/15 rules loaded**, none firing; series present: `cms_http_response_count_total`, `phpfpm_up` 1/1, `mysql_up` 1, `mysql_global_status_threads_connected`, `redis_up` 1, `redis_connected_clients`, container CPU/memory; Grafana: dashboard "Conference CMS" (23 panels), data sources `db` (restricted grafana account) "Database Connection OK" and `prom` OK |
| alert | test-copy MySQL stopped ~2.5 min | **DatabaseDown** inactive → pending (~30 s) → **firing** (after its 1 m) → inactive ~1 min after MySQL restarted; no other alert; active alerts empty afterwards |
| 18c | `promtool check rules` (pinned Prometheus image, no network); temporary 2nd mysqld-exporter on the test-copy network with `--collect.info_schema.innodb_metrics --collect.binlog_size`, same restricted account (settings copied, not displayed), removed after | alert-rules.yml 15 SUCCESS, alert-rules-database.proposed.yml **7 SUCCESS**; `mysql_binlog_size_bytes` 6.97e7 and `…_lock_deadlocks_total` 0 available with PROCESS + REPLICATION CLIENT. Enabling the two collectors on the real exporter = owner decision (proposal unchanged) |
| accounts | `SHOW GRANTS` test copy | monitor: PROCESS, REPLICATION CLIENT only (used by the exporter); grafana: SELECT on 5 + 3 columns only |
| off | monitoring containers stopped, gateway recreated | METRICS_LOG empty in scalable.env and in the gateway, health 200 |

## Checkpoint 23 (2026-12-23): recovery, SEO implementation, lab verification

Start: HEAD 6f390e0 (after a252768: 97b9d04 load 10–250 + MySQL/storage outages PASS, 6f390e0 monitoring/alerts PASS;
both recorded in checkpoint 22 but not yet in FINAL_RELEASE_READINESS_REPORT.md). Uncommitted at start (preserved, not
touched): `PRODUCTION_READINESS_PROGRESS.md` (12-11 notes), `docs/university-submission/` (unpublished). Available memory
2.2–2.9 GB all session (below the 4 GB floor): candidate rebuild, test-copy stages, benchmarks 24–26 and the Linux
rehearsal not started. Live: 8/8 containers up/healthy, not touched.

Recovered open items: benchmarks B/C/D + unused indexes + report-export memory (test plan steps 24–26), Linux rehearsal,
candidate rebuild after new changes, final package; new: SEO (phases 5–20).

| Step | Command / evidence | Result |
|---|---|---|
| S1 | audit (SEO_AUDIT_REPORT.md) | every address = same index.html + 200: soft 404s, home title/OG on conference pages, og:image on the retired Vercel domain, no robots policy by environment, stale titles leaked by page clean-ups |
| S2 | implementation (f78f79d) | `App\Modules\Seo` + nginx `@page`/`@shell`, client `SeoRouteManager` |
| S3 | `php vendor/bin/phpunit` | 163 tests, 1 skip (hb-shape on Windows); SeoTest 44/44; route inventory exit 0 (368 + 44 PHP-only) |
| S4 | `npx tsc -b`, `npm run lint`, `npx vitest run`, `npm run build` | 0 errors; 0 problems; 231/231 (seoRoutes 61); build OK, markers kept |
| S5 | lab MySQL 127.0.0.1:3399, `conference_cms_php_feat` + synthetic SEO fixtures (hostile name, venue, organiser, keynote, hidden speaker, draft, deleted); scratch PHP on 4390 | statuses 200/301/404 as designed; escaping holds; **defect SEO-1: sitemap 503 on MySQL** (DATETIME arrives as DateTimeImmutable) → fixed (3eacecb), production-mode sitemap valid XML, draft/deleted excluded, Host header ignored, SEO_EXCLUDE_SLUGS works |
| S6 | throwaway internal-network stack (nginx-unprivileged 1.31 gateway + candidate app image running this branch's `app/`, no DB, no ports) | `nginx -t` OK; /api `X-Robots-Tag: noindex`; DB outage → 503 + Retry-After + app shell; FPM stopped → shell 503 noindex with security headers; page TTFB median 12.3 ms vs 2.4 ms static (p99 22 ms); removed after |
| S7 | `e2e/seo.spec.ts` via scratch proxy (built files, else PHP) | 6/6 Chromium, Firefox, WebKit |
| S8 | `main`, `conferenceFeatures`, `adminPortal` (Chromium) | 30/30 |
| S9 | lab performance (Playwright Chromium, Moto G4, 4× CPU, 150 ms / 1.6 Mbit/s; medians of 3) | home LCP 1.84 s CLS 0.054 TBT 34 ms; privacy 1.91 s; conference 2.55 s → **2.34 s** after 8d07f1c (chunk + data together); `<link rel=preload>` rejected: WebKit fetched twice; INP proxy (FAQ tap) 104 ms |
| — | test-environment note | a rerun of `main` and a first `responsive`+`usabilityAudit` run failed at sign-in: "Too many attempts" (20 per 15 min) because the scratch server ran in development mode; the lab's browser runs use NODE_ENV=test. Rerun in test mode |
| S10 | `responsive` + `usabilityAudit` (Chromium, scratch server in test mode) | 65/65 |
| S11 | rendered audit 360/1440 px of 6 public pages | 1 h1 each, no heading skips, all img alt, no vague links, no unnamed controls, no overflow; small targets = spaced footer lists / inline links |
| 24 (B) | `scale-bench.sh cms-scalable-mysql-1 <root pw from the container env, not displayed> B-20261223` (test copy, 10,007 users) | 19 shapes within recorded ranges (01 15.6 ms; 09/10/15 ≈ 0 with indexes; 13 3.3 ms: 295 synthetic load drafts); 16 = 17 same row; EXPLAIN ANALYZE 16 9.5 ms filter vs 17 const (0.4 µs); 18/19 index-bounded; SEO lookup `ref` slug idx, sitemap 1.25 ms at 301 conferences. C/D + 25 not run (memory) |
| 27 | read-only `SELECT @@…` on cms-live-mysql-1 | identical to FINAL_DATABASE_ENGINEERING_REPORT.md §7 (256 MB, 80, PS off, binlog ON/ROW/14 d, 1/1, 50 s, 100 MB redo, 16 MB tmp, RR, slow 0.5 s) |
| 26 | lab `conference_cms_php_scale` (feat-conf 10,006 registrations), temporary lab read account (dropped), one CLI process per export | CSV ≤ 0.54 s / ≤ 54 MB; **XLSX registrations 49 s, attendance 260 s (> 130 s gateway timeout)** → DBE-4 fixed (ea6f4c9): 3.8 s / 6.1 s, 11/11 workbook parts identical, peak 156 / 252 MB unchanged; attendance page export 3.1 s / 108 MB |
| contract | `lab.sh sync`; `lab.sh contract 95-reports`, `00-foundation` | 20/20, 25/25 (first 95 run was on the stale lab copy: discarded) |
| audits | npm audit (prod/all), composer audit | 2 new advisories (12-22): es-toolkit high, commonmark medium → FV-14 lockfile updates (491427e) → 0/0/0; Vitest 231, build, PHPUnit 163, analytics 2/2, seo under preview 2 + 4 skipped by design |
| integration | `git merge-base --is-ancestor php-backend conference-features` | yes (fast-forward, 79 commits) |
| docs | SEO_AUDIT_REPORT, SEO_IMPLEMENTATION_GUIDE, SEO_ROUTE_INVENTORY, SEO_TEST_REPORT, SEO_PRODUCTION_CHECKLIST; readiness report reconciled (31 + SEO matrix); PARITY_REPORT | written |

**Stop point (2026-12-23):** available memory 2.2–2.9 GB all session; no application was closed. Not started: candidate
rebuild + Trivy (16), Docker test-copy re-run of the affected specs incl. `seo` (17, S18), Firefox/WebKit re-run of
`usabilityAudit`/`responsive` (3), benchmarks C/D + step 25 (11), Linux rehearsal (29). Exact commands:
FINAL_RELEASE_READINESS_REPORT.md "Stop point". Lab MySQL on 3399 stopped again (`lab.sh down`); synthetic SEO fixtures removed; scratch servers stopped; throwaway containers removed.

**Addendum (2026-12-23, after the stop point above):** review of the release path found **SEO-5** (design, new code):
`Switch-Version` starts new PHP copies first and recreates the gateway last, so PHP-made pages could name asset files the
old gateway lacks for up to a minute. Fixed: the web stage writes `dist/_shell-assets.html`; nginx (`@page`, `ssi on`,
FastCGI parameter via a server-level variable) includes it in place of PHP's asset tags. Verified: PHPUnit 166 (SeoTest
47), route inventory 0, `nginx -t`, throwaway stack with deliberately mismatched builds (200/404/503 pages all name the
gateway's 6 assets, 0 stale, fragment 404 from outside), busybox grep identical. Trade-off: no 304 for pages through SSI.

### 2026-12-23 — resume attempt (no stage started)

Free memory at start 2.3 GB. With the owner's approval Chrome was closed (all processes): free memory rose to
3.83–3.87 GB and stayed there for a minute (VS Code ≈ 1.9 GB, WSL/Docker VM ≈ 1.9 GB, which runs the operational copy
and was not touched). Below the 4 GB floor, so no heavy stage was started; the list and commands in
FINAL_RELEASE_READINESS_REPORT.md "Stop point" are unchanged. Decision: still BLOCKED.
After the owner closed a VS Code window: 3.42–3.51 GB free over a minute (VS Code processes total ≈ 3.3 GB, up from
≈ 1.9 GB before). Still below 4 GB; nothing started.
Owner asked Claude to free memory itself. This session runs inside VS Code (claude.exe <- VS Code terminal), so VS Code
was not closed. Stopped VS Code's Pylance and TypeScript language servers (≈ 1.1 GB): VS Code restarted them within a
minute. Restarted Windows Explorer (575 → 240 MB): free memory peaked at 4.04 GB and fell back to 3.42–3.49 GB within
45 s. No stable 4 GB; nothing started. Remaining large users: VS Code ≈ 3 GB (hosts this session), WSL/Docker VM ≈ 1.9 GB
(operational copy; not touched), Malwarebytes and Defender (not touched).

### 2026-12-23 — checkpoint 24 (session restarted outside VS Code; 5.6–5.8 GB free)

| Stage | Result |
|---|---|
| 1 Candidate images from HEAD (b46b36a) | `conference-cms:candidate` sha256:9173d543…, `conference-cms-gateway:candidate` sha256:fbed2144… (gateway stage uncached); 12-21 images kept as `:candidate-20261221`; `nginx -t` OK in the image, `/var/www/web/_shell-assets.html` present |
| 1 Trivy 0.77.0 (pinned digest), HIGH/CRITICAL fixable | app (debian 12.15) **0**, gateway (alpine 3.24.2) **0** (JSON count) |
| 1 Certificate tests in the app image (image PHP 8.3.38 + hb-shape, network none) | CertificateUnicodeTest + PdfFontsTest **9/9** |
| 2 SEO in the final images: test copy (`cms-scalable`, port 8090) on both candidates, all services healthy | statuses `/` 200, `/c/e2e-conf` 200, `/c/nope` 404, `/no-such-page` 404, `/author` 301, `/C/E2E-CONF` and `/c/e2e-conf/` 301 → `/c/e2e-conf`, `/privacy` 200, `/robots.txt` 200 `Disallow: /` + X-Robots-Tag noindex, `/sitemap.xml` 404 (non-production, by design), `/api/health` X-Robots-Tag noindex, `/verify/…` noindex and no canonical, `/reset-password?token=…` noindex, token not echoed; `Host`/`X-Forwarded-Host: evil.example` not reflected; one `<title>` and one robots meta; JSON-LD parses (home WebSite+Organization, conference WebPage; no Event because no test-copy conference has a venue — 0 of 301, by design); page headers CSP/HSTS/Permissions/Referrer/nosniff, `no-cache`, no Set-Cookie; **SSI resolved** (no `<!--#` left), all 6 asset URLs 200 from this gateway. SeoTest with the image's PHP (intl present, network none) **47/47, 303 assertions** (production indexing, Event, escaping, sitemap). Doc fix: SEO_IMPLEMENTATION_GUIDE §5 said "no canonical on non-indexable pages"; code and tests mean private pages (wording corrected, no code change) |
| 3 Affected specs through the Docker candidate (`lab.sh e2e-docker`, `LAB_RUN_TAG=seo`, Chromium, 1 worker) | first run: 100/101 — `conferenceFeatures` "unknown ID says Not recognised" failed: `/api/certificates/verify/…` 500 `Unknown column 'c.version'`. **Cause (FV-15, test harness):** `e2e-docker` seeds `verify.sql` (a pre-12-15 dump that drops and recreates every table) and, unlike `restore_db`, never re-applied the reviewed changes, so the test copy fell back to the old structure while `schema_changes` still listed them. Fix in `scripts/test-lab/lab.sh`: after the seed, the new feature tables are dropped and `LAB_SCHEMA_CHANGES` re-applied (tracking change skipped, the test copy keeps its `schema_changes` records); seed output silenced. Earlier Docker runs (12-10/11) predate the changes and are unaffected. Rerun of all six: **adminPortal 5, conferenceFeatures 6, main 19, responsive 54, seo 6, usabilityAudit 11 = 101/101**; test copy afterwards: `certificates.version` present, both lifecycle triggers, 7 change records |
| 4 Firefox and WebKit re-runs on the Docker candidate (`playwright.crossbrowser.config.ts`, changes re-applied) | Firefox: responsive **54/54**, usabilityAudit **11/11**; WebKit: responsive **54/54**, usabilityAudit **11/11** (seo 6/6 in all three engines was already verified on 12-23) |
| 5 Benchmarks C/D (step 24) | Throwaway `db-scale-cd-20261223` (mysql:8.0 = test copy's image, `--network none`, 1 GB, 256 MB pool, random password never shown) restored from test-copy backup 20261209-185328 (SHA-256 verified; 10,048 users — the newest backup with the load data: the e2e-docker reseeds of stage 3 had replaced the test copy's B data) + the 5 reviewed changes (79 tables, 24 triggers = test copy). **C** (`scale-seed-c.sql`, 47 s): 50,048 users, 502 conferences, 199,936 registrations, 49,741 submissions, 1,000,236 audit, 200,303 e-mails — 19 shapes: 01 10.3 ms, 11 12.4, 12 5.6, 05 3.2, 03 3.0, 16 2.1, rest ≤ 1.4. **D** (`scale-seed-d.sql`, 15 s, first run): 100,048 users, 299,848 registrations, 220,303 e-mails (2,020 final failures), 100,067 sessions; 435 MB data + 877 MB indexes — 01 10.1, 11 12.9, 19 12.9 ms (DBE-6 threshold 1 s: far below), 05 6.5, 12 6.3, 03 4.0, 16 2.6, 02 1.0, rest ≤ 0.8 and **18 118.6 ms (DBE-5 threshold 20 ms: exceeded)**. 16 and 17 return the same row at C and D; 17 "rows fetched before execution" (≈ 0.5 µs), 16 filter over the conference's rows (2.4–2.5 ms). **DBE-5 → defect FV-16:** at D the optimizer walks `email_logs_queued_idx` in date order, reading 203,605 rows to find 20 (estimate 2,103: it cannot see that the failed rows are final); with the real `FOR UPDATE SKIP LOCKED` every 10-second poll took 182 ms holding **407,481 row locks** (stalling e-mail inserts). Fix (bb25670, code only): `FORCE INDEX (email_logs_queue_idx)` — the index is in the base schema and on live (read-only check): 5.7 ms, 4,169 locks, identical ids; conference-scoped form 4.2 ms; bench 18 at D 1.57 ms. PHPUnit 166 (1 skip) with `-d extension=pdo_sqlite` (this terminal's PHP does not load it; the 4 "could not find driver" errors without it are environmental). App candidate rebuilt (sha256:2af64ffe…), Trivy 0, hint present in the image |
| 6 Unused indexes (step 25) | D copy: both `submission_authors_email_idx` and `submissions_title_ft` made INVISIBLE (MySQL accepts it for FULLTEXT); 19 shapes within ±1 ms (noise), query 13 plan unchanged (`submissions_created_by_idx`, `submission_authors_user_idx`). D data loaded into the test copy (its 7 `schema_changes` records kept), MySQL restarted with `performance_schema=ON` (temporary override outside the repository), candidate images, counters reset, 250-user profile twice: run 1 **1.5 % errors = 310 × 409 `conference_ended`** (the 12-09 data's e2e conference ended 12-11: the guard is right; data artefact), conference re-dated to today..+3 (synthetic), run 2: **511 req/s, median 8, p95 37, p99 52 ms, 0 % errors**, app CPU 410 %, MySQL 253 %, host ≥ 5.1 GB free; deadlocks 0, lock timeouts 0, max row-lock wait 12 ms. Over both runs (≈ 41k requests): both indexes **0 reads**, listed by `sys.schema_unused_indexes`; `email_logs_queue_idx` 34,748 reads (worker + health). **Outcome: removal proposal for the owner** (one reviewed change + rollback via `db-changes.sh`; not written, not applied). Test copy afterwards: normal MySQL options (`performance_schema=OFF`), app services stopped, holds the D data set; throwaway container, its volume and the password file removed. Memory: the Docker VM's clean file cache was dropped once (`drop_caches`, no container changed) — 3.7 → 5.6 GB free |
| 7 Isolated Linux rehearsal of `deploy/production/cms.sh` | Ubuntu 24.04.5 userland (bash 5.2, Docker CLI 29.10.2, Compose v5.8.1 = this computer's) in a tool container on the same engine through its socket (WSL Ubuntu has no Docker integration; enabling it would change Docker Desktop settings, so not done). Fresh `git clone` of HEAD (Linux line endings, 0 CR in cms.sh), project `cms-rehearsal`, own env/backup/home folders on the engine host's disk (first attempt on its `/tmp`: `noexec` tmpfs, artefact), candidate images via the clone's compose file only (`:local`/`:previous` never built or re-tagged; `update`/`rollback` deliberately not run: they re-tag the live copy's images), Caddy on 127.0.0.1:8180/8443 (local certificate), worker off, dummy Brevo key, synthetic test-copy backup 20261221-134612. **Defects found and fixed:** FV-17 `init` left the init folder root-owned (700): MySQL's entrypoint (uid 999) could not list it, first start failed (e9a9b8a); FV-18 `grants` checked only the first table (`docker compose exec` in the `while read` loop consumed stdin) → on a server the least-privilege grants would silently stay incomplete; `email`/`grants` printed NULL (b42047a); FV-19 `container-stats` inherited the app image's health check (port 10000): always unhealthy, `monitor alerts/full` exit 1 and `health` NOT OK while monitoring runs (615c4b1). **Results after the fixes:** `secrets` 9 generated; `init`; `up` (binlog 14 days, health JSON over HTTPS); `migrate` (checksums, restore, `grants --apply` 91 changes → UPDATE 70 / DELETE 21 tables, monitor accounts, files, e-mail cut-off set); `status`, `health` OK; `email` read-only; `grants` exact; `monitor-accounts` (PROCESS/REPLICATION CLIENT; column-level SELECT); `backup` OK (no off-site: no restic.env); `verify` 71/14/148 = running, all row counts equal; `schema status` 2 of 7 → `precheck` OK → 5 × `apply next` (rehearsal database; tokens set for it) each "structure verified" → `adopt` 12-07/12-08 → `verify` expected state, CHECK TABLE 18/18 → 7 of 7; `grants --apply` 6 → UPDATE 73 / DELETE 24 (= the test copy's 12-21 feature grants); `monitor alerts` exit 0, 6/6 targets up, 15 alert rules, no Grafana; `monitor status`; `monitor full` all healthy; `monitor off` → `health` OK at every step; `schedule` wrote /etc/cron.d/conference-cms (backup 02:30, verify Sun 04:00, health */5, disk hourly) + logrotate. Production mode through Caddy: only Caddy publishes (loopback here); MySQL accounts: app, locked owner, 2 monitor accounts, `root@127.0.0.1`, `root@localhost`, **no root@'%'**; `/` 200, `/c/e2e-conf` 200, `/c/nope` 404, `/author` 301, robots `Disallow: /`, sitemap 404; HSTS 2 years, CSP, SAMEORIGIN, nosniff, referrer; canonical `https://localhost:8443/c/e2e-conf`, noindex; sign-in of an unconfirmed synthetic user 403 `email_not_verified` (production policy), after confirming it 200 with `HttpOnly; Secure; SameSite=Lax`; cross-origin write 403; `SEO_INDEXING=true` on a non-public host: still `Disallow: /`, sitemap 404, X-Robots-Tag noindex (robots text then says "SEO_INDEXING is off": wording only). Torn down: containers, volumes, networks, tool image, folders; test copy MySQL restarted; live untouched |
| 8/9 Final integrated candidate | Changed since stage 4: the worker claim (FV-16, in the rebuilt app image) and deployment files (not in the images). `bulkEmail` on the Docker candidate PASS and the worker of image 2af64ffe delivered 2/2 to the test copy's catcher (0 queued, 0 errors); failover: one FPM copy stopped during 160 requests → 160 × 200; both stopped → gateway shell 503, Retry-After 60, no-store, noindex, API 502; recovery 200 (5 × 429 on `/api/health` = its rate limit); test copy back to MySQL only. (Free memory 3.87–3.95 GB at the start of these two light checks.) |
| 10/11 Reconciliation and package | FINAL_RELEASE_READINESS_REPORT.md: requirements 1–30 **PASS** (20/21/23/26 with physical or manual parts open), 31 requires physical devices and testers; SEO S1–S18 **PASS** (S9/S10/S15 parts require public hosting), S17 N/A, S19 requires owner approval + hosting; **release approval package issued** for the owner's decision (images, commit, migration order, grants, checks, rollback, GitHub plan, optional index removal). Also updated: SEO_TEST_REPORT §7, DATABASE_BENCHMARK_REPORT §5b, FINAL_DATABASE_ENGINEERING_REPORT DBE-3/DBE-5, PUBLIC_DEPLOYMENT_PLAN §14 |

**Development frozen (2026-12-23, checkpoint 24).** No further change without the owner. Open, outside automation:
physical-device checklist and UAT (requirement 31; ACCEPTANCE_TEST_PACK.md), public-hosting items (Let's Encrypt, Brevo
delivery and webhook, restic to real storage, `cms.sh update`/`rollback` on the server, Google rendering, rich-result
and preview validators, field Core Web Vitals) and every approval in FINAL_RELEASE_READINESS_REPORT.md "Required
approvals" (push, merge, live backup + schema changes + grants + update, public deployment, indexing, analytics).

## Checkpoint 25 (2026-12-23 evening): release preparation; development stays frozen

The owner accepted the checkpoint-24 results as the basis for release preparation. No feature, design, technology or
architecture change; no live container, operational database, Windows MySQL 3306 or SewaSathi change; nothing pushed
or merged; no real e-mail; indexing off. Free memory before each heavy step:
- 4.16–4.34 GB for the image check and the UAT restore;
- 3.25 GB at the start of the Windows switch rehearsal (the test copy was running; recorded honestly, below the
  owner's 4 GB floor);
- 6.10 GB after the owner approved closing Chrome and closed VS Code, then 4.02 GB at the restart of the Linux
  rehearsal.

A first Linux attempt was stopped at 2.57 GB, before any step ran.

| Stage | Result |
|---|---|
| 1 Release candidate | HEAD 533e289; `:candidate` images 2af64ffe6e19 (built 10:13 UTC, 1 min after bb25670; the FV-16 query is in the image) and fbed2144ed0a; commits after bb25670/b46b36a change no file in the build context. A cached rebuild under a check tag gave **identical layers and config but different IDs** (check tags removed): the release must switch to the verified images by tag, not rebuild. The 2 unused indexes are kept (owner) |
| 2 UAT environment | test copy restored from UAT baseline 2 (12-11, same structure as live: 2 of 7) on the old `:local` images; `scalable.ps1 backup` 20261223-190159; db-changes.sh precheck OK; the 5 changes applied in 5/4/4/3/2 s, health 200 after each with the old application running; adopt; verify = expected state after 7, CHECK TABLE 18/18; status 7/7; `db-hardening.ps1 feature-grants -Apply` → UPDATE 73 / DELETE 24. Test copy then on `candidate.yaml`; `uat-setup.mjs` 12/12 sign-ins. **`start-uat.bat`** (tested). Baseline 3 = 20261223-192117 (KEEP.txt). E-mail of the test copy goes only to its catcher (SMTP host fixed in compose.yaml, allow-list @example.com/.test/test.local); ports loopback only |
| 3 Team UAT | UAT_GUIDE.md +26 lifecycle cases (E-1…E-7 conference creation, convenor appointment, team roles, date move for event-day tests; S-6, D-6, N-6/7, A-6/7) + QC (9), DV (9), CA (8); `uat-tracker.py` accepts two-letter IDs; UAT_TRACKER.xlsx and UAT_ROLE_INSTRUCTIONS.md regenerated: 120 scenarios, 0 results. Checked against the code: live questions open only from the session start and sessions must fall within the conference dates (E-7); a convenor can move the dates (tested on the synthetic second conference, then restored); check-in works on any day |
| 4 Physical devices | PHYSICAL_DEVICE_TEST_PLAN.md (emulated vs physical; device × browser; access L/U/W/S; DV-1…9; criteria). Practice copy listens on 127.0.0.1 only: Android via `adb reverse`; iPhone/iPad/Mac need the Wi-Fi option (owner approval; not prepared) or staging |
| 5 QR camera | `scripts/uat-qr-tickets.mjs`: 32 attendees + a second synthetic conference with 2 attendees through sign-up, role approval and payment; states: 24 valid, 2 unpaid, cancelled, revoked, 2 reissued (old + new), long name, certificate-name person, 2 wrong-conference. Found on the way: account names accept only `[A-Za-z .'-]` (sign-up, profile, admin and member forms, same as the Node original): not changed (no feature change); Unicode reaches certificates through reissue's recipient name. Check (scratch script): 34 images decoded with ZXing, 34 distinct codes, read-only desk lookup = expected (26 valid, cancelled, 410 revoked, 2 × 410 replaced, 2 × 404 other conference); no check-in recorded. Sheet at `%LOCALAPPDATA%\ConferenceCMS\scalable\uat-qr\index.html`. UAT_QR_CAMERA_CHECKLIST.md (20 checks) |
| 6 Certificates | UAT_CERTIFICATE_CHECKLIST.md: supported / unsupported scripts table (certificates vs badges and other PDFs), 17 checks (Acrobat + another reader, 100 % print, QR on screen and paper, verification, revoke/reissue, design) |
| 7 UAT documents | UAT_DEFECT_REPORT_TEMPLATE.md, UAT_SIGNOFF_FORM.md, UAT_TEAM_HANDOVER.md and ACCEPTANCE_TEST_PACK.md updated (start-uat.bat, baseline 3, FV-8 fixed status). Nothing marked passed |
| 8 GitHub | `php-backend` = origin (fa80de4) is an ancestor: fast-forward, 97 ahead / 0 behind at 533e289; `main` = origin, untouched; CI jobs reviewed (frontend, node-reference, php, image with Trivy and compose config; tick.yml runs only from `main`); audits npm prod 0, all 0, composer 0 (server/ legacy 8, documented); no tracked secret files or key patterns in files or the 97 commits; author address already public in 291 commits. GITHUB_INTEGRATION_PLAN.md + PR body |
| 9 Database release | read-only on live: 2 of 7, all "file ok"; binary log ON 14 days; root@127.0.0.1/localhost; monitor account. OPERATIONAL_DATABASE_RELEASE.md (= the stage-2 sequence). New read-only helper `scripts/db-rowcounts.sh` (counts; `--check` = CHECK TABLE on every table, exit 1 otherwise): first draft used `mysqlcheck`, absent from the mysql image, and would have printed OK on failure; rewritten and tested (79/79 OK, wrong database exits 1, GROUP_CONCAT limit raised) |
| 10 Docker release | Switch rehearsed on the test copy from a scratch clone with tags renamed to `conference-cms-reh*` (live tags never touched): old live images on the migrated schema → release (candidate into `:previous`, `scalable.ps1 rollback`) 213/213 requests answered, all 5 services on 2af64ffe/fbed2144 → rollback to old 218/219 (1 during the gateway's ~2 s swap) → re-release 212/212; sign-in 200 each time; rehearsal tags removed; live `:local`/`:previous` unchanged. Every post-release command run against the test copy. DOCKER_RELEASE_PROCEDURE.md |
| 11 Linux update/rollback | Isolated `docker:dind` engine (own image store; API only inside its network) + Ubuntu 24.04 tool container, fresh clone 965ac9b, old live images loaded with docker save/load, UAT backup 20261223-190159. First run stopped by the rehearsal script before `update` (no backup in BACKUP_DIR, so the schema changes were refused; a test of new code on the old schema would prove nothing); script fixed and rerun. A: old version, migrate, backup, 5 × apply, adopt, verify 18/18, 7/7, grants 73/24, health OK. B: `update` exit 0, 1,129 s (no-cache build), outage ≈ 8 s, new images 7eab4ae925be/fdb1f32bf6b6, real 404, data fingerprint unchanged. C: `rollback` exit 0, outage ≈ 39 s (every service recreated, L-4), old images on the new schema OK, data unchanged. D: `update` 31 s, outage ≈ 8 s, IDs ace4334c82b8/91b68ff09e1b (≠ B: L-1). E: rollback without `:previous` refused, exit 1. Probe every 0.5 s through Caddy (429 = its own health rate limit). Torn down; host tags unchanged; live 8/8. LINUX_DEPLOYMENT_VERIFICATION.md |
| 12 Hosting / 13 SEO / 14 University | PUBLIC_HOSTING_CHECKLIST.md; **FV-20**: PUBLIC_DEPLOYMENT_PLAN.md §12 installed Ubuntu's docker.io/docker-compose-v2 (27.5.1 / v2.33.0), with which `cms.sh up` fails ("worker has no healthcheck configured", first rehearsal log) → Docker's own repository; SEO_PRODUCTION_CHECKLIST.md gates + canonical/JSON-LD checks; UNIVERSITY_DOCUMENTATION_UPDATES.md (folder not touched) |
| 15 Handover | FINAL_DEPLOYMENT_HANDOVER.md; FINAL_RELEASE_READINESS_REPORT.md checkpoint-25 section and FV-20; REMAINING_TASKS.md §13 |

**Still frozen (checkpoint 25).** Remaining: UAT and physical devices (prepared), public hosting, and the owner approvals in
FINAL_DEPLOYMENT_HANDOVER.md §12.

## Checkpoint 26 (2026-12-23 evening): owner-approved GitHub integration; ngrok demo prepared (not opened)

- GitHub (approved: push, and merge after CI). Read-only checks first:
  - local = GitHub for `php-backend` fa80de4 and `main` fc03d12; fast-forward possible;
  - no branch protection visible to this account (404 without admin);
  - final scan of 533e289..HEAD and the tree: no secret patterns, no new addresses except synthetic and documented
    ones, no `.env`, dumps or university files tracked.
- **Found:** Vercel is connected (status on `main`), and `vercel.json` disabled builds only for `php-backend`. Pushing
  `conference-features` would have started a public Vercel preview of the old Node-backed frontend. Fixed first:
  `"conference-features": false` (5293b1a; same pattern as 24636e9). Render: `render.yaml` `autoDeploy: false`; no
  Render status on any branch commit.
- Push; PR #3 → php-backend; CI 8/8 pass (frontend, node-reference, php, image; push and pull_request runs); no
  deployment created. Fast-forward merge pushed: `php-backend` = `conference-features` = 5293b1a; PR #3 merged
  15:31 UTC; `main` and the default branch unchanged.
- Demo tunnel (owner request; tunnel NOT opened, ngrok not installed yet):
  - `deploy/scalable/demo.yaml` (test copy only: APP_URL/CLIENT_ORIGIN = DEMO_URL, CLIENT_ORIGINS localhost,
    TRUST_PROXY=1, SEO_INDEXING=false);
  - `scripts/demo.ps1` + start/stop/status-demo.bat: random testers' password (user-only ACL), ngrok traffic policy
    basic-auth + X-Robots-Tag; asks for OPEN; checks 401 without and 200 with the password; stop restores localhost
    settings.
  - Verified locally with a placeholder address (no tunnel):
    - config valid;
    - origins 200 / 200 / 403;
    - cookie HttpOnly; SameSite=Lax (no Secure: development mode);
    - sign-in limit per client (A 429 after 21, B 19 left);
    - e-mail links use the demo address;
    - noindex everywhere;
    - stop restored `http://localhost:8090`, TRUST_PROXY empty;
    - live 8/8 untouched.
  - UAT_DEMO_ACCESS.md (owner's ngrok account and token steps, what is and is not exposed, free-plan limits: 20,000
    requests/month, live pages poll); UAT guide, device plan (option N), camera checklist, handovers updated.

### 2026-12-23 evening — demo tunnel opened (owner-approved), demo tooling fixed
- Before opening:
  - ngrok 3.39.11 (Microsoft Store edition; its `ngrok.yml`, with an authtoken line, is inside the package folder);
  - `ngrok config check` valid;
  - port 8090 published only by `cms-scalable-gateway-1` (live on 8080, not tunnelled);
  - the practice copy's private network holds only cms-scalable containers.
- Owner requirement "Secure cookies over HTTPS": development mode never sets `Secure`, and production mode would refuse
  the mail catcher and the unverified synthetic accounts. So the ngrok response policy re-adds `Set-Cookie` with
  `; Secure` (set-vars → remove-headers → add-headers; the CMS emits only its session cookie). No application change.
- **Defect in the demo script (fixed):** the OPEN prompt failed open when no console was attached (a statement-
  terminating Read-Host error under ErrorAction Continue), so a run intended to stop there opened the tunnel. The owner
  had approved opening. Now try/catch plus a case-sensitive `OPEN` check; tested non-interactive and with a wrong
  answer: both refuse. A failed safety check now closes the tunnel at once and restores the local settings.
- **Through the tunnel:**
  - basic auth: none 401, wrong 401, right 200; browsers without the password see only ngrok's notice page (no CMS
    content), then 401;
  - `uat-2027` 200; upstream database `conference_cms_scale`; Mailpit/Grafana paths 404;
  - session cookie `HttpOnly; SameSite=Lax; Secure`, sign-out clear `Secure`;
  - robots `Disallow: /`, `X-Robots-Tag: noindex`, HSTS;
  - worker smtp → mail-catcher, allow-list; NODE_ENV development; SEO_INDEXING false.
- The demo address is kept out of the public repository (demo-url.txt only).
