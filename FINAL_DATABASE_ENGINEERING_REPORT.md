# Final database engineering report (2026-12-20)

Branch `conference-features` (local; nothing pushed or merged). Final database security, query and scalability review.
This is not a redesign. It builds on, and does not repeat, the verified work in DATABASE_OPTIMIZATION_REPORT.md,
DATABASE_BENCHMARK_REPORT.md, DATABASE_SECURITY_REPORT.md, CONFERENCE_FEATURES_DATABASE_REPORT.md and
FINAL_ENGINEERING_REVIEW.md. **Database development is frozen after this review.** What follows is final verification
only (FINAL_CONFERENCE_FEATURES_TEST_PLAN.md).

**Resources decided the method.** The computer had **0.64–0.94 GB free memory** during the whole review, below the
1.2 GB floor for even light work (4 GB for heavy work). So no database, container, PHPUnit run, EXPLAIN or benchmark was
started. The review is a static analysis of the code and the target schema, plus file-level checks that need almost
no memory (`php -l`, `bash -n`, checksums, YAML parsing, the privilege-definition check). Every measurement it calls
for is written into the test plan (steps 6, 12, 18c, 21, 24–27). **No figure in this report is new unless it says
"measured" with a date; nothing was fabricated.**

Severity: Critical / High / Medium / Low / Informational, as in FINAL_ENGINEERING_REVIEW.md.

## 1. Existing database strengths (verified earlier, re-confirmed where cheap)

- **Target structure unchanged:** recomputed today from `database-schema/current_schema.sql`: **79 tables, 862
  columns, 164 foreign keys, 103 CHECK constraints, 318 indexes (79 PK + 71 UNIQUE + 1 FULLTEXT + 167 others), 24
  triggers**. MANIFEST checksums 7/7 OK. `app-privileges-check.sh` PASS (3/3). This review made no schema change, so the
  counts stay as they are.
- **Index hygiene (static, all 318):** no exact duplicates; **no non-unique index is a left prefix of another**
  (the 12-07 and 12-15 changes removed the last ones); **every one of the 164 foreign keys has a leading index**. Of
  the 167 plain secondary indexes, 133 back foreign keys and 34 serve queries; with the FULLTEXT index that is 35
  query indexes, all but two of which have a reading query (DBE-3).
- **Integrity in the database, not only in code:** composite `(id, conference_id)` foreign keys make cross-conference
  references impossible. Duplicate prevention by unique keys covers registration (one active per person and
  conference), attendance (registration + local day, session + user), ballots, question votes, reviews (one per
  assignment), assignments (submission + reviewer + round) and certificates (one active per recipient/type/key). The audit
  log refuses UPDATE/DELETE by trigger *and* by missing privilege.
- **Concurrency:** per-conference counters (`conference_counters … FOR UPDATE`), row locks on every state change
  reviewed (review accept/decline/submit, decisions, announcements, polls, tickets), `Db::txRetry` only around
  database-only callbacks. Measured 12-15: 250 simultaneous users, 0 duplicates, 0 lost upvotes, **0 deadlocks**.
- **Hot paths are single-row unique lookups:** session resolve (`token_hash`, `last_seen_at` written at most once a minute),
  QR token, certificate verification, duplicate-vote checks (0.1–0.4 ms at 10k participants, 12-15).
- **Bounded lists:** paged lists validate `page` (2^53−1 cap, 12-19), attendance lists cap at page 100,000, and the
  attendance export caps at 20,000 rows. Deferred joins page over ids.
- **No implicit conversions in joins:** every table uses `utf8mb4_0900_ai_ci`; ids are `CHAR(36)` on both sides of every
  foreign key. The connection's `utf8mb4_unicode_ci` applies only to literals and parameters, and a column's collation
  takes precedence over them, so indexes stay usable.
- **Durability kept:** `innodb_flush_log_at_trx_commit=1`, doublewrite on, and on the operational copy binary log ROW,
  14 days, `sync_binlog=1` (verified read-only 12-11).

## 2. Confirmed security findings

