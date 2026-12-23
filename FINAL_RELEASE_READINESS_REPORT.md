# Final release readiness report

Date 2026-12-20/21, updated 2026-12-23 (checkpoint 23) and **2026-12-23 (checkpoint 24, final automated verification)**,
branch `conference-features` (local; nothing pushed, merged, released or deployed; no live migration, no live permission
change, no live container change, no real e-mail, no indexing enabled). Code commits since the 12-21 candidate (4d2a106):
f78f79d, 3eacecb, 8d07f1c, 9e077fb (SEO and page handling), ea6f4c9 (XLSX exports), 491427e (two advisories),
**bb25670** (e-mail worker claim, FV-16); deployment files **e9a9b8a, b42047a** (`cms.sh`, FV-17/18) and **615c4b1**
(`container-stats` health check, FV-19); test tooling **ff92038** (FV-15).

## Decision

**All mandatory automated requirements PASS on the final candidate images. The release approval package is issued
below for the owner's decision. Nothing is released.** Production readiness for real users is **not** claimed:

1. **Physical devices and team acceptance (requirement 31)** are not done: testers and devices are needed.
2. **Public hosting** items (Let's Encrypt, Brevo delivery, Google rendering, rich-result and preview validators, field
   Core Web Vitals) need the approved public domain and server.
3. **Every release step needs the owner's written approval** ("Required approvals"); none was requested or used.

Search-engine indexing is implemented but **off** everywhere (`SEO_INDEXING=false`; even `true` has no effect without a
public HTTPS `APP_URL`, verified in the production-mode rehearsal).

## Release preparation (checkpoint 25, 2026-12-23 evening): still frozen

The verification results above are accepted by the owner as the basis for release preparation. Development stays
frozen. **FINAL_DEPLOYMENT_HANDOVER.md** is the entry point; nothing was pushed, merged, released or deployed:
- live copy and operational database unchanged;
- read-only status checks only: 2 of 7 changes, binary log ON 14 days, root restricted, monitoring account;
- no real e-mail.

Done in this checkpoint:
- Candidate confirmed:
  - HEAD 533e289;
  - app image built one minute after bb25670, containing the FV-16 query;
  - commits after it change no file in either image.
  - A cached rebuild gives identical layers but a different image ID. So the release procedure switches to the
    verified images by tag, through `scalable.ps1`'s own rolling switch, instead of `-Live update`.
- UAT practice copy = test copy on the candidate images:
  - UAT baseline 2 restored;
  - db-changes.sh precheck + 5 × apply (5/4/4/3/2 s, health 200 after each, old application running), adopt,
    verify 18/18, status 7/7;
  - feature grants 73/24;
  - 34 synthetic QR tickets (`scripts/uat-qr-tickets.mjs`): decoded 34/34, 34 distinct, expected desk answers;
  - baseline 3 saved;
  - `start-uat.bat`.
