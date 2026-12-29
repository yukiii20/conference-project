# Remaining tasks (updated 2026-12-11 afternoon; **current list: section 10 below, 2026-12-26**)

> Public IP addresses in this file are masked with documentation examples (198.51.100.x, 2001:db8::); `email-live.bat` shows the real one.

Read this file first, then `LIVE_DOCKER.md`. **Nothing is public, and it is not ready for public use** until section 2 is done.
Email: `EMAIL_SYSTEM_GUIDE.md` (how it works), `EMAIL_TROUBLESHOOTING.md`, `EMAIL_TEST_REPORT.md` (what was tested).

## 1. Your tasks now

The current list is **section 5** (end of this file). Everything listed here earlier (Brevo address, cutover, real email
test, XAMPP monitor, credential rotation, history cleanup, automatic backup, `AGENTS.md`) is done; see
`FINAL_PROJECT_REPORT.md` sections 12 to 16.

## 2. Before public use

| Need | Why |
|---|---|
| A server and a domain (from about 6 EUR a month) | `DEPLOYMENT_GUIDE.md` has the steps |
| Your own sender domain verified in Brevo | A gmail.com sender may land in spam |
| Automatic backups to another place, and one restore test there | None exists |
| Monitoring alerts, a load test and a rollback rehearsal on that server | Only done on this computer |

## 3. Decisions for later

- `vercel.json` still points to the old Node service because the old live site uses it. Change it when you deploy.
- `AGENTS.md` and parts of `README.md` still describe the Node server as the main one. `AGENTS.md` is your instruction file,
  so it was not changed.
- Delete `server/` (271 MB) when you no longer want to compare with the old Node version.
- Optional clean-up: `demo-video/work` (200 MB), `Conference_Project_Analysis.zip`, and old `.env` copies in
  `.local-run/backup` and `backend-php/.env.before-origin-fix` (they contain passwords).

## 4. Known limits

- PDF certificates and badges use fonts without Nepali (Devanagari) letters, so such names will not print correctly.
- The members list and audience report load everybody at once: 2 MB for 8,000 people.
- Registering with an address that already has an account reveals that it exists (accepted trade-off).

## 5. Status at the end of 2026-12-06

Done and verified: Docker is the operational CMS; email reaches every real recipient (test environments isolated);
leaked local credentials rotated (old password refused); Git history cleaned (team member's address and public IPs,
unpushed commits only; nothing pushed); daily backup at 13:00 with full verification; desktop folder "Conference CMS".

**Genuinely remaining:**
1. **Email #53: closed, intentionally unsent** (its conference B (archived) was archived; you decided not to restore
   it).
2. **Render / Aiven:** run the hidden-value comparison in `GIT_HISTORY_AUDIT.md` section 6; change values there only if it
   says SAME.