| # | Severity | Finding | Status |
|---|---|---|---|
| **DBE-1** | **Medium** | **Lost update in the failed sign-in counter.** `recordFailedLogin` wrote `failed_login_count = <count read before the bcrypt check> + 1`. Simultaneous wrong passwords (the bcrypt check, tens of ms, sits between the read and the write) all wrote the same value. The 5-failures-per-15-minutes account lockout therefore allowed about 5 × *parallelism* guesses. With several clients, each also under the per-client limit of 20 per 15 min, the account-level cap was the only guard across clients, and it leaked. Affects `/auth/login`, `/auth/admin-login`, join-with-existing-account and invitation acceptance (4 call sites). | **Fixed:** one atomic `UPDATE … SET locked_until = CASE WHEN failed_login_count + 1 >= 5 THEN … END, failed_login_count = failed_login_count + 1`. The assignment order gives the same result on MySQL (left-to-right) and SQLite. Responses and sequential behaviour unchanged. Regression test `tests/Unit/FailedLoginCounterTest.php` (4 tests, SQLite). `php -l` OK; **PHPUnit not run (memory): plan step 6**. Parity note in PARITY_REPORT.md. |

No other security defect was found. Verification matrix (✔ = verified, with date or source; ○ = recommendation):

| Control | State |
|---|---|
| Parameterized queries / SQL injection | ✔ 1,228 calls reviewed (DATABASE_SECURITY_REPORT §3), interpolation sweep 12-19 (only fixed-string ORDER BY), runtime probe 38/38. The SQL added today is fully bound. Emulated prepares with the charset set in the DSN (safe). |
| Application account least privilege | ✔ `app-privileges.txt` single definition; check PASS today; SELECT/INSERT, UPDATE 70 (+3 with feature grants), DELETE 24, no DDL, no UPDATE/DELETE on `audit_logs`. |
| Root access | ✔ no `root@'%'` on the operational copy (12-11); server template `MYSQL_ROOT_HOST=127.0.0.1`. |
| Monitoring accounts | ✔ `monitor`: PROCESS + REPLICATION CLIENT, 3 connections; `grafana`: 8 e-mail-log columns (12-11). Production compose refuses to start the exporter/Grafana without them. |
| Backup account | ○ Backups run as `root@localhost` through the socket inside the container. A dedicated `backup` account (SELECT, SHOW VIEW, TRIGGER, EVENT, PROCESS, RELOAD, REPLICATION CLIENT; `mysqldump --single-transaction --source-data`) would remove root from the daily job. Server first; one approval. |
| Migration account | ✔ the owner account is locked except during approved schema work. The runner refuses without `CMS_CHANGE_APPROVED`. ○ On the server, run `cms.sh schema` as the owner account rather than root. |
| Network isolation | ✔ MySQL/Redis only on internal networks, no published port (verified by `scalable-test.mjs`). |
| TLS | ✔ supported (`DB_SSL`, CA verification on). Not required on one host. ○ `require_secure_transport=ON` if MySQL ever moves to another host. |
| Encryption at rest | ○ not enabled (F7). On the server: provider/LUKS disk encryption. InnoDB tablespace encryption would need a keyring and is not justified on a single host. |
| Encrypted backups | ✔ server: restic AES-256 off-site (`cms.sh backup`). Local: protected folder; off-site copy only after 7-Zip AES/BitLocker (DISASTER_RECOVERY.md). |
| Credential rotation / secret storage | ✔ INCIDENT_RESPONSE.md "Rotate how" table; secrets in untracked env files; history scan clean (12-19). |
| Session token protection | ✔ only SHA-256 hashes stored; httpOnly SameSite=Lax cookie; admin idle limit; revoked on user deactivation. |
| Cross-conference isolation | ✔ composite FKs + ownership checks; probe 38/38; wrong-conference tickets refused (B-7). |
| Audit log integrity | ✔ triggers + privileges. P1 (erasure procedure) remains the owner's decision. |
| Sensitive data exposure | ✔ public verification returns no e-mail/ids/reasons; one-time links redacted in the e-mail log; rate-limit keys are SHA-256 (no IP/e-mail in Redis). |
| Resource exhaustion | ✔ max_connections 80 with FPM bounding connections, rate limits, page caps, the attendance export cap. ○ DBE-4 (report exports), ○ `innodb_lock_wait_timeout` and connect timeout (§7). |

## 3. Confirmed performance bottlenecks and query findings

