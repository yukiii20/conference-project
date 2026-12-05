# Load test report, 2026-12-04

**Result:** two copies behind the load balancer answered **398 requests per second** without errors. The kind of server the
XAMPP application uses managed about **20**.

Computer: 20 logical processors, 16 GB memory, about 2 GB free during the tests. Data: 10,000 people, 8,000 registrations in
one conference, 100,000 log entries, 300 conferences. Each simulated person opens pages with 0.5-1.5 seconds between them
(visitors 45%, authors 30%, organisers 15%, administrators 6%, writes 4%), for 22 seconds after an 8-second start. Every run
had 0% errors.

![Requests answered per second](docs/images/load-throughput.svg)

![Time to answer 95% of requests](docs/images/load-p95.svg)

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

![Database time before and after](docs/images/database-time.svg)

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

## Redis copy of the public pages (2026-12-05, 2 copies, same data, measured back to back)

| Workload | Cache | 250 people | 500 people | MySQL CPU |
|---|---|---|---|---|
| Visitors only | off | 379/s, p95 143 ms | 456/s, p95 633 ms | 132-149% |
| Visitors only | on | 386/s, p95 127 ms | 382/s, p95 865 ms | 7-9% |
| Full mix | off | 351/s, p95 504 ms | 381/s, p95 1,175 ms | 343% |
| Full mix | on | 312/s, p95 415 ms | 337/s, p95 1,151 ms | 282-321% |

Redis answered 72,465 of 72,505 lookups (99.9%), and the answers were byte for byte the same as without it. The cache takes
nearly all database work away from visitors, but the number of requests answered did not rise: on this computer the PHP
processes (2 copies with 3 processor cores each) are the limit for these pages, and repeated runs vary by about 10%. **It is
therefore off by default** (`PUBLIC_CACHE_SECONDS=0`). Turn it on when the database is the shared limit, for example with
copies on several servers.

## Not measured

Sign-in under load (limited to 20 attempts per 15 minutes) and large uploads under load. Repeat with `scripts\run-load-tests.ps1`; baseline: `lab.sh baseline`.
