# Load test report, 2026-12-04

**Result:** two copies behind the load balancer answered **398 requests per second** without errors. The kind of server the
XAMPP application uses managed about **20**.

Computer: 20 logical processors, 16 GB memory, about 2 GB free during the tests. Data: 10,000 people, 8,000 registrations in
one conference, 100,000 log entries, 300 conferences. Each simulated person opens pages with 0.5-1.5 seconds between them
(visitors 45%, authors 30%, organisers 15%, administrators 6%, writes 4%), for 22 seconds after an 8-second start. Every run
had 0% errors.

| Simulated people | XAMPP-style server | 1 copy | 2 copies | 3 copies |
|---|---|---|---|---|
| 25 | 19/s, p95 776 ms | 50/s, 35 ms | 51/s, 34 ms | - |
| 100 | 21/s, p95 3,877 ms | 196/s, 43 ms | 196/s, 43 ms | 195/s, 43 ms |
| 250 | - | 243/s, 626 ms | **356/s, 459 ms** | 363/s, 377 ms |
| 500 | - | 246/s, 1,990 ms | **398/s, 887 ms** | 361/s, 1,221 ms |

(requests per second, then the time within which 95% were answered)

At 500 people, two copies: average 615 ms, median 673 ms, p99 947 ms, application CPU 635%, MySQL CPU 380% (limit 400%),
application memory 187 MB.

**What this means**
- Up to about 100 people at once, one copy is enough and pages take about 10 ms (median).
- Two copies are the best choice here. A third gives nothing: MySQL is at its processor limit.
- These are people with pauses between pages, not 500 requests in the same instant, and the tests came from the same
  computer. The result does not show support for thousands of people at once.

## Improvements made from measurements

| Change | Before | After |
|---|---|---|
| "My submissions" query | 41 ms | 0.7 ms |
| Session "last seen" written on every request | 19% of database time | once a minute |
| Registrations list (earlier test, one request) | 209 ms | 100 ms |
| Audit log (earlier test, one request) | 92 ms | 30 ms |
| Database time for the same 8-second load | 41.6 s | 13.0 s |

One copy before these query changes: 229 requests/s at 250 people with MySQL at 334% CPU; after: 243/s at 207%. Earlier
2- and 3-copy results were discarded because the test itself had made one author's list longer with every run.

**Limits of the comparison:** the XAMPP-style server ran on Windows with its own MySQL; the copies ran in Linux containers.

## Not measured

Sign-in under load (limited to 20 attempts per 15 minutes), large uploads under load, and Redis page caching (see
`SCALABLE_ARCHITECTURE.md`). Repeat with `scripts\run-load-tests.ps1`; baseline: `lab.sh baseline`.