| # | Severity | Finding | Decision |
|---|---|---|---|
| **DBE-2** | Low | **Non-sargable desk ticket-code lookup.** `lookupByCode` used `WHERE r.conference_id=? AND UPPER(r.registration_number)=?`. MySQL cannot use an index through a function on the column (no functional index exists), so each typed code read **every registration of the conference** (via a `conference_id` index, then a clustered-row lookup each for `registration_number`). It runs at the check-in desk, in bursts. The column collation is already case-insensitive, so `UPPER()` added nothing. | **Fixed:** `WHERE r.registration_number=? AND r.conference_id=?` → `registrations_number_uq` (globally unique), one row. Identical matches (same collation, ASCII numbers `<CODE>-R0001`). Before/after: bench queries 16/17 added; **not measured yet (plan step 24)**. Expected from plan semantics: rows examined ≈ conference size → 1. |
| DBE-3 | Low | **Two statically unused indexes:** `submissions_title_ft` (FULLTEXT; neither the PHP nor the Node code issues `MATCH()`) and `submission_authors_email_idx` (every author query filters by `submission_id` first; the two e-mail comparisons use `LOWER(email)`, which cannot use it). Both cost writes only on rarely written tables. | **Kept.** No removal without measured evidence (rule). Plan step 25: invisible-index test on the disposable copy (check first whether MySQL accepts INVISIBLE for a FULLTEXT index; if not, drop it only in the disposable copy), the 250-user profile, and a `performance_schema` index-usage check there. Removal would be one reviewed schema change with a rollback file and the owner's approval. **2026-12-23 (step 25):** invisible → no effect; 0 reads under 2 × 250 users on D; `sys.schema_unused_indexes` lists both → removal proposed to the owner (not written, not applied). |
| DBE-4 | Low (risk, unmeasured) | **Report CSV exports load a whole conference into PHP.** `ReportService` (registrations, attendance, members, reviews) has no row cap (unlike the attendance export, 20,000). Rows are held twice (typed rows + output array) before the CSV string. At the 10k-participant dataset's ≈ 100,000 attendance events, the attendance report may approach `memory_limit=512M` (estimate only). Organiser-only, on request. | **Not changed** (a cap or streaming changes the output for very large conferences and needs measurement first). Plan step 26: peak memory and time of each report on the 10k dataset. Threshold: if peak > 50 % of `memory_limit`, stream rows (unbuffered query + `fputcsv`) in one reviewed change. |
| DBE-5 | Informational | **E-mail worker claim reads accumulated failures.** `(status='queued' OR (status='failed' AND attempts<5 …)) ORDER BY queued_at LIMIT 20 FOR UPDATE SKIP LOCKED` runs every 10 s. The `(status, queued_at)` index serves both ranges, but finally failed rows (attempts = 5) are never purged, so each poll reads (and under REPEATABLE READ locks for a few ms) all of them. | Kept. Plan step 24 measures it (bench 18, seed D adds 2,000 final failures). Threshold: > 20,000 final failures or claim > 20 ms → add `attempts` to the predicate's index path or apply the e-mail log retention (owner's decision, already proposed). **2026-12-23 (step 24 D): threshold exceeded** (118.6 ms; 182 ms and 407k locks with FOR UPDATE) → FV-16 fixed in code (`FORCE INDEX (email_logs_queue_idx)`, bb25670): 5.7 ms, 4k locks; retention not needed. |
| DBE-6 | Informational | **Daily session clean-up is a full-scan DELETE** (`expires_at < NOW() OR revoked_at IS NOT NULL`; no index fits an OR across two columns). Under REPEATABLE READ it holds next-key locks on the scanned rows for its duration, so sign-ins wait for it. Once a day. | Kept. Bench 19 measures the rows it reads at 100k sessions. Threshold: > 500k sessions or > 1 s → delete in batches by primary key (`LIMIT 5000` loop). |
| DBE-7 | Informational | **Leading-wildcard searches** (`LIKE '%…%'`): Super Admin user and conference search scan the whole table; the others are confined to one conference (members, registrations, attendance, reviews, suggestions, audience search). Three of them do not escape `%`/`_` in the search text (a broader match, not an injection: values are bound; same as the Node contract). | Kept (staff-only, bounded). Threshold: Super Admin user search > 100 ms (≈ 100k–200k users) → prefix search or an n-gram FULLTEXT index (measured first). |
| DBE-8 | Informational | `publishDue` (every minute) filters `status='scheduled' AND publish_at<=NOW()`; the only fitting index starts with `conference_id`, so it scans `announcements`. Tiny table. | Kept. Threshold: > 50k announcements. |
| DBE-9 | Informational | No PDO connect timeout: an unreachable (not stopped) database host would hold a request for PHP's `default_socket_timeout` (60 s). On one Docker host a stopped MySQL refuses at once. | ○ Server/remote DB: `PDO::ATTR_TIMEOUT => 5` (one reviewed change). |
| DBE-10 | Informational | `performance_schema=OFF` on both copies (saves ≈ 150–250 MB). As a result there are no runtime per-index usage or statement-digest statistics. "Unused index" evidence must come from a test copy with it ON (step 25). | Keep OFF on the laptop; ON for the server (§7). |

