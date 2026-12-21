# Final release readiness report

Date 2026-12-20/21, updated 2026-12-21 (checkpoint 18), branch `conference-features` (local; nothing pushed, merged, released or deployed; no live
migration, no live permission change, no real e-mail). HEAD at the time of writing: see `git log -1`; the verified
code state is **86ef230** (application) plus test-lab/test-spec commits 2f2dacd, 417a368, 1d8b142, 34d06ca, 5d0ecb5, and
the CI route-inventory fix f9b28de (no application code).

## Decision

**Not ready for release: BLOCKED.** Every mandatory check that ran has passed, with the corrections below. The defects
it found were fixed and re-verified. But several mandatory stages are still incomplete:

- the WebKit browser suite (Chromium and Firefox: 25/25 each)
- the contract regression
- the Docker test copy on the candidate image (migration through the runner, replicas, failover, Redis across
  replicas, monitoring, load tests, benchmarks)
- the Linux rehearsal
- physical devices and user acceptance

Done on 2026-12-21: reseed, certificate PDF inspection (automated part), branch integration (CI defect FV-9 fixed),
acceptance pack. FV-8 (names with letters outside Windows-1252 printed as "?") was **fixed on
2026-12-21 with the owner's approval**: Noto fonts (OFL), Devanagari shaped by HarfBuzz (commit 3d7e8b9).

Free memory stayed at 2.3–2.7 GB on 2026-12-21: the owner's Chrome holds about 1.4 GB and VS Code about 1.7 GB, so
heavy stages could not start (see "Stop point"). Production readiness is **not** claimed.

## Stop point and exact next commands

**2026-12-21 ~14:45 (checkpoint 21, HEAD after this commit):** done since the owner closed Chrome and Edge: candidate
images rebuilt and scanned (0/0), Unicode certificates verified in the image, affected specs in Chromium/Firefox,
**WebKit 25/25**, **contract 87/88 (+ documented 71)**, test copy migrated with the runner (7/7) and feature grants
(73/24), candidate on two replicas: balancing, failover, crash recovery, shared Redis limits and Redis outage, worker and
scheduler recovery. **Not started (memory):** available memory plateaued at 3.7–3.8 GB with the test copy running
(VS Code ≈ 2.6 GB, WSL VM ≈ 1.9 GB) even after pausing the idle worker, scheduler and mail catcher. The test copy is
stopped (data kept in its volumes; migrated, with the feature grants). Remaining, in order, each after confirming ≥ 4 GB:

```powershell
# start the test copy on the candidate images (test copy only; deploy/scalable/candidate.yaml, never with live.yaml)
docker compose -p cms-scalable --env-file "$env:LOCALAPPDATA\ConferenceCMS\scalable\scalable.env" -f deploy\scalable\compose.yaml -f deploy\scalable\candidate.yaml up -d --no-build
# 13. load test, 10 / 25 / 50 / 100 / 250 people (never 500); results in %LOCALAPPDATA%\ConferenceCMS\scalable\load-results.csv
& .\scripts\run-load-tests.ps1 -Label candidate-20261221 -Levels 10,25,50,100,250   # in PowerShell; with powershell -File the list is one string
# 14. monitoring: add --profile alerts to the compose command above (log-exporter first, then the rest, as cms.sh monitor
#     alerts does); check Prometheus targets and the 15 rules, Grafana on port 3001, then 18c (promtool on
#     deploy/scalable/monitoring/alert-rules-database.proposed.yml); then remove the profile
```

Then FINAL_CONFERENCE_FEATURES_TEST_PLAN.md steps 24–26 (benchmarks B/C/D, unused indexes, report export memory) and
the Linux rehearsal in WSL Ubuntu (`CMS_REHEARSAL=1`, its own project names; the same Docker engine as live).

**2026-12-21 (checkpoint 20, HEAD b8e1a86):** available memory 2.1–2.7 GB (the owner's Chrome ≈ 1.4 GB and Edge ≈ 0.7 GB
are open again and were not closed; VS Code ≈ 2.7 GB). Done light: read-only live account check (PASS), the
unprintable-name guard (FV-12), the QR decoder fix (FV-11). Heavy stages not started. **Next, when ≥ 4 GB is available:**
rebuild both candidate images (the app code and frontend changed: `docker build -t conference-cms:candidate .`,
`docker build --target gateway -t conference-cms-gateway:candidate .`), Trivy, certificate tests in the image; then
`checkinMethods` and `conferenceFeatures` again in Chromium and Firefox (QR decoder change), then WebKit, contract and
the Docker/Linux stages below.

