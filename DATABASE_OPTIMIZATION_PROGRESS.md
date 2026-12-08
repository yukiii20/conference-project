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
| 12 | Large dataset | see log | | |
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

## Next exact action
Phase 12: Scenario C (50k users, 500 conferences, 200k registrations, 50k submissions, 1M audit rows) in a throwaway,
network-less MySQL container restored from the latest test-copy backup; time the top query shapes from the profile.