Reviewed and found sound (no change): SELECT * (6 uses, each one row or one page of a narrow table); dashboard (16
small conference-scoped queries, accepted; the attendance summary is cached 15 s); report/analytics aggregation
(conference-scoped); N+1 sweep (only `PollService::forModerator`, ≤ 100 polls, already accepted); `OFFSET` paging
(page sizes 20–50; deep pages are rare; earlier thresholds: keyset paging when the e-mail log passes ~1M); counts
(linear, 12.8 ms at 200k e-mails; same thresholds); review flows (assignment row lock); counters (`FOR UPDATE`).
Open from before and unchanged: B-3 (moderation last-writer-wins, accepted).

## 4. Query improvements made

| Change | File | API response | Verification |
|---|---|---|---|
| DBE-1 atomic failed-login increment | `backend-php/app/Modules/Auth/AuthService.php` (+ call site in `Invitations/InvitationService.php`) | unchanged | `php -l` OK; new PHPUnit test (plan step 6); contract sign-in scenarios (step 21) |
| DBE-2 sargable ticket-code lookup | `backend-php/app/Modules/Registration/RegistrationAttendanceService.php` | unchanged | `php -l` OK; feature API suite check-in by code (step 12), contract scenario 121 (step 21), bench 16/17 + EXPLAIN (step 24) |

## 5. Index changes and justification

**None.** No index was added or removed. Nothing measured justified one, and measurement was not possible. The two
removal candidates (DBE-3) and their test are in plan step 25. Composite column order was checked for the
conference-scoped indexes used by the reviewed queries (equality columns first, then range/sort: e.g. `(conference_id,
registered_at)`, `(status, queued_at)`, `(session_id, status, vote_count)`, `(conference_id, attendance_date,
voided_at, registration_id)`). No reordering is indicated. Selectivity and write overhead were measured earlier
(DATABASE_BENCHMARK_REPORT §3; CONFERENCE_FEATURES_DATABASE_REPORT §2: +6–8 % index size, insert cost within noise).

## 6. Before-and-after measurements

No new measurement (memory). Earlier evidence still applies, because nothing it covers changed: 12-08 indexes (273 → 0.13 ms,
205 → 0.34 ms, 68 → 0.06 ms at 1M audit / 200k e-mail rows); F1 rewrite (14 → 6.5 ms); MySQL CPU at 250 users −40 %;
feature indexes at 10k participants (DATABASE report §3). Pending: DBE-2 before/after (bench 16 vs 17) and the 100k
scenario (§9).

## 7. Configuration recommendations

Current operational/test-copy MySQL (`deploy/scalable/compose.yaml`): buffer pool 256 MB, `max_connections=80`,
`performance_schema=OFF`, binary log via `MYSQL_BINLOG` (ON on live, ROW, 14 d), `skip-name-resolve`, `mysqlx=OFF`,
slow log ON at 0.5 s, container `mem_limit` 900 MB / 4 CPUs. Everything else is at MySQL 8.0 defaults. That includes
REPEATABLE READ (the locking code relies on it), `innodb_lock_wait_timeout=50`, `innodb_redo_log_capacity=100M`,
`tmp_table_size=16M`, `wait_timeout=28800` (connections are not persistent, so irrelevant) and an auto-sized thread cache.

