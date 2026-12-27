# Final test report

## 2026-12-27 — acceptance fix round (D-1), candidate `final-4a28b30`

Code **4a28b30**; images `conference-cms:final-4a28b30` **sha256:e01c55b1c708…** and
`conference-cms-gateway:final-4a28b30` **sha256:b1b583c546…** (full IDs: FINAL_RELEASE_CHECKLIST.md §1), built from a
clean `git archive` of the commit. Isolated environments only (test lab 127.0.0.1:3399 with the five reviewed schema
changes applied after each restore, throw-away containers); synthetic data; live and the UAT practice copy only read.

**Input reviewed:** no tester results have been returned (UAT_TRACKER.xlsx is the unchanged template; no defect report,
feedback or sign-off). The only confirmed defect was D-1 from the automated audit.

### D-1: what was wrong (measured, corrects the 12-26 record)
The super-admin header fits at 320 px (ends at 296 of 312 px). The overflow came from the statistic cards
(`StatCard`): a long word in the label ("submissions", "registrations", "conferences" ≈ 84 px) could not wrap, so the
36 px icon was pushed out of the card: by up to 21 px at 320 px, onto the border at 360 px (all engines), and in the
staff check-in desk's "Today" column (100 px of content) at **every** width, desktops included. At 320 px in WebKit
(classic 8 px scrollbar) this made the page 5 px wider than the screen. Fix: the card is a size container; at 8.5 rem
of content or less the icon goes above the label; the label may shrink and splits a word only as a last resort; padding
and gap slightly tighter below 640 px. Wider cards look exactly as before. A first attempt (hyphenating labels) was
rejected after a screenshot showed words split mid-word in WebKit.

### Results