**2026-12-21 ~08:00 (checkpoint 19):** after closing Chrome (owner-approved) and the Firefox run, available memory
stayed at 3.4–3.7 GB for 15 minutes; VS Code (this session) holds ≈ 2.5 GB. WebKit, the contract suite and the Docker
test-copy stages need ≥ 4 GB and were not started. Freeing about 0.5 GB more (for example restarting VS Code after this
session, or closing other applications) is enough. Next commands, in order (Git Bash, repository root; reseed first
if it is no longer 2026-12-21..24):

```bash
export LAB_SCHEMA_CHANGES="2026-12-16_schema_changes 2026-12-15_attendance 2026-12-15_certificates 2026-12-15_live_qa_polls 2026-12-15_feature_indexes"
E2E_BROWSERS=webkit bash scripts/test-lab/lab.sh e2e     # step 16
bash scripts/test-lab/lab.sh contract                     # step 21 (88 scenarios)
```

then the Docker test copy with the candidate images (steps 11b, 13b, 17, 18b, 18c, 24–27; load at 10/25/50/100/250
users) and the Linux rehearsal in WSL Ubuntu (separate project names; same Docker engine as live).

**2026-12-21:** the lab was reseeded at 06:36 (conference 12-21..12-24) and the Firefox progress was archived, so the
Firefox run starts from the first spec. Reseed again if it starts on a later day. Heavy stages wait for ≥ 4 GB free:
closing Chrome (about 1.4 GB) would be enough, but only with the owner's approval.

**Earlier (2026-12-20/21):** the Firefox suite was stopped by Claude Code for critically low system memory, and the computer had also slept for
7 h during the run. 6/7 spec files had passed; bulkEmail failed with the worker exiting `0xC0000142` (no resources),
which is not a result. Free memory after cleanup was 3.2–3.8 GB, below the 4 GB floor. The lab database is stopped.

When ≥ 4 GB is free (Git Bash, repository root):

```bash
export LAB_SCHEMA_CHANGES="2026-12-16_schema_changes 2026-12-15_attendance 2026-12-15_certificates 2026-12-15_live_qa_polls 2026-12-15_feature_indexes"
# The lab seed holds a conference dated CURDATE()..+3 (seeded 2026-12-20): reseed on any later day first.
bash scripts/test-lab/lab.sh reseed
E2E_BROWSERS=firefox bash scripts/test-lab/lab.sh e2e      # resumes: skips the 6 Firefox spec files already passed
E2E_BROWSERS=webkit  bash scripts/test-lab/lab.sh e2e      # step 16
bash scripts/test-lab/lab.sh contract                       # step 21 (88 scenarios; 71 and the CR-18 step differ by design)
```

After a reseed, rerun the 6 passed Firefox files as well: delete `%LOCALAPPDATA%\ConferenceCMS\test-lab\e2e-passed-firefox.txt`.
Then follow FINAL_CONFERENCE_FEATURES_TEST_PLAN.md steps 11b, 13b, 17, 18b, 18c, 20, 24–28 and the Linux checks (step 22
is done).

## Totals (this phase, executed and counted)

| | Executed | Passed | Failed | Skipped/blocked |
|---|---:|---:|---:|---:|
| Static checks: tsc (forced), ESLint, `php -l` 261 files, production build, MANIFEST 7 checksums | 5 | 5 | 0 | 0 |
| Dependency audits: npm prod, npm all, composer | 3 | 3 (after fix) | 0 | 0 |
| Frontend unit tests (Vitest) | 164 | 164 | 0 | 0 |
| Backend unit/feature tests (PHPUnit) | 117 | 116 | 0 | 1 skipped on Windows (runs in the image: 7/7 certificate tests) |
| Feature API suite (security, concurrency, attendance, certificates, Q&A, polls, rate limits, demo flow) | 199 | 199 | 0 | 0 |
| Redis LiveCache integration (up / down) | 8 | 8 | 0 | 0 |
| Database drills: live-backup rehearsal, backup/restore, PITR, privilege definition | 4 | 4 (after fixes) | 0 | 0 |
| Image vulnerability scans (candidate app, gateway) | 2 | 2 (after rebuild) | 0 | 0 |
| Browser, Chromium: 25 spec files (final passing runs) | 190 | 182 | 0 | 8 skipped by design |
| Browser, Firefox: 25 spec files (12-21, final passing runs) | 190 | 182 | 0 (feedback passed on rerun, see FV-10) | 8 skipped by design |
| Browser, WebKit | 0 | – | – | blocked |
| Contract (Node/PHP) 88 scenarios | 0 | – | – | blocked |