| Setting | Local development / operational copy (16 GB laptop, ~1 GB free) | Future public server (≥ 4 GB, MySQL on the same host) | Evidence |
|---|---|---|---|
| `innodb_buffer_pool_size` | **keep 256M** | **1G** (`MYSQL_BUFFER=1G`); revisit when data > 700 MB | 4.6 MB operational data; hit rate 99.8–99.9996 %; earlier threshold (phase 18) |
| `max_connections` | keep 80 | keep 80 (2 replicas ≈ 38 needed; peak 23 at 500 users) | phase 6 budget |
| `performance_schema` | keep OFF (memory) | **ON** (unused-index and digest statistics, lock analysis; ≈ +200 MB) | DBE-10 |
| `innodb_lock_wait_timeout` | keep 50 or 15 | **15** (frees PHP workers from a stuck lock; `txRetry` already handles 1205) | max measured row-lock wait 18 ms |
| `max_execution_time` (SELECT only) | keep 0 | ○ 30000 ms globally (largest measured statement: export 0.44 s) | safety net, after the step 26 measurement |
| `innodb_redo_log_capacity` | keep 100M | keep; 512M if `Innodb_redo_log_*` checkpoint age stays high under load | low write volume |
| `tmp_table_size` / `max_heap_table_size` | keep 16M | keep | 0 disk temporary tables measured |
| `transaction_isolation` | keep REPEATABLE READ | keep | lock design depends on it |
| Durability: `innodb_flush_log_at_trx_commit=1`, `sync_binlog=1`, doublewrite | **keep** | **keep** | never weakened |
| Binary log | ON on live (ROW, 14 d) | ON, ROW, 14 d (`cms.sh`) | PITR |
| Slow log | 0.5 s | 0.5 s; review weekly | |
| `mem_limit` (MySQL container) | keep 900M | 1.6G (1G pool + overhead + 80 × per-thread buffers) | mysqld 339–357 MB at 250 users with 256M pool |
| Crash recovery | default (redo + doublewrite) | same; `DatabaseRestarted` alert (§8) | |
| Disk | 48.9 GB free (12-11) | alert at 20 % free (node_exporter) | |

None of these was applied: the operational database and its configuration are not to be changed without approval.

## 8. Monitoring requirements