3. **After you have checked the cleaned repository:** delete `%LOCALAPPDATA%\ConferenceCMS\git-recovery-20261206` (the
   bundles still contain the removed data). Then the branch is ready to push (your approval; the repository stays public: `CONTRIBUTING.md` "First
   publication").
4. **External backup disk** (later): `scripts\install-live-backup-task.ps1 -At 13:00 -CopyTo <drive>:\cms-backups`.
5. **Before public use** (section 2 below): server, domain, verified sender domain, Brevo webhook, off-site backups.
   Until then email links open only on this computer, and Brevo must be re-authorised when your internet address changes.
6. The conference A invitation (#51) stays held; its link expires 2026-12-12 13:36 UTC.


## 6. Database optimization (2026-12-08): done, with proposals for you

All 26 phases are done (`DATABASE_OPTIMIZATION_PROGRESS.md`); the five tested indexes are on the operational database
since 2026-12-08 14:58 (backup `live\backups\20261208-145411`). Your decisions, none urgent:
1. **Binary log** for point-in-time recovery (F5; restart needed).
2. **Read-only monitoring account** on the operational copy (F6; tested on the test copy).
3. **Retention** for the audit and e-mail logs, and an approved procedure to erase one person's data from the
   append-only audit log (P1).
4. Restrict `root@'%'` to localhost at the next privilege change (F8).
5. Rebuild the university DOCX/PDF from the updated Markdown (`docs/university-submission/_tools/build-docs.mjs`,
   then `convert-word.ps1`); that folder is still untracked.
6. (Pushed since; see section 7 for the current local commits.)


## 7. Final optimization (2026-12-09): released

Done with your approval: the optimized version is live (two releases, both verified; rollback images kept); the
auto-start task is re-registered with retries (one real run: result 0, nothing restarted); all commits pushed to
`php-backend`, GitHub Actions 4/4 green. Details: `FINAL_SYSTEM_OPTIMIZATION_REPORT.md`.

**Still yours:**
1. **2026-12-10 after 13:00:** run `status-live.bat`. "Last backup: 2026-12-10T13:0… OK …" means the first scheduled
   run with the retention and file-check fixes worked. If it says FAILED, read the end of
   `%LOCALAPPDATA%\ConferenceCMS\live\backup-task.log`.
2. **After the next restart, or a sign-in after sleep:** the end of
   `%LOCALAPPDATA%\ConferenceCMS\live\autostart.log` should read "attempt ended, exit code 0". Observed 2026-12-11 09:39 (section 8).
3. **GitHub default branch:** kept `main`. Switching is safe only after you have checked, in the Vercel project
   (Settings → Git → Production Branch) and in the Render service (Settings → Branch), that neither follows the GitHub
   default; or once the old services are switched off.
4. **Old Node site (Render + Vercel from `main`):** 8 npm advisories, none reachable (LEGACY_NODE_VULNERABILITIES.md).
   Recommended: switch both services off once the PHP version is public.
5. **Role-chip contrast** (the last axe finding): approve a darker chip text, e.g. `#806229` (4.84:1), or keep it.
6. Unsaved-changes warning outside the convenor area (navigation behaviour; your decision).
7. Database decisions 6.1–6.5 above (binlog/PITR, monitoring account, retention and erasure, `root@'%'`).
8. University folder: rebuild DOCX/PDF from the Markdown when no tests are running.


## 8. Production preparation and UAT (2026-12-11): prepared, nothing released or bought

Read `FINAL_HANDOVER.md` (status, costs, checklist, approvals). Record: `PRODUCTION_PREPARATION_PROGRESS.md`.

Done and verified: auto-start after a real restart (result 0); the **automatic backup was failing silently** (none
2026-12-10, catch-up run killed) and is fixed in code, tested through the launcher; unsaved-changes warnings and
chip contrast implemented (23/23 browser specs; WebKit and Chromium responsive 54/54 without retries); UAT conference
and 11 accounts on the test copy (`UAT_GUIDE.md`, `UAT_FEEDBACK_TEMPLATE.md`); public deployment plan
(`PUBLIC_DEPLOYMENT_PLAN.md`, `deploy/production/`) rehearsed here in production mode with synthetic data.
Supersedes items 7.1, 7.2 (observed), 7.5, 7.6 above.

**Yours (each needs your approval; none done):**
1. Re-register the backup task: `powershell -ExecutionPolicy Bypass -File scripts\install-live-backup-task.ps1 -At 13:00`
   — until then the daily backup can fail again after sign-in. A manual one was made today (`20261211-104018`).
2. Release the new frontend to live (`scripts\scalable.ps1 -Live update`); confirm the chip colour `#806229`.
3. Live database hardening (binlog, `root@'%'`, monitoring account, retention periods): section 6 / FINAL_HANDOVER §8.3.
4. Send `UAT_GUIDE.md` and the template to project members; UAT passes only on their signed reports.
5. Buy server + domain; Brevo sender domain and server key; R2/B2 bucket; uptime + heartbeat checks.
6. Push `php-backend` (local commits since 89e56da).
7. GitHub settings with the owner's account: branch protection, Dependabot alerts, secret scanning.
8. Before launch: port the erasure tool to `deploy/production/cms.sh`; complete `PRIVACY_NOTICE_DRAFT.md`.

## 9. Readiness pass (2026-12-11 afternoon): supersedes section 8's list

**Read `PRODUCTION_READINESS_REPORT.md`** (matrix, approval package in three groups, completion report). New since
section 8: dialog forms guarded; 13 PHP advisories patched (CI fails until pushed); `delete-narrow` prepared (app
account cannot delete payments/registrations/certificates); PITR drill passed; 14 alert rules; privacy, incident and
monitoring guides; UAT tracker + per-role instructions + `uat-admin` account. The 13:00 backup ran OK today.
Pending because of low memory: restore the UAT test copy and run the contract suite (report part E).

## 10. After the approved actions (2026-12-11 evening)

Done: backup task re-registered and verified; database maintenance window (binary log 14 days, root restricted,
DELETE narrowed, monitoring accounts); UAT environment restored (baseline 20261211-191320); pushed to GitHub, CI 4/4.
**Not done: the release** — blocked by memory (PRODUCTION_READINESS_REPORT.md part F has the exact next step).
Yours: real UAT (UAT_TEAM_HANDOVER.md), encrypted external drive (DISASTER_RECOVERY.md), Word/PDF conversion, public
deployment, GitHub settings, retiring the old Node site.

## 11. Conference features (2026-12-16): database work done; release blocked by memory

Done and committed locally on `conference-features` (not pushed): indexes, query rewrites, deadlock fix, lifecycle
triggers, data-preserving rollback, LiveCache, least-privilege grants, contract 15/15, feature API 198/198, PHPUnit
101/101 (CONFERENCE_FEATURES_DATABASE_REPORT.md, CONFERENCE_FEATURES_PROGRESS.md).

Waiting for ≥ 4 GB free memory (close Chrome, Word, Photos while testing): frontend tsc/lint/Vitest/build; candidate
images + vulnerability scan; Redis integration test; PITR drill (`bash scripts/test-lab/feature-pitr.sh`);
live-backup rehearsal of the final four files; browser suite (one worker, three browsers); integration check against
`php-backend` in a separate worktree.

Your tasks: phone-camera scan; approvals for the four migrations, `db-hardening.ps1 -Live feature-grants -Apply`,
the live update, pushing the branch and merging.

## 12. Conference features (2026-12-16 evening): development and preparation done; one final test stage left

Everything that can be done without heavy resources is done and committed locally (CONFERENCE_FEATURES_PROGRESS.md,
checkpoints 5–8). What is left is exactly FINAL_CONFERENCE_FEATURES_TEST_PLAN.md (23 steps, with ≥ 4 GB free memory),
then the approvals listed there. Owner tasks inside the plan: phone-camera test (step 20), visual and PDF
inspection (17–18), UAT with testers, final acceptance (23).


## 13. Release preparation (2026-12-23 evening): everything prepared, development frozen

**Read FINAL_DEPLOYMENT_HANDOVER.md** (supersedes the lists above). All automated verification passed on the final
candidate images (533e289). Prepared:
- the UAT practice copy (`start-uat.bat`) and every team, device, camera and certificate checklist;
- the exact GitHub, database and Docker release and rollback procedures, rehearsed where safe;
- the public hosting checklist and SEO activation.

Yours:
- team acceptance and physical devices;
- the approvals listed in FINAL_DEPLOYMENT_HANDOVER.md §12;
- buying hosting when you decide.

## 10. Final hosting preparation (2026-12-26): the current list

Everything automatable before buying hosting is done and verified (FINAL_TEST_REPORT.md, PRODUCTION_READINESS_REPORT.md).

**Needs people (none done; never mark passed without a real tester):**
1. Team UAT of the whole lifecycle, every role (UAT_GUIDE.md §5, UAT_ROLE_INSTRUCTIONS.md, UAT_TRACKER.xlsx).
2. Real devices: Android phones, iPhones, iPads, laptops/desktops (PHYSICAL_DEVICE_TEST_PLAN.md); real cameras with
   ≥ 30 tickets (UAT_QR_CAMERA_CHECKLIST.md); certificates in two PDF readers and on paper (UAT_CERTIFICATE_CHECKLIST.md);
   a screen-reader pass.
3. University/organisers: complete and approve PRIVACY_NOTICE_DRAFT.md and TERMS_OF_USE_DRAFT.md (decision lists in both).

**Needs your approval / purchases (in order):**
4. Push `final-hosting`; after CI, merge into `php-backend` (GITHUB_INTEGRATION_PLAN.md commands).
5. Buy the server and the domain (HOSTING_COST_COMPARISON.md §6–7); create the free accounts (R2, uptime, Healthchecks).
6. Brevo: sender domain (SPF/DKIM/DMARC), server key, server IPv4 (EMAIL_PRODUCTION_GUIDE.md).
7. Deploy: DEPLOYMENT_GUIDE.md Part 1 (live backup, move window, schema changes + grants, real test e-mail, go-live).
8. Afterwards: switch off the old Node site (Render + Vercel from `main`); GitHub branch protection, Dependabot, secret
   scanning; SEO indexing only when you decide (SEO_PRODUCTION_CHECKLIST.md).

**Needs the real server (cannot be done here):** Let's Encrypt, off-site restic backup and its restore test, Brevo
delivery + webhook, a load test and a reboot on the real VM, the external uptime check.

**Known limits (accepted or later):** single server; ≈ 6–8 s of 502 during a release/rollback; ≤ 24 h data loss if the
whole server is lost; the lab's preview server on this computer stops now and then (FV-10, test-lab only).

**Unreleased local commits awaiting approval (2026-12-28/29):** D-2 sign-in message (ffc89db), idempotency fixes
(IDEMPOTENCY_AND_CONCURRENCY_AUDIT.md) and list avatars with profile-photo thumbnails. After the release that contains
the avatar change, run once per copy (safe to repeat; dry run without `--write`):
`docker compose exec app php scripts/avatar-thumbnails.php --write`. Until then, photos uploaded earlier show at full
size in lists, so nothing breaks.