Failures seen and resolved during the phase are listed under "Defects". None was hidden by weakening an
assertion or raising a timeout.

## Evidence (commands and results)

All recorded with times in CONFERENCE_FEATURES_PROGRESS.md, checkpoint 17. Summary:

- **Frontend:**
  - `npx tsc -b --force`: 0 errors; ESLint: 0 errors and 0 warnings
  - Vitest: 26 files, 164 tests
  - `npm run build`: passes; largest chunk change ConvenorPage +7.5 % against 12-09 (limit 10 %)
- **Backend:**
  - `php -l`: 0 errors in 261 files
  - PHPUnit: 111/111, 424 assertions
  - Host note: `php -d extension=pdo_sqlite`. This computer's `php.ini` doesn't enable pdo_sqlite; CI and the image do.
- **Dependency audits:** after commit 86ef230, composer audit 0, npm audit 0 (production and development).
- **Candidate images** (HEAD 86ef230):
  - `conference-cms:candidate` sha256:218b82e22c47…, contains Symfony 7.4.27
  - `conference-cms-gateway:candidate` sha256:63d843a5ee4c…
  - Trivy 0.77.0, HIGH/CRITICAL with a fix available: **0 / 0**
  - The live images, scanned read-only, have 7 HIGH (app, Debian) and 6 HIGH (gateway, busybox). Releasing the candidate fixes them.
- **Redis:** with Redis up, 6/6 (miss and hit, TTL, lock released, forget, stampede 20 → 1 computation, no secrets in keys). With Redis down, 2/2 (database value in 4 ms, no error).
- **Schema changes:**
  - MANIFEST 7/7 checksums; the change files are unchanged since 12-16.
  - Rehearsal on a copy of **today's live backup** (20261220-155918, verified by its own task), with no network:
    - 71 tables restored; 5 changes applied in 0.6–1.3 s each
    - existing rows unchanged (row hashes); new tables empty
    - schema matches `current_schema.sql`; CHECK TABLE 79/79
    - rollback restores the original definitions, with identical CHECKSUM on all 71 tables; re-apply identical; backup round trip identical
    - The live database has 0 registrations, certificates and questions.
- **Lab feature database:**
  - feature API 199/199 under an account restricted like live (UPDATE on 73 tables, DELETE on 24)
  - backup/restore PASS: 78 tables, 24 triggers, the certificate files' SHA-256 equals `content_sha256`
  - PITR PASS: 78 table checksums equal the state just before the accident; 24 triggers / 164 FK / 317 indexes / 101 checks; restore and replay in 11.2 s
- **Browser (Chromium, 1 worker, lab):** 25/25 spec files, including:
  - responsive 54/54 (9 widths)
  - responsiveDevices 36 passed: 9 more widths, 5 landscape and 200 %-zoom viewports, touch-only navigation, and the stubbed camera with Switch camera (rear, then front)
  - checkinMethods: upload, code entry, verify-only
  - conferenceFeatures: verification page, live-page refusals, unknown ticket
  - unsavedChanges, uxResilience, usabilityAudit, and lifecycle specs main/portal/convenorPortal/submissions/registration/programme/notifications/reviewBidding
  - 49 e-mails caught locally by the lab's SMTP sink in the final passing runs; none left the computer.

**Added 2026-12-21 (checkpoint 18):**
- lab reseed PASS
- certificate PDF inspection (4 PDFs, QR decode, SHA-256)
- branch integration: clean merge; on the merged tree npm ci, tsc, lint, build, Vitest 164/164, PHPUnit 111/111, `php -l`, composer validate and audit, route inventory (after FV-9) and compose config
- Node reference tsc and lint
- ACCEPTANCE_TEST_PACK.md

## Defects found and fixed in this phase