Existing (15 rules, promtool OK 12-16): DatabaseDown, DatabaseConnectionsHigh, DatabaseSlowQueries, DatabaseLockWaits,
plus application, Redis, container and live-feature rules. The live monitoring profile is stopped by design (A-4).
**Prepared, not loaded:** `deploy/scalable/monitoring/alert-rules-database.proposed.yml` (7 rules, parses as YAML; not
referenced by `prometheus.yml`, so nothing running changes): DatabaseDeadlocks (needs
`--collect.info_schema.innodb_metrics`), DatabaseBufferPoolMisses (> 1 % for 30 min), DatabaseDiskTemporaryTables,
DatabaseAbortedConnects (failed database authentication), DatabaseRestarted, DatabaseBinlogLarge (needs
`--collect.binlog_size`), SignInFailuresHigh (401/429 on the sign-in routes). Adoption: plan step 18c (promtool, the
two collector flags on the test copy, metric names confirmed in Prometheus, then appended to `alert-rules.yml`: 15 → 22).
Not Prometheus metrics here, watched as MONITORING_AND_ALERTING.md says: backup result, free disk (server:
node_exporter), e-mail queue (worker heartbeat). Grafana shows the Prometheus alerts; no notification channel is set
(owner's choice).

## 9. Backup and recovery readiness; scalability benchmarks

Backup/DR (unchanged, verified earlier): daily 13:00 backup with the binlog position, isolated restore checks, binary
log 14 d for point-in-time recovery (drill script `feature-pitr.sh`: plan step 13), migration rollback files for all 7
MANIFEST changes (the separate archive copy has none, by design), data-preserving rollback 14/14 (12-16), off-site encrypted copy on
the server (restic). **Open:** an off-site copy for the operational laptop (owner); PITR drill with the final schema (step 13).
Recovery after accidental deletion: restore the last backup into a separate MySQL and replay the binlog to just before
the statement (DISASTER_RECOVERY.md; step 13 proves it).

Benchmarks. Measured earlier: B = 10,031 users, C = 50,031 users (15 query shapes, 12-08), feature queries at 1k/10k
participants (12-15), 100/250/500 simulated users (12-08; 500 is no longer allowed on this computer). **Prepared today
for 100,000 users:** `scripts/test-lab/scale-seed-d.sql` (applied after C in the same throwaway, network-less
container: +50,000 users, +99,912 registrations, 100,000 sessions, 20,000 e-mails with 2,000 final failures). Also
`scale-bench.sh` queries 16–19 (ticket code before/after, worker claim, session clean-up rows; `bash -n` OK). Plan step
24 runs B, C and D and records ms per call, rows, EXPLAIN ANALYZE access paths, then the 250-user k6 profile on the test copy
(requests/s, mean, p95, p99, error rate, MySQL/app CPU and memory, deadlocks). **No result exists for D yet, and no
user count is claimed as supported.**

## 10. Schema verification

Target (from `current_schema.sql`, recomputed today): 79 / 862 / 164 FK / 103 CHECK / 318 indexes / 24 triggers.
Equal to the stated targets; unchanged by this review. MANIFEST: 7 entries, order deliberate
(`2026-12-16_schema_changes` first so every later change is tracked), checksums 7/7 OK. Rollback files exist for all
7; `2026-12-15_archive.sql` has none by design. The operational database holds 2 of 7 (read-only status 12-16); the 5
pending changes and `feature-grants` each need approval (§14). Reconciling the live structure against the target is the
runner's `verify` after approved application (step 13b on the test copy first). It was not repeated against live today.

## 11. Future scalability (recommendations and adoption thresholds; nothing implemented)

| Option | Adopt when (measurable) | Why not now |
|---|---|---|
| Read replica | MySQL CPU > 70 % sustained at the target load **after** app replicas are added, with > 80 % reads; or reporting queries > 1 s competing with live traffic | PHP replicas, not MySQL, saturate first (app ≈ 620 % vs MySQL ≈ 250 % CPU at 250 users) |
| Connection pooler (ProxySQL) | > 4 app replicas, or `Threads_connected` > 70 % of max at peak, or MySQL on another host with connect latency > 5 ms | FPM bounds connections; 23 peak at 500 users |
| Partitioning (`audit_logs`, `email_logs` by month) | > 20M rows or > 5 GB in one table, or retention deletes too slow | 1M audit rows answer in < 1 ms through indexes; partitioning would need the PK to include the date |
| Log archiving | `audit_logs` > 10M rows or the owner sets retention (P1) | append-only by trigger; archiving needs the approved DBA procedure |
| Dedicated database server | the shared server's MySQL needs > 50 % of RAM, or `mem_limit` pressure, or a separate failure domain is required | single-host deployment is the documented plan |

## 12. Tests completed (2026-12-20, all light, memory 0.64–0.94 GB free)

| Check | Result |
|---|---|
| Schema counts recomputed from `current_schema.sql` | 79 / 862 / 164 / 103 / 318 / 24 = targets |
| MANIFEST checksums (CR removed, as the runner) | 7/7 OK |
| `scripts/test-lab/app-privileges-check.sh` | PASS (3/3) |
| Static index analysis (duplicates, left prefixes, FK coverage, unused candidates) | 0 / 0 / 164 of 164 covered / 2 candidates |
| Static SQL review (SELECT *, non-sargable, LIKE, loops, counters, locking, jobs, exports) | findings §2–3 |
| `php -l` on the 3 changed PHP files and the new test | OK |
| `bash -n scripts/test-lab/scale-bench.sh` | OK |
| Proposed alert rules and existing rules parsed (js-yaml) | 7 and 15 rules |

Executed: 8 static/consistency checks. Failed: 0. **Not executed: PHPUnit, any database query, EXPLAIN, benchmark,
load test, promtool.**

## 13. Tests deferred (in FINAL_CONFERENCE_FEATURES_TEST_PLAN.md)

Step 6 (PHPUnit with `FailedLoginCounterTest`: expected 108/108), 12 and 21 (check-in by code and sign-in regression),
18c (proposed alert rules), 24 (benchmarks B/C/D + EXPLAIN ANALYZE + 250-user load), 25 (invisible-index evaluation),
26 (report export memory), 27 (read-only configuration snapshot of the operational MySQL, to confirm §7's "current"
column; a SELECT of system variables, no change). Every earlier deferral is unchanged.

## 14. Remaining risks

1. DBE-1/DBE-2 are not yet exercised by PHPUnit or the API suites (memory). A failure would surface in steps 6/12/21.
2. 100k-user behaviour is unmeasured (step 24). Do not quote a supported user count.
3. DBE-4: very large conferences' report exports could exhaust PHP memory (step 26).
4. The operational laptop has no off-site backup and no disk encryption. Monitoring is stopped (owner's choices).
5. The live database still lacks the 5 approved-pending changes. The feature code expects them only after release.

## 15. Required approvals (none requested or used in this review)

1. Push `conference-features` / merge into `php-backend` (unchanged from FINAL_ENGINEERING_REVIEW §17).
2. The 5 schema changes and `feature-grants` on the operational database, one approval each, after a verified backup.
3. Adopting the proposed alert rules on the operational copy (after step 18c), and starting monitoring there.
4. Any configuration change in §7 (operational copy or server). Recommended for the server only.
5. Removing either DBE-3 index (only after step 25 evidence; a new reviewed change file with rollback).
6. A dedicated backup account and the server's migration account (§2).

**Database development is frozen.** Remaining work is the final verification in FINAL_CONFERENCE_FEATURES_TEST_PLAN.md.
