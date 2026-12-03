# Remaining tasks (updated 2026-12-03, after final verification)

Read this file first. The application works on this computer with the real database and Brevo email.
**It is not ready for public use yet** (section 3).

## 1. Your tasks, most important first

### 1.1 Move the project out of OneDrive (about 10 minutes)
OneDrive is signed in and starts when you sign in to Windows. Windows marks the project files, including `.env` with the
Brevo key and database passwords, as waiting to upload.

1. Quit OneDrive if its icon is near the clock.
2. Run:
   ```powershell
   cd "C:\Users\ADMIN\OneDrive\Desktop\conference project"
   powershell -ExecutionPolicy Bypass -File scripts\move-out-of-onedrive.ps1 -CheckOnly
   powershell -ExecutionPolicy Bypass -File scripts\move-out-of-onedrive.ps1
   ```
3. Check http://localhost, then delete the old folder and empty the OneDrive recycle bin.
4. Look at onedrive.com. If the folder was ever uploaded, replace the Brevo key and database passwords
   (`SECURITY_AUDIT.md` section 3).

The check mode was run and passed. The move itself was not run.

### 1.2 Stop other devices on your network reaching MySQL and XAMPP
MySQL (3306, 33060) and Apache (80, 443) listen on every network interface, firewall rules allow them, and your network is
marked Public. The CMS itself accepts only this computer, but MySQL and `C:\xampp\htdocs` over HTTPS do not.
In PowerShell **as administrator**:
```powershell
Disable-NetFirewallRule -DisplayName 'Port 3306','Port 33060','mysqld','Apache HTTP Server','httpd.exe'
```
The CMS keeps working. Other devices can then no longer open your XAMPP sites; undo with `Enable-NetFirewallRule` and the
same names.

### 1.3 Backups
A backup was made and restored successfully. Repeat regularly, and copy backups to another disk:
```powershell
powershell -ExecutionPolicy Bypass -File backend-php\scripts\local-db\backup.ps1
```
They are in `%LOCALAPPDATA%\ConferenceCMS\backups`, readable only by your account, SYSTEM and Administrators.

## 2. Unfinished verification

The computer ran low on memory and the long test runs were stopped. They were not restarted.

| Check | Result |
|---|---|
| Browser tests (118) | 115 passed in the last run. 3 usability checks (convenor, manager, super admin) did not pass; two ended in crashes or never ran, and the convenor one failed a page check. All 3 passed in the previous full run |
| API comparison, Node and PHP (88 scenarios) | 39 run: **25 identical (461 steps)**, 14 incomplete, 49 not run. One real difference was found (upload size, fixed). The other 13 mostly lack one-off test data from November |
| Emails created by the browser tests | Not inspected. All 26 email types were checked separately the same day |
| Slow database queries under load | Not measured. Live pages answer in about 45 ms with little data |

To finish these, close some programs (browsers used most of the memory) and ask for the tests to be run again.

## 3. Before public use

| Need | Why |
|---|---|
| A server with PHP-FPM (Docker image in `backend-php/`, never built here) | The local PHP server handles one request at a time |
| A domain with HTTPS | Sign-in cookies and email links require it; links now point to `localhost` |
| Your own sender domain verified in Brevo (SPF, DKIM, DMARC) | A gmail.com sender may be replaced or land in spam |
| A new production database and durable file storage | Never copy a test database |
| `EMAIL_ALLOWED_RECIPIENTS` emptied on that server only | Here, only approved addresses receive email |
| Automatic off-site backups, monitoring, a load test and a rollback drill | None has been done |

Steps: `DEPLOYMENT_GUIDE.md`. `vercel.json` and `render.yaml` still point to the old Node service.

## 4. Useful commands

| Purpose | Command |
|---|---|
| Is everything running? | `status-cms.bat` |
| Is email healthy? | in `backend-php`: `php artisan emails:check --provider` |
| Stop automatic email | `backend-php\scripts\local-db\configure-email.ps1 -DisableWorker` |
| Lost administrator password | in `backend-php`: `php artisan cms:reset-admin-password --database=conference_cms_local` |

Email only reaches addresses in `EMAIL_ALLOWED_RECIPIENTS` (`backend-php\.env`). Add an address **before** the system needs
to write to it: a blocked message is not retried.

## 5. Optional clean-up

`demo-video/work/` (200 MB), the qpdf zip (27 MB), `backend-php/.env.before-origin-fix`, and later `server/`. The old `.env`
copies in `.local-run/backup/` contain passwords; delete them once you no longer need to roll back.
