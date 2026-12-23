# Final release readiness report

Date 2026-12-20/21, updated **2026-12-23 (checkpoint 23)**, branch `conference-features` (local; nothing pushed, merged,
released or deployed; no live migration, no live permission change, no real e-mail). HEAD: see `git log -1`. Code commits
since the last candidate image (4d2a106): f78f79d, 3eacecb, 8d07f1c (SEO, page handling in nginx/PHP), ea6f4c9 (XLSX
export performance), 491427e (two dependency advisories). Earlier test-lab commits and documentation are listed below.

## Decision

**Not ready for release: BLOCKED.** Every mandatory automated check that ran has passed (after the fixes listed under
"Defects"). Still open, in this order:

1. **Candidate images rebuilt and scanned with the 12-23 code** (gateway config and PHP changed), then on the Docker test
   copy: `seo`, `main`, `responsive`, `usabilityAudit`, `conferenceFeatures`, `adminPortal` (production-equivalent gateway,
   two FPM replicas). Blocked: available memory 2.2–2.9 GB all day (needs ≥ 4 GB; applications not closed without approval).
2. Database benchmarks at 50k/100k (scenarios C/D, step 24) and the unused-index evaluation (step 25). Blocked: memory.
3. Linux deployment rehearsal (requirement 29). Blocked: memory, and WSL Ubuntu shares Docker Desktop's engine with the
   operational copy (only with its own project names, networks, volumes and ports).
4. Physical devices and team acceptance (requirement 31): testers needed.

Production readiness is **not** claimed. Search-engine indexing is implemented but **off** everywhere until the owner
approves a public HTTPS domain (SEO_PRODUCTION_CHECKLIST.md).

## Stop point and exact next commands

**2026-12-23 (checkpoint 23).** Done today without heavy resources: SEO implementation and verification (SEO_TEST_REPORT.md),
benchmark scenario B + plans (step 24, part), step 26 (report export memory → DBE-4 fixed), step 27 (live configuration,
read-only: identical), dependency advisories fixed, readiness reconciliation. The lab MySQL (127.0.0.1:3399) and the
test-copy MySQL container were left as found (lab started for the tests; synthetic SEO fixtures removed).

When ≥ 4 GB is free (check: `Get-CimInstance Win32_OperatingSystem | % FreePhysicalMemory`), in order:

```powershell
# 1. candidate images from HEAD, then scan (Trivy as in checkpoint 21) and the certificate tests in the image
docker build -t conference-cms:candidate .
docker build --target gateway --no-cache-filter gateway -t conference-cms-gateway:candidate .
# 2. test copy on the candidate (never live.yaml)
docker compose -p cms-scalable --env-file "$env:LOCALAPPDATA\ConferenceCMS\scalable\scalable.env" -f deploy\scalable\compose.yaml -f deploy\scalable\candidate.yaml up -d --no-build
```

```bash
# 3. the affected browser specs through the real gateway (Git Bash, repository root)
LAB="$(cygpath -u "$LOCALAPPDATA")/ConferenceCMS/test-lab"
ls e2e/*.spec.ts | xargs -n1 basename | sed 's/\.spec\.ts$//' | grep -vxE 'seo|main|responsive|usabilityAudit|conferenceFeatures|adminPortal' > "$LAB/e2e-docker-seo-passed.txt"
LAB_COMPOSE_EXTRA=deploy/scalable/candidate.yaml LAB_RUN_TAG=seo bash scripts/test-lab/lab.sh e2e-docker
# 4. gateway check on the test copy: page statuses and headers (expect 200/301/404, X-Robots-Tag noindex, /api noindex)
PORT=<the test copy's CMS_PORT, shown by scripts\scalable.ps1 status>
for p in / /c/e2e-conf /c/nope /author /robots.txt /sitemap.xml /api/health; do curl -s -o /dev/null -w "%{http_code} $p\n" "http://localhost:$PORT$p"; done
# 5. step 24 C/D and step 25 (FINAL_CONFERENCE_FEATURES_TEST_PLAN.md), then the Linux rehearsal (CMS_REHEARSAL=1)
```

Older stop points (kept for the record):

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
| **12-23:** benchmark scenario B (19 queries) + EXPLAIN ANALYZE; export memory (10 exports); live configuration snapshot | 31 | 31 | 0 | C/D and step 25 blocked (memory) |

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
| SEO-3 | test environment | 47 sign-in failures in two runs against the scratch PHP server: "Too many attempts" (it ran in development mode; the lab uses `NODE_ENV=test`) | scratch server in test mode | 19/19 and 65/65; correct guard behaviour |

