# Remaining tasks (2026-12-04)

Read this file first. Your daily application (http://localhost) and the scalable version (http://localhost:8080) both work on
this computer. **Nothing is public, and it is not ready for public use** until section 2 is done.

## 1. Your tasks now

1. **Restart the daily application once** so its email worker gets a fix: double-click `restart-cms.bat`. Before the fix,
   email stopped after a MySQL restart until the application was restarted.
2. **Copy a backup to an external disk.** Every backup is on this disk. Folder: `%LOCALAPPDATA%\ConferenceCMS\backups`.
3. **Delete the old copy** `OneDrive\Desktop\conference project`. It was checked: it holds nothing the new copy
   (`C:\Users\ADMIN\Projects\conference-project`) lacks. Open Claude Code in the new folder from now on.
4. **Look at onedrive.com.** If that folder was ever uploaded, replace the Brevo key and the database passwords
   (`SECURITY_AUDIT.md` section 3), and empty the OneDrive recycle bin.
5. **If your old public site uses a free Aiven MySQL database, sign in at Aiven and export it.** Aiven no longer offers that
   plan to new databases and does not say what happens to existing ones.

6. **Optional: finish the repeat of the browser tests.** It stopped at 10 of 118 because memory ran low. Close some programs,
   then in Git Bash: `bash scripts/test-lab/lab.sh e2e-docker`. It continues where it stopped.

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
- The architecture diagrams are Mermaid text. Picture files were not created.

## 4. Known limits

- PDF certificates and badges use fonts without Nepali (Devanagari) letters, so such names will not print correctly.
- The members list and audience report load everybody at once: 2 MB for 8,000 people.
- Registering with an address that already has an account reveals that it exists (accepted trade-off).
