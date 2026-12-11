# Final test report (2026-12-09)

Everything below ran against isolated environments: the code itself, the Docker **test copy** (port 8090,
`conference_cms_scale`, synthetic data, email caught locally) and throwaway containers. Nothing ran against the live
copy, apart from read-only health checks. "Candidate" means the image built from commits 5cb1996, f6e4723 and
98c5cf5, which was run on the test copy only.

| Suite | Target | Result | Notes |
|---|---|---|---|
| PHPUnit | backend-php | **Passed** 93/93 (359 assertions) | after every backend change |
| Route inventory | backend-php | **Passed** 368/368 + 6 documented PHP-only | |
| PHP syntax (php -l) | all PHP sources | **Passed** | |
| composer audit | backend-php | **Passed**, 0 advisories | |
| Frontend lint / unit / build | root | **Passed**, 152/152 tests | |
| Node reference (tsc, lint) | server/ | **Passed** | kept as the migration reference |
| CI "Production image" job, every step | candidate | **Passed** | 4 processes, site served, `/.env` 404, no `.env*` files, Trivy 0 fixable HIGH/CRITICAL, gateway build, both compose files |
| Security probe (`scripts/security-probe.mjs`) | test copy, candidate | **Passed** 38/38 (twice) | access control, isolation, CSRF, injection, sessions, rate limits, headers, path traversal. **A middle run gave 32/38**, after the browser seed had replaced the test data: no second conference was present (data), and the mass-assignment check echoed the seed's name "E2E Convenor", which the name rule refuses (digit), giving a 400. Fixture fix in the probe (a fixed valid name); the name rule is unchanged |
| Scalable / resilience (`scripts/scalable-test.mjs`) | test copy, candidate | **Passed**, all checks | one copy killed (0 failed), Redis stopped, MySQL stopped (503, then recovered in 1 s), shared rate limit, upload races, one-time email and scheduler. The first run's restarts brought the copies back on the default image, because the script had no override. It now accepts `LAB_COMPOSE_EXTRA`; the final run stayed on the candidate image throughout (checked before and after) |
| Invitation end to end (`scalable-invite-check.mjs`) | test copy | **Passed** 6/6, twice | |
| Email verification (`email-verify.mjs`) | test copy, candidate | **Passed** 111/111 | **First runs: 2 failures (HTTP 429)**, reproducible when run straight after the invitation check (a shared sign-in allowance). Test fix in 546ee22: each suite clears the rate-limit counters first; the limit itself is unchanged. After the fix: 6/6, 111/111, 6/6 back to back |
| Concurrency race (`concurrency-race.sh 20`) | test copy, candidate | **Passed** | same person ×20: 1 ok, 19 conflicts, 1 row; 20 people: 20 unique consecutive numbers; 0 deadlocks |
| Conference lifecycle (`scripts/lifecycle-check.mjs`, new) | test copy, candidate | **Passed** 75/75, twice | first run 59/72: 13 failures caused by the new script's own wrong request shapes (settings, reviewer list), fixed in the script; no application change |
| Browser tests (Playwright, Chromium, **1 worker**) | Docker test copy, candidate | **Passed** 22/22 specs, 124 tests | run twice (before and after the bell fix); after the sign-up fix the 5 affected specs again: 37/37; after the cross-browser test fixes portal 13/13, responsive 54/54, uxResilience 6/6 |
| Live release checks (read-only) | live copy | **Passed** | two releases; 8/8 containers; health, routing, 401/403/404, Redis, worker, scheduler; 5 pages × 2 widths rendered, 0 script errors |
| GitHub Actions | push 7cf3685 | **Passed** 4/4 | run 48319177249; the image check failed on every push before |
| Responsive spec with 360 and 1920 px added | Docker test copy | **Passed** 54/54 | was 42 |
| Accessibility (axe-core 4.14.1, 19 pages, 5 kinds of visitor) | test copy, candidate | **12** findings (25 → 18 → 12 today; 104 before 2026-12-05) | the 12 left are the role-chip contrast (brand colour, your decision) |
| Backup and restore | test copy | **Passed** | backup, then restore in 23 s; every row count, triggers, FKs, indexes and files identical |
| Monitoring | test copy, candidate | **Passed** | 6/6 Prometheus targets up; 27/27 dashboard expressions return data |
| Load 10–250 users | test copy | **Passed**, 0 % errors | FINAL_PERFORMANCE_REPORT.md |
| Load 500 users | test copy | **Not executed** | stopped by the low-memory guard, then excluded by the owner |
| Firefox (Playwright build 1555) | Docker test copy, candidate, 1 worker | **Passed**: main 19/19, portal 13/13, responsive 54/54, uxResilience 5/5 + 1 skipped | the upload-progress test needs Chromium's DevTools protocol (skipped elsewhere) |
| WebKit (Playwright build 2370, Windows) | same | main 19/19, portal 13/13, uxResilience 5/5 + 1 skipped; **responsive 53/54 + 1 flaky** (passed on retry) | WebKit's Windows build counts the scrollbar against CSS width: a long page at exactly 768 px is laid out at 760 px (mobile drawer). The app stays usable there (Menu opens; checked). The first runs failed 2 and 3 tests; the test helpers now wait for either the link or the Menu toggle; staff "My ticket" at 768 px stays flaky (the check-in page keeps resizing). Real Safari uses overlay scrollbars. Not every Safari version is covered |
| Node ↔ PHP contract (88 scenarios) | lab | **Not re-run** | last result 2026-12-08 (`test-lab/contract-results.txt`). The router change keeps route order and matching; route inventory, PHPUnit and the browser and API suites above passed |
| Formal user acceptance testing | | **Not done** | none claimed |

Flaky tests: none hidden. All intermittent failures were in the test set-up (shared sign-in allowance, seed data,
image override) and are explained above; none needed an application change. Raw outputs: the university evidence
register E25–E34 (local, untracked).

## Addendum 2026-12-11

Contract 87/88 after the PHP library update (scenario 71: known Node-side deadlock). Lab Chromium 23/23 with the
new frontend before that update; a combined run afterwards could not complete under memory pressure (PRODUCTION_READINESS_REPORT.md part F).
WebKit and Chromium responsive 54/54 without retries. PITR drill PASS. Narrowed DELETE grants: lifecycle 75/75, browser 22/23
(the 23rd needs the unreleased frontend). Alert rules: 14 ok, RedisDown fired on an induced outage. UAT tracker formulas verified in Excel.
