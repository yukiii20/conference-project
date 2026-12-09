# Final performance report (2026-12-09)

All figures were measured on this computer (i9-12900H, 20 threads, 16 GB) against the **test copy** (synthetic data:
10,000 people, 8,000 registrations, 100,000 log entries, 300 conferences), never against the live copy. The live
copy was running at the same time, so about 2.3–3.7 GB of memory was free.

## What was changed and why it was slow

| Change | Why it was slow | Commit |
|---|---|---|
| The route table is built only for the routes a request can reach, and each pattern is compiled the first time it is tried | Every API request built all 374 routes (55 module routers) and compiled every pattern, about 1.2 ms of CPU before any work started | 5cb1996 |
| Laravel's config and events are cached when the container starts | Laravel read 10 config files and looked for events on every request, about 0.8 ms | f6e4723 |
| The image no longer contains the compiler or the `-dev` headers | No speed effect. The aim is security and image size (1.07 → 1.01 GB) | f6e4723 |

Nothing that affects durability or safety was relaxed. MySQL settings, transactions, validation, rate limits, the
number of copies and the number of PHP workers are all unchanged.

## CPU per request (sequential, both copies, cgroup counters, 600 requests per point, old and new code alternated)

| Variant | `/api/conferences/public` | `/api/conferences/e2e-conf` |
|---|---|---|
| Before (a6eaadd) | 7.50 / 7.74 ms | 6.32 / 6.25 ms |
| Lazy route table | 6.05 / 5.99 ms | 4.96 / 4.73 ms |
| + Laravel caches (candidate) | **5.17 ms (−32 %)** | **3.86 ms (−38 %)** |

## Load test (`scripts/run-load-tests.ps1`, k6 mixed workload, 2 copies, 30 s per level, same data and settings)

Mix: visitors 45 %, authors 30 %, organisers 15 %, administrators 6 %, writes 4 %, with 0.5–1.5 s between pages.

| Users | Before: req/s · median · p95 · p99 | Candidate: req/s · median · p95 · p99 | App CPU | MySQL CPU |
|---|---|---|---|---|
| 10 | 20.7 · 8 · 33 · 43 ms | 20.9 · 5 · 29 · 43 ms | 27 → 19 % | 11 → 12 % |
| 25 | 51.9 · 8 · 32 · 39 ms | 51.9 · 5 · 30 · 37 ms | 50 → 52 % | 22 → 20 % |
| 50 | 104.3 · 8 · 34 · 41 ms | 103.6 · 5 · 30 · 36 ms | 113 → 68 % | 43 → 40 % |
| 100 | 207 / 203 · 9 · 38–39 · 50–52 ms | 206 · 6 · 34 · 47 ms | 214–218 → 162 % | 92–101 → 98 % |
| 250 | 392 / 439 · 44–63 · **234–385** · 281–458 ms | **507 / 507** · 8–10 · **48–59** · 72–99 ms | 629–630 → 496–504 % | 256–268 → 314–318 % |

The 100- and 250-user levels were run twice for each version (before, candidate, before, candidate) because the
baseline varies by about 10 % between runs. Errors were 0 % in every run. The 500-user level was not run: the first
attempt was stopped by the low-memory guard, and the owner then excluded it.

**How to read this:** below 100 users the number of requests is set by the simulated people's pauses, so only the
response times and CPU use change. At 250 users the old version used up the PHP processors (630 % of the 600 % the
two copies are allowed) and requests queued: p95 234–385 ms. The candidate stays below that limit: p95 48–59 ms,
and about 30 % more requests answered.

**New bottleneck:** at 250 users the copies use 84 % of their CPU allowance (504 of 600 %) and MySQL uses 80 % of
its own (318 of 400 %). They are now nearly balanced, so both would need more room before this computer could carry
much more. The most verified on this computer is **250 people with these pauses: 507 requests per second, p95 under
60 ms, no errors**. This is not a figure for any number of people at once, and the load came from the same computer.

## Other measurements

| Item | Result |
|---|---|
| Statements per request (test copy) | session 8.3, notifications 5.1, my submissions 6.1, public list 4.1 (each includes 2 connection SETs) |
| Frontend first load | 6 files, 533 kB, **146 kB gzipped**; the QR scanner (125 kB gz), charts (109 kB gz) and Word preview (47 kB gz) load only where they are used; 57 files, 658 kB gz in total |
| Image size | 1.07 → 1.01 GB |
| Backup of the test copy | database 2.3 MB gz, files 1.7 MB; restore 23 s; every row count, 14 triggers, 148 foreign keys, 292 indexes and 285 files identical |
| Memory at 250 users | app copies ≤ 640 MB each (limit), host never below 2.9 GB free |

## Looked at and not changed

- **Redis cache for public pages:** stays off. It was measured on 2026-12-05 and gave no throughput gain, because PHP
  was the limit.
- **PHP-FPM workers and copies:** unchanged (2 copies × 8 workers). The earlier test showed that a third copy gives
  nothing on this computer.
- **Merging the two connection `SET` statements into one:** this would save one round trip per request. It is
  identical on MySQL 8 but not verified on the XAMPP MariaDB, and MySQL is not the limit. Optional.
- **FastCGI keep-alive from nginx to PHP:** this would also save one connection set-up per request. It was not tried,
  because there was no measured need.
- **Frontend:** the code splitting is already in place, and no measured problem justified a change.
