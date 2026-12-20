# Database optimization progress

Resume file for the 26-phase database task (started 2026-12-06, resumed 2026-12-08). A new session reads this first,
continues from "Next exact action", and does not repeat phases marked Done.

Environments: operational = `cms-live` (port 8080, `conference_cms_local`, real data, **never changed without approval**);
test copy = `cms-scalable` (port 8090, `conference_cms_scale`, synthetic only). All experiments run on the test copy.

Status words: **Done** = implemented and verified; **Tested** = implemented and tested, report pending; **Partial**;
**Not started**; **Proposed** = needs the owner's approval (operational database).

| # | Phase | Status | Evidence / result | Commit |
|---|---|---|---|---|
| 1 | Audit | Done | DATABASE_AUDIT.md (71 tables, 148 FKs, 289 indexes, 14 triggers; findings F1–F8) | see log |
| 2 | Baseline | Done | `baseline-2026-12-07`, `db-before*` rows in logs/final-2026-12-06/db-load-results.csv; slow-log profile at 250 users (48,620 statements, 58 shapes) | – |
| 3 | Query optimization | Done | Submissions list: 3 dependent subqueries → one grouped join; identical 3,001-row results; 14 ms → 6.5 ms/call (8 clients) | 9f5669e |
| 4 | Indexes | Done (test and operational) | +registrations(conference_id, registered_at) 6.1 → 0.3 ms; +users(created_at) 1.1 → 0.1 ms; −2 duplicates. Applied to `conference_cms_local` 2026-12-08 14:58:38 +0545 (380 ms) with the phase 12 indexes, after owner approval | 9f5669e |
| 5 | Configuration | Done (no change justified) | buffer pool hit 99.9996 %, 0 disk temp tables, max 23/80 connections; durability kept | – |
| 6 | Connections | Done (no change) | Budget 2 replicas × 8 FPM children × ≤2 connections + worker/scheduler/exporter/backup ≈ 38 of 80 (4 replicas ≈ 70); measured peak 23. Bypassing FPM with 50 raw processes hits 1040 Too many connections, so FPM is the guard. No pooling: no measured need | – |
| 7 | Redis caching | Done (reviewed, no change) | Public pages only, `cache:` namespace, Redis errors fall back to MySQL, no auth data. Stays off: after F1 the PHP replicas, not MySQL, are the limit (app 623 % vs MySQL 239 % CPU at 250 users) | – |
| 8 | Data integrity | Done (read-only) | 0 orphans on 148 FKs, 11 domain checks 0 on both DBs; CHECK TABLE OK | – |
| 9 | Transactions/concurrency | Done | scripts/test-lab/concurrency-race.sh: 20 simultaneous registrations of one user → 1 ok, 19 conflict (409), 1 row; 20 users → 20 unique consecutive numbers; 0 deadlocks. Deadlocks/lock timeouts/row-lock waits 0 on both DBs. No retry added (Node has none; 0 deadlocks measured) | see log |
| 10 | Security | Done (test) / Proposed (live) | 1,228 SQL calls scanned, ~100 built dynamically: every identifier from a code allow-list, every value bound, DSN charset set (safe emulated prepares). MySQL/Redis publish no ports; gateway on 127.0.0.1; no secrets in image or Git. F6 fixed on the test copy: `cms_scale_monitor` (PROCESS, REPLICATION CLIENT, 3 connections) feeds every dashboard metric, denied SELECT/UPDATE on app tables; compose falls back to the app account when DB_MONITOR_USER is unset | see log |
| 11 | Conference isolation | Done | scripts/security-probe.mjs 38/38 on the test copy | – |
| 12 | Large dataset | Done (test and operational) | Scenario C (50k users, 500 conferences, 200k registrations, 50k submissions, 1M audit, 200k e-mail rows) in network-less `db-scale-c`. 12 of 15 query shapes flat or sub-linear; three grew with data: audit by date 36 → 273 ms, audit by action 21 → 205 ms, e-mail log page 20 → 68 ms. New indexes: 0.13 / 0.34 / 0.06 ms; insert cost unchanged. database-schema/changes/2026-12-08_log_indexes.sql + rollback; applied to the operational database 2026-12-08 14:58:38 +0545 (290 ms) | 2669aa6 |
| 13 | Concurrent load | Done | 100/250/500 users before/after, repeated (CSV above) | – |
| 14 | Storage | Done (read-only; retention = proposal) | Test copy 58.5 MB data + 84.2 MB indexes (UUID char(36) PKs repeated in every secondary index); 0 BLOB columns (files in object storage); expired sessions/tokens purged daily. Removed yesterday's 64 MB profile.log and a mis-named slow log from the test datadir (511 → 448 MB) | – |
| 15 | Resilience | Done | MySQL restart: API 500 for 4.6 s, then recovered without restarts; worker lost 1 batch, reconnected (fresh connections per batch), nothing duplicated. Redis stopped: pages 200, login 401, rate limit falls back to APCu. Replica restart: 60/60 requests 200 | – |
| 16 | Backup/restore | Done | test-copy backup 4.3 s (2.4 MB gz); restore into network-less container 11.1 s; tables, rows, FKs (148), indexes (289), triggers (14) identical | – |
| 17 | Monitoring | Done | 5 database panels (ids 19–23) provisioned in Grafana on the test copy; all 7 expressions return a live series through the Grafana data source (up 1, connections 5 % of limit, reads from memory 100 %, row-lock waits/slow queries/disk sorts/disk temp tables 0). Exporter connects as `cms_scale_monitor` (PROCESS, REPLICATION CLIENT only) | see log |
| 18 | Future scalability | Done (analysis; proposals need approval) | Scenario C = 1.1 GB (372 MB data + 738 MB indexes) in a 256 MB buffer pool, every paged query ≤ 2.6 ms. Growth drivers: audit_logs ≈ 590 B/row (1M rows = 560 MB), registrations ≈ 1.5 kB/row, e-mail log ≈ 320 B/row. What grows linearly: counts for paging (e-mail log 3 → 12.8 ms at 50k → 200k), the convenor submissions overview (all rows of one conference: 17 ms for 3,205), users-by-day chart (all rows of 30 days). Thresholds and proposals in the log | see log |
| 19 | Migrations | Done | database-schema/changes/2026-12-07_query_indexes.sql + rollback; old+change==new, +rollback==old | 9f5669e |
| 20 | Regression | Done | After all 5 indexes (2026-12-08): PHPUnit 93/93 (359 assertions); security probe 38/38; scalable test 22/22; concurrency race 1 ok + 19 conflict / 20 unique consecutive numbers / 0 deadlocks; lab (throwaway MySQL :3399, reseeded with the new schema) contract scenarios 34, 50, 91, 102, 135, 136, 137, 145, 149, 150, 153 (activity log, admin users and audit, e-mail log, registrations, dashboard) 11/11, 187/187 comparisons identical to Node. Earlier (12-07 query change): contract 70, 71, 80, 81, 120, 122, 124, 141 | see log |
| 21 | Privacy | Done (review; 1 proposal) | Passwords bcrypt ($2y$, 3 of 3 operational accounts); session, sign-in and invitation tokens stored only as SHA-256; IPs hashed; one-time links redacted from the e-mail log after sending or final failure (operational rows: 3 of 3 sent/failed redacted; only the held invitation #51 still has its link, by design until sent); plain bearer tokens only where the product shows them again (calendar feed URL, certificate verification code, ticket QR); monitoring account cannot read data; backups readable only by the owner, SYSTEM and Administrators; all benchmark and rehearsal data synthetic or kept inside network-less throwaway containers | see log |
| 22 | Documentation | Done | New: DATABASE_ARCHITECTURE.md, DATABASE_OPTIMIZATION_REPORT.md, DATABASE_BENCHMARK_REPORT.md, DATABASE_SECURITY_REPORT.md, DATABASE_MAINTENANCE_GUIDE.md (every figure from this file or logs/). Updated: DATABASE_AUDIT.md findings (F2–F4 applied, F6 status, F1 running, new F9), LIVE_DOCKER.md and DISASTER_RECOVERY.md (retention 14, not 7). University portfolio (untracked folder): performance report §6/6A/Table 11.1, database design report, data dictionary and index appendix regenerated, NFR-003 → implemented and verified (RTM regenerated), viva guide, evidence register, missing information, story, checklist; master report Markdown regenerated | see log |
| 23 | Comparison | Done | DATABASE_OPTIMIZATION_REPORT.md §6: MySQL CPU at 250 users 401–413 % → 239–250 %; median 234–282 → 104 ms; registrations page 6.1 → 0.3 ms; user list 1.1 → 0.1 ms; audit by date/action and e-mail log at 10× data 273/205/68 → 0.13/0.34/0.06 ms; p95 at 500 users not improved (PHP replicas saturated). Operational: 289 → 292 indexes, data and constraints identical | see log |
| 24–26 | Restrictions / acceptance / final report | Done | Restrictions held (log). Acceptance: all 18 approval conditions met (log). Final report: DATABASE_OPTIMIZATION_REPORT.md + the session summary | see log |

## Log (newest last)

### Session 1 (2026-12-06), stopped by usage limit
Phases 1–5, 8, 11, 13, 16, 19 completed as in the table. Dashboard panels written but not committed. DATABASE_AUDIT.md
written but not committed. The other five DATABASE_*.md reports not written. Test copy left in the "after" state
(change applied, new code running). Chart drafted at docs/database/load-before-after.svg, which is **git-ignored** (the
`database/` pattern in .gitignore matches it); it moves to docs/db/.

### Session 2 (2026-12-08)
- Recovered state from git and the previous transcript. Verified yesterday's work: the submissions-list rewrite cannot
  double-count because `reviews.assignment_id` is unique (`reviews_assignment_uq`); dashboard JSON valid; test copy
  runs the new indexes and code. `docs/university-submission/` belongs to a different task and is left untouched.

- Checkpoint 1538be9: audit, dashboard panels, this file.
- Phases 6, 7, 9, 15 completed (table). Concurrency harness added; it set up `load-conf-299` on the test copy
  (settings row, open registration window, `race` category) and created ~100 synthetic registrations there.

- Phases 10 and 14 completed (table). Test env file now has DB_MONITOR_USER/DB_MONITOR_PASSWORD (value never printed).

- Phase 12 (Docker Desktop restarted mid-session; every container came back by itself, `db-scale-c` was restarted by
  hand with its seed complete). `db-scale-c` had three indexes not recorded anywhere (an experiment from before the
  restart), so its first run is labelled `C+idx`; they were dropped and C re-measured on the shipped schema, twice.
  scripts/test-lab/scale-bench.sh (20 calls per statement, docker-exec overhead subtracted, < ~1 ms reads as 0)
  gained query 15 (audit by action) and an optional query filter. Raw rows: logs/final-2026-12-06/db-scale-bench.csv
  (git-ignored). Same MySQL 8.0.46 and 256 MB buffer pool on both. ms per call, B (10k users / 100k audit / 50k
  e-mail) → C (10×):

  | Query | B | C | C + new indexes |
  |---|---|---|---|
  | 01 convenor submissions overview (3,205 rows) | 16–18 | 17–19 | – |
  | 03 registrations count / 05 users count | 2.9–3.5 / 0.2–0.5 | 2.3 / 2.3 | – |
  | 09 Super Admin audit log, date filter | 35–36 | 273–277 | 0.13 (EXPLAIN ANALYZE) |
  | 10 e-mail log page | 20 | 68–70 | 0.06 |
  | 11 e-mail log count | 3.0–3.5 | 12.3–12.8 | – |
  | 12 users created in last 30 days (10–12k rows) | 4.4–4.7 | 5.6–6.9 | – |
  | 15 audit log, action filter | 21 (0 hits) | 205 | 0.34 |
  | 02, 04, 06–08, 13, 14 (paged / indexed) | ≤ 1.9 | ≤ 2.6 | – |

  Indexes audit_logs(occurred_at), audit_logs(action, occurred_at), email_logs(queued_at): change file + rollback;
  on the test copy old + change == new, + rollback == old (byte-identical dumps), re-apply == new, and
  database-schema/current_schema.sql matches MySQL's own definition of both tables. B with indexes: 0.36 / 0.75 /
  0.47 ms. Inserting 100,000 audit rows (rolled back): 2.1–3.6 s without, 1.6–2.3 s with (noise; no cost visible).
  Test copy left with the indexes; **not applied to the operational database (needs approval).** `db-scale-c` stopped,
  kept for phase 18/23.
  Remaining growth (not fixed, small): counts (03, 05, 11) scan an index and grow linearly (12.8 ms at 200k e-mails);
  01 returns every submission of a conference and depends on conference size, not total data.

### Session 3 (2026-12-08, afternoon): owner approved applying the five indexes to the operational database
- Approval conditions: fresh verified backup, scripts verified in isolation, risk check, quiet period, rollback on any
  failure, no deletes, no real e-mail, no push, Windows MySQL :3306 / XAMPP untouched.
- Phase 17 done (table): `scalable.ps1 start -Monitoring` on the test copy; panels checked via the Grafana API.

- Index review (operational, read-only): live structure == schema file before 9f5669e (0 differing definition
  lines); none of the 5 new indexes exists; none is a prefix of an existing index (registrations has (conference_id,
  status), email_logs (status, queued_at), audit_logs (conference_id|actor_user_id, occurred_at): none serves an
  unfiltered date order). The 2 removed indexes are prefixes of the composite indexes behind agenda_items_session_fk
  (session_id, conference_id) and payments_registration_fk (registration_id, conference_id); no code names an index
  (no FORCE/USE INDEX). Operational size 4.5 MB in 71 tables; 936 GB free on the MySQL volume.
- Fresh operational backup `live\backups\20261208-145411` (`scalable.ps1 -Live backup`): restored in a separate MySQL,
  identical to the live database; storage volume holds 0 uploaded files (archive correct). Side note: the archive
  check prints "sh: 1: set: not found" (a byte-order mark from PowerShell 5.1 before `set -e`); the check still
  compares hashes, so it cannot pass falsely, but `set -e` is not in effect there.
- scripts/test-lab/index-rehearsal.sh on that backup (network-less throwaway MySQL): both changes OK (349 + 259 ms),
  data unchanged (row counts + CHECKSUM TABLE, 71 tables), schema == database-schema/current_schema.sql (trigger
  DEFINER ignored: root on the operational copy, cms_local_owner in the XAMPP-made file), CHECK TABLE 71/71 OK,
  rollback == original definitions (re-added duplicates are listed last, so not byte-identical), re-apply ==
  first apply, dump of the changed database restores to identical schema and data. PASS.
  The schema file listed registrations_conf_registered_idx where it was typed by hand on 12-07; moved to where MySQL
  puts it (last).

- **Operational apply, 2026-12-08 14:58:38 +0545 (09:13:38 UTC).** Quiet: 0 requests in 15 min, 0 open transactions,
  only 2 idle app connections. Applied as root in `cms-live-mysql-1` with lock_wait_timeout 10 s:
  2026-12-07_query_indexes.sql 380 ms, 2026-12-08_log_indexes.sql 290 ms, both exit 0, no MySQL warnings.
  Verified: the 5 indexes exist with the right columns, the 2 duplicates are gone; indexes 289 → 292, triggers 14,
  foreign keys 148, check constraints 89 (all unchanged); CHECK TABLE 71/71 OK; live schema ==
  database-schema/current_schema.sql; exact row counts and CHECKSUM TABLE of all 71 tables identical before/after
  except platform_settings.email_worker_status (the worker heartbeat written at 09:13:42, i.e. the worker kept
  running).
- Application after the change (read-only): /api/health ok (database 1 ms, e-mail queue 1 queued = the held
  invitation, 0 failed in 24 h, storage s3); / 200; /api/conferences/public 200 (1 conference) and its page 200;
  /api/auth/me 401 without a session; sign-in with an unknown address 401 "Email or password is incorrect." (no row
  written: audit_logs 18, users 4 unchanged); 0 error lines in app, worker and scheduler logs; worker heartbeat 19 s
  old; scheduler ran every job after the change (announcement-publisher each minute, email-recovery and
  schedule-change-emails at 09:15), 0 FAIL today.
  Finding (not caused by the change): `docker logs` showed no scheduler output after 2026-12-07 06:57 because Docker
  Desktop's unclean restart left 220 NUL bytes in that container's json log; forward reads stop there (`--tail` works).
  The raw file shows 168 normal runs 06:30–09:18 UTC. The scheduler container was restarted once (09:18:20 UTC) while
  diagnosing; harmless, not needed. Also: `php artisan schedule:list` (an ad-hoc command) fails because Laravel's own
  cache defaults to `database` on an unset SQLite connection; schedule:work/run do not use that cache.

- Read-only performance check on the operational database (EXPLAIN / EXPLAIN ANALYZE of SELECTs only): registrations
  page uses registrations_conf_registered_idx, audit by date audit_logs_time_idx, audit by action
  audit_logs_action_time_idx (all backward index scans, "Using index"); users (4 rows) and e-mail log (6 rows) are
  sorted in memory, the cheaper plan at that size (the indexes take over as the tables grow, see phase 12); agenda by
  session uses agenda_items_session_fk and payments by registration payments_registration_fk (the removed duplicates
  are not missed). All five queries 0.006–0.04 ms on the operational data.

- Phase 20. scalable-test first failed 4 upload checks ("This submission does not exist."): the synthetic conference
  e2e-conf ended 2026-12-07 and an ended conference refuses new submissions (SubmissionService::67), so the draft was
  never created (and the test opened the deadline only after creating it). Test fixed: before the draft it keeps the
  synthetic conference's end date ≥ today + 30 days and opens the window. Not related to the indexes. Browser suite
  (118 tests) not re-run: no code or UI change. Local (git-ignored) root current_schema.sql given the 3 phase 12 indexes
  (it already had the 12-07 ones); it lists registrations_conf_registered_idx in creation order, the tracked file in
  the operational order (same definition).

- Phase 18 thresholds (measured at C, extrapolated linearly; proposals, not done):
  1. E-mail log / user list counts: about 6 ms per 100k rows; at ~1M e-mails (≈ 60 ms per page view) replace the
     exact total with "more pages" (keyset paging) or a cached count.
  2. Convenor submissions overview returns every submission of a conference (17 ms at 3,205); paginate when one
     conference passes ~10k submissions.
  3. Users-by-day chart reads every row of 30 days (6 ms at 11.7k rows); GROUP BY DATE in SQL if sign-ups pass
     ~100k a month.
  4. Audit log is the largest table and is append-only (triggers); a retention/archive rule (e.g. move entries older
     than N years to an archive table or a dump) is the owner's decision. E-mail log rows older than 1 year could be
     deleted the same way.
  5. Buffer pool: 256 MB is ample for the operational 4.5 MB; give MySQL ~1 GB (50–70 % of a dedicated server) before
     the data passes ~500 MB. Connections: phase 6 (2 replicas ≈ 38 of 80). PHP replicas, not MySQL, limit throughput
     (phase 7), so no read replica, partitioning or sharding is justified.
  6. UUID char(36) keys make indexes ~2× the data; BINARY(16) would roughly halve that but touches every table and
     query: not worth it below several GB.
- Phase 21: also checked the feedback e-mail key "link" (not covered by the _url/_link/token redaction pattern): it
  holds only /portal/feedback?c=<conference id> (sign-in required), no secret. Proposal: the audit log keeps old/new
  values and cannot be edited by the app (append-only), so erasing one person's data needs a documented DBA
  procedure; none exists yet.

- Phase 22 notes: the university folder is untracked (another task's work) and is left uncommitted; its DOCX/PDF copies
  are now older than the Markdown (rebuilding needs `marked` and Word: `node _tools/build-docs.mjs <marked.esm.js> <out>`
  then `powershell -File _tools/convert-word.ps1 <out>`). The master Markdown was regenerated with a stand-in renderer
  (HTML discarded): only the intended changes plus three front-matter blocks that no longer leak (the generator's
  front-matter match fails on CRLF files; the edited sources are now LF).
- Phase 24, restrictions checked at the end: operational e-mail log still 6 rows, newest 2026-12-06 13:44 (no e-mail
  sent); users 4, conferences 4, audit 18 (no record deleted or added by this work); Windows MySQL80 service running
  and never connected to; XAMPP Apache not running and not touched; the lab mysqld (:3399) stopped again; no UI or
  security setting changed; no new services (only scripts and documents); nothing pushed (origin/php-backend was
  last pushed at 11:32 today, before this session; 2669aa6 and later are local).
- Phase 25, the 18 approval conditions: (1) phases complete; (2) Grafana panels verified; (3)(4) index review, none
  redundant or present; (5) backup 20261208-145411 restore-verified; (6) rehearsal PASS; (7) locking (INPLACE/NONE,
  10 s limit, no open transactions), disk (936 GB free, +<0.1 MB) and rollback assessed; (8) applied in a quiet period;
  (9) all 5 present, 2 duplicates gone; (10) data, constraints, triggers, CHECK TABLE verified; (11) site, sign-in
  path, conferences, worker, scheduler verified; (12) read-only EXPLAIN; (13) intensive tests only on the test copy,
  lab and throwaways; (14) backup round trip of the changed schema; (15) all 26 phases done; (16) this file updated
  per phase; (17) documentation updated; (18) committed locally.

## Next exact action
None in this task. Owner decisions: proposals F5 (binary log), F6 on the operational copy (monitor account), F8,
P1 (audit-log erasure procedure), log retention, and the phase 18 thresholds. Rebuild the university DOCX/PDF.

### 2026-12-20: final database engineering review
See FINAL_DATABASE_ENGINEERING_REPORT.md (DBE-1 atomic failed-login counter, DBE-2 sargable ticket-code lookup; no index
or schema change; benchmarks at 100k prepared in `scale-seed-d.sql`, measurements in the final test plan steps 24–27).
Database development is frozen.
