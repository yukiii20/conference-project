# Database optimization report

What was changed in the database layer of the Conference CMS (6–8 December 2026), why, and what it measurably did.
Every figure below was measured; raw rows are in `logs/final-2026-12-06/` (git-ignored) and the phase-by-phase record
is [DATABASE_OPTIMIZATION_PROGRESS.md](DATABASE_OPTIMIZATION_PROGRESS.md). Method and full tables:
[benchmark report](DATABASE_BENCHMARK_REPORT.md).

## 1. Summary

| Change | Where | Effect (measured) |
|---|---|---|
| Convenor submissions list: three dependent subqueries per submission → one grouped join | code (`ReviewService`) | 14 → 6.5 ms per call under 8 clients; identical results |
| Index `registrations (conference_id, registered_at)` | schema, 2026-12-07 file | registrations page 6.1 → 0.24–0.36 ms |
| Index `users (created_at)` | 2026-12-07 file | Super Admin user list 1.1 → 0.06–0.17 ms |
| Removed duplicate indexes `agenda_items_session_idx`, `payments_registration_idx` | 2026-12-07 file | less write work; lookups use the composite FK indexes |
| Index `audit_logs (occurred_at)` | 2026-12-08 file | audit log by date at 1M rows 273 → 0.13 ms |
| Index `audit_logs (action, occurred_at)` | 2026-12-08 file | audit log by action at 1M rows 205 → 0.34 ms |
| Index `email_logs (queued_at)` | 2026-12-08 file | e-mail log page at 200k rows 68 → 0.06 ms |

Under 250 simultaneous users the database's CPU use fell by about 40 % and the median response time halved
(section 5). The PHP application servers, not MySQL, are now the limit.

All five indexes and both removals are on the operational database since **2026-12-08 14:58 +0545**, after the
owner's approval, a verified backup and a rehearsal on a restored copy (section 7).

## 2. Query optimization (finding F1)

A profile of 48,620 statements at 250 users (slow log at 0 s on the test copy, 58 statement shapes) showed one shape
using 36 % of all database time: the convenor's submissions list computed the number of reviewers, completed reviews
and the average score with three dependent subqueries per submission. It now computes them once per conference in a
grouped join. Because `reviews.assignment_id` is unique (`reviews_assignment_uq`), the join cannot count a review twice;
results were compared on 3,001 submissions with every review status (including cancelled assignments with submitted
reviews) and were identical. 14 ms → 6.5 ms per call with 8 clients.

## 3. Indexes

Each index was added only where a measured query read or sorted far more rows than it returned.

**2026-12-07** (`database-schema/changes/2026-12-07_query_indexes.sql`)
- `registrations (conference_id, registered_at)`: the registrations page ("newest first", 50 per page) sorted every
  registration of the conference (8,001 rows; 26 % of database time under load). Now it reads 50 index entries.
- `users (created_at)`: the Super Admin user list sorted all users.
- Removed `agenda_items_session_idx (session_id)` and `payments_registration_idx (registration_id)`: each is the first
  column of the composite index behind a foreign key (`(session_id, conference_id)`, `(registration_id,
  conference_id)`); EXPLAIN shows every lookup using the composite index. The other 10 indexes MySQL calls
  "redundant" back composite foreign keys and were kept.

**2026-12-08** (`database-schema/changes/2026-12-08_log_indexes.sql`), found by the large-dataset test (phase 12)
- `audit_logs (occurred_at)` and `audit_logs (action, occurred_at)`: the Super Admin audit log filtered by date or by
  action read and sorted every entry; the existing `(conference_id, occurred_at)` and `(actor_user_id, occurred_at)`
  indexes cannot serve a filter without a conference or actor.
- `email_logs (queued_at)`: the e-mail log page (`ORDER BY queued_at DESC, id DESC`) sorted every entry; `(status,
  queued_at)` cannot serve it. InnoDB adds the primary key to every index, so the `id` tie-break comes free.

Cost: inserting 100,000 audit rows took 1.6–3.6 s with or without the new indexes (no measurable difference). The operational
database is 4.6 MB in total after the change.

