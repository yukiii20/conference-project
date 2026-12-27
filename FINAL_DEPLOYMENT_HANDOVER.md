# Final deployment handover

## Update 2026-12-27 evening — final launch preparation (read this first)

Start here: **FINAL_RELEASE_CHECKLIST.md** — the v1.0.0 candidate with image and archive checksums, what is verified,
the purchasing and configuration list (≈ $21/month), the 14 launch steps with exact commands, rollback, and the
GitHub recommendations. Testers: **UAT_FINAL_ACCEPTANCE_PACK.md §2a** (who tests what; 94 + 26 + 6 checks).
Decision: PRODUCTION_READINESS_REPORT.md (top). Development is frozen; nothing bought, migrated, deployed or e-mailed.

## Update 2026-12-27 — acceptance fix round

The final candidate is now **commit 4a28b30, images `conference-cms:final-4a28b30` (e01c55b1c708) and
`conference-cms-gateway:final-4a28b30` (b1b583c54632)**. It fixes acceptance defect D-1 (statistic-card icon pushed out
of narrow cards; see FINAL_TEST_REPORT.md top for the corrected cause). Release candidate and step-by-step deployment
checklist: **FINAL_RELEASE_CHECKLIST.md**. `final-8f295f2` stays as the rollback image. Local commits only; the UAT
practice copy still runs `final-8f295f2`; no tester results have been returned yet.

## Update 2026-12-26 — final hosting preparation (read this first)

Branch **`final-hosting`** (local; 29 commits on top of the published `php-backend` 4fc27f2: the mobile UX, UI/UX and
dark-mode work of 12-24…12-26 plus this pass). **Nothing pushed, merged, released, bought or deployed**; live, its
database and the UAT data are unchanged; no real e-mail sent; indexing off.

| | |
|---|---|
| Final candidate (code) | **8f295f2** (later commits: `cms.sh`, tests, documents only) |
| Images | `conference-cms:final-8f295f2` sha256:1ee31527f0d0…, `conference-cms-gateway:final-8f295f2` sha256:36c8d750bce3… — Trivy 0 (HIGH/CRITICAL with a fix) |
| Replaces | the 12-23 candidate `:candidate-20261223a` (2af64ffe / fbed2144) for the **public server**. For a release on **this computer** first, the 12-23 procedure (DOCKER_RELEASE_PROCEDURE.md) still applies, now with the final images instead |
| Tests | FINAL_TEST_REPORT.md (top): Vitest 334, PHPUnit 175, contract 82/88 + 6 documented, browsers 29/29 in Chromium, Firefox and WebKit, migration rehearsal on today's live backup PASS, isolated Linux rehearsal of the whole server life cycle |
| Decision | PRODUCTION_READINESS_REPORT.md §1–2 (matrix), architecture diagram §3 |
| Procedure | DEPLOYMENT_GUIDE.md Part 1 (21 steps, approvals and rollback per stage) |

Documents of this pass (each is the single source for its topic): HOSTING_COST_COMPARISON.md, SERVER_SETUP_GUIDE.md,
DOMAIN_DNS_HTTPS_GUIDE.md, EMAIL_PRODUCTION_GUIDE.md, DATABASE_DEPLOYMENT_GUIDE.md, PRODUCTION_SECURITY_CHECKLIST.md,
DISASTER_RECOVERY.md (public-server section), MONITORING_AND_ALERTING.md §8, LINUX_DEPLOYMENT_VERIFICATION.md §5,
TERMS_OF_USE_DRAFT.md, FINAL_HOSTING_PROGRESS.md. Where an older document (PUBLIC_DEPLOYMENT_PLAN.md, the sections
below) differs, these apply.

**Approvals needed (none given):** push `final-hosting` (and later merge into `php-backend`); buying the server and
domain; DNS records; Brevo sender domain, server key and IP; the off-site bucket; the live backup and the move window;
each of the five schema changes and the feature grants (on live first, or on the server: DATABASE_DEPLOYMENT_GUIDE.md
§4); one real test e-mail; going live; search indexing; GitHub settings (branch protection, Dependabot, secret scanning).

**Your files left untouched:** `PRODUCTION_READINESS_PROGRESS.md` (uncommitted change), `MOBILE_UX_IMPROVEMENT_REPORT.md`,
`docs/university-submission/` (untracked), every backup.

---

Date 2026-12-23, branch `conference-features`. **Development is frozen.**