- Windows release switch rehearsed on the test copy with renamed tags (live tags untouched):
  - release 213/213 requests answered;
  - rollback to the old images on the new schema 218/219 (the gateway's planned ~2 s swap);
  - re-release 212/212.
- Linux `cms.sh update`/`rollback`: rehearsed in an isolated Docker-in-Docker engine with its own image store
  (LINUX_DEPLOYMENT_VERIFICATION.md §3):
  - old live images → schema 7/7 + grants 73/24 → `update` (no-cache build of 533e289; about 8 s outage);
  - `rollback` (about 39 s outage; all services recreated);
  - `update` again (about 8 s);
  - rollback without `:previous` refused;
  - data fingerprint unchanged throughout; two builds of the same code gave two different IDs (L-1);
  - the host's tags were unchanged.
  This removes the "update/rollback not rehearsed" limitation, except for a real server.
- GitHub readiness:
  - fast-forward possible;
  - audits npm 0/0, composer 0;
  - no tracked secrets or real personal data.
- Documents:
  - UAT: 120 scenarios; camera, device and certificate checklists; defect template; sign-off form;
  - releases: OPERATIONAL_DATABASE_RELEASE.md, DOCKER_RELEASE_PROCEDURE.md, GITHUB_INTEGRATION_PLAN.md;
  - hosting and SEO: PUBLIC_HOSTING_CHECKLIST.md, SEO checklist gates;
  - UNIVERSITY_DOCUMENTATION_UPDATES.md.
- Defect **FV-20** (deployment documentation) fixed. Read-only release helper `scripts/db-rowcounts.sh` (row counts,
  CHECK TABLE).
- Memory: the owner approved closing Chrome and closed VS Code; the Docker VM's clean file cache was dropped twice;
  heavy steps started at ≥ 4 GB.

## Stop point (checkpoint 24): development frozen

Mandatory automated verification is complete; development is frozen at this commit. Final images:
`conference-cms:candidate` **sha256:2af64ffe6e19…** (built from bb25670; later commits change no file in the image) and
`conference-cms-gateway:candidate` **sha256:fbed2144ed0a…** (built from b46b36a; no gateway or frontend file changed
since). The 12-21 images are kept as `:candidate-20261221`. State left behind: the test copy (`cms-scalable`) has only
MySQL running, with normal options, holding the synthetic 100k-user data set D (an `e2e-docker` run reseeds it); the
rehearsal project, its volumes and every throwaway container are removed; the live copy (8 containers) was never
touched. Memory: the owner approved closing Chrome and asked Claude to free memory itself; the session was restarted
outside VS Code; once, the Docker VM's clean file cache was dropped (no container changed).

Nothing further runs without the owner. The next actions are the owner's decisions in "Release approval package".

Older stop points (kept for the record):

**2026-12-23 (checkpoint 23):** heavy stages blocked by memory (2.2–2.9 GB). Its listed commands were all executed in
checkpoint 24 (CONFERENCE_FEATURES_PROGRESS.md).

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
| Browser, WebKit: 25 spec files (12-21, after FV-10/FV-13) | 25 files | 25 | 0 | camera case skipped (no media stack on Windows WebKit) |
| Contract (Node/PHP) 88 scenarios (12-21) | 88 | 87 | 0 | 71 = documented intentional difference |
| **12-23:** PHPUnit after SEO, DBE-4, SEO-5 and dependency updates | 166 | 165 | 0 | 1 skipped on Windows (hb-shape) |
| **12-23:** Vitest | 231 | 231 | 0 | 0 |
| **12-23:** `e2e/seo.spec.ts` Chromium / Firefox / WebKit (PHP page handling) | 18 | 18 | 0 | 0 |
| **12-23:** affected specs Chromium (`main`, `conferenceFeatures`, `adminPortal`, `responsive`, `usabilityAudit`, `analytics`, `seo` under Vite preview) | 103 | 99 | 0 | 4 skipped by design (seo server checks under the Vite preview) |
| **12-23:** contract `95-reports`, `00-foundation` (synced lab copy) | 45 | 45 | 0 | 0 |
| **12-23:** dependency audits npm prod, npm all, composer | 3 | 3 (after FV-14) | 0 | 0 |
| **12-23:** benchmark scenario B (19 queries) + EXPLAIN ANALYZE; export memory (10 exports); live configuration snapshot | 31 | 31 | 0 | 0 |
| **Checkpoint 24:** candidate images (app, gateway) built and Trivy-scanned | 2 (+1 app rebuild after FV-16) | 3 | 0 | 0 |
| **Checkpoint 24:** certificate tests in the app image; SeoTest with the image's PHP | 9 + 47 | 56 | 0 | 0 |
| **Checkpoint 24:** SEO through the real gateway on the candidate (statuses, headers, JSON-LD, SSI, injection) | 24 checks | 24 | 0 | 0 |
| **Checkpoint 24:** affected specs on the Docker candidate, Chromium (`seo`, `main`, `responsive`, `usabilityAudit`, `conferenceFeatures`, `adminPortal`) | 101 | 101 (after FV-15) | 0 | 0 |
| **Checkpoint 24:** Firefox and WebKit on the Docker candidate (`responsive`, `usabilityAudit`) | 130 | 130 | 0 | 0 |
| **Checkpoint 24:** benchmarks C and D (19 shapes each + 7 EXPLAIN ANALYZE) and the worker-claim lock measurement | 52 | 52 (after FV-16) | 0 | 0 |
| **Checkpoint 24:** unused-index evaluation (invisible-index bench, 2 × 250-user profile on D with performance_schema) | 3 | 3 | 0 | 0 (run 1: 310 × 409 `conference_ended` from the dated data set; correct guard; re-dated and repeated) |
| **Checkpoint 24:** PHPUnit after FV-16 | 166 | 165 | 0 | 1 skipped on Windows (hb-shape) |
| **Checkpoint 24:** Linux rehearsal: every `cms.sh` command except `update`/`rollback` + production-mode checks | 31 | 31 (after FV-17/18/19) | 0 | 0 |
| **Checkpoint 24:** integrated: `bulkEmail` with worker delivery; failover; PHP-down fallback | 3 | 3 | 0 | 0 |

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
| SEO-1 | application (new code, 12-23) | sitemap answered 503 on MySQL: DATETIME values arrive as `DateTimeImmutable` (unit tests run without MySQL) | normalised to UTC text inside the cached closure (3eacecb) | lab MySQL: valid sitemap, draft/deleted excluded |
| DBE-4 | application (pre-existing, found 12-23 by step 26) | XLSX report exports at 10k participants: attendance 260 s (> the gateway's 130 s `fastcgi_read_timeout`: a 504), registrations 49 s; the empty-cell post-processing searched the whole sheet once per empty cell | each row and its cells indexed once (ea6f4c9) | attendance 6.1 s, registrations 3.8 s; all workbook parts byte-identical; peak memory unchanged; contract 95-reports 20/20 |
| FV-14 | security (dependency) | es-toolkit < 1.53.1 (high, GHSA-mc5p-3gj7-h877) and league/commonmark < 2.11.1 (medium, GHSA-3jp3-hwvj-8g9p), published 12-22; neither reached by application code | lockfile updates only (491427e) | audits 0; Vitest, build, PHPUnit, analytics spec |
| SEO-5 | design (new code, found in review before any release) | pages made by the PHP copies would name asset files the old gateway lacks during `scalable.ps1 update` (gateway recreated last, up to ~1 min) | asset tags come from the gateway via nginx SSI (`_shell-assets.html`, built in the web stage) | throwaway stack with mismatched builds: every page names the gateway's assets |
| FV-15 | test tooling (checkpoint 24) | `lab.sh e2e-docker` seeded a pre-12-15 dump that recreates every table and never re-applied the reviewed changes: the Docker candidate ran on the old structure (`Unknown column 'c.version'`, 1 failure in 101) | `LAB_SCHEMA_CHANGES` re-applied after the seed; the test copy keeps its tracking records (ff92038) | 101/101 on the full schema; earlier Docker runs (12-10/11) predate the changes |
| FV-16 | application (pre-existing, found by step 24 D) | e-mail worker claim at 220k e-mail rows: MySQL walked `email_logs_queued_idx` past every sent row — 182 ms and 407,481 row locks every 10-second poll (stalling e-mail inserts); DBE-5's 20 ms threshold exceeded | `FORCE INDEX (email_logs_queue_idx)` (bb25670; index in the base schema and on live, read-only check); no schema change | 5.7 ms, 4,169 locks, identical rows; scoped form 4.2 ms; bench 18 at D 1.57 ms; PHPUnit 166; worker delivered in the image (`bulkEmail`, mail catcher 2/2); 250 users 0 % |
| FV-17 | deployment (Linux only) | `cms.sh init` left the init folder root-owned (700): MySQL's entrypoint (uid 999) could not list it; the first start on a server fails | folder handed to uid 999 too (e9a9b8a) | Linux rehearsal: first start OK |
| FV-18 | deployment (Linux) | `cms.sh grants` checked only the first table (`docker compose exec` inside `while read` consumed the list): the least-privilege grants would silently stay incomplete after `migrate`; `email`/`grants` printed NULL | list read on fd 3; IFNULL (b42047a) | migrate → 91 changes, UPDATE 70 / DELETE 21; after the 5 changes 73 / 24 (= test copy) |
| FV-19 | deployment / monitoring | `container-stats` inherited the app image's health check (port 10000): always unhealthy, so `cms.sh monitor alerts/full` failed and `cms.sh health` reported NOT OK while monitoring ran (the 5-minute cron would alarm) | own check on port 9417 (615c4b1); `compose config` valid | rehearsal: alerts exit 0, 6/6 targets, 15 rules; health OK |
| FV-20 | deployment documentation (checkpoint 25, from the first Linux rehearsal's log) | PUBLIC_DEPLOYMENT_PLAN.md §12 installed Ubuntu's `docker.io` + `docker-compose-v2` (Docker 27.5.1, Compose v2.33.0 on 24.04.5): with them `cms.sh up` stops at `up --wait` with "container …-worker-1 has no healthcheck configured" (the worker's check is disabled on purpose), so the first server start would fail | install Docker from Docker's own repository (`docker-ce`, `docker-compose-plugin`); the hosting checklist says the same | both Linux rehearsals passed with Docker 29.10 / Compose v5.8.1 |
| SEO-3 | test environment | 47 sign-in failures in two runs against the scratch PHP server: "Too many attempts" (it ran in development mode; the lab uses `NODE_ENV=test`) | scratch server in test mode | 19/19 and 65/65; correct guard behaviour |

No application defect was found by the tests run before 12-23; 12-23 found DBE-4 (pre-existing) and SEO-1 (new code, before commit of the final state); checkpoint 24 found FV-16 (pre-existing, at 100k scale) and the Linux-only deployment defects FV-17/18/19. The 24 code-review fixes and 4 responsive fixes from
12-20 (CR-1…24, R-1…4) are covered by PHPUnit, Vitest, tsc, ESLint, the API suite, Chromium, Firefox and WebKit (12-21) and the contract suite
(87/88 + documented 71, 12-21).

**Lab flake (not an application defect):** notifications failed twice because the lab's single-threaded `php -S` or
the Vite preview server did not answer. It then passed 3/3, including the same ordering twice. Production uses
nginx with PHP-FPM.

## Release requirements: PASS / FAIL / open

Reconciled 2026-12-23 (checkpoint 24) against the final HEAD and images. No requirement was removed. "12-21 code" means the result stands for the
code it ran on; later commits that touch the same area are named and their re-run is listed.

| # | Requirement | Decision | Basis |
|---|---|---|---|
| 1 | Frontend type check, lint, unit tests, build | **PASS** | 12-23: tsc 0, ESLint 0, Vitest 231/231, build OK |
| 2 | Frontend dependency audit | **PASS** | 12-23: 0 (prod and all) after FV-14 |
| 3 | Browser console errors, loading/empty/error states, validation, unsaved changes, duplicate submission | **PASS** | three engines on the 12-21 code; on the final Docker candidate `usabilityAudit` 11/11 and `main` 19/19 (Chromium), `usabilityAudit` 11/11 in Firefox and WebKit |
| 4 | PHP syntax, PHPUnit | **PASS** | PHPUnit 166 after FV-16 (1 skip on Windows: hb-shape); in the app image: certificate tests 9/9 (hb-shape shaping) and SeoTest 47/47 |
| 5 | API integration, auth/session, RBAC, cross-conference isolation, validation, upload security | **PASS** | API suite 201/201 (12-21); 12-23 changes touch no API route or guard (page router returns to the kernel for `/api` and `/files`, tested) |
| 6 | API contract regression (Node/PHP) | **PASS** | 87/88 + documented 71 (12-21); 12-23 `95-reports` 20/20 (XLSX change) and `00-foundation` 25/25 (unknown routes, files) on the synced copy |
| 7 | Background worker and scheduler | **PASS** | 12-21 recovery; checkpoint 24: worker claim fixed (FV-16) and verified in the final image (delivery to the catcher 2/2, 250 users with the worker running) |
| 8 | Schema changes: checksums, order, tracking, rehearsal on a live backup copy, rollback | **PASS** | MANIFEST 7/7; no schema change on 12-23 |
| 9 | Test copy migrated with the runner; feature grants on the test copy | **PASS** | 7 of 7, UPDATE 73 / DELETE 24 (12-21) |
| 10 | Keys, constraints, triggers, indexes vs the target | **PASS** | rehearsal schema = file; no schema change since |
| 11 | Query plans and benchmarks at 10k/50k/100k | **PASS** | B (10k) 12-23; **C (50k) and D (100k)** checkpoint 24 on a network-less copy (all FKs/checks/triggers on): every shape ≤ 13 ms after FV-16 (18: 118.6 → 1.6 ms at D); 16 = 17 same row, 17 const; 19 (session clean-up) 12.9 ms at 100k sessions (DBE-6 threshold 1 s); step 25: both statically unused indexes 0 reads under 2 × 250 users, invisible without effect → **removal proposal** (owner) |
| 12 | Concurrency, duplicate prevention | **PASS** | API suite concurrency cases; 250-user runs 0 % errors (12-21) |
| 13 | Database permissions definition | **PASS** | app-privileges-check |
| 14 | Restricted root and monitoring accounts on live | **PASS** | read-only 12-21; 12-23 configuration snapshot identical to §7 |
| 15 | Backup restore, PITR | **PASS** | lab, copy of a live backup (12-20/21) |
| 16 | Candidate images built, scanned | **PASS** | checkpoint 24: app sha256:2af64ffe6e19… (after FV-16), gateway sha256:fbed2144ed0a… (stage uncached); Trivy 0.77.0 HIGH/CRITICAL fixable 0 / 0 |
| 17 | Gateway, both FPM replicas, load balancing, failover, restart/recovery, limits, network isolation, monitoring | **PASS** | 12-21 full set; checkpoint 24 on the final images: two replicas under 250 users 0 % errors; one copy stopped during requests 160/160 × 200; both down → gateway shell 503 + Retry-After + noindex, API 502, recovery; `/api/health` rate limit 429; monitoring on the production stack 6/6 targets, 15 rules (Linux rehearsal) |
| 18 | Redis rate limits and cache across replicas; Redis/MySQL/storage outages | **PASS** | 12-21: shared counter, Redis outage 20/20, MySQL outage recovery with data unchanged (CHECK TABLE 5/5), storage outage without partial records |
| 19 | Load tests 10/25/50/100/250 on the isolated environment | **PASS** | 12-21: 0 % errors at every level; checkpoint 24, final images on the 100k data set (D): 250 users 511 req/s, median 8, p95 37, p99 52 ms, 0 % errors, no deadlock; never 500 |
| 20 | QR attendance | **PASS (API + Chromium, Firefox)**; live camera physical | unchanged |
| 21 | Camera permission, start/stop, cleanup, switch | **PASS (emulated)**; physical **requires physical-device testing** | unchanged |
| 22 | Certificates | **PASS (API)** | unchanged; verification pages keep noindex (12-23 tested in page and header) |
| 23 | Certificate PDF visual inspection | **PASS (automated, emulated)**; manual items open | unchanged |
| 24 | Live Q&A and polls | **PASS** | unchanged |
| 25 | E-mail workflows in the catcher | **PASS (catcher)** | lab sink (12-21); checkpoint 24: worker in the final image delivered to the test copy's catcher; no real e-mail sent (rehearsal: worker off, dummy key) |
| 26 | Responsive 320–2560 px, landscape, zoom, touch | **PASS (emulated)**; manual screenshots and physical devices **require physical-device testing** | 12-21 three engines; final Docker candidate `responsive` 54/54 in Chromium, Firefox and WebKit |
| 27 | Full conference lifecycle | **PASS** | 12-21 three engines + contract; final candidate `main` 19/19 |
| 28 | Security regression | **PASS (automated)** | 12-21 suites + 12-23 SEO security cases (XSS, JSON-LD, Host header, open redirect, cache poisoning, leakage, sitemap cost) |
| 29 | Linux deployment rehearsal | **PASS** | checkpoint 24: Ubuntu 24.04 userland, fresh clone, project `cms-rehearsal` with its own volumes/networks/ports on the shared engine: `secrets`, `init`, `up`, `migrate`, `status`, `health`, `email`, `grants` (dry/apply), `monitor-accounts`, `backup`, `verify`, `schema status/precheck/apply ×5/adopt/verify`, `monitor alerts/status/full/off`, `schedule`; production-mode security and SEO checks; FV-17/18/19 fixed on the way. `update`/`rollback` not run (they re-tag the live copy's images on this engine): server step A9 |
| 30 | Branch integration in a worktree; CI configuration | **PASS** | 12-21 merge test; 12-23: `php-backend` (fa80de4) is still an ancestor (fast-forward, 79 commits), route inventory exit 0 with the new routes listed |
| 31 | Physical devices, UAT | **Requires physical-device testing and testers** (prepared) | ACCEPTANCE_TEST_PACK.md; not automatable |

**All 30 automatable requirements PASS** (20, 21 and 23 keep their physical/manual parts open). Requirement 31 needs
people and devices, not automation.

## SEO acceptance matrix (2026-12-23, final candidate: checkpoint 24)

Evidence: SEO_TEST_REPORT.md. "Hosting" = requires the approved public HTTPS domain.

| # | Requirement | Decision | Evidence |
|---|---|---|---|
| S1 | Route-by-route inventory, every App.tsx route classified | **PASS** | SEO_ROUTE_INVENTORY.md; parity tests (Vitest, PHPUnit) |
| S2 | Unique title and description per public page | **PASS** | route table tests; conference titles from data |
| S3 | Canonical URLs from trusted configuration, no query string, case/slash variants redirected | **PASS** | PHPUnit, lab, Playwright |
| S4 | Robots policy by environment; noindex on private pages in HTML and header | **PASS** | PHPUnit matrix; lab; throwaway gateway; final candidate on the test copy and in production mode (rehearsal) |
| S5 | Certificate verification noindex, holder name not searchable | **PASS** | tests; crawl allowed so noindex is read |
| S6 | Real 404 for unknown pages and unpublished conferences (no soft 404) | **PASS** | lab, Playwright, gateway; final candidate (test copy and production mode) |
| S7 | Old addresses: permanent redirects, one hop, no open redirect | **PASS** | PHPUnit, Playwright |
| S8 | XML sitemap: valid, published conferences only, genuine lastmod, environment-aware, no localhost in production | **PASS** | PHPUnit, lab MySQL (SEO-1 fixed) |
| S9 | Structured data: WebSite, Organization, WebPage, Event from real facts; injection-safe | **PASS** (Google's Rich Results Test: **Hosting**) | PHPUnit, lab |
| S10 | Link previews without JavaScript: OG + X tags, banner or branded fallback | **PASS** (platform debuggers: **Hosting**) | initial-HTML tests |
| S11 | Client navigation: no leaked metadata | **PASS** | `seo.spec.ts` in three engines |
| S12 | Initial HTML discoverability; crawlable links; JS resources crawlable | **PASS** | noscript summary, `<a href>` only, `/assets` not blocked |
| S13 | API outage behaviour | **PASS** | 503 + Retry-After; PHP-down fallback |
| S14 | Security regression for SEO | **PASS** | SEO_TEST_REPORT.md §3 |
| S15 | Core Web Vitals (lab): LCP ≤ 2.5 s, CLS ≤ 0.1, INP proxy ≤ 200 ms on the public pages | **PASS (lab)**; field data **Hosting** | home 1.84 s / 0.054; conference 2.34 s / 0.026; privacy 1.91 s; INP proxy 104 ms |
| S16 | Accessibility of public pages (headings, alt, link text, names, overflow) | **PASS (emulated)**; physical devices **require physical-device testing** | rendered audit; `responsive` 54/54 and `usabilityAudit` 11/11 in three engines on the final candidate |
| S17 | Multilingual / hreflang | **N/A** | no translated pages exist; `lang="en"` |
| S18 | Production candidate (Docker test copy) re-run of the SEO spec | **PASS** | checkpoint 24: `seo` 6/6 through the real gateway on the final images; statuses, headers, JSON-LD, SSI assets, Host-header and token checks; SeoTest 47/47 with the image's PHP; production mode behind Caddy: noindex, `Disallow: /`, sitemap 404, and `SEO_INDEXING=true` without a public HTTPS host has no effect |
| S19 | Search Console, sitemap submission, indexing activation, analytics | **Requires owner approval + hosting** | SEO_PRODUCTION_CHECKLIST.md (analytics off, none installed) |

## Release approval package

**Issued 2026-12-23 (checkpoint 24) for the owner's decision.** Every mandatory automated requirement passes on the final
images. Issuing it approves nothing: each step below still needs the owner's written approval ("Required approvals").

| Item | Content |
|---|---|
| 1. Release candidate commit | HEAD of `conference-features` (`git rev-parse HEAD`; the documentation commit after 2d8903b). Code in the images: bb25670 (app), b46b36a (gateway; no gateway or frontend change since 9e077fb) |
| 2. Candidate images | `conference-cms:candidate` sha256:2af64ffe6e190b08c802d0a72b573e7965430755c59141bc79ba7f263bcbdd09; `conference-cms-gateway:candidate` sha256:fbed2144ed0a24b766df2f605a135889f65cb458df6b8c9a43b66760e7d834b3 (Trivy 0 / 0) |
| 3. Git branch status | local only; ahead of `php-backend` (fa80de4) by the 12-23 work, fast-forward possible; nothing pushed or merged |
| 4. Passed test results | this report (Totals, Requirements 1–30, SEO S1–S18), SEO_TEST_REPORT.md, CONFERENCE_FEATURES_PROGRESS.md checkpoints 17–24 |
| 5–7. Manual, physical-device and team acceptance checklists | ACCEPTANCE_TEST_PACK.md, RESPONSIVE_COMPATIBILITY_REPORT.md §8, QR_ATTENDANCE_GUIDE.md, UAT_GUIDE.md — **not yet carried out** |
| 8. Operational database backup | `backup-live.bat`, then `feature-rehearsal.sh` on that backup ("Release steps" 3) |
| 9. Migration sequence | `2026-12-16_schema_changes` → `attendance` → `certificates` → `live_qa_polls` → `feature_indexes`, one approval each, then `adopt` and `verify` (rehearsed on Linux 12-23 and on the test copy 12-21) |
| 10. Feature database grants | `scripts\db-hardening.ps1 -Live feature-grants -Apply` (UPDATE 73 / DELETE 24); on the server `cms.sh grants --apply` (FV-18 fixed) |
| 11–12. Release and health verification | "Release steps" 5–6; plus `/robots.txt` = `Disallow: /` on the operational copy, `/c/<unknown>` 404, `cms.sh health`/`scalable.ps1 -Live status` |
| 13. Rollback procedure | "Rollback steps"; SEO needs no data rollback (`SEO_INDEXING` stays false); FV-16 is code only |
| 14. GitHub integration plan | after approval: push `conference-features`, PR into `php-backend` (CI: route inventory, PHPUnit with pdo_sqlite + hb-shape, Vitest, build, compose config), fast-forward merge; `main` stays on the old Node deployment until the public move |
| 15. Public hosting prerequisites | "Public hosting readiness checklist" |
| 16. SEO production activation | SEO_PRODUCTION_CHECKLIST.md |
| 17. Owner decision, optional | removal of `submission_authors_email_idx` and `submissions_title_ft` (step 25 evidence: 0 reads; one reviewed change + rollback through `db-changes.sh`; not written, not needed for the release) |
| 18. Owner decision, optional | e-mail log retention (DBE-5 alternative): not needed after FV-16 |

## Browser compatibility matrix

| Engine | Kind | Result |
|---|---|---|
| Chromium (Playwright) | emulated | 25/25 spec files (this phase); final Docker candidate: 6 affected files 101/101 |
| Firefox (Playwright 1555) | emulated | 25/25 spec files (12-21; feedback on rerun); final candidate `responsive` + `usabilityAudit` 65/65; `seo` 6/6 (12-23) |
| WebKit (Playwright 2370, Windows) | emulated | **25/25 spec files** (12-21, after FV-10 and FV-13); final candidate `responsive` + `usabilityAudit` 65/65; `seo` 6/6 (12-23) |
| iPhone/iPad Safari, Android Chrome, Samsung Internet, Edge | physical | **not tested**; checklist in RESPONSIVE_COMPATIBILITY_REPORT.md §8 |

## Performance

- Load (12-21, test copy, candidate): 10/25/50/100/250 simulated users, 0 % errors; see requirement 19. No user count is
  claimed beyond what was run; 500 was not run on this computer.
- Database (12-23): scenario B within the recorded ranges; C (50k users, 200k registrations, 1M audit rows) and D (100k users,
  300k registrations, 220k e-mails, 100k sessions): every application query shape ≤ 13 ms after FV-16.
- Load on the 100k data set, final images: 250 users 511 req/s, p95 37 ms, p99 52 ms, 0 % errors.
- Report exports at 10k participants (12-23): CSV ≤ 0.54 s and ≤ 54 MB; XLSX after DBE-4 ≤ 6.1 s, peak ≤ 252 MB of 512 MB
  (attendance report at the 50 % threshold: a streaming writer is recommended before events much larger than 10k).
- Public pages (12-23, lab, throttled mobile): LCP 1.84–2.34 s, CLS ≤ 0.054, INP proxy 104 ms (SEO_TEST_REPORT.md §4).
  Lab values, not field data.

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
- This computer's `php.ini` lacks pdo_sqlite for local PHPUnit (`php -d extension=pdo_sqlite`).
- `cms.sh update` and `rollback` were rehearsed only in an isolated engine (checkpoint 25), not on a real server.
  Update outage about 8 s; rollback about 39 s (it recreates every service).
- With `SEO_INDEXING=true` on a non-public host, robots.txt says "SEO_INDEXING is off": the behaviour is right, the
  wording imprecise.
- Two indexes are unused (step 25); kept until the owner decides.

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
8. Public search indexing: `SEO_INDEXING=true` on the approved HTTPS domain; Search Console DNS verification and
   sitemap submission; any analytics (none installed).

## Release steps (only with the owner's written approvals)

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
- [x] `cms.sh` Linux checks (health, email, grants, monitor-accounts, monitor, schema, schedule) rehearsed (`CMS_REHEARSAL=1`, 2026-12-23; FV-17/18/19 fixed); `update`/`rollback` on the server
- [ ] Monitoring alerts delivered; load test and rollback rehearsal on that server
- [ ] Physical-device checklist and UAT signed off
- [ ] Owner's written approval for each item in "Required approvals"
