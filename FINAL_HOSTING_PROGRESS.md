# Final hosting preparation — progress (resume from here)

Started 2026-12-26 on branch `final-hosting` (from `dark-mode` @ 1caddae). Nothing bought, pushed, merged, released or
deployed; the operational database and current UAT data are untouched. Update this file after every phase.

## Phase 1 — Current state (2026-12-26, read-only checks)

| Item | State |
|---|---|
| Branch / commit | `final-hosting`, starting at 1caddae = `php-backend` (4fc27f2, on GitHub) + 12 local commits: demo tunnel (ba93943), mobile UX (5cd3bfb), UI/UX fixes (2968bee, 10eff07, 8e64ec8, 5421805), dark mode (9a73aaa … 1caddae). None pushed |
| Latest verified release candidate | commit 533e289; images `conference-cms:candidate-20261223a` **2af64ffe6e19** / `conference-cms-gateway:candidate-20261223a` **fbed2144ed0a** (FINAL_DEPLOYMENT_HANDOVER.md §2). Trivy 0 HIGH/CRITICAL with a fix on 12-23 |
| `:candidate` tag now | 4d5a5bcae9a1 / 2adca8107d63, built 2026-12-23 16:19 UTC (after the verified pair, which was kept as `:candidate-20261223a`); used by the practice copy. Not touched |
| Operational Docker (live, `cms-live`) | 8/8 containers up and healthy, images `conference-cms:local` 4f067f48b594 / gateway 4ac83d8fd011 (the 2026-12-11 release). The conference-features release has **not** been applied (needs the approvals in FINAL_DEPLOYMENT_HANDOVER.md §12) |
| UAT practice copy (`cms-scalable`) | running on `:candidate` (4d5a5bcae9a1); UAT baseline 3 = backup 20261223-192117 (KEEP). Not reset |
| Pending UI/UX and dark-mode work | in the 12 local commits above; browser-verified in the lab on 2026-12-26 (DARK_MODE_REPORT.md): Chromium 28/29, Firefox 28/29, WebKit 17/29 with the same WebKit failures on the pre-dark-mode build (test-harness and older-branch issues, Phase 2) |
| Backend changes not yet in any candidate | ui-ux-fixes: `FileSend` cache headers, `RasterImage` size limit, `PublicImage`, supporter/conference logo routes (+2 unit tests). PHPUnit and the contract suite still to run on them |
| Pending database migrations | live: 2 of 7 reviewed changes applied; 5 pending (`2026-12-16_schema_changes`, `2026-12-15_attendance`, `_certificates`, `_live_qa_polls`, `_feature_indexes`), each needing approval; rehearsed on a copy of a live backup (12-23) |
| Production deployment scripts | `deploy/production/cms.sh` (secrets, init, up, status, health, backup, verify, migrate, schema, grants, monitor, schedule, update, rollback, logs), `compose.production.yaml`, `production.env.example`; rehearsed on an Ubuntu 24.04 userland 2026-12-23 (LINUX_DEPLOYMENT_VERIFICATION.md, limits L-1 … L-7) |
| Security configuration | origin and view-as guards, Redis-shared rate limits, append-only audit log, least-privilege DB accounts, binlog 14 d on live, no `root@'%'`, CSP/HSTS headers, `cap_drop: ALL`, `no-new-privileges` (FINAL_SECURITY_REPORT.md, DATABASE_SECURITY_REPORT.md) |
| Tests completed earlier | see FINAL_RELEASE_READINESS_REPORT.md (requirements 1–30, SEO S1–S18), FINAL_DEPLOYMENT_HANDOVER.md §3 |
| Outstanding (from before) | manual UAT, physical devices, real cameras, certificates on paper (none done); server, domain, Brevo domain, off-site backups (not bought); erase-person tool port to `cms.sh` (PUBLIC_DEPLOYMENT_PLAN.md §15) |
| Resources | 52 GB free disk; memory 2.7–4.3 GB available (heavy stages only at ≥ 4 GB) |

## Plan for this phase (what is new; everything else is reused)

1. Close the browser-test issues found on 2026-12-26 (WebKit viewport warning in console checks, uiUx D3/D4,
   WebKit 768 px timeouts).
2. PHPUnit (in the image) and the contract suite for the ui-ux backend changes.
3. Production code/config review: hard-coded URLs, startup fail-safe, `cms.sh` limits L-1/L-2/L-4, erase-person on
   the server, Caddy image pin.