## 4. Settings reviewed and kept

| Area | Decision | Evidence |
|---|---|---|
| Buffer pool 256 MB | kept | 99.9996 % of reads from memory after 500-user tests; 0 temporary tables on disk |
| Durability (`flush_log_at_trx_commit=1`, doublewrite) | kept | never weakened for speed |
| Connections (80) | kept; no pooler | budget about 38 of 80 for 2 replicas; peak 23 at 500 users; PHP-FPM bounds the connections |
| Redis caching | kept as is (public pages only) | after F1 the application replicas, not MySQL, use the CPU (app 623 % vs MySQL 239 % at 250 users) |
| Transactions | no retry added | 20 simultaneous registrations: 1 succeeds, 19 get a clear conflict, 0 deadlocks |
| Binary log | still off (finding F5) | proposal: enables point-in-time recovery; needs a restart and approval |

## 5. Load test before and after (test copy, k6, same machine)

| Users | Run | Requests/s | Median | p95 | MySQL CPU | App CPU |
|---|---|---|---|---|---|---|
| 250 | before | 322.9 / 265.2 | 234 / 282 ms | 430 / 982 ms | 401 / 413 % | 618 / 612 % |
| 250 | after | 334.4 / 354.0 | 104 / 104 ms | 601 / 427 ms | 250 / 239 % | 627 / 623 % |
| 500 | before | 321.4 / 347.6 | 962 / 768 ms | 1,275 / 1,344 ms | 402 / 414 % | 603 / 595 % |
| 500 | after | 337.1 / 372.4 | 767 / 528 ms | 1,660 / 1,599 ms | 255 / 253 % | 634 / 628 % |

0 errors in every run. At 100 users: p95 66 → 42 ms, MySQL CPU 173 → 102 %. The p95 at 500 users did not improve: the
application containers are saturated (≈ 620 % CPU in every run), so the queueing is in PHP, not in MySQL. More
application replicas or a larger server, not database work, is the next step for that load.

## 6. Before and after (comparison)

| Measure | Before | After |
|---|---|---|
| Share of database time in the two worst statements under load (F1 + F2) | 62 % | both removed (rewritten / indexed); not re-profiled |
| MySQL CPU at 250 users | 401–413 % | 239–250 % |
| Median response at 250 users | 234–282 ms | 104 ms |
| Registrations page / user list (10k users) | 6.1 / 1.1 ms | 0.3 / 0.1 ms |
| Audit by date / by action / e-mail log at 10× data | 273 / 205 / 68 ms | 0.13 / 0.34 / 0.06 ms |
| Operational database | 289 indexes, 4.5 MB | 292 indexes, 4.6 MB; same data, constraints and triggers |

## 7. Applying it to the operational database

1. Index review against the operational database (none of the five existed; none is a prefix of another; the two
   removals are true duplicates; no code names an index).
2. Fresh backup `20261208-145411`, restored in a separate MySQL and proven identical.
3. `scripts/test-lab/index-rehearsal.sh` on that backup in a network-less MySQL: apply, data unchanged (row counts
   and checksums of all 71 tables), schema equals the schema file, CHECK TABLE 71/71, rollback restores the
   definitions, re-apply, and a backup of the changed database restores identically. PASS.
4. Quiet period (0 requests in 15 minutes, no open transaction); applied with a 10 s lock-wait limit: 380 ms and
   290 ms, online (`ALGORITHM=INPLACE, LOCK=NONE`).
5. Afterwards: indexes present; triggers 14, foreign keys 148, checks 89 unchanged; CHECK TABLE 71/71; every row
   count and checksum unchanged except the e-mail worker's heartbeat; site, sign-in path, public pages, worker and
   scheduler working; regression suites green (phase 20 in the progress file).

## 8. Not done (proposals for the owner)

- Binary log for point-in-time recovery (F5).
- Read-only monitoring account on the operational copy (F6; done and tested on the test copy).
- Retention for `audit_logs` and `email_logs`, and exact counts → keyset paging when the e-mail log passes ~1M rows
  (DATABASE_OPTIMIZATION_PROGRESS.md, phase 18).
