# Remaining tasks (2026-12-06, email system verified; Docker cutover prepared, not done)

Read this file first, then `LIVE_DOCKER.md`. **Nothing is public, and it is not ready for public use** until section 2 is done.
Email: `EMAIL_SYSTEM_GUIDE.md` (how it works), `EMAIL_TROUBLESHOOTING.md`, `EMAIL_TEST_REPORT.md` (what was tested).

## 1. Your tasks now

**The cutover is done (2026-12-06 09:13 UTC): your CMS is http://localhost:8080.** XAMPP is stopped; its database is kept
for going back (`scripts\restore-xampp-from-live.ps1`, `LIVE_DOCKER.md` section 7).

1. **Confirm the test email arrived** at x***@gmail.com (the second approved address) (check spam). Brevo accepted it at 09:14:29 UTC
   (email #52). Real delivery counts as verified only when it is in the inbox.
2. **Pause the XAMPP monitor as administrator.** The cutover could not (no administrator rights). Its worker and scheduler are
   blocked anyway (`cutover.txt`), but run once in an administrator PowerShell:
   `Disable-ScheduledTask -TaskName ConferenceCMS-XamppMonitor`. Do not start XAMPP's CMS for daily work.
3. **The conference A convenor invitation is held** (your decision): its link points to `http://localhost:8080`, which the invitee cannot
   open from another computer. When a public HTTPS address exists, have him use "Forgot password" there with his address
   (it is on the allowed list), or appoint him again. The held email is never sent automatically. Its link expires
   2026-12-12 13:36 UTC.
4. **Email only reaches the two allowed addresses** (`EMAIL_ALLOWED_RECIPIENTS` in `live.env`). Add an address there and run
   `restart-live.bat` before the system needs to write to it; email to anyone else fails at once ("Not delivered").
5. **Decide on starting with Windows.** Task `ConferenceCMS-DockerLive` is installed and starts the live copy one minute
   after sign-in. Keep it (needed to work without XAMPP) or remove it: `scripts\install-live-autostart.ps1 -Remove`. It has
   not yet been seen working after a real sign-in: after your next restart, check `status-live.bat`.
6. **Copy a backup to an external disk.** Every backup is on this disk: `%LOCALAPPDATA%\ConferenceCMS\backups` (XAMPP) and
   `%LOCALAPPDATA%\ConferenceCMS\live\backups` (Docker).
7. **Delete the old copy** `OneDrive\Desktop\conference project`. It holds nothing the new copy lacks.
8. **Look at onedrive.com.** If that folder was ever uploaded, replace the Brevo key and the database passwords
   (`SECURITY_AUDIT.md` section 3), and empty the OneDrive recycle bin.
9. **If your old public site uses a free Aiven MySQL database, sign in at Aiven and export it.**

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
