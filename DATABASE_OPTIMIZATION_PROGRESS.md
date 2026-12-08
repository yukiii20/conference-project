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
| 4 | Indexes | Done (test) / Proposed (live) | +registrations(conference_id, registered_at) 6.1 → 0.3 ms; +users(created_at) 1.1 → 0.1 ms; −2 duplicates | 9f5669e |
| 5 | Configuration | Done (no change justified) | buffer pool hit 99.9996 %, 0 disk temp tables, max 23/80 connections; durability kept | – |
| 6 | Connections | Done (no change) | Budget 2 replicas × 8 FPM children × ≤2 connections + worker/scheduler/exporter/backup ≈ 38 of 80 (4 replicas ≈ 70); measured peak 23. Bypassing FPM with 50 raw processes hits 1040 Too many connections, so FPM is the guard. No pooling: no measured need | – |
| 7 | Redis caching | Done (reviewed, no change) | Public pages only, `cache:` namespace, Redis errors fall back to MySQL, no auth data. Stays off: after F1 the PHP replicas, not MySQL, are the limit (app 623 % vs MySQL 239 % CPU at 250 users) | – |
| 8 | Data integrity | Done (read-only) | 0 orphans on 148 FKs, 11 domain checks 0 on both DBs; CHECK TABLE OK | – |
| 9 | Transactions/concurrency | Done | scripts/test-lab/concurrency-race.sh: 20 simultaneous registrations of one user → 1 ok, 19 conflict (409), 1 row; 20 users → 20 unique consecutive numbers; 0 deadlocks. Deadlocks/lock timeouts/row-lock waits 0 on both DBs. No retry added (Node has none; 0 deadlocks measured) | see log |
| 10 | Security | Done (test) / Proposed (live) | 1,228 SQL calls scanned, ~100 built dynamically: every identifier from a code allow-list, every value bound, DSN charset set (safe emulated prepares). MySQL/Redis publish no ports; gateway on 127.0.0.1; no secrets in image or Git. F6 fixed on the test copy: `cms_scale_monitor` (PROCESS, REPLICATION CLIENT, 3 connections) feeds every dashboard metric, denied SELECT/UPDATE on app tables; compose falls back to the app account when DB_MONITOR_USER is unset | see log |
| 11 | Conference isolation | Done | scripts/security-probe.mjs 38/38 on the test copy | – |
| 12 | Large dataset | Done (test) / Proposed (live) | Scenario C (50k users, 500 conferences, 200k registrations, 50k submissions, 1M audit, 200k e-mail rows) in network-less `db-scale-c`. 12 of 15 query shapes flat or sub-linear; three grew with data: audit by date 36 → 273 ms, audit by action 21 → 205 ms, e-mail log page 20 → 68 ms. New indexes: 0.13 / 0.34 / 0.06 ms; insert cost unchanged. database-schema/changes/2026-12-08_log_indexes.sql + rollback | see log |
| 13 | Concurrent load | Done | 100/250/500 users before/after, repeated (CSV above) | – |
| 14 | Storage | Done (read-only; retention = proposal) | Test copy 58.5 MB data + 84.2 MB indexes (UUID char(36) PKs repeated in every secondary index); 0 BLOB columns (files in object storage); expired sessions/tokens purged daily. Removed yesterday's 64 MB profile.log and a mis-named slow log from the test datadir (511 → 448 MB) | – |
| 15 | Resilience | Done | MySQL restart: API 500 for 4.6 s, then recovered without restarts; worker lost 1 batch, reconnected (fresh connections per batch), nothing duplicated. Redis stopped: pages 200, login 401, rate limit falls back to APCu. Replica restart: 60/60 requests 200 | – |
| 16 | Backup/restore | Done | test-copy backup 4.3 s (2.4 MB gz); restore into network-less container 11.1 s; tables, rows, FKs (148), indexes (289), triggers (14) identical | – |
| 17 | Monitoring | see log | 5 database panels added to deploy/scalable/monitoring/dashboard.json; 27 expressions parse (promtool) | |
| 18 | Future scalability | see log | | |
| 19 | Migrations | Done | database-schema/changes/2026-12-07_query_indexes.sql + rollback; old+change==new, +rollback==old | 9f5669e |
| 20 | Regression | see log | PHP 93/93; contract scenarios 70, 71, 80, 81, 120, 122, 124, 141 pass | |
| 21 | Privacy | see log | | |
| 22 | Documentation | see log | | |
| 23 | Comparison | see log | | |
| 24–26 | Restrictions / acceptance / final report | see log | | |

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

## Next exact action
Phase 17: confirm the five database panels show data on the test copy's Grafana (start the monitoring profile of
`cms-scalable`); then phase 18 (future scalability) using the Scenario C table above.