| ID | Kind | Defect | Fix | Verified by |
|---|---|---|---|---|
| FV-1 | security (dependency) | 32 composer advisories published 12-10..17: html-sanitizer (XSS/memory), http-foundation, http-kernel, mime, mailer, routing, error-handler (Symfony 7.4.24–26); guzzle proxy header. 1 critical Vite dev-server advisory | patch/minor updates only (86ef230) | audits 0; full frontend and backend suites re-run |
| FV-2 | security (image) | candidate gateway 6 HIGH busybox CVEs: the `apk upgrade` layer came from the cache | gateway stage rebuilt without cache | Trivy 0 |
| FV-3 | test tooling | rehearsal compared index **order** with the schema file; live received one index later, so the definitions were identical (`db-changes.sh verify` is set-based) | index lines compared as a set per table | rehearsal PASS |
| FV-4 | test tooling | PITR drill used `mysqlbinlog` inside mysql:8.0, which no longer ships it; nothing was replayed | Windows 8.0.46 `mysqlbinlog.exe` (as the documented procedure); errors now stop the drill | PITR PASS |
| FV-5 | test tooling (important) | lab browser runs silently skipped the four feature schema changes (tracking table not dropped; restore errors ignored). Every browser run since 12-16 had been on a partial schema | table dropped; restore or schema error stops the run | Chromium 25/25 on the full schema |
| FV-6 | test tooling | the lab reseed was refused by the reference importer's safety check (account had grants on other lab databases); the stale 12-11 seed made the conference dates past | the lab account is recreated per seed | reseed PASS |
| FV-7 | test defect | spec expected the live pages' own 401 text; the routes redirect to sign-in first (since 12-15) | assert the redirect and the API's 401 | 6/6 |
| FV-8 | application | certificate PDFs used the base-14 fonts (Windows-1252): any other letter, e.g. "Ānanda Śrī", ṣ ṇ ū, Vietnamese, Devanagari, printed as "?". The documented limit said Devanagari only. The Node version behaved the same | **fixed (owner-approved):** `UnicodePdf`, bundled Noto fonts (SIL OFL 1.1), Devanagari shaped by HarfBuzz `hb-shape` (the PDF library cannot shape it), per-glyph ToUnicode + ActualText, two-line wrapping of very long names; Windows-1252 text unchanged | CertificateUnicodeTest 7/7 in the image (host 6 + 1 skip); 11 synthetic samples: extraction 11/11 (pypdf, pdfminer), fingerprints 11/11, QR 11/11 (php-qrcode reader; ZXing-js 10/11), PDFium and pdf.js visual check; API 199/199; Trivy 0 |
| FV-9 | CI | `check-route-inventory.php` (CI "PHP API" job) failed with 34 unexpected routes: the 12-15 feature routes were never added to its documented list. CI would have failed on this branch and after the merge | the 34 routes (all in CONFERENCE_FEATURES_ARCHITECTURE.md §3) listed | exit 0 in the main tree and the merged worktree |
| FV-10 | test environment (**root cause found, fixed**: Vite preview exits when its standard input ends; lab preview now `CI=true`) | twice in 50 spec-file runs (Chromium notifications 12-20, Firefox feedback 12-21) the lab's API (`php -S`) and Vite preview servers stopped answering at the start of a spec and then refused connections, with no error logged; no Windows crash or resource-exhaustion event; not reproduced in 6 isolated reruns | per-spec server logs with exit status added to `lab.sh` for the next occurrence; production uses nginx + PHP-FPM, not these servers | evidence in CONFERENCE_FEATURES_PROGRESS.md checkpoint 19 |
| FV-11 | application (fixed) | the check-in decoder ZXing-JS 0.23 read only 192/200 server-made ticket PNGs and 184/200 certificate QR codes (finder patterns not found); the codes are valid (ZBar 400/400, php-qrcode). "Upload QR image" failed for about 1 in 25 downloaded tickets | `qrDecode.ts` retries in pure-barcode mode → 200/200 and 200/200; 3 failing tickets as Vitest fixtures; same in `pdf-qr.mjs`. Live camera frames: physical test with ≥ 30 tickets | Vitest 170/170; API 201/201 |
| FV-12 | application (fixed) | a certificate could be made with "?" in place of letters for scripts without a bundled font (Bengali, Tamil, Arabic, CJK, …) | refused with a 400 before anything is stored; bulk generation skips and lists such recipients; the convenor page names them | PHPUnit, API suite +2 |
| FV-13 | test defect | `responsiveDevices` drawer helper clicked an off-screen link in WebKit; camera stub impossible in Windows WebKit (no MediaStream) | viewport-based helper; camera case skipped on Windows WebKit with the reason | 36 / 36 / 35 passed |