4. Final candidate images under new tags (never `:candidate`/`:local`), Trivy, dependency audits.
5. Isolated Linux rehearsal of the final candidate (update, rollback, restart).
6. Current hosting prices; the requested documents (consolidated, no conflicting copies).

## Log

### Phase 2 — frontend and UI/UX verification (2026-12-26) — done

Reused: the UI/UX pass (UI_UX_IMPROVEMENT_REPORT.md: whitespace, file pickers, video pause, image sizes, stale data
after edits, busy states, duplicate-submit guards, wording), the mobile pass (MOBILE_UX_IMPROVEMENT_REPORT.md) and
dark mode (DARK_MODE_REPORT.md). Their regression specs (`uiUx`, `mobileUx`, `darkMode`, `responsive`,
`responsiveDevices`, `usabilityAudit`, the seven role dashboards) ran in the lab in all three engines on 2026-12-26.

New defects found and fixed (commit 03e8184):
- **WebKit drawer loop at 768 px (real, user-visible with classic scrollbars):** measured with a probe — the
  drawer's scroll lock removed the scrollbar, WebKit's width media query (which excludes the scrollbar) flipped from
  760 to 768 px, the layout switched to the desktop sidebar, the lock was released, and so on. The lock now pins the
  page (fixed body, empty scrollbar track) when scrollbars take space; the drawer uses the shared lock. WebKit
  `responsive` 52/54 → **54/54**.
- Test harness: WebKit's console line about the valid `interactive-widget` viewport key (from the mobile pass) failed
  every "no console errors" check in WebKit; ignored by name only (`e2e/browserNoise.ts`). WebKit abstractBook,
  agenda, audience, convenorPortal, feedback, main (19), portal (13), sessionTimer, usabilityAudit (11): **all pass**.
- `uiUx` D4 test checked an sr-only input with `toBeHidden` (always "visible" to Playwright): now checks its 1 × 1 size.
- `uiUx` D3 in WebKit: media requests bypass `page.route` (measured: route never hit, real file played); skipped in
  WebKit only, still covered by Chromium/Firefox.
Public wording scan (landing, conference, auth pages, content): no developer terms in visible text (only code comments).
Unit tests 334/334, lint, types OK. Full Chromium/Firefox re-run follows on the final candidate (the lock change
touches every engine).

### Phases 3, 5, 6, 8 — production configuration review (2026-12-26) — done, rehearsal pending

Reviewed (unchanged, already correct): only Caddy publishes ports; MySQL/Redis/storage on the internal network;
`TRUST_PROXY=1` (Caddy replaces X-Forwarded-* from the internet); production start-up refuses a weak
`SESSION_SECRET`, non-https `APP_URL`/`CLIENT_ORIGIN`, a test database, file-based rate limits, missing
Brevo/storage settings (`backend-php/app/Core/Env.php`); `APP_DEBUG=false` in the image and compose; links in
e-mails, certificates, QR codes and invitations are built from `APP_URL` only; no localhost/ngrok/Vercel/Render
address in runtime code (only defaults that production overrides, and local-catcher detection); no demo credentials in
runtime code; `EMAIL_RECIPIENTS=open` with an empty allow-list on the server (real recipients receive mail; dev, UAT and
lab keep their allow-lists); `EMAIL_WORKER_NOT_BEFORE` set by `cms.sh migrate` (old queued mail never sent).

Changed (commit f121e8c):
- `cms.sh release DIR`: loads the **verified, scanned** images (`docker save` files + SHA-256) instead of building (L-1).
- `update`/`release` keep the running images as `:previous` and `:pre-<time>` (L-2); `rollback [TAG]`.
- `rollback` recreates only app/worker/scheduler/gateway (L-4; ~39 s outage with MySQL restart before).
- `cms.sh erasure-report` / `erase-person` — port of the Windows tool (open item "before launch").
- Caddy 2.11.9, MySQL 8.0.46, Redis 7.4.12 pinned by digest (the versions live runs and the rehearsal used).
- `deploy/production/Caddyfile` + `SITE_ALIASES` (e.g. `www.` → 301 to `https://SITE`); checked with `caddy adapt`.
- shellcheck: only the existing, intentional SC2206.

### Backend verification of the UI/UX changes (2026-12-26)
- PHPUnit inside the image (code read-only, no network): **173/173**, 793 assertions.
- Lab backend copy was older than the branch (synced now; earlier lab browser runs today used the older backend).
- Contract suite (Node reference vs PHP, fresh run): **82/88 identical**; 5 differ only by the documented public-file
  `Cache-Control: public, max-age=2592000, immutable` (PARITY_REPORT.md, UI_UX_IMPROVEMENT_REPORT.md D5), scenario 71
  is the documented concurrent-upload difference. No new difference.