| Suite | Result | Kind |
|---|---|---|
| D-1 regression tests (mobileUx: admin dashboard 320 and 360 px, convenor Attendance 320 px + side by side at 1280 px) | **old code: 3/3 fail** (icons 128..169 px outside cards 16..148 etc., page +5 px); **fix: 3/3 pass** in WebKit, Chromium and Firefox | automated |
| Types, lint (src + e2e), production build | clean | automated |
| Vitest | **334/334** (30 files) | automated |
| PHPUnit (inside the image's PHP 8.3.38, repository read-only, no network, local `.env` masked) | **175/175**, 796 assertions | automated |
| Browser suites, Chromium / Firefox / WebKit (29 spec files each, final code) | **29/29 / 29/29 / 29/29** | automated |
| Same, on the image's own frontend bundle: mobileUx ×3 engines, adminPortal + convenorPortal (WebKit) | all pass | automated |
| Image smoke start (as CI) | 4 processes RUNNING, `id="root"` served, `/.env` 404, no `.env*` in the image | automated |
| Dependency audits | npm production 0, composer 0 | automated |
| Trivy 0.77.0 (pinned digest), HIGH/CRITICAL with a fix | app **0**, gateway **0** | automated |
| Commit diff scan (secrets, personal data) | nothing (only the synthetic fixture password constant) | automated |
| Contract suite | **not re-run**: no route, payload or PHP file changed | — |
| Super Admin dashboard at 320 / 414 px, WebKit screenshots | icons inside cards, whole words, 414 px unchanged look | **manual (me, not a tester)** |
| Real phones, cameras, paper; 94 lifecycle scenarios | **not done**: testers have not returned results | manual, outstanding |

Re-runs and lab notes (no product defect): the lab's seed snapshot was from an earlier day, so the fixture conference
had ended and `sessionTimer` could not create a session for tomorrow → `lab.sh reseed`, then pass; WebKit
`convenorPortal` and `seo` re-run after the lab's preview server stopped / was not ready (FV-10); `unsavedChanges`
(WebKit) and `mobileUx` record-cards test (WebKit, image bundle) each 1 flaky = a sign-in to the single-threaded lab
server took > 45 s, passed on retry.

Test fixes (test code only): `registration.spec.ts` now waits for the certificate release before signing in again
(WebKit could cancel it: 1 e-mail instead of 2); `themeTokens.test.ts` normalises CRLF (on this Windows checkout with
`core.autocrlf=true` the file failed to load, so its 79 tests were silently not running).

---

# Final test report — final hosting candidate (2026-12-26)

Candidate: branch `final-hosting`, code at **8f295f2** (commits after it change only `deploy/production/cms.sh`,
tests and documents — none is in the image build context). Images `conference-cms:final-8f295f2`
**sha256:1ee31527f0d0462530775d00e825855b47f536c418af8ed75d9ae834046643ce** and `conference-cms-gateway:final-8f295f2`
**sha256:36c8d750bce3fc474ba2e042590f9693e5faec9922a54d8c8c71414175d57b4b**. Everything ran in isolated environments
(test lab 127.0.0.1:3399, throw-away containers, an isolated Docker engine); live was only read. Synthetic data only.
Results are as measured; a "re-run" is stated where a lab infrastructure failure (below) forced one.

| Suite | Result |
|---|---|
| Frontend types, lint, unit tests | `tsc -b`, ESLint (src + e2e) clean; Vitest **334/334** (30 files) |
| PHP unit/feature tests (inside the final image's PHP, code read-only, no network) | **175/175**, 796 assertions |
| Contract comparison with the Node reference (88 scenarios, fresh run) | **82/88 identical**; 5 differ only by the documented public-image `Cache-Control … immutable`, 1 (scenario 71) by the documented concurrent-upload behaviour — no new difference |
| Browser suites, Chromium (29 spec files, every role, phone/tablet/desktop, dark mode) | **29/29** (uiUx and responsiveDevices re-run after the lab's preview server stopped) |
| Browser suites, Firefox | **29/29** (reviewBidding re-run after a test race was fixed, see below; audience and portal each 1 flaky = passed on retry) |
| Browser suites, WebKit | **29/29** (portal and responsive re-run after preview stops; portal's release race fixed; responsive 1 flaky) |
| Dark-mode suite (contrast audit 15 pages × phone/desktop, persistence, no flash, print, keyboard) | 22/22 in each engine |
| Dependency audits | npm production 0, npm all 0, composer 0 (after `nesbot/carbon` 3.17.0) |
| Image scan (Trivy 0.77.0, HIGH/CRITICAL with a fix) | app **0**, gateway **0** |
| Migration rehearsal on today's live backup 20261226-130003 (no network) | **PASS**: 5 changes 0.2–0.4 s each, existing data unchanged (row hashes), schema = current_schema.sql, CHECK TABLE 79/79, rollback byte-identical, re-apply identical, backup compatible |
| Isolated Linux server rehearsal (LINUX_DEPLOYMENT_VERIFICATION.md §5) | install → migrate → 7 of 7 → **release of the scanned images** (6.1 s outage) → rollback (6.6 s, was ≈ 39 s) → dated rollback → erasure → restart alert → **server restart: back in 22 s by itself** → verify; 3 defects found and fixed |
| Frontend size (final vs 12-23 candidate) | entry script 107.9 KB vs 108.6 KB gzip; all scripts +8 KB gzip (lazy sections); CSS +3.3 KB gzip (dark theme) |

## Defects found in this pass

| # | Where | Defect | Status |
|---|---|---|---|
| H-1 | WebKit, 768 px, classic scrollbars | phone drawer and desktop sidebar flipped without end (scroll lock changed the width WebKit measures) | fixed 03e8184, verified (WebKit responsive 54/54) |
| H-2 | `composer audit` | `nesbot/carbon` < 3.17.0, 2 advisories published 2026-12-26 | fixed 9bc1113 |
| H-3 | production overlay | MySQL fixed at 900 MiB while the plan recommended 1–4 GB buffers | fixed 09bbfb8 (`MYSQL_MEM_LIMIT`) |
| H-4 | monitoring | no scheduler heartbeat, no container-restart alert | fixed 6fa7ae2, rehearsed |
| H-5 | `cms.sh release` | refused Git Bash's binary-mode checksum lines | fixed 686bb2e, rehearsed |
| H-6 | `cms.sh migrate` | accepted a backup whose trigger owner does not exist (every write to those tables would fail) | fixed 34d7a53 |
| H-7 | `cms.sh verify` | restored with the floating `mysql:8.0` | fixed 34d7a53, rehearsed |
| H-8 | e2e (tests only) | WebKit console note about `interactive-widget`; sr-only input check; WebKit media routing; two sign-out-before-save races | fixed 03e8184, 6828115 |
| H-9 | documents | `schema adopt` needs its own approval token | fixed c81423c |

**Lab infrastructure (not the application):** the lab's Vite preview server stopped mid-spec in 6 spec-file runs of the final pass (and 3 earlier today) (FV-10,
`preview exited with status 0`; every affected test failed with "connection refused" and passed when the spec file was
run again). It concerns only the lab's static preview on this computer; the Docker gateway and the server use nginx.

## Not tested (needs people, devices, a server or a domain)

Manual UAT of the conference lifecycle by testers (94 scenarios, UAT_GUIDE.md), real phones/tablets/iPads/laptops
(PHYSICAL_DEVICE_TEST_PLAN.md), real cameras (UAT_QR_CAMERA_CHECKLIST.md), printed certificates
(UAT_CERTIFICATE_CHECKLIST.md), screen-reader pass, Let's Encrypt, Brevo delivery and webhook on the real domain,
restic to a real bucket, a load test on the real server. **None of these is marked passed.**

---

# Earlier report (2026-12-09), kept for the record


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
