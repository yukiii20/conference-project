# Remaining tasks (checked 2026-12-03)

This is the one file to read first. It replaces the lost final message of the previous session.
Detail lives in the reports listed at the end.

**Where things stand:** the application runs, but still on the synthetic test database. Moving it to a
clean, real database takes three commands that only you can run (section 2). After that, real email
needs a provider account (section 3).

## 1. Current status

| Area | Status on 2026-12-03 |
|---|---|
| Application | Running at http://localhost (Apache → React → PHP API → MySQL) |
| XAMPP automatic startup | **Works.** Today Apache started and the CMS came up by itself; every startup check passed |
| Database in use | `conference_cms_php_test` (synthetic test data) |
| Clean database `conference_cms_local` | **Not set up.** `.env.local-db` and the database pin do not exist |
| Super Admin for real use | **Not created** |
| Real email | **Not configured.** `EMAIL_MODE=console`, worker off. The 1,201 synthetic queued emails are untouched |
| Scheduled jobs (reminders, announcements) | Off. They start by themselves after the database switch |
| Security fixes | All planned fixes are done, with regression tests. Accepted and residual risks: `SECURITY_AUDIT.md` |
| Git | Branch `php-backend`. The remote copy of this branch is 136 commits behind; nothing was pushed |

## 2. Your tasks: move to the real database (about 5 minutes)

Open a normal PowerShell window (not as administrator) and run these one at a time. Stop if one reports
an error.

```powershell
cd "C:\Users\ADMIN\OneDrive\Desktop\conference project\backend-php"
```

**Step 1: create the database.** Type the `root` password of the **MySQL80** service when MySQL asks.
Nothing appears while you type.

```powershell
powershell -ExecutionPolicy Bypass -File scripts\local-db\provision.ps1
```

Expected: `All checks passed.`, then `Done. conference_cms_local is ready`.

**Step 2: create your Super Admin.** You are asked for your email, full name and a new password: 12+
characters with upper case, lower case, a number and a symbol, and not containing the part of your email
before the `@`. Use a real email address you can read.

```powershell
powershell -ExecutionPolicy Bypass -File scripts\local-db\create-super-admin.ps1
```

**Step 3: switch the application over.** It restarts the CMS for you.

```powershell
powershell -ExecutionPolicy Bypass -File scripts\local-db\switch-database.ps1
```

**Step 4: check it.**

```powershell
..\status-cms.bat
```

- `Database name` should say `PINNED` and the scheduler should be `RUNNING`.
- Sign in at http://localhost/super-admin/login and create your first conference.
- Accounts and conferences from the test database will not be there. That is intended.

**Step 5: make a backup and prove it restores** (asks for the MySQL root password again).

```powershell
powershell -ExecutionPolicy Bypass -File scripts\local-db\backup.ps1
powershell -ExecutionPolicy Bypass -File scripts\local-db\restore-test.ps1
```

**To undo the switch** (no database is changed or deleted):

```powershell
powershell -ExecutionPolicy Bypass -File scripts\local-db\switch-database.ps1 -Rollback
```

## 3. Your tasks: real email (after section 2)

1. Choose a provider: Brevo, or any provider's SMTP service. Gmail works for small volumes with an app password.
2. Open `backend-php\.env` in Notepad and add these lines with your own values. **Do not paste them into a chat.**
   If a line with the same name exists, change it instead of adding a second one.

   ```
   EMAIL_MODE=smtp
   SMTP_HOST=<provider's server>
   SMTP_PORT=587
   SMTP_SECURE=false
   SMTP_REQUIRE_TLS=true
   SMTP_USER=<from provider>
   SMTP_PASS="<from provider>"
   MAIL_FROM="Conference CMS <address the provider has verified>"
   EMAIL_ALLOWED_RECIPIENTS=<only your own Super Admin email address>
   CMS_EMAIL_WORKER=on
   ```

   For Brevo's API: `EMAIL_MODE=brevo` and `BREVO_API_KEY=<key>` instead of the `SMTP_*` lines.
3. Run `restart-cms.bat`, then `status-cms.bat`. The email worker should be `RUNNING`.
4. Send the one test: open http://localhost/forgot-password, enter your Super Admin address, and check your
   inbox and spam folder.

