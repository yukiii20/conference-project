# Remaining tasks (updated 2026-12-09; final optimization in section 7)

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


## 7. Final optimization (2026-12-09): your decisions

Everything is in `FINAL_SYSTEM_OPTIMIZATION_REPORT.md`. The live CMS still runs the a6eaadd image.
1. **Release to live** (section 4 of the report): backup, then `scripts\scalable.ps1 -Live update`; rollback with
   `-Live rollback`. About a third less CPU per request; p95 at 250 users 234–385 → 48–59 ms (test copy).
2. **Re-register the auto-start task** with the retry: `powershell -File scripts\install-live-autostart.ps1`. On
   2026-12-09 the task was killed one second after sign-in, the CMS stayed down and the 13:00 backup failed.
3. **Push** `php-backend` (11 local commits plus reports; fast-forward, no force). This fixes the failing GitHub check.
4. **GitHub default branch → php-backend**, tag `node-final` on main; do not merge into `main` while Vercel and Render
   deploy it (report section 3).
5. Old Node service on Render: `server/` now has 8 npm advisories (2 high). Switch it off, or keep it as is.
6. Accessibility: role-chip contrast 4.28:1 (brand colour); unsaved-changes warning outside the convenor area.
7. Optional: install Firefox/WebKit for Playwright (download about 200 MB); merge the two connection SETs.
8. Check on 2026-12-10 after 13:00 that `status-live.bat` shows the backup as OK (first run with the retention fix).
Items 6.1–6.5 above are still open.