No application defect was found by the tests run before 12-23; 12-23 found DBE-4 (pre-existing) and SEO-1 (new code, before commit of the final state). The 24 code-review fixes and 4 responsive fixes from
12-20 (CR-1…24, R-1…4) are now covered by PHPUnit, Vitest, tsc, ESLint, the API suite and Chromium. Firefox, WebKit
and the contract suite are still pending for them.

**Lab flake (not an application defect):** notifications failed twice because the lab's single-threaded `php -S` or
the Vite preview server did not answer. It then passed 3/3, including the same ordering twice. Production uses
nginx with PHP-FPM.

## Release requirements: PASS / FAIL / BLOCKED

Reconciled 2026-12-23 against the current HEAD. No requirement was removed. "12-21 code" means the result stands for the
code it ran on; later commits that touch the same area are named and their re-run is listed.

| # | Requirement | Decision | Basis |
|---|---|---|---|
| 1 | Frontend type check, lint, unit tests, build | **PASS** | 12-23: tsc 0, ESLint 0, Vitest 231/231, build OK |
| 2 | Frontend dependency audit | **PASS** | 12-23: 0 (prod and all) after FV-14 |
| 3 | Browser console errors, loading/empty/error states, validation, unsaved changes, duplicate submission | **PARTIAL** | PASS in all three engines on the 12-21 code; after the 12-23 page changes `usabilityAudit` 11/11 and `main` 19/19 in Chromium; Firefox/WebKit re-run pending (memory) |
| 4 | PHP syntax, PHPUnit | **PASS** | 12-23: PHPUnit 166 (1 skip: hb-shape on Windows; the image runs it); `php -l` on changed files; certificate tests in the image pending with the rebuild (code unchanged since 12-21) |
| 5 | API integration, auth/session, RBAC, cross-conference isolation, validation, upload security | **PASS** | API suite 201/201 (12-21); 12-23 changes touch no API route or guard (page router returns to the kernel for `/api` and `/files`, tested) |
| 6 | API contract regression (Node/PHP) | **PASS** | 87/88 + documented 71 (12-21); 12-23 `95-reports` 20/20 (XLSX change) and `00-foundation` 25/25 (unknown routes, files) on the synced copy |
| 7 | Background worker and scheduler | **PASS** | test copy, candidate (12-21) |
| 8 | Schema changes: checksums, order, tracking, rehearsal on a live backup copy, rollback | **PASS** | MANIFEST 7/7; no schema change on 12-23 |
| 9 | Test copy migrated with the runner; feature grants on the test copy | **PASS** | 7 of 7, UPDATE 73 / DELETE 24 (12-21) |
| 10 | Keys, constraints, triggers, indexes vs the target | **PASS** | rehearsal schema = file; no schema change since |
| 11 | Query plans and benchmarks at 10k/50k/100k | **PARTIAL** | 12-23 B (10k) on the test copy: all 19 shapes within the recorded ranges; 16 and 17 return the same row, 17 resolved before execution (0.4 µs) vs 9.5 ms; SEO queries: page lookup `ref` on `conferences_slug_idx` (1 row), sitemap 1.25 ms at 301 conferences; step 26 done (DBE-4 fixed); step 27 identical. **C/D (50k/100k) and step 25: BLOCKED (memory)** |
| 12 | Concurrency, duplicate prevention | **PASS** | API suite concurrency cases; 250-user runs 0 % errors (12-21) |
| 13 | Database permissions definition | **PASS** | app-privileges-check |
| 14 | Restricted root and monitoring accounts on live | **PASS** | read-only 12-21; 12-23 configuration snapshot identical to §7 |
| 15 | Backup restore, PITR | **PASS** | lab, copy of a live backup (12-20/21) |
| 16 | Candidate images built, scanned | **BLOCKED** | the 12-21 images (4d2a106) passed (Trivy 0/0) but predate f78f79d…491427e (gateway config, PHP, lockfiles): rebuild + scan needed; memory 2.2–2.9 GB |
| 17 | Gateway, both FPM replicas, load balancing, failover, restart/recovery, limits, network isolation, monitoring | **PARTIAL** | PASS on the 12-21 candidate (balancing 10/10, failover 40/40 and 60/60, monitoring 6/6 targets, 15 rules, DatabaseDown fires and recovers). The changed `site.conf` passed `nginx -t` and a throwaway gateway + FPM check (page statuses, `/api` noindex, PHP-down fallback 503); full re-run with two replicas comes with 16 |
| 18 | Redis rate limits and cache across replicas; Redis/MySQL/storage outages | **PASS** | 12-21: shared counter, Redis outage 20/20, MySQL outage recovery with data unchanged (CHECK TABLE 5/5), storage outage without partial records |
| 19 | Load tests 10/25/50/100/250 on the isolated environment | **PASS** | 12-21 test copy, candidate: 0 % errors at every level; 20.4 / 51.6 / 101.9 / 210 / 484–506 req/s; p95 24–36 ms up to 100 users, 65–121 ms at 250 (tail variance under host CPU contention recorded); never 500 |
| 20 | QR attendance | **PASS (API + Chromium, Firefox)**; live camera physical | unchanged |
| 21 | Camera permission, start/stop, cleanup, switch | **PASS (emulated)**; physical **BLOCKED** | unchanged |
| 22 | Certificates | **PASS (API)** | unchanged; verification pages keep noindex (12-23 tested in page and header) |
| 23 | Certificate PDF visual inspection | **PASS (automated, emulated)**; manual items open | unchanged |
| 24 | Live Q&A and polls | **PASS** | unchanged |
| 25 | E-mail workflows in the catcher | **PASS (lab sink)** | unchanged; no real e-mail sent |
| 26 | Responsive 320–2560 px, landscape, zoom, touch | **PASS (emulated, 12-21 code, three engines)**; 12-23 `responsive` 54/54 Chromium; manual screenshots **BLOCKED** | |
| 27 | Full conference lifecycle | **PASS** | 12-21 three engines + contract; 12-23 `main` 19/19 |
| 28 | Security regression | **PASS (automated)** | 12-21 suites + 12-23 SEO security cases (XSS, JSON-LD, Host header, open redirect, cache poisoning, leakage, sitemap cost) |
| 29 | Linux deployment rehearsal | **BLOCKED** | memory; WSL Ubuntu would share the operational Docker engine (allowed only with its own names, networks, volumes and ports) |
| 30 | Branch integration in a worktree; CI configuration | **PASS** | 12-21 merge test; 12-23: `php-backend` (fa80de4) is still an ancestor (fast-forward, 79 commits), route inventory exit 0 with the new routes listed |
| 31 | Physical devices, UAT | **BLOCKED** (prepared) | ACCEPTANCE_TEST_PACK.md; testers needed |

