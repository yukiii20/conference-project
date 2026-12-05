# Live Docker copy: your CMS on Docker

Status 2026-12-05: **ready for your check and your approval. Not switched over.** XAMPP (http://localhost) is still your CMS.
The live Docker copy (http://localhost:8080) holds an identical copy of your real data taken on 2026-12-05 and sends no email.

## 1. What is where

| | XAMPP (today) | Live Docker copy | Test Docker copy |
|---|---|---|---|
| Address | http://localhost | http://localhost:8080 | http://localhost:8090 |
| Data | `conference_cms_local` (MySQL80) | copy in its own MySQL container | synthetic only |
| Files | `backend-php\storage-local` | its own S3 storage | its own |
| Email | Brevo, approved address only | **off** until the cutover | caught at http://localhost:8026 |
| Monitoring | none | http://localhost:3000 (optional) | http://localhost:3001 (optional) |
| Start / stop | starts with XAMPP Apache | `start-live.bat` / `stop-live.bat` | `start-scalable.bat` / `stop-scalable.bat` |
| Settings and passwords | `backend-php\.env` | `%LOCALAPPDATA%\ConferenceCMS\live\live.env` (only you can open it) | `...\scalable\scalable.env` |

The live and test copies share nothing: separate databases, files, Redis, networks, ports and passwords. The test tools
refuse to run against anything that lacks the synthetic test conference, so they cannot reach the live copy.

The live copy starts by itself one minute after you sign in to Windows (`scripts\install-live-autostart.ps1`; remove with
`-Remove`). It opens Docker Desktop if needed.

## 2. What was checked on 2026-12-05

| Check | Result |
|---|---|
| Fresh backup of `conference_cms_local` (read-only account) | made and checksum-verified |
| Copy identical to the backup (every table, row, trigger and account) | yes: same checksum, 71 tables, 14 triggers |
| Your Super Admin | present with both administrator roles; its stored password is the same, so your password is unchanged |
| Roles and permissions | 51 role permissions, 30 email templates, as in XAMPP |
| Uploaded files | none exist yet; the copy step is built and checks each file |
| Database account | cannot change tables; can only add to the audit log (70 table rights, as in XAMPP) |
| Public pages, sign-in pages, 404 page | load in a real browser without errors |
| Writes from another website | refused (403) |
| Two copies, Redis, nginx, worker, scheduler | running; worker idle because email is off |
| Prometheus and Grafana | all sources up; Grafana reads the live database |
| Brevo key | present, **but Brevo refuses it from this computer's address** (section 6) |
| Going back to XAMPP after a cutover | rehearsed: a live backup restored into a separate MySQL came out identical |

**Not checked by me: signing in with your Super Admin.** I do not know your password and did not change it. Please sign in at
http://localhost:8080/super-admin/login with your usual email and password. Anything you change in the live copy before the
cutover is overwritten by the cutover, because it copies the XAMPP data again.

## 3. Using it before the cutover

Look around, sign in, check your data. Do not do real work there yet: XAMPP is still where your data lives. To refresh the
copy with the latest XAMPP data: `powershell -ExecutionPolicy Bypass -File scripts\scalable.ps1 -Live migrate`.

## 4. The cutover (only when you decide)

1. Fix the Brevo address check (section 6).
2. Run `powershell -ExecutionPolicy Bypass -File scripts\scalable.ps1 -Live cutover` and type `CUTOVER`. It:
   - pauses the XAMPP monitor and stops the XAMPP application (its database and files are not changed);
   - backs up `conference_cms_local` again, copies it into the live copy and proves the copy is identical;
   - switches email on (Brevo, the same approved recipient as now). Only email created after this moment is sent: nothing
     copied from XAMPP is sent again;
   - starts everything and checks the Brevo connection.
3. Sign in at http://localhost:8080. Your CMS is now the Docker copy.

## 5. Going back

- **Before the cutover:** `stop-live.bat`. XAMPP was never changed.
- **After the cutover:** `powershell -ExecutionPolicy Bypass -File scripts\restore-xampp-from-live.ps1` and type `RESTORE`. It
  backs up the XAMPP database first, switches the live copy's email off, backs it up, replaces `conference_cms_local` with
  it (MySQL asks for its root password), checks the result and starts XAMPP again. The restore step itself was rehearsed on a
  separate MySQL server, not on your real database.

## 6. Email: the Brevo address check

Brevo only accepts requests from addresses you listed in your Brevo account. On 2026-12-05 it refused both:
- **XAMPP, today:** this computer's IPv6 address. Windows changes it from time to time, so this can break again.
- **Docker:** this computer's IPv4 address, which your internet provider gave you.

**This means email from your current XAMPP CMS is also being refused right now.** In Brevo, open *Security > Authorised IPs*
and either add your current IPv4 address (Brevo's message names it) or switch the IP restriction off. Then check without
sending anything: `powershell -ExecutionPolicy Bypass -File scripts\scalable.ps1 -Live email-check` (the cutover does the
same check at the end). For XAMPP: `php artisan emails:check --provider` in `backend-php`.

## 7. Backups and everyday commands

| | |
|---|---|
| Status | `status-live.bat` |
| Backup (database, files, checksums; last 7 kept) | `powershell -ExecutionPolicy Bypass -File scripts\scalable.ps1 -Live backup` |
| Monitoring | `start-live.bat -Monitoring`, then http://localhost:3000 (password: `GRAFANA_PASSWORD` in `live.env`) |
| Update after a code change | `scripts\scalable.ps1 -Live update`; undo with `-Live rollback` |

Backups are in `%LOCALAPPDATA%\ConferenceCMS\live\backups`, on the same disk. Copy them to an external disk.

Both XAMPP and the Docker copies are on `localhost`. Browsers share sign-in cookies between them, so signing in to one can
sign you out of another. That is harmless.