**Update 2026-12-23 evening (owner-approved):**
- **pushed and merged:** `php-backend` = `conference-features` = 5293b1a on GitHub, by fast-forward after CI 8/8
  (PR #3). `main` is unchanged.
- **demonstration tunnel prepared, not opened:** an ngrok HTTPS address for remote testers of the practice copy
  (UAT_DEMO_ACCESS.md, `start-demo.bat`).

Nothing is released or deployed:
- the live copy and its database are unchanged;
- no real e-mail was sent;
- search indexing stays off.

## 1. Current status in one paragraph

The Conference CMS with the new conference features passes every automated check, on the exact images that would be
released:
- QR tickets and check-in;
- certificates with public verification;
- live Q&A and polls;
- search-engine readiness.

The practice copy for team testing is ready, and every release step is written down and rehearsed where that is
safe. Three things are still needed before real users:
1. **people** testing it (team acceptance and real phones, tablets and computers);
2. **your approvals**, one per step;
3. for the public website, **a server and a domain**.

## 2. Verified release candidate

| | |
|---|---|
| Commit | **533e289** (code); the documentation commits after it change no file in the images |
| Application image | `conference-cms:candidate` **sha256:2af64ffe6e190b08c802d0a72b573e7965430755c59141bc79ba7f263bcbdd09** (built from bb25670, 2026-12-23 10:13 UTC; contains the FV-16 fix, checked inside the image) |
| Gateway image | `conference-cms-gateway:candidate` **sha256:fbed2144ed0a24b766df2f605a135889f65cb458df6b8c9a43b66760e7d834b3** |
| Vulnerability scan | Trivy 0.77.0: 0 HIGH/CRITICAL with a fix, both images |
| Dependencies (re-checked 2026-12-23 evening) | npm production 0, npm all 0, composer 0 |
| Rollback images on this computer | today's live `conference-cms:local` 4f067f48b594 / gateway 4ac83d8fd011; also `:pre-release-20261211`, `:pre-final-20261209`, `:candidate-20261221` |
| Your files kept untouched | `PRODUCTION_READINESS_PROGRESS.md` (your uncommitted change), `docs/university-submission/` (untracked), every backup |
| The two unused indexes | **kept**, as you decided (removing them gave no measurable benefit) |

A rebuild of the same commit gives identical layers but a different image ID. So the release uses the verified images
themselves (DOCKER_RELEASE_PROCEDURE.md), not a rebuild.

## 3. Completed automated tests

All recorded in FINAL_RELEASE_READINESS_REPORT.md ("Totals", requirements 1–30, SEO S1–S18):

- Frontend: types, lint, 231 unit tests, production build. Backend: PHP syntax, PHPUnit 166 (1 skipped on Windows,
  passes in the image), 201 feature API checks, contract comparison with the original system (87/88 + 1 documented
  difference).
- Browsers (emulated): Chromium, Firefox and WebKit. Every spec file on the 12-21 code; on the final images 101/101
  (Chromium) and 130/130 (Firefox and WebKit).
- Database:
  - schema changes rehearsed on a copy of a real live backup and rolled back byte-identically;
  - point-in-time recovery drill;
  - benchmarks at 10,000, 50,000 and 100,000 users (every query ≤ 13 ms);
  - 250 simulated users at 0 % errors.
- Infrastructure:
  - load balancing and failover (one copy stopped: 160/160 requests answered);
  - Redis, MySQL and storage outages;
  - the Linux server tool `cms.sh`: every command; `update` and `rollback` added on 2026-12-23 evening in an isolated
    Docker engine (data unchanged; outages of about 8 s for an update and about 39 s for a rollback).
- SEO through the real gateway, and in production mode behind HTTPS.

**Added on 2026-12-23 evening (this handover):**
- the database release sequence rehearsed on the test copy, from today's live structure (2 of 7 → 7 of 7, health 200
  after each change, CHECK TABLE 18/18, grants 73/24);
- the Windows release switch with the verified images, and its rollback (213/213, 218/219, 212/212 requests answered
  during the three switches);