Mandatory automated requirements not yet passing: **11 (part), 16, 17 (part), 29**, and 3 (Firefox/WebKit re-run).
Requirement 31 needs people, not automation.

## SEO acceptance matrix (2026-12-23)

Evidence: SEO_TEST_REPORT.md. "Hosting" = requires the approved public HTTPS domain.

| # | Requirement | Decision | Evidence |
|---|---|---|---|
| S1 | Route-by-route inventory, every App.tsx route classified | **PASS** | SEO_ROUTE_INVENTORY.md; parity tests (Vitest, PHPUnit) |
| S2 | Unique title and description per public page | **PASS** | route table tests; conference titles from data |
| S3 | Canonical URLs from trusted configuration, no query string, case/slash variants redirected | **PASS** | PHPUnit, lab, Playwright |
| S4 | Robots policy by environment; noindex on private pages in HTML and header | **PASS** | PHPUnit matrix; lab; throwaway gateway |
| S5 | Certificate verification noindex, holder name not searchable | **PASS** | tests; crawl allowed so noindex is read |
| S6 | Real 404 for unknown pages and unpublished conferences (no soft 404) | **PASS** | lab, Playwright, gateway |
| S7 | Old addresses: permanent redirects, one hop, no open redirect | **PASS** | PHPUnit, Playwright |
| S8 | XML sitemap: valid, published conferences only, genuine lastmod, environment-aware, no localhost in production | **PASS** | PHPUnit, lab MySQL (SEO-1 fixed) |
| S9 | Structured data: WebSite, Organization, WebPage, Event from real facts; injection-safe | **PASS** (Google's Rich Results Test: **Hosting**) | PHPUnit, lab |
| S10 | Link previews without JavaScript: OG + X tags, banner or branded fallback | **PASS** (platform debuggers: **Hosting**) | initial-HTML tests |
| S11 | Client navigation: no leaked metadata | **PASS** | `seo.spec.ts` in three engines |
| S12 | Initial HTML discoverability; crawlable links; JS resources crawlable | **PASS** | noscript summary, `<a href>` only, `/assets` not blocked |
| S13 | API outage behaviour | **PASS** | 503 + Retry-After; PHP-down fallback |
| S14 | Security regression for SEO | **PASS** | SEO_TEST_REPORT.md §3 |
| S15 | Core Web Vitals (lab): LCP ≤ 2.5 s, CLS ≤ 0.1, INP proxy ≤ 200 ms on the public pages | **PASS (lab)**; field data **Hosting** | home 1.84 s / 0.054; conference 2.34 s / 0.026; privacy 1.91 s; INP proxy 104 ms |
| S16 | Accessibility of public pages (headings, alt, link text, names, overflow) | **PASS (emulated)**; physical devices **BLOCKED** | rendered audit, responsive 54/54 |
| S17 | Multilingual / hreflang | **N/A** | no translated pages exist; `lang="en"` |
| S18 | Production candidate (Docker test copy) re-run of the SEO spec | **BLOCKED** | with requirement 16 |
| S19 | Search Console, sitemap submission, indexing activation, analytics | **Requires owner approval + hosting** | SEO_PRODUCTION_CHECKLIST.md (analytics off, none installed) |

## Release approval package

**Not issued.** The package may only be issued when every mandatory automated requirement passes (16, 17, 11, 29 and the
Firefox/WebKit re-run of 3 are open). Prepared components, ready to be finalised then:

| Item | State |
|---|---|
| 1. Release candidate commit | HEAD of `conference-features` after the rebuild (`git rev-parse HEAD`); last tested code 491427e + documentation |
| 2. Candidate image identifiers | to be recorded at the rebuild (the current `:candidate` tags, app 4bbb28695c94 and gateway ecff521e5ccc from 12-21, are superseded) |
| 3. Git branch status | local only; 79 commits ahead of `php-backend` (fa80de4), fast-forward possible; nothing pushed |
| 4. Passed test results | this report, SEO_TEST_REPORT.md, CONFERENCE_FEATURES_PROGRESS.md checkpoints 17–23 |
| 5–7. Manual, physical-device and team acceptance checklists | ACCEPTANCE_TEST_PACK.md, RESPONSIVE_COMPATIBILITY_REPORT.md §8, QR_ATTENDANCE_GUIDE.md, UAT_GUIDE.md |
| 8. Operational database backup commands | `backup-live.bat`, then `feature-rehearsal.sh` on that backup ("Release steps" 3) |
| 9. Migration sequence | `2026-12-16_schema_changes` → `attendance` → `certificates` → `live_qa_polls` → `feature_indexes`, one approval each ("Release steps" 5) |
| 10. Feature database grants | `scripts\db-hardening.ps1 -Live feature-grants -Apply` (UPDATE 73 / DELETE 24) |
| 11–12. Release and health verification commands | "Release steps" 5–6 below, plus the SEO checks: `/robots.txt` must say `Disallow: /` on the operational copy, `/c/<unknown>` 404 |
| 13. Rollback procedure | "Rollback steps" below; SEO needs no data rollback (`SEO_INDEXING` stays false) |
| 14. GitHub integration plan | after approval: push `conference-features`, open a PR into `php-backend` (CI: route inventory, PHPUnit with pdo_sqlite + hb-shape, Vitest, build, compose config); merge fast-forward; `main` stays on the old Node deployment until the public move |
| 15. Public hosting prerequisites | "Public hosting readiness checklist" below |
| 16. SEO production activation checklist | SEO_PRODUCTION_CHECKLIST.md |

## Browser compatibility matrix

| Engine | Kind | Result |
|---|---|---|
| Chromium (Playwright) | emulated | 25/25 spec files (this phase) |
| Firefox (Playwright 1555) | emulated | 25/25 spec files (12-21; feedback on rerun) |
| WebKit (Playwright 2370, Windows) | emulated | **25/25 spec files** (12-21, after FV-10 and FV-13) |
| iPhone/iPad Safari, Android Chrome, Samsung Internet, Edge | physical | **not tested**; checklist in RESPONSIVE_COMPATIBILITY_REPORT.md §8 |

## Performance

- Load (12-21, test copy, candidate): 10/25/50/100/250 simulated users, 0 % errors; see requirement 19. No user count is
  claimed beyond what was run; 500 was not run on this computer.
- Database (12-23): scenario B within the recorded ranges; 50k/100k (C/D) pending.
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
8. Public search indexing: `SEO_INDEXING=true` on the approved HTTPS domain; Search Console DNS verification and
   sitemap submission; any analytics (none installed).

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
