# Final release candidate and deployment checklist (2026-12-27)

**Update 2026-12-27 afternoon (owner-approved):** UAT backup `20261227-145712` (KEEP, verified by a full restore); the
practice copy runs `final-4a28b30` with every UAT record kept; D-1 verified there; smoke, mobile, authentication,
permission and e-mail-isolation checks passed; `final-hosting` pushed, CI success, `php-backend` fast-forwarded. `main`,
Vercel and Render unchanged. Nothing released to the live copy, deployed publicly, bought or e-mailed; indexing off.
Details: FINAL_HOSTING_PROGRESS.md (last section).
Detailed procedure for every step: DEPLOYMENT_GUIDE.md Part 1. Results: FINAL_TEST_REPORT.md (top).

## 1. Release candidate

| | |
|---|---|
| Code | commit **4a28b30** (D-1 fix; later commits change documents only) |
| App image | `conference-cms:final-4a28b30` **sha256:e01c55b1c708033484f11fd2deb6db0e1dab2b2b7bc3ffcaf7a2871b8ad654ba** |
| Gateway image | `conference-cms-gateway:final-4a28b30` **sha256:b1b583c546321e085e5cf013bd9e42088f26d3d3029178c50dd056fa79786a97** |
| Built from | a clean `git archive` of 4a28b30 (no working-tree or untracked file can enter; the build context is also an allow-list) |
| Replaces | `final-8f295f2` (1ee31527f0d0 / 36c8d750bce3), which differs only in the StatCard component. Keep it as the rollback image |
| Never touched | `:candidate`, `:local`, `:previous`, `:candidate-20261223a` |
| Schema | no change compared with `final-8f295f2` (still the five reviewed changes in `database-schema/changes/`) |
| Open defects | none known. D-1 fixed (automated), awaiting the tester's re-test on a real phone. No tester results have been returned yet (§3) |

## 2. Checklist

Tick in order. **APPROVAL** = only with the owner's explicit approval at that moment.

### A. Before any release (done = verified in this round)
- [x] D-1 root cause measured, fixed, regression test proves before/after (FINAL_TEST_REPORT.md §2026-12-27)
- [x] Types, lint, Vitest 334/334, production build
- [x] PHPUnit 175/175 with the image's PHP (no backend change)
- [x] Browser suites 29/29 in Chromium, Firefox and WebKit on the final code; D-1 + admin + convenor specs again on the image's own frontend bundle
- [x] Dependency audits 0 (npm production, composer); Trivy 0 HIGH/CRITICAL with a fix (app, gateway)
- [x] Image smoke start: 4 processes RUNNING, site served, `/.env` 404, no `.env` in the image
- [ ] Contract suite: **not re-run, not needed**: no route, payload or PHP file changed since the 82/88 + 6 documented run
- [x] **APPROVED 12-27** UAT backup `20261227-145712`: checksums, full restore into a throw-away MySQL = running database (79 tables, every row count, 24 triggers, 54 accounts, 4 conferences), 348/348 files; marked KEEP
- [x] **APPROVED 12-27** practice copy switched to `final-4a28b30` (`UAT_IMAGE_TAG`; MySQL, Redis, storage not restarted); row counts and files identical afterwards
- [x] D-1 on the updated practice copy (automated, 3 engines × 5 widths × 7 cards): every icon inside its card, 0 overflow
- [x] Practice copy checks (automated): 12/12 accounts sign in with their role; mobile audit 405 measurements × 3 engines, 0 overflow; security probe 38/38; e-mail isolation (catcher only, allow-list, no Brevo key, worker without internet, no message ever delivered outside the test domains); tunnel: 401 without the testers' password, noindex, cross-origin write 403, anonymous admin API 401, Mailpit/Grafana/`.env` not reachable
- [ ] Testers: re-test D-1 on a real 320–375 px phone (Super Admin dashboard, convenor Attendance, staff check-in desk) — **manual, not done**
- [ ] Testers: return the trackers, defect reports and UAT_SIGNOFF_FORM.md (UAT_FINAL_ACCEPTANCE_PACK.md §7); any new confirmed defect → new fix round and new candidate
- [ ] Owner signs UAT_SIGNOFF_FORM.md

### B. Publish the code
- [x] **APPROVED 12-27** push `final-hosting` (secret/personal-data scan clean); CI run 52091242623 on 4e886bf: frontend, Node reference, PHP, production image (build, start, Trivy) — **all success**
- [x] **APPROVED 12-27** `php-backend` fast-forwarded a70ce1b → 4e886bf (later document-only commits follow the same way); `main` unchanged (fc03d12); Vercel builds disabled for both branches, Render `autoDeploy: false`
- [ ] Optional: run `release.yml` for scanned, checksummed release images

### C. Hosting (DEPLOYMENT_GUIDE.md Part 1, Stage A)
- [ ] **APPROVAL** buy the server (recommendation: 2 vCPU / 4 GB, HOSTING_COST_COMPARISON.md) and the domain
- [ ] **APPROVAL** DNS records; HTTPS through Caddy (DOMAIN_DNS_HTTPS_GUIDE.md)
- [ ] Server hardening (SERVER_SETUP_GUIDE.md, PRODUCTION_SECURITY_CHECKLIST.md)
- [ ] **APPROVAL** Brevo sender domain, server key and IP (EMAIL_PRODUCTION_GUIDE.md)
- [ ] **APPROVAL** off-site backup bucket; uptime/heartbeat accounts (DISASTER_RECOVERY.md, MONITORING_AND_ALERTING.md §8)
- [ ] `cms.sh install`, then `cms.sh release` of the `final-4a28b30` images (checksums verified)

### D. Move the data (Stage B, announced window ≈ 30 min)
- [ ] **APPROVAL** live backup on this computer, verified (checksums + test restore)
- [ ] **APPROVAL** each of the five schema changes and the feature grants, one at a time through `scripts/db-changes.sh` / `cms.sh migrate` (DATABASE_DEPLOYMENT_GUIDE.md §4)
- [ ] Restore on the server; row counts, triggers and files compared

### E. Verify and open (Stage C)
- [ ] `cms.sh verify`, health, worker and scheduler heartbeats, restart alert
- [ ] **APPROVAL** one real test e-mail to the owner's own address
- [ ] Smoke by role (sign-in, submission, review, registration, check-in, certificate verification)
- [ ] **APPROVAL** go live; **APPROVAL** search indexing (`SEO_INDEXING`, SEO_PRODUCTION_CHECKLIST.md)
- [ ] GitHub settings (branch protection, Dependabot, secret scanning): **APPROVAL**

### Rollback
- Application: `cms.sh rollback` to `final-8f295f2` (rehearsed: 6.6 s, LINUX_DEPLOYMENT_VERIFICATION.md §5). The D-1 fix is
  frontend-only, so rolling back has no data effect.
- Database: each schema change has its rollback file (rehearsed byte-identical on the 12-26 live backup).

## 3. Manual versus automated evidence

| Kind | What exists |
|---|---|
| **Automated** (this round) | everything ticked in §2 A; all of it ran in the isolated test lab or throw-away containers with synthetic data |
| **Manual by me** (this round, not a tester) | screenshots of the Super Admin dashboard at 320 and 414 px (WebKit, practice copy API, read-only) checked by eye: icons inside cards, whole words |
| **Manual by testers** | **none returned (as of 2026-12-27 afternoon)**: UAT_TRACKER.xlsx is still the blank template; no defect report, feedback form or sign-off has been received. The 94 lifecycle scenarios and 26 physical checks (cameras, devices, paper) are not done |