On this computer only addresses in `EMAIL_ALLOWED_RECIPIENTS` can receive mail. Mailing everyone requires a
production deployment.

## 4. Credentials you need (never share them in a conversation)

| What | Where you type it |
|---|---|
| MySQL `root` password | Only at MySQL's own prompt (steps 1 and 5) |
| New Super Admin password | Only at the hidden prompt (step 2) |
| Email provider login or API key | Only in `backend-php\.env` |

The database passwords for the application are generated automatically.

## 5. Decisions for you (not urgent)

- **Save this session's changes in Git.** They are not committed yet:
  ```powershell
  cd "C:\Users\ADMIN\OneDrive\Desktop\conference project"
  git add REMAINING_TASKS.md backend-php/composer.lock backend-php/scripts/local-db
  git commit -m "Fix working-database setup scripts; patch Laravel CVE-2026-142612; add REMAINING_TASKS"
  ```
- **OneDrive.** The project is inside your OneDrive folder. If OneDrive syncs it, the `.env` passwords, uploads
  and backups are copied to the cloud too. Consider excluding the folder from sync, or sending backups elsewhere
  with `backup.ps1 -Destination <folder>`.
- **Production:** hosting, HTTPS domain, durable file storage, and when to replace the Node service
  (`DEPLOYMENT_GUIDE.md`).
- **Optional clean-up:** `backend-php/.env.before-origin-fix`, the qpdf zip, `demo-video/work/`, and later `server/`
  (`FINAL_CLEANUP_REPORT.md`).

## 6. What this session found and fixed

| Problem | Result |
|---|---|
| `provision.ps1` and `switch-database.ps1` treated success as failure, so **the steps you were given before could not have worked** | Fixed |
| `provision.ps1` called its final check with a wrong option | Fixed |
| The final check could not see the database triggers, so it always failed | Fixed (reads them with the backup account) |
| New high-severity Laravel advisory, CVE-2026-142612 (crafted JSON can overload the API) | Patched: 12.73.0 → 12.75.0 |

The setup sequence was then rehearsed on a temporary, separate MySQL server, since deleted: provision, switch,
backup, restore test and rollback all succeeded. The API also worked on that database with its restricted
account (admin sign-in, create and publish a conference). **Not rehearsed:** the password prompts (MySQL's and
the Super Admin's), because they need a person typing, and the automatic CMS restart after the switch.

## 7. Test results (2026-12-03)

| Check | Result |
|---|---|
| PHP unit/feature tests | 71/71 (the 9 in `SmtpDeliveryTest` left out) |
| Database integration tests | 55/55 (the 8 email-worker checks left out) |
| Frontend tests | 144/144; lint, types and build clean |
| API routes | 368/368 present |
| Dependency audits | Composer 0, frontend npm 0. Node reference (`server/`) not re-checked; 2 moderate accepted earlier |

The left-out tests send synthetic email to a local catcher, and you asked for none to be dispatched. They passed
on 2026-12-02.

**Not run:** Node-vs-PHP contract suite and the Playwright browser suite (last run 2026-11-30), Docker build,
load test, real email delivery, production deployment.

## 8. Previously completed work

- Migration of the API from Node to PHP: all 368 routes.
- Security hardening: sign-in, tokens, origins, rate limits, private files, email safety guards, dependencies.
- Working-database tooling, command-line Super Admin creation, backups.
- XAMPP automatic startup, with scheduler and email worker support.
- Codebase clean-up, CI workflow, faster local API.

Known open items accepted earlier: `FINAL_PROJECT_REPORT.md` section 18.

**Reports:** `FINAL_PROJECT_REPORT.md` (overview), `DATABASE_SETUP.md`, `EMAIL_SYSTEM_SETUP.md`, `SECURITY_AUDIT.md`,
`TESTING_REPORT.md`, `DEPLOYMENT_GUIDE.md`, `XAMPP_AUTOMATIC_STARTUP.md`, `HARDENING_PROGRESS.md`,
`FINAL_CODEBASE_AUDIT.md`, `FINAL_CLEANUP_REPORT.md`.
