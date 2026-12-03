# Remaining tasks (updated 2026-12-03, after the Brevo work)

This is the one file to read first. It replaces the lost final message of the previous session.
Detail lives in the reports listed at the end.

**Where things stand:** the application runs on the clean working database `conference_cms_local` with a Super Admin.
Email is ready for Brevo but **still off**: the Brevo key is not stored anywhere in this project, so only you can enter it.

## 1. Current status

| Area | Status |
|---|---|
| Application and XAMPP startup | Running; starts with Apache |
| Database | `conference_cms_local`, pinned. No synthetic email in it |
| Super Admin | Created |
| Scheduler | Running |
| Real email | **Off.** Brevo tested locally only; no real email has been sent |
| Synthetic emails in `conference_cms_php_test` | Untouched, and now blocked from sending by an extra guard |

## 2. Your tasks: turn on Brevo email

1. **Copy the old key:** Render → the backend service → Environment → `BREVO_API_KEY`. If it is gone, generate a new key
   in the same Brevo account (Settings → SMTP & API → API Keys). Look at `MAIL_FROM` there too.
2. **Enter it** at the hidden prompt. Never paste it into a chat.
   ```powershell
   cd "C:\Users\ADMIN\OneDrive\Desktop\conference project\backend-php"
   powershell -ExecutionPolicy Bypass -File scripts\local-db\configure-email.ps1
   ```
3. **Send one test email** to the address you approved:
   ```powershell
   php artisan emails:test --database=conference_cms_local --to=<approved address>
   ```
4. **After it arrives, turn on automatic sending:**
   ```powershell
   powershell -ExecutionPolicy Bypass -File scripts\local-db\configure-email.ps1 -EnableWorker
   ```

Problems? Run `php artisan emails:check --provider` and see `EMAIL_SYSTEM_SETUP.md` section 8.3.

## 3. Your task: backups

No backup of the working database exists yet. Make one and prove it restores (asks for the MySQL root password):

```powershell
powershell -ExecutionPolicy Bypass -File scripts\local-db\backup.ps1
powershell -ExecutionPolicy Bypass -File scripts\local-db\restore-test.ps1
```

## 4. Credentials you need (never share them in a conversation)

| What | Where you type it |
|---|---|
| Brevo API key | Only at the hidden prompt of `configure-email.ps1` |
| MySQL `root` password | Only at MySQL's own prompt (restore test) |

The database passwords for the application are generated automatically.

## 5. Decisions for you (not urgent)

- **OneDrive.** The project is inside your OneDrive folder. If OneDrive syncs it, the `.env` passwords, uploads
  and backups are copied to the cloud too. Consider excluding the folder from sync, or sending backups elsewhere
  with `backup.ps1 -Destination <folder>`.
- **Production:** hosting, HTTPS domain, durable file storage, and when to replace the Node service
  (`DEPLOYMENT_GUIDE.md`).
- **Optional clean-up:** `backend-php/.env.before-origin-fix`, the qpdf zip, `demo-video/work/`, and later `server/`
  (`FINAL_CLEANUP_REPORT.md`).

## 6. What the database session found and fixed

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

## 7. Email work (2026-12-03)

| Problem found | Result |
|---|---|
| PHP could not verify Brevo's HTTPS certificate, so every send would have failed | Fixed; verification stays on |
| A timeout after sending was retried, which could send an email twice | Fixed |
| Stopping Apache killed the worker mid-send, which could send an email twice | Fixed: it finishes the current message |
| The worker could exceed Brevo's daily limit, and "no credits" lost the email for good | Fixed |
| Nothing tied real sending to the working database | Fixed |
| Due dates were sent as raw UTC timestamps; announcements lost their line breaks | Fixed |

**Tests:** PHP 86/86, database integration 63/63 (on a temporary MySQL server, since deleted), local delivery of all
26 emails. Frontend unchanged since 144/144 earlier the same day.

**Not run:** real Brevo delivery, Node-vs-PHP contract suite, Playwright browser suite, Docker build, load test,
production deployment, and an actual Apache stop with the worker running (its stop function was tested directly).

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
