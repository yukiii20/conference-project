# Remaining tasks (2026-12-06, email system verified; Docker cutover prepared, not done)

Read this file first, then `LIVE_DOCKER.md`. **Nothing is public, and it is not ready for public use** until section 2 is done.
Email: `EMAIL_SYSTEM_GUIDE.md` (how it works), `EMAIL_TROUBLESHOOTING.md`, `EMAIL_TEST_REPORT.md` (what was tested).

## 1. Your tasks now (updated 2026-12-06 evening)

**Your CMS is the Docker copy, http://localhost:8080, since 2026-12-06 09:13 UTC.** XAMPP is stopped and kept for going
back (`scripts\restore-xampp-from-live.ps1`). Daily commands: `LIVE_DOCKER.md` section 9.

1. **Confirm real email arrived.** Brevo accepted the test email to x***@gmail.com (#52, 09:14 UTC) and your password
   reset (#54, 11:19 UTC). Real delivery is verified only when you confirm they are in the inbox (check spam).
2. **A convenor invitation was blocked (#53, to x***@gmail.com, 11:01 UTC):** the address is not on
   `EMAIL_ALLOWED_RECIPIENTS`, so nothing was sent. To send it: add the address to that line in
   `%LOCALAPPDATA%\ConferenceCMS\live\live.env`, run `restart-live.bat`, then **Retry** it on the email page. Its link
   points to `http://localhost:8080`, which works only on this computer.
3. **Pause the XAMPP monitor as administrator** (the cutover could not): in an administrator PowerShell,
   `Disable-ScheduledTask -TaskName ConferenceCMS-XamppMonitor`.
4. **The conference A convenor invitation stays held** (your decision). Its link expires 2026-12-12 13:36 UTC.
5. **Approve or decline the daily automatic backup** (`DISASTER_RECOVERY.md` section 0):
   `powershell -ExecutionPolicy Bypass -File scripts\install-live-backup-task.ps1 -At 13:00 [-CopyTo E:\cms-backups]`.
6. **Decide whether the team may get the database structure through Git.** A fresh clone installs and passes all unit
   tests, but cannot create a database without `current_schema.sql` and `reference-export/` (structure and reference rows
   only, no personal data). Both are kept out of Git by your rule in `AGENTS.md`. Either commit them, or share them
   privately (`TEAM_SETUP.md` section 4).
7. **Before pushing to GitHub:** today's local commits mention a team member's full email address in their history (the
   current files are masked). Rewrite those commits or accept it before the first push.
8. **Decide on starting with Windows.** Task `ConferenceCMS-DockerLive` is installed and starts the live copy one minute
   after sign-in. Keep it (needed to work without XAMPP) or remove it: `scripts\install-live-autostart.ps1 -Remove`. It has
   not yet been seen working after a real sign-in: after your next restart, check `status-live.bat`.
9. **Copy a backup to an external disk.** Every backup is on this disk: `%LOCALAPPDATA%\ConferenceCMS\backups` (XAMPP) and
   `%LOCALAPPDATA%\ConferenceCMS\live\backups` (Docker).
10. **Delete the old copy** `OneDrive\Desktop\conference project`. It holds nothing the new copy lacks.
11. **Look at onedrive.com.** If that folder was ever uploaded, replace the Brevo key and the database passwords
   (`SECURITY_AUDIT.md` section 3), and empty the OneDrive recycle bin.
12. **If your old public site uses a free Aiven MySQL database, sign in at Aiven and export it.**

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
