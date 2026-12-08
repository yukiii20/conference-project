# Database benchmark report

Measurements behind the [optimization report](DATABASE_OPTIMIZATION_REPORT.md). Intensive tests ran only on synthetic
copies; the operational database was only ever read (EXPLAIN of SELECTs, counts, checksums).

## 1. Environments

| Scenario | Database | Size |
|---|---|---|
| A: operational | `conference_cms_local` (read-only checks) | 4 users, 4 conferences, 18 audit entries, 6 e-mails; 4.6 MB |
| B: test copy | `conference_cms_scale` in `cms-scalable` | 10,031 users, 316 conferences, 8,079 registrations, 3,205 submissions, 102,636 audit entries, 50,132 e-mails; 53 MB data + 86 MB indexes |
| C: 10× | `db-scale-c`, a network-less container restored from B and grown with `scripts/test-lab/scale-seed-c.sql` | 50,031 users, 500 conferences, 199,991 registrations, 49,941 submissions, 1,002,636 audit entries, 200,132 e-mails; 372 MB data + 738 MB indexes |

All: MySQL 8.0.46, 256 MB buffer pool, same computer. C keeps every foreign key, unique key, check and trigger
enabled while it is filled; dates are spread over two years.

## 2. Query benchmark (B vs C)

`scripts/test-lab/scale-bench.sh <container> <root-password> <label> [query filter]` runs each of 15 application
query shapes 20 times in one session after one warm-up run, subtracts the fixed cost of `docker exec` (measured with
`SELECT 1`), and reports milliseconds per call. Values under about 1 ms are within the noise and print as 0; for
those, MySQL's own `EXPLAIN ANALYZE` time is given. It refuses the operational container.

| # | Query (application screen) | B | C | C with the 2026-12-08 indexes |
|---|---|---|---|---|
| 01 | Convenor submissions overview (all 3,205 of one conference) | 16–18 | 17–19 | – |
| 02 | Registrations page (50) | 0.9–1.2 | ≤ 0.2 | – |
| 03 | Registrations count | 2.9–3.5 | 2.3 | – |
| 04 | Super Admin users page (50) | ≤ 1.9 | ≈ 0 | – |
| 05 | Users count | 0.2–0.5 | 2.1–2.3 | – |
| 06 | Public conference list | 0.8–1.4 | 0.9–2.6 (485 rows vs 301) | – |
| 07 | Audit log, latest 50 | ≤ 0.9 | ≈ 0 | – |
| 08 | Audit log of one conference | ≤ 0.8 | ≈ 0 | – |
| 09 | Super Admin audit log, last 7 days | 35–36 | 273–277 | 0.13 |
| 10 | E-mail log page | 20 | 68–70 | 0.06 |
| 11 | E-mail log count | 3.0–3.5 | 12.3–12.8 | – |
| 12 | Users created in the last 30 days (chart) | 4.4–4.7 | 5.6–6.9 | – |
| 13 | An author's own submissions | 1.0–1.7 | ≤ 0.3 | – |
| 14 | A user's notifications | ≤ 0.6 | ≤ 1.6 | – |
| 15 | Audit log filtered by action | 21 (0 matches) | 205 | 0.34 |

Twelve shapes stay flat because they read a page through an index. Three grew roughly with the table and are fixed by
the 2026-12-08 indexes. The counts (03, 05, 11) and the full lists (01, 12) grow linearly but stay small at this
size; thresholds are in the progress file (phase 18). On B with the new indexes: 0.36 / 0.75 / 0.47 ms (09 / 10 / 15).

A first run on C was discarded: that container still had three indexes from an unrecorded experiment (it showed
0 ms for 09, 10 and 15). They were dropped and C re-measured twice on the shipped schema.

## 3. Index cost

Inserting 100,000 audit rows into C inside a transaction that was rolled back: 2.1–3.6 s without, 1.6–2.3 s with the
two audit indexes. The difference is within the run-to-run noise.

## 4. Load test (B, k6 through the load balancer)

Profile (`deploy/scalable/load.js`): people browsing with about one second between pages: public list and conference
page, session, an author's submissions and notifications, the convenor's submissions and registrations, the Super
Admin user list and audit log, plus marking notifications read and creating draft submissions; 100, 250 and 500
virtual users; each "before" and "after"
run twice. Raw rows: `logs/final-2026-12-06/db-load-results.csv`.

| Users | Before: req/s, median, p95, MySQL CPU | After: req/s, median, p95, MySQL CPU |
|---|---|---|
| 100 | 196.7, 10 ms, 66 ms, 173 % | 196.4, 10 ms, 42 ms, 102 % |
| 250 | 322.9 / 265.2, 234 / 282 ms, 430 / 982 ms, 401 / 413 % | 334.4 / 354.0, 104 / 104 ms, 601 / 427 ms, 250 / 239 % |
| 500 | 321.4 / 347.6, 962 / 768 ms, 1,275 / 1,344 ms, 402 / 414 % | 337.1 / 372.4, 767 / 528 ms, 1,660 / 1,599 ms, 255 / 253 % |

0 errors throughout. Application CPU was 595–634 % in every run at 250 and 500 users: the PHP replicas are the
bottleneck, which explains why the p95 at 500 users did not improve while MySQL's CPU fell by 40 %.

## 5. Operational database (read-only, after the change)

`EXPLAIN ANALYZE` of the five affected SELECTs: 0.006–0.04 ms. The registrations page, audit by date and audit by
action already use the new indexes; the 4-row user list and 6-row e-mail log are sorted in memory, which MySQL
correctly prefers at that size.

## 6. Reproducing

```bash
# B (test copy running):
bash scripts/test-lab/scale-bench.sh cms-scalable-mysql-1 "$(docker exec cms-scalable-mysql-1 printenv MYSQL_ROOT_PASSWORD)" B
# C: restore a test-copy backup into a container started with --network none, run scale-seed-c.sql in it, then:
bash scripts/test-lab/scale-bench.sh db-scale-c "$(docker exec db-scale-c printenv MYSQL_ROOT_PASSWORD)" C
```