Memory at this point: 2.6 GB available (Chrome open again) — image build, Trivy and browser suites wait for ≥ 4 GB.

### Phases 4, 7–17, 20 — documents and the changes they needed (2026-12-26)

| Phase | Result | Commit |
|---|---|---|
| 4 Hosting | HOSTING_COST_COMPARISON.md: prices re-checked today; Hetzner CX plans "not available" to new orders since mid-2026 → recommendation **Vultr 2 vCPU/4 GB India (≈ $20)**, Hetzner CX33 if orderable | 9bc1113 |
| 5 Domain/HTTPS | DOMAIN_DNS_HTTPS_GUIDE.md; finding: stored certificate PDFs keep the QR address of their issue time (none on live today) | 9bc1113 |
| 6 Server | SERVER_SETUP_GUIDE.md (lock-out-safe SSH, ufw, fail2ban, unattended upgrades, Docker repo, permissions, tunnel access) | 9bc1113 |
| 7 Database | DATABASE_DEPLOYMENT_GUIDE.md (review table, 5 pending changes, path A/B, rollback); fix: `MYSQL_MEM_LIMIT` (the plan's 1G/4G buffers did not fit the fixed 900 MiB limit) | 09bbfb8 |
| 9 E-mail | EMAIL_PRODUCTION_GUIDE.md (workflows, SPF/DKIM/DMARC, IP, webhook, recipient policy per environment, no re-send of old mail) | 9bc1113 |
| 11 Security | PRODUCTION_SECURITY_CHECKLIST.md; review of the 12-26 backend diff; **nesbot/carbon 3.17.0** (2 advisories published today); npm 0/0 | 9bc1113, 09bbfb8 |
| 13 DR | DISASTER_RECOVERY.md public-server section: RPO/RTO, layers, PITR (Ubuntu `mysql-server-core-8.0` 8.0.46 ships `mysqlbinlog`; checked), full server recovery | abe6e7a |
| 14 Monitoring | scheduler heartbeat (new job + test), `cms.sh health` heartbeats + container restarts; MONITORING_AND_ALERTING.md §8 | 6fa7ae2 |
| 15 CI/CD | `npm audit --omit=dev` in CI; `release.yml` (manual, build + Trivy gate + saved images); Vercel disabled for release branches; actionlint clean | 09bbfb8 |
| 17 Privacy | TERMS_OF_USE_DRAFT.md (with the decisions list); existing privacy/retention/erasure/incident drafts reused | 09bbfb8 |
| 20 Procedure | DEPLOYMENT_GUIDE.md Part 1: 21 steps, approvals marked, rollback per stage | b7ab445, edd169d |

PHPUnit after all backend changes: 175/175 (last run before a cosmetic test edit; re-run at the final stage).

**Blocked by memory (0.7–1.4 GB available; Chrome ≈ 2.3–3.5 GB is open again):** final candidate image build + Trivy,
full browser suites on the final code (Chromium, Firefox, WebKit; backend now synced), migration rehearsal on today's
live backup (20261226-130003), security/lifecycle probes on the test copy (backup → run → restore of the UAT data),
and the isolated Linux rehearsal of the new `cms.sh` commands (release, rollback TAG, erase-person, aliases, health).

### Heavy stages (2026-12-26 evening; Chrome and Edge ended with the owner's approval, ≥ 4 GB free)

| Stage | Result |
|---|---|
| Final images from 8f295f2 (`final-8f295f2`; `:candidate`/`:local` untouched) | app 1ee31527f0d0 (55 s), gateway 36c8d750bce3; contain Carbon 3.17.0, scheduler heartbeat, dark mode, scroll-lock fix |
| Trivy 0.77.0 HIGH/CRITICAL with a fix | app 0, gateway 0 |
| PHPUnit with the final image's PHP | 175/175 |
| Browser suites on the final code (lab backend synced) | Chromium 29/29, Firefox 29/29, WebKit 29/29 — after re-runs for 6 lab preview stops (FV-10) and two test races fixed (6828115) |
| Migration rehearsal on live backup 20261226-130003 | PASS (FINAL_TEST_REPORT.md) |
| Isolated Linux rehearsal of the final candidate | LINUX_DEPLOYMENT_VERIFICATION.md §5: release/rollback/dated rollback/erasure/restart alert/server restart/verify; 3 defects fixed (686bb2e, 34d7a53), adopt token documented (c81423c) |
| Security probes on the Docker test copy | **not re-run**: the test copy holds the current UAT data and runs the 12-23 images; the backend diff since the last probe (12-23) was reviewed, and the contract suite and all browser suites passed on the final code. Run `scripts/security-probe.mjs` on the staging server or after a test-copy backup |
| Frontend size | entry 107.9 KB gzip (was 108.6), all scripts +8 KB gzip, CSS +3.3 KB gzip |

### Phase 21 — documents (done)
FINAL_TEST_REPORT.md, PRODUCTION_READINESS_REPORT.md (decision, matrix, architecture diagram), FINAL_DEPLOYMENT_HANDOVER.md
(update at the top), REMAINING_TASKS.md §10, PUBLIC_HOSTING_CHECKLIST.md updated; this file.

**State at the end:** branch `final-hosting`, nothing pushed/merged/released/bought/deployed; live unchanged (8/8 up);
UAT copy and data unchanged; lab MySQL running on 3399 (test data only). Next: the owner's approvals (REMAINING_TASKS.md §10).

## Release to GitHub and UAT demonstration update (2026-12-26 evening, owner-approved)

| Step | Result |
|---|---|
| Review of the 29 commits | fast-forward of `origin/php-backend` possible; 367 files (159 evidence screenshots/JSON, 144 frontend, 11 backend, 6 deploy) |
| Secret / personal-data scan of every added line | no keys, tokens, private keys or passwords; e-mail addresses only in reserved test domains plus the site's public contact address (already published in `src/content/site.ts`); phone numbers only the dummies; no public IPs. Screenshots: synthetic data; the UI/UX home screenshot (12-25) shows the owner's practice conference "AI meet" (public fields only, no person) |
| Push `final-hosting` | CI run 51967503147 on a72c5ef: frontend, Node reference, PHP, production image (build, start, Trivy) — **all success** |
| Fast-forward `php-backend` 4fc27f2 → a72c5ef, push | done; CI run 51968064907 **success**. `main` unchanged (fc03d12); Vercel builds disabled for both branches, Render blueprint `autoDeploy: false` |
| UAT backup before the switch | `scalable\backups\20261226-210757` (KEEP): checksums OK; full restore into a throw-away MySQL = running database (79 tables, every row count equal, 24 triggers, 54 accounts, 4 conferences); 348/348 files in the archive |
| Migrations on UAT | none needed: the practice database already had 7 of 7; the final code adds no schema change |
| Image switch | `UAT_IMAGE_TAG=final-8f295f2` in the practice copy's scalable.env (old file kept as `.before-final-20261226`); `start-uat.bat`: app ×2, worker, scheduler, gateway on the final images; MySQL/Redis/storage not restarted; all records kept (incl. the owner's manual-test account and "AI meet") |
| Smoke | `uat-setup.mjs`: 12/12 accounts sign in with their roles; pages 200/404/301 as expected; noindex everywhere; security headers |
| Security probe (`security-probe.mjs`, final images) | **38/38** (the probe's rename of the synthetic e2e convenor was reverted) |
| E-mail isolation | SMTP only to the local catcher, no Brevo key, allow-list `@example.com,@example.test,@test.local`, worker only on the internal network; the 5 probe e-mails are in the catcher; the one message ever queued to the owner's real test address was refused ("Not delivered") |
| Demonstration tunnel (`demo.ps1 start -Confirmation OPEN`) | its checks passed (401 without the testers' password, 200 with it, practice database, cookie HttpOnly/Secure/SameSite=Lax); through the public address: pages, noindex, sign-in 200, cross-origin write 403, anonymous admin API 401, Mailpit/Grafana/8080 not reachable, forwarded host not reflected |
| Mobile layout audit (practice copy) | Chromium 405 measurements, 0 horizontal overflow; WebKit and Firefox 128 each, 0 overflow — their two admin screens were refused 429 by the sign-in limit (20 per 15 min per address, used up by the probe): re-run below |
| Tester pack | UAT_FINAL_ACCEPTANCE_PACK.md (94 lifecycle + 26 physical, accounts, limits, freeze rules, acceptance criteria); UAT_TEAM_HANDOVER.md and UAT_GUIDE.md §7 updated |

Feature development is frozen from here: only confirmed acceptance defects are fixed (pack §6).
| Mobile audit, admin screens re-run after the limit (15:47 UTC) | Firefox 30 measurements, 0 overflow; **WebKit 30, 2 overflow: super-admin dashboard at 320 px, 5 px** (header: menu, title, ◐, bell, avatar). Chromium/Firefox 1 px (within tolerance). Recorded as acceptance defect **D-1 (Low)** in UAT_FINAL_ACCEPTANCE_PACK.md; not fixed now (freeze: one fix round after UAT, so the demonstration keeps the scanned candidate) |

## Acceptance fix round (2026-12-27)

| Step | Result |
|---|---|
| Review of UAT input | no tester results returned (tracker = template, no defect reports, feedback or sign-off); only D-1 open |
| D-1 investigation (practice copy, synthetic super-admin, read-only) | header fits (ends 296/312 px); real cause = `StatCard` label could not wrap, icon pushed up to 21 px out of the card; also convenor Attendance on phones and the staff desk "Today" cards at every width |
| Fix | commit 4a28b30: size-container card, icon above the label when the content is ≤ 8.5 rem; first attempt (hyphenation) rejected after a screenshot |
| Regression proof | new mobileUx D-1 tests: old code 3/3 fail, fix 3/3 pass (WebKit, Chromium, Firefox) |
| Suites | Vitest 334, PHPUnit 175 (image PHP), browsers 29/29 in all 3 engines; key specs again on the image's own bundle |
| Images | `final-4a28b30` app e01c55b1c708 / gateway b1b583c54632 from a clean `git archive`; smoke start OK; Trivy 0/0; audits 0 |
| Memory | owner approved closing Chrome (window closed gracefully) and dropping the Docker VM cache; owner closed Opera and Chrome later themselves; browser suites ran at 3.8–3.9 GB (just under the 4 GB floor, monitored), image build at 4.2 GB |
| Not changed | live, its database, the UAT practice copy (still `final-8f295f2`, data kept), `:candidate`/`:local`; no push, no e-mail, no purchase |
| Next (approvals) | FINAL_RELEASE_CHECKLIST.md §2: switch the practice copy to `final-4a28b30` for the D-1 re-test, testers' results and sign-off, then push / hosting / move / go-live |

## UAT update to final-4a28b30, GitHub release (2026-12-27 afternoon, owner-approved)

| Step | Result |
|---|---|
| UAT backup | `scalable\backups\20261227-145712` (KEEP): checksums OK; full restore into a throw-away MySQL (no network) = running database: 79 tables with every row count equal, 24 triggers, 54 accounts, 4 conferences; 348/348 files |
| Image switch | `UAT_IMAGE_TAG=final-4a28b30` (old file kept as `.before-final-4a28b30-20261227`); `start-uat.bat`: app ×2, worker, scheduler, gateway on the new images; MySQL/Redis/storage not restarted; row counts and files identical afterwards |
| D-1 on the practice copy (automated) | super-admin dashboard 320–414 px × Chromium/Firefox/WebKit: 105/105 card measurements with the icon inside, 0 page overflow |
| Mobile audit (automated, all roles, 15 viewports) | 405 measurements in each engine, **0 horizontal overflow**, no sign-in failures (12-26: WebKit 2 = D-1) |
| Smoke (automated) | `uat-setup.mjs`: 12/12 accounts sign in with their role; no account created |
| Authentication and permissions (automated) | `security-probe.mjs` **38/38**; the probe's mass-assignment rename of the synthetic e2e convenor changed only its display name (e-mail, status, admin flag untouched) and was restored with one targeted update (the API rejects the digit in "E2E Convenor") |
| E-mail isolation (automated) | SMTP only to the local catcher; allow-list `@example.com,@example.test,@test.local`; no Brevo key; worker on an internal network, no internet (`Network is unreachable`); all 136 logged messages to test domains except the 12-24 one to the owner's own address, refused by the allow-list ("Not delivered") |
| Demonstration tunnel (`demo.ps1 start -Confirmation OPEN`) | open; address not written in the repository (`demo-url.txt`); 401 without the testers' password, 200 with it, practice database, cookie HttpOnly/Secure/SameSite=Lax, `noindex, nofollow`, cross-origin write 403, anonymous admin API 401, Mailpit/Grafana/tick/`.env` 404, forwarded host not reflected |
| Changes since the backup | test activity only: sign-in sessions, 5 password-reset tokens + e-mails to e2e-author@example.com (probe), the restored display name |
| Secret / personal-data scan of the 2 commits | clean (only `e2e-admin@example.com`, 127.0.0.1, the fixture password constant) |
| Push `final-hosting` | CI 52091242623 on 4e886bf: all 4 jobs success |
| Fast-forward `php-backend` a70ce1b → 4e886bf | CI 52091635275 success; `main` unchanged (fc03d12); Vercel disabled for both branches, Render `autoDeploy: false` |
| Memory | 3.9–4.8 GB free during the checks |
| Not done (manual, testers) | D-1 re-test on a real phone, 94 lifecycle scenarios, 26 physical checks, sign-off |

## Final launch preparation (2026-12-27 evening)

| Step | Result |
|---|---|
| UAT re-check (no suites repeated: nothing changed) | v1.0.0 images on app ×2, worker, scheduler, gateway; MySQL, Redis, storage, catcher healthy; heartbeats < 20 s; 12/12 accounts; isolation + noindex active; tunnel → `localhost:8090` only, 401 without password; data and 348 files unchanged |
| Live copy | healthy, unchanged images, not tunnelled; `db-changes.sh status` (read-only): 2 of 7, five pending, all files match |
| Tester feedback | none (no tracker, report, sign-off, suggestion or feedback record; one attendee sign-in) |
| Defects | none confirmed; no code changed |
| Tester guide | UAT_FINAL_ACCEPTANCE_PACK.md §2a: who-tests-what plan by area/role, e-mail note for remote testers, 6 cross-cutting checks (dark mode, automatic updates with the real intervals, images, uploads) |
| Hosting configuration | production compose (15 services, 80/443 only) valid with/without monitoring; Caddyfile valid; `cms.sh` syntax and commands; manifest checksums 7/7 forward + rollback |
| Prices (official sources) | Vultr $20/$40 (API), DigitalOcean $24/$48, Hetzner all unavailable, R2 $0.0185 from 2027-01-01, UptimeRobot/Healthchecks free; Brevo not readable automatically |
| Release | archives `app.tar`/`gateway.tar` + SHA256SUMS in `%LOCALAPPDATA%\ConferenceCMS\releases\v1.0.0-final-4a28b30`; local tag `v1.0.0` (not pushed) |
| GitHub (read-only) | public; no branch protection; no Dependabot; alerts off — recommendations in FINAL_RELEASE_CHECKLIST.md §6 |
| Documents | FINAL_RELEASE_CHECKLIST.md rewritten as the single launch document; cost update; readiness decision; handover pointer |

## GitHub pre-release v1.0.0 (2026-12-27 night, owner-approved)

| Step | Result |
|---|---|
| Tag check | `v1.0.0` annotated → f9a9261; application code identical to 4a28b30; on `php-backend`; 4/4 CI checks success; image IDs and archive checksums match |
| Scan before publishing | real secret values of live and practice settings (17), the testers' access file, the tunnel address and any ngrok token: **0** in the commit, tag, notes and assets; whole repository: only the tunnel user name, a fixed constant in `scripts/demo.ps1` since 12-23 (the password is generated locally and never stored); no real UAT account or private record; personal-looking addresses are package maintainers (composer.lock), test fixtures and the site's published contact address; "phone number" hits are dummies and one SVG coordinate |
| Push `ab7c7b2` | `final-hosting` CI 52103391828 success → `php-backend` fast-forwarded, CI 52103747689 success; `main` fc03d12 unchanged |
| Tag and pre-release | tag pushed; https://github.com/yukiii20/conference-project/releases/tag/v1.0.0 — pre-release, not latest, UAT and deployment stated as pending; assets SHA256SUMS.txt, RELEASE.txt |
| GitHub settings (read-only) | public, personal account `yukiii20`; no protection or rulesets; Dependabot alerts disabled; secret scanning not visible; this computer's login `prashant7-alt` has no admin right → the owner account must switch them on (FINAL_RELEASE_CHECKLIST.md §6) |

### 2026-12-30 — UAT release recovery
- final-hosting 414633b, cached origin a2adfce. Exclude existing owner edits and untracked material from release staging.
- 8090 final-4a28b30 (app e01c55b1c708, gateway b1b583c54632), 8080 local (app 4f067f48b594, gateway 4ac83d8fd011). Running UAT uses compose.yaml + candidate.yaml + demo.yaml. Local and demo startup now follow scalable.env. Compose image resolution checked. Restart pending.
- ffc89db has recorded 345 unit and 10 browser passes. 4787134 has concurrency evidence in IDEMPOTENCY_AND_CONCURRENCY_AUDIT.md. 414633b avatar regression pending. No schema files changed. Keep the older five operational changes and feature grants gated per OPERATIONAL_DATABASE_RELEASE.md.
- Below 4 GiB free. Resume with isolated sequential regressions and receipt/action reproduction, contract checks, image build and scan, fresh UAT database and file backup with isolated restore verification before switching. Preserve current records. Rehearsal, privacy review and approvals pending.

### Registration follow-up
- Free RAM 0.63 GiB. Browser reproduction pending. RegistrationsList uses a 900 px minimum table above 639 px and a nonwrapping action row. StaffSection explicitly requests read-only mode. Verify clipping separately from permissions. Private organiser receipt GET requires registration.manage. Preserve the existing startup edits.

### Registration layout regression checkpoint
- Fresh Vitest signInError and Avatar 14/14. Chromium isolated Vite fixture, synthetic pending registration with mocked API. Action right edge 1218px at 768 and 1024 before fix. After container-based card fallback and wrapping, action/receipt edges 234/207 at 320, 768 and 1024, 1423/890 at 1440. Receipt link now styled as a button. Real file transport, role and payment integration pending.
- Keep UAT on final-4a28b30 until verified. Never run the audit shell unchanged under the no-database-deletion restriction (drops a lab database). No Docker or database changes in this phase.
- Fresh tsc -p tsconfig.app.json --noEmit and ESLint on RegistrationsList.tsx and Table.tsx passed after the layout change.
- Fresh PhaseThreeAuthorizationTest 11/11, 22 assertions (session required only). Isolated MySQL 3399 conference_cms_php_idem fixture 76668e, 35 passes and 1 failure. Keyed payment retries, concurrent draft and signup, receipt approval/rejection and cross-conference key checks passed. Unkeyed legacy payments duplicate. A1 identical check-in requests returned four successes and one conflict. Investigate transaction snapshot and audit replay before release. Preserve the lab database, use a new isolated fixture on retry. Memory below 4 GiB after audit. UAT backup, image build and deployment pending.

### Local concurrency follow-up from 1b19de4
A1 was a stale audit snapshot. Locking the registration before reading the timezone gave five successful same-ID scans and one attendance row. Distinct scans returned one success and one conflict. The replay scope includes the registration and date.
Fixture c95f10 on isolated port 3399 produced 35 passes and one assertion failure. P1 observed two HTTP 400 service errors and zero payments. The expected status separator had different encoding. The revised check compares numeric statuses. Targeted rerun pending. Keyed parallel writes, lost response, rollback, interrupted transaction, distinct payments, receipt approvals and rejections passed. Lab mail sink only. No changes to UAT or live.
- Fresh direct PHP guard checks for absent, empty and whitespace keys all returned 400. RAM below 4 GiB. The untracked checkpoint-audit runner is limited to P1 with a new lab name. Exclude both temporary runner files from staging.

### Release verification checkpoint after concurrency fixes
- Isolated fixture 12b422 passed the revised P1 numeric assertion (two 400 responses, zero writes). Together with the 35 other passing checks on the same application code, all 36 audit cases have passed across two runs. The earlier failed assertion remains in the historical record.
- Fresh synthetic fixture d8f421 on the lab MySQL only. Two independent PHP HTTP servers on loopback, same QR request concurrently and once more on replica two gave 200/200/200, one row. Partial cash payment 25, retry 25, separate 75 gave running totals 25, 25, 100 and two rows. Missing HTTP key gave 400 and kept two rows.
- Synthetic PNG and PDF private receipt endpoints returned exact bytes, matching MIME and inline disposition to convenor and manager, 403 to author and 404 for another conference. Browser rendering, dark mode and broader role matrix still pending. Mail confined to local test capture. Lab PHP listeners closed and databases retained.
- PHP inventory 368/368 + 44 PHP-only. Payment caller review covered the modal UUID v4 and Web Crypto fallback, lifecycle and UAT QR scripts and explicit contract UUIDs. Diff pattern review flagged a sign-in fixture assignment. Full privacy and advisory review pending.
- UAT startup Compose image resolution and demo script syntax verified. No active local ngrok control API detected. No deployment. Require 4 GiB before heavy work. Do not run the destructive in-place restore action for rehearsal. Push authorised after mandatory checks, then require green CI before fast-forwarding php-backend. Preserve main and the operational copy.

### 2026-12-30 local verification after 3f9910a

- Recovered 36/36 across two runs from the preceding checkpoint (35 plus corrected P1). Renamed the mock 401 response factory to clarify the privacy finding. Targeted Vitest 14/14 and full Vitest 348/348 across 32 files.
- One Chromium page at a time with an intercepted synthetic API and bundled RegistrationsList. Light and dark at 320, 768, 1024 and 1440 showed management actions within the viewport and hid them in read-only mode. The receipt popup decoded a one-pixel PNG and opened a generated PDF with application/pdf. PDF page rendering remains unconfirmed. These checks used mocked responses. See the previous checkpoint for private API authorization.
- Local diff pattern check found only example.com in the selected email patterns and no remaining password assignment or selected key signatures. Offline npm audit reported zero from cache. Current npm and Composer advisories, full privacy and secret gates, contract comparison and container scans remain pending.
- Docker engine pipe access denied. GitHub remote lookup failed at DNS. UAT backup, isolated restore, deployment, demo and rollback remain pending. No release image approved. Preserve the existing image selection until verification. Conditional GitHub approval covers both branches in sequence with green CI required at each tip.

### UAT snapshot and dependency checkpoint

- Approved host access restored Docker and GitHub read access. Remote final-hosting at a2adfce. UAT gateway final-4a28b30 healthy and 8090 /api/health returned 200.
- UAT backup 20261230-211833 under the private scalable backups directory. Both archive hashes matched the manifest. Offline extraction matched 355 storage files against the read-only volume by SHA-256. MySQL 8 on tmpfs with networking disabled restored 79 tables. Counts agreed with UAT for 54 users, 4 conferences, 3 submissions, 40 registrations and 30 payments. Repeat before a later cutover if writes occur.
- Online npm audit flagged minimatch. Composer reported seven advisories across four packages. Updated the two lockfiles and installed dependencies. npm reported zero and composer audit --locked reported zero. The earlier frontend run predates these dependency updates. Image and regression gates remain open.

### Automated regression evidence for 2b8fea3

- Updated dependencies installed. Vitest 348/348 (one worker), tsc app and ESLint src passed. PHP with PDO SQLite and a 512 MiB PHP memory limit completed 176 tests, 798 assertions, one skip. Default CLI lacked SQLite and hit the 128 MiB limit in RasterImageMaxSideTest.
- Contract lab on 3399, synthetic fixtures. Auth 58/58, profile 10/10, members 25/25, payments 27/27 and receipts 12/12. The baseline fixture lacked ticket and attendance columns. After the reviewed attendance change via LAB_SCHEMA_CHANGES, attendance passed 34/34, receipt rejection 17/17 and directory 18/18. No new full parity claim.
- Chromium PDF viewer test through loopback returned application/pdf and rendered the generated red TEST RECEIPT heading (13,689 matching pixels). The earlier link test established popup navigation. PNG decoded. Both used synthetic content.
- Trivy secret scan of the HEAD archive exited zero. Checked outgoing commits for selected credential signatures and email addresses. Only 19 example.com matches. Both images built under check-211833. Offline service class autoload and gateway shell asset checks passed. Cached Trivy checks passed with December 27 data. Refresh in progress.
- CertificateUnicodeTest including Devanagari shaping passed in the network-disabled candidate with test dependencies mounted read-only (8 tests, 50 assertions). The host skip was missing hb-shape.
- December 30 Trivy DB from upstream, verified layer digest. Application (Debian and Composer) and gateway (Alpine) returned zero fixable HIGH or CRITICAL findings per CI policy. Both scans were capped at 512 MiB.

### December 30 UAT deployment record

- The December 30 UAT backup 20261230-221955 supersedes the earlier rehearsal snapshot. Archive checksums passed. Network-isolated restore matched all 79 table counts, including 54 users, 4 conferences, 3 submissions, 40 registrations and 30 payments. Compared 355 extracted files by SHA-256 before and after the deployment. The backup remains in private scalable storage.
- Selected final-9a41ae0 on 8090. Rehearsed the previous final-4a28b30 images with a process-only override, verified five containers and HTTP 200, then ran start-uat.bat again with a conflicting inherited tag. The saved selection won. Both PHP replicas and the gateway were healthy. The worker and scheduler ran. Health and the practice page returned 200. The page sent noindex, nofollow. The worker selected mail-catcher.
- Hosted CI on final-hosting passed run 52792861288. The reference branch php-backend advanced by fast-forward from a2adfce. The ngrok opening was blocked by automatic review over external data exposure. Existing tester protections remain required. No live cutover approved.
- php-backend CI 52793483135 passed at 9a41ae0. The follow-up documents the same runtime and leaves the UAT image tag pinned to that tested build.
