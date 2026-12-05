# Remaining tasks (2026-12-05 21:00, Docker cutover prepared and verified, not done)

Read this file first, then `LIVE_DOCKER.md`. **Nothing is public, and it is not ready for public use** until section 2 is done.

## 1. Your tasks now

1. **Brevo refuses both copies.** In Brevo, *Security > Authorised IPs*, add the IPv4 address `198.51.100.17` (keep the
   protection on). Check with `powershell -ExecutionPolicy Bypass -File scripts\scalable.ps1 -Live email-check` (sends
   nothing). This is the only thing blocking the cutover.
2. **Do new work only in the Docker copy** (http://localhost:8080), where your conference A conference already is. Work done in XAMPP
   as well would stop the cutover (`LIVE_DOCKER.md` section 3).
3. **Decide about the conference A convenor invitation** (`LIVE_DOCKER.md` section 5): send it at the cutover (add the invitee to
   `EMAIL_ALLOWED_RECIPIENTS` first, then cutover with `-NotBefore 2026-12-05T13:36:55Z`), or leave it unsent. The link
   expires 2026-12-12 13:36 UTC.
4. **Approve the cutover**: `scripts\scalable.ps1 -Live cutover-check`, then `scripts\scalable.ps1 -Live cutover`
   (`LIVE_DOCKER.md` section 4). Until then XAMPP stays your official CMS.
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