- 34 synthetic QR tickets prepared and checked (all decode, all different, each gives the expected desk answer);
- read-only checks of live: 2 of 7 changes, binary log on (14 days), root restricted, monitoring account;
- a GitHub readiness check: fast-forward possible, no secrets or personal data tracked;
- fixes: FV-20 (the server's Docker installation step) and the read-only release helper `scripts/db-rowcounts.sh`.

## 4. Outstanding manual tests (none done; never mark them passed before a real tester has done them)

| What | Document | Who |
|---|---|---|
| Team acceptance of the whole conference lifecycle, every role (94 scenarios) | UAT_GUIDE.md §5, UAT_ROLE_INSTRUCTIONS.md | project members who did not build it |
| Real phones, tablets, laptops and desktops: Chrome, Safari, Edge, Firefox, Samsung Internet (9 checks per device) | PHYSICAL_DEVICE_TEST_PLAN.md | testers with the devices |
| Real camera with at least 30 tickets (34 prepared) | UAT_QR_CAMERA_CHECKLIST.md | staff testers, Android + iPhone |
| Certificates in Acrobat and another reader, printed at 100 %, Unicode names, QR on paper | UAT_CERTIFICATE_CHECKLIST.md | convenor tester |
| Sign-off | UAT_TRACKER.xlsx (results), UAT_DEFECT_REPORT_TEMPLATE.md, UAT_SIGNOFF_FORM.md | testers, then you |

## 5. Team acceptance: how it works

1. You start the practice copy on this computer: double-click **`start-uat.bat`**. It uses the verified images,
   synthetic data and caught e-mail (http://localhost:8026), and has no connection to the real database. Stop it with
   `stop-scalable.bat`.
2. Testers sit at this computer (one browser profile or private window per account). Phones connect as described in
   PHYSICAL_DEVICE_TEST_PLAN.md §2: Android over USB now; iPhone, iPad and Mac need either the Wi-Fi option (your
   approval) or the future staging site.
3. Accounts: UAT_GUIDE.md §3 (password `UatTest!2027` for every synthetic account).
4. Testers fill in UAT_TRACKER.xlsx (yellow cells only) and return it as `UAT_TRACKER-<name>.xlsx`.
5. To start again from the beginning: `powershell -File scripts\scalable.ps1 restore -Backup
   %LOCALAPPDATA%\ConferenceCMS\scalable\backups\20261223-192117`, then `start-uat.bat`.

UAT passes only when UAT_GUIDE.md §8 is met and you sign UAT_SIGNOFF_FORM.md.

## 6. GitHub integration — DONE 2026-12-23 (GITHUB_INTEGRATION_PLAN.md top)

The commands below were used. Later local commits (the demo-tunnel preparation) need the same push → CI →
fast-forward steps.

```bash
git push -u origin conference-features                                   # APPROVAL "push"
gh pr create --base php-backend --head conference-features --title "Conference features: QR attendance, certificates, live Q&A and polls, SEO, release preparation" --body-file docs/code-review/PR_BODY_conference-features.md
gh pr checks --watch                                                     # 4 jobs green
git fetch origin && git switch php-backend && git merge --ff-only origin/php-backend && git merge --ff-only conference-features && git push origin php-backend   # APPROVAL "merge"
```
`main` and the old Vercel/Render deployments stay unchanged.

## 7. Database migration sequence (exact commands: OPERATIONAL_DATABASE_RELEASE.md)

1. `backup-live.bat`. It is verified by its own restore check.
2. `feature-rehearsal.sh` on that backup.
3. Row counts.
4. Precheck.
5. The five changes, **in this order, one approval each:**
   1. `2026-12-16_schema_changes`
   2. `2026-12-15_attendance`
   3. `2026-12-15_certificates`
   4. `2026-12-15_live_qa_polls`
   5. `2026-12-15_feature_indexes`
6. `adopt`, then `verify` (CHECK TABLE 18/18).
7. Feature grants (UPDATE 73 / DELETE 24).
8. CHECK TABLE on all tables, and row counts compared with step 3.

The runner refuses a file whose checksum does not match MANIFEST, a change out of order, a missing approval, or a
backup older than 6 hours.

## 8. Release procedures

**a. This computer (operational copy):** DOCKER_RELEASE_PROCEDURE.md:
1. pre-checks;
2. §7 above;
3. keep today's images as `:pre-features-<date>`;
4. put the verified candidate in `:previous` and switch with `scripts\scalable.ps1 -Live rollback` (the script's
   rolling switch);
5. point `:previous` back at today's version;
6. post-checks: image IDs, load balancer, Redis, worker, scheduler, e-mail configuration, storage, guards;
7. a new verified backup.

**b. Linux server (later):**
- PUBLIC_DEPLOYMENT_PLAN.md §12;
- `cms.sh update`/`rollback` reviewed and rehearsed in an isolated engine: LINUX_DEPLOYMENT_VERIFICATION.md (results
  and limitations L-1 … L-7).

## 9. Rollback procedures

- **Application:** `scripts\scalable.ps1 -Live rollback`, which returns to `:pre-features-<date>`. The old version
  works on the new database structure (rehearsed).
- **Database:**
  1. `db-hardening.ps1 -Live feature-revoke -Apply`;
  2. `rollback last` five times in reverse order (only while no feature data exists), or the archive script first if
     it does;
  3. last resort: restore the pre-release backup, plus point-in-time recovery from the binary log (14 days).
- **Server:** `cms.sh rollback` (LINUX_DEPLOYMENT_VERIFICATION.md §4).

## 10. Public hosting requirements

PUBLIC_HOSTING_CHECKLIST.md covers:
- the server (Ubuntu 24.04, 2 vCPU, 4 GB, fixed IPv4), with Docker from Docker's repository (FV-20);
- SSH keys, a firewall allowing only 22/80/443, automatic updates;
- the domain and DNS, and the HTTPS certificate from Caddy/Let's Encrypt;
- MySQL and Redis on the private network only, with least-privilege accounts, and secrets in production.env (600);
- persistent volumes;
- Brevo: a verified sender domain (SPF/DKIM/DMARC), a new key, the server's IP, one approved real test message;
- encrypted off-site backups (restic to R2/B2) and a restore test from them;
- Prometheus alerts, an external uptime check and a backup heartbeat;
- automatic start, manual CI/CD-checked deployments, and rollback.

Nothing has been bought.

## 11. SEO activation (SEO_PRODUCTION_CHECKLIST.md)

Do this only after hosting, privacy verification and UAT:
1. `SITE=<domain>` (this sets `APP_URL`);
2. `SEO_INDEXING=true`, then restart;
3. check robots.txt, the sitemap, canonical URLs and structured data with the listed `curl` commands;
4. Google Search Console: a Domain property verified by a DNS TXT record, then submit the sitemap;
5. URL Inspection for Google's rendering; the Rich Results Test;
6. social link-preview debuggers, with public URLs only;
7. real-user Core Web Vitals in Search Console.

Analytics stay off unless you approve them (cookieless self-hosted analytics recommended). To undo:
`SEO_INDEXING=false`.

## 12. Required owner approvals (none has been given or used)

1. ~~Push `conference-features` to GitHub~~ — approved and done 2026-12-23.
2. ~~Merge it into `php-backend` (fast-forward)~~ — approved and done after CI (5293b1a).
3. A fresh live backup (`backup-live.bat`).
4. Each of the five schema changes on the live database (5 approvals).
5. The live feature grants (`db-hardening.ps1 -Live feature-grants -Apply`).
6. The live application update with the verified images.
7. (If needed) any rollback.
8. Opening the ngrok demonstration address for remote testers (UAT_DEMO_ACCESS.md; each time `start-demo.bat` asks
   for OPEN). The local Wi-Fi option W is no longer needed.
9. Installing Android platform tools for USB phone tests (software on this computer).
10. Buying the server, domain, off-site storage, and a Brevo plan if needed.
11. DNS changes.
12. Brevo sender domain, a new key, and one real test e-mail.
13. Public deployment.
14. Public search indexing and Search Console.
15. Any analytics.
16. GitHub settings (branch protection, Dependabot, secret scanning).
17. Optional: e-mail log retention; publishing or committing the university documents.

## 13. Remaining risks and limitations

- **Physical devices, real Safari and real cameras are untested** (emulation only). The scanner's decoder missed some
  uploaded images before FV-11; live camera frames are untested.
- **Account names accept only English letters** (`A–Z`, space, `. ' -`), as in the original system. Unicode names reach
  certificates only through the convenor's correction (reissue). Certificates refuse Bengali, Tamil, Arabic, Chinese
  and other unsupported scripts. Badges, the abstract book and reports still print non-Windows-1252 letters as "?".
- **Linux:** a real server, Let's Encrypt, off-site backups, cron over days and a reboot are not yet exercised. A server
  `cms.sh update` causes an outage of about 8 s and `rollback` about 39 s (it restarts MySQL and Caddy too). `update`
  builds a new, unscanned image each time, so scan it, or load the verified images instead
  (LINUX_DEPLOYMENT_VERIFICATION.md §4). The Caddy image is not pinned.
- **Release switch on this computer:** one request in 219 failed during the planned ~2-second gateway replacement in
  the rehearsal.
- **The image vulnerability scan is time-sensitive:** if CI's Trivy step finds something newly published, the images
  must be rebuilt and re-verified, and the new IDs then replace the ones above.
- Other known limits (FINAL_RELEASE_READINESS_REPORT.md):
  - member lists load everyone at once;
  - the conference end time uses Nepal time;
  - role-chip contrast is 4.28:1;
  - 185 frontend files had a pattern review only;
  - two unused indexes are kept;
  - the robots.txt wording is imprecise when `SEO_INDEXING=true` is set on a non-public host.
- The university documents are out of date (UNIVERSITY_DOCUMENTATION_UPDATES.md); not published.

## 14. What you need to do personally, step by step

**This week: team testing (no approval needed beyond running it)**
1. Double-click `start-uat.bat`. Wait for "Ready".
2. Send your testers `UAT_TEAM_HANDOVER.md` and agree times (some steps wait for others).
3. Give each tester the account for their role (UAT_GUIDE.md §3). Testers sit at this computer, or use an Android
   phone over USB (PHYSICAL_DEVICE_TEST_PLAN.md §2 U).
4. Print `%LOCALAPPDATA%\ConferenceCMS\scalable\uat-qr\index.html` for the camera tests.
5. Collect the returned `UAT_TRACKER-<name>.xlsx` files. Read every bug report and decide which must be fixed (only
   genuine defects; a fix means a new candidate and re-verification).
6. When UAT_GUIDE.md §8 is met, sign `UAT_SIGNOFF_FORM.md`.
7. Afterwards, `stop-scalable.bat`.

**GitHub: done** (pushed and merged 2026-12-23). For testers away from this computer: UAT_DEMO_ACCESS.md §2
(ngrok account, token) and §3 (`start-demo.bat`).

8. (done) Push.
9. (done) Merge.

**Then: the live release on this computer (seven approvals, one quiet hour)**

10. Close Chrome and other large programs (the steps need memory).
11. Follow OPERATIONAL_DATABASE_RELEASE.md steps 0–7, approving the backup, each of the five changes, and the grants.
12. Follow DOCKER_RELEASE_PROCEDURE.md §3–4, approving the update.
13. Use the CMS normally for a day; then `backup-live.bat`.

**Later: the public website**

14. Choose and buy a server and a domain (PUBLIC_HOSTING_CHECKLIST.md A, C).
15. Set up Brevo's sender domain and DNS records.
16. Deploy with PUBLIC_DEPLOYMENT_PLAN.md §12. Test everything there, including iPhones and the camera.
17. Only then, if you want search engines: SEO_PRODUCTION_CHECKLIST.md.

## 15. Where everything is

| Topic | File |
|---|---|
| Final results, requirements, defects | FINAL_RELEASE_READINESS_REPORT.md, CONFERENCE_FEATURES_PROGRESS.md (checkpoints 17–25) |
| Team testing | UAT_TEAM_HANDOVER.md, UAT_DEMO_ACCESS.md, UAT_GUIDE.md, UAT_ROLE_INSTRUCTIONS.md, UAT_TRACKER.xlsx, UAT_QR_CAMERA_CHECKLIST.md, PHYSICAL_DEVICE_TEST_PLAN.md, UAT_CERTIFICATE_CHECKLIST.md, UAT_DEFECT_REPORT_TEMPLATE.md, UAT_SIGNOFF_FORM.md, ACCEPTANCE_TEST_PACK.md |
| GitHub | GITHUB_INTEGRATION_PLAN.md, docs/code-review/PR_BODY_conference-features.md |
| Live release | OPERATIONAL_DATABASE_RELEASE.md, DOCKER_RELEASE_PROCEDURE.md, DISASTER_RECOVERY.md |
| Linux server | LINUX_DEPLOYMENT_VERIFICATION.md, PUBLIC_DEPLOYMENT_PLAN.md, deploy/production/cms.sh |
| Public hosting and SEO | PUBLIC_HOSTING_CHECKLIST.md, SEO_PRODUCTION_CHECKLIST.md |
| University | UNIVERSITY_DOCUMENTATION_UPDATES.md |