No application defect was found by the tests run in this phase. The 24 code-review fixes and 4 responsive fixes from
12-20 (CR-1…24, R-1…4) are now covered by PHPUnit, Vitest, tsc, ESLint, the API suite and Chromium. Firefox, WebKit
and the contract suite are still pending for them.

**Lab flake (not an application defect):** notifications failed twice because the lab's single-threaded `php -S` or
the Vite preview server did not answer. It then passed 3/3, including the same ordering twice. Production uses
nginx with PHP-FPM.

## Release requirements: PASS / FAIL / BLOCKED

| # | Requirement | Decision | Basis |
|---|---|---|---|
| 1 | Frontend type check, lint, unit tests, build | **PASS** | above |
| 2 | Frontend dependency audit | **PASS** | 0 after FV-1 |
| 3 | Browser console errors, loading/empty/error states, validation, unsaved changes, duplicate submission | **PASS (Chromium, Firefox, WebKit)** | usabilityAudit, uxResilience, unsavedChanges, main in all three engines |
| 4 | PHP syntax, PHPUnit | **PASS** | `php -l` 0 errors; PHPUnit 119/119 on the host (1 skip: no hb-shape on Windows); certificate shaping tests 7/7 in the image (before the 12-21 guard; re-run in the rebuilt image pending) |
| 5 | API integration, auth/session, RBAC, cross-conference isolation, validation, upload security | **PASS** | API suite 199/199, PHPUnit, Chromium specs |
| 6 | API contract regression (Node/PHP) | **PASS** | 87/88 identical; 71 = the documented intentional difference (concurrent upload: Node 500 deadlock, PHP 201) |
| 7 | Background worker and scheduler | **PASS (test copy, candidate)** | queued email held while the worker was stopped, sent ~4 s after restart (local catcher only); scheduler 11 jobs / 30 min, 0 failures, resumes after restart |
| 8 | Schema changes: checksums, order, tracking, rehearsal on a live backup copy, rollback | **PASS** | MANIFEST 7/7; rehearsal PASS |
| 9 | Test copy migrated with the runner (13b); feature grants on the test copy (11b) | **PASS** | precheck OK; 5 × apply next (2–5 s each, structure verified), verify (CHECK TABLE 18/18), adopt, status 7 of 7; grants UPDATE 73 / DELETE 24 |
| 10 | Keys, constraints, triggers, indexes vs the target | **PASS** | rehearsal schema = file; PITR meta |
| 11 | Query plans and benchmarks at 10k/50k/100k (steps 24–26) | **BLOCKED** | not run this phase; 12-15 EXPLAIN evidence only |
| 12 | Concurrency, duplicate prevention | **PASS (lab)** | API suite concurrency cases; 12-15 250-user lab run (0 deadlocks) |
| 13 | Database permissions definition | **PASS** | app-privileges-check |
| 14 | Restricted root and monitoring accounts on live | **PASS (read-only, 2026-12-21)** | app UPDATE 70 / DELETE 21 (73/24 after the approved feature grants), monitor PROCESS + REPLICATION CLIENT, grafana 8 columns, no root@'%', owner locked, binlog ON/ROW/14 d/sync 1/flush 1 |
| 15 | Backup restore, PITR | **PASS (lab, today's live backup copy)** | above |
| 16 | Candidate images built, scanned | **PASS** | app sha256:4bbb28695c94…, gateway sha256:ecff521e5ccc… (HEAD 4d2a106 code); Trivy 0 HIGH/CRITICAL fixable; certificate tests 9/9 inside the image |
| 17 | Gateway, both FPM replicas, load balancing, failover, restart/recovery, limits, network isolation, monitoring (18b/18c) | **PASS for replicas, balancing, failover, recovery**; monitoring pending | 10/10 split; 40/40 and 60/60 HTTP 200 while a replica was stopped / its FPM killed; automatic restart (count 0 → 1) |
| 18 | Redis rate limits and cache across replicas; Redis/MySQL/storage outages | **PASS (Redis)** | one shared counter across replicas (first 429 at request 61 of 70); Redis outage: 20/20 pages 200, logged fallback, recovery; LiveCache up/down 12-20 |
| 19 | Load tests 10/25/50/100/250 on the isolated environment | **BLOCKED** | not run this phase (memory); previous 250-user lab result 12-15 |
| 20 | QR attendance (valid/invalid/duplicate/revoked/reissued/wrong conference/window/corrections/exports/concurrency) | **PASS (API + Chromium, Firefox)**; FV-11 fixed for uploaded images (decoder 200/200); live camera: physical test with ≥ 30 tickets | API suite 201/201; checkinMethods; Vitest fixtures |
| 21 | Camera permission, start/stop, cleanup, switch | **PASS (emulated: Chromium, Firefox; stubbed camera)**; WebKit on Windows has no media stack (skipped with reason); physical **BLOCKED** | responsiveDevices; ACCEPTANCE_TEST_PACK.md §2 |
| 22 | Certificates: eligibility, generation, verification, revocation, reissue, fingerprint, rate limit | **PASS (API)** | API suite 201/201, incl. refusal of unprintable names (400, nothing stored, no number used) and bulk generation reporting them |
| 23 | Certificate PDF visual inspection (step 18) | **PASS (automated and emulated)**; manual items open | after FV-8: correct rendering of English, romanised Nepali, Nepali and Hindi Devanagari, Spanish, Vietnamese, German, Greek, Cyrillic, mixed script and a two-line long name in two readers (PDFium, pdf.js); text extraction, QR, IDs, fingerprints, revocation and reissue chain. **Manual:** printing at 100 % on paper, phone scan of a printed QR, Acrobat |
| 24 | Live Q&A and polls | **PASS (API + Chromium, Firefox, WebKit audience spec)** | API suite 201/201; audience spec |
| 25 | E-mail workflows in the catcher | **PASS (lab sink)** for the flows the specs cover; retry, daily limits, provider outage and worker recovery as in EMAIL_TEST_REPORT.md (not re-run) | 49 caught messages |
| 26 | Responsive 320–2560 px, landscape, zoom approximation, touch | **PASS (Chromium, Firefox, WebKit emulated)**; manual screenshots **BLOCKED** | responsive 54/54 in all three; responsiveDevices 36 / 36 / 35 |
| 27 | Full conference lifecycle | **PASS (Chromium, Firefox, WebKit; contract 87/88 + documented 71)** | main, portal, convenorPortal, submissions, reviewBidding, registration, programme, audience, badges, abstractBook, notifications |
| 28 | Security regression | **PASS (automated)** | API suite security and enumeration cases; secret scan of commits (no credentials, no env files) |
| 29 | Linux deployment rehearsal | **BLOCKED** | needs a Linux machine or VM |
| 30 | Branch integration in a worktree; CI configuration | **PASS** (after FV-9) | clean merge into php-backend (fast-forward possible); merged tree: npm ci, tsc, lint, build, Vitest 164/164, PHPUnit 111/111, php -l, composer validate/audit, route inventory, compose config; Node reference tsc and lint |
| 31 | Physical devices, UAT | **BLOCKED** (prepared) | ACCEPTANCE_TEST_PACK.md; testers needed |

## Browser compatibility matrix

| Engine | Kind | Result |
|---|---|---|
| Chromium (Playwright) | emulated | 25/25 spec files (this phase) |
| Firefox (Playwright 1555) | emulated | 25/25 spec files (12-21; feedback on rerun) |
| WebKit (Playwright 2370, Windows) | emulated | **25/25 spec files** (12-21, after FV-10 and FV-13) |
| iPhone/iPad Safari, Android Chrome, Samsung Internet, Edge | physical | **not tested**; checklist in RESPONSIVE_COMPATIBILITY_REPORT.md §8 |

## Performance

Not measured in this phase. The last verified results are:
- the 250-user lab run of 12-15 (7/7 checks, 0 deadlocks)
- the EXPLAIN ANALYZE results at 1k and 10k (DATABASE report §3)

Steps 24–26 and the k6 profiles at 10/25/50/100/250 users on the test copy remain to be run. No user count is claimed.

## Remaining limitations

- Physical devices and real Safari are untested.
- Certificates: scripts without a bundled font (Bengali, Tamil, Arabic, CJK, …) still print as "?"; badges, the abstract book
  and report PDFs still use the base-14 fonts (Windows-1252). Copying Devanagari from a PDF reader that ignores ActualText may add
  a space after a pre-base vowel sign (ि).
- The member and audience lists load everybody at once.
- The conference end time uses Nepal time (CR-7).
- The role-chip contrast is 4.28:1.
- 185 frontend files have had a pattern review only.
- The production Caddy image is not pinned.
- This computer's `php.ini` lacks pdo_sqlite for local PHPUnit.

## Physical-device and user-acceptance tests required

- RESPONSIVE_COMPATIBILITY_REPORT.md §8: 17 points × iPhone Safari, iPad Safari, Android Chrome, Samsung Internet, Edge.
- ACCEPTANCE_TEST_PACK.md brings these together with a sign-off table.
- QR_ATTENDANCE_GUIDE.md "Physical phone-camera test" (9 points, including Switch camera).
- UAT_GUIDE.md / UAT_ROLE_INSTRUCTIONS.md with the testers, recorded in UAT_TRACKER.xlsx.

## Required approvals (none requested or used)

1. Push `conference-features`; merge into `php-backend` (later `main`).
2. A fresh operational backup and its isolated restore check.
3. The five schema changes on the operational database, one approval each.
4. `scripts\db-hardening.ps1 -Live feature-grants -Apply`.
5. The live application update with the verified candidate image.
6. Public deployment: domain, server, Brevo domain authentication, and `APP_URL` set to the public HTTPS address before real certificates are issued.
7. FV-8: approved 2026-12-21 and done for certificates (badges and other PDFs unchanged).

## Release steps (only after every BLOCKED item above passes and the approvals are given)

From CONFERENCE_FEATURES_ARCHITECTURE.md §8:

1. Rebuild the candidate from the final commit; record image ids and `git rev-parse HEAD`.
2. On the test copy:
   - `scripts\scalable.ps1 backup`
   - 5 × `CMS_CHANGE_APPROVED=<id> bash scripts/db-changes.sh --container <test mysql> conference_cms_scale apply next --backup <folder>`, then `adopt` and `verify`
   - `scripts\db-hardening.ps1 feature-grants -Apply`
   - the browser suite on the candidate; a phone scan
3. Run `backup-live.bat` (keep it), then `feature-rehearsal.sh` on that backup.
4. `docker tag conference-cms:local conference-cms:pre-features-<date>`, and the same for the gateway.
5. In a quiet window, on live:
   - `db-changes.sh --container cms-live-mysql-1 conference_cms_local precheck --backup <3>`
   - `apply next` × 5, then `adopt` and `verify`
   - `scripts\db-hardening.ps1 -Live feature-grants -Apply`
   - `scripts\scalable.ps1 -Live update`
6. Post-release checks:
   - 8/8 containers healthy; `/api/health`
   - the 401/403 guards; worker and scheduler logs
   - a synthetic check-in, poll and public verification
   - `db-changes.sh … status` = 7 of 7; `db-hardening.ps1 -Live status`
   - the next backup and its restore check

## Rollback steps

From §9:

- **Application only:** `scripts\scalable.ps1 -Live rollback`. The previous version runs on the new additive schema.
- **Schema before any feature data exists:** `db-hardening.ps1 -Live feature-revoke -Apply`, then the rollback files in reverse order (indexes → live_qa_polls → certificates → attendance → schema_changes). The rehearsal above proved identical data after rollback.
- **Schema after feature data exists:** `2026-12-15_archive.sql` first. The data-preserving rollback passed 14/14 in the lab on 12-16.
- **Last resort:** restore the pre-release backup (DISASTER_RECOVERY.md). PITR uses the Windows `mysqlbinlog.exe` (FV-4).

## Public hosting readiness checklist (PUBLIC_DEPLOYMENT_PLAN.md)

- [ ] Server and domain; Caddy with HTTPS (pin the Caddy image)
- [ ] `APP_URL` / `CLIENT_ORIGIN` set to `https://…` (the production configuration refuses http, as the Redis test showed)
- [ ] Brevo sender domain authenticated, webhook secret set
- [ ] Off-site backups and a restore test there; binary-log retention; PITR rehearsal on that server
- [ ] `cms.sh` Linux checks (health, email, grants, monitor-accounts, monitor, schema, schedule) rehearsed (`CMS_REHEARSAL=1`)
- [ ] Monitoring alerts delivered; load test and rollback rehearsal on that server
- [ ] Physical-device checklist and UAT signed off
- [ ] Owner's written approval for each item in "Required approvals"
