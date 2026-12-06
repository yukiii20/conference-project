# Remaining tasks (2026-12-06, email system verified; Docker cutover prepared, not done)

> Public IP addresses in this file are masked with documentation examples (198.51.100.x, 2001:db8::); `email-live.bat` shows the real one.

Read this file first, then `LIVE_DOCKER.md`. **Nothing is public, and it is not ready for public use** until section 2 is done.
Email: `EMAIL_SYSTEM_GUIDE.md` (how it works), `EMAIL_TROUBLESHOOTING.md`, `EMAIL_TEST_REPORT.md` (what was tested).

## 1. Your tasks now (updated 2026-12-06, late evening)

**Your CMS is the Docker copy, http://localhost:8080.** XAMPP is stopped (its monitor disabled by you) and kept for going
back. Real email delivery is confirmed. Every real person now receives their email without an allow-list
(`EMAIL_SYSTEM_GUIDE.md` section 13). Daily commands: `LIVE_DOCKER.md` section 9.

1. **Brevo refuses again: your provider changed this computer's IPv4 to `198.51.100.28`.** In Brevo, *Security >
   Authorised IPs*, add it (keep the protection on), then run `email-live.bat` until it says `Brevo key accepted`. Email
   created meanwhile waits and goes out by itself. Expect this after router restarts (`EMAIL_TROUBLESHOOTING.md` section 1).
2. **Email #53 (convenor invitation, "conference B", to x***@gmail.com) is ready for one retry, awaiting your
   approval.** It will get a new set-password link (the old one stops working). After approval and step 1:
   `docker exec -it cms-live-worker-1 php artisan emails:retry --database=conference_cms_local --id=53` (asks first), or
   **Retry** on the email page as Super Admin. The link points to `http://localhost:8080`, so it opens only on this
   computer.
3. **The conference A convenor invitation (#51) stays held.** Its link expires 2026-12-12 13:36 UTC.
4. **Rotate the database password and session secret exposed on GitHub** (`GIT_HISTORY_AUDIT.md` H-1). They are the
   old Node setup's (`server/.env`, MySQL80 account `cms_app`); the Docker copy does not use them. Also change them
   anywhere they were reused (old Render/Aiven site).
5. **Before the first push of `php-backend`:** approve the history cleanup of four unpushed commits containing a team
   member's address (`GIT_HISTORY_AUDIT.md` Step 2), or accept it.
6. **Approve or decline the daily automatic backup** (`DISASTER_RECOVERY.md` section 0):
   `powershell -ExecutionPolicy Bypass -File scripts\install-live-backup-task.ps1 -At 13:00 [-CopyTo E:\cms-backups]`.
7. **`AGENTS.md` still says never to commit `reference-export/`.** Following your instruction, a reviewed copy of the
   schema and the reference rows is now in Git under `database-schema/` (no personal data). Update `AGENTS.md` if you agree.
8. **Starting with Windows stays on** (task `ConferenceCMS-DockerLive`, as you asked). Check `status-live.bat` after your
   next restart.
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

## 5. Status after the final tasks (2026-12-06, late)

Done with your approval: credentials rotated (old password refused by MySQL), automatic daily backup installed and
verified, the four commits with a team member's address cleaned (22 unpushed commits rewritten, nothing pushed),
`AGENTS.md` updated, public IP addresses masked in the current files.

Still waiting for you:
1. **Approve the retry of email #53**: convenor invitation for the invitee (x***@gmail.com), conference conference B
   (code 22). It sends one email with a new link (the old link stops working). The link opens only on this computer.
2. **Render / Aiven:** only if the Aiven password ever equalled the leaked local one (or the leaked session secret was typed
   into Render): reset it there (`GIT_HISTORY_AUDIT.md` section 4). I cannot see those services.
3. **Optional:** remove the public IP addresses from older unpushed commits too (a second rewrite of `php-backend`).
4. **Delete the Git recovery bundle** (`%LOCALAPPDATA%\ConferenceCMS\git-recovery-20261206`) once you are happy with the
   cleaned history.
5. **External backup disk:** when you have one, `scripts\install-live-backup-task.ps1 -At 13:00 -CopyTo <drive>:\cms-backups`.
6. The conference A invitation (#51) stays held; its link expires 2026-12-12 13:36 UTC.
