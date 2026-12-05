# Remaining tasks (2026-12-05, after preparing the live Docker copy)

Read this file first. Your daily application (http://localhost) and the scalable version (http://localhost:8080) both work on
this computer. **Nothing is public, and it is not ready for public use** until section 2 is done.

## 1. Your tasks now

1. **Email is being refused by Brevo, also in XAMPP.** In Brevo, *Security > Authorised IPs*: add your current IPv4 address,
   or switch the restriction off (`LIVE_DOCKER.md` section 6). Check with
   `powershell -ExecutionPolicy Bypass -File scripts\scalable.ps1 -Live email-check` (sends nothing).
2. **Sign in to the live Docker copy** at http://localhost:8080/super-admin/login with your usual Super Admin email and
   password, and look around. Do no real work there yet.
3. **Decide about the cutover.** When you approve, run `scripts\scalable.ps1 -Live cutover` (`LIVE_DOCKER.md` section 4).
   Until then XAMPP stays your CMS.
4. **Copy a backup to an external disk.** Every backup is on this disk: `%LOCALAPPDATA%\ConferenceCMS\backups` (XAMPP) and
   `%LOCALAPPDATA%\ConferenceCMS\live\backups` (Docker).
5. **Delete the old copy** `OneDrive\Desktop\conference project`. It holds nothing the new copy lacks.
6. **Look at onedrive.com.** If that folder was ever uploaded, replace the Brevo key and the database passwords
   (`SECURITY_AUDIT.md` section 3), and empty the OneDrive recycle bin.
7. **If your old public site uses a free Aiven MySQL database, sign in at Aiven and export it.**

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
