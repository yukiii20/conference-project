# Incident response and maintenance (operational CMS, 2026-12-11)

For the live Docker copy on this computer (http://localhost:8080). Every command below exists and was used in this
project; `.bat` files are double-clicked in the project folder (`C:\Users\ADMIN\Projects\conference-project`);
PowerShell lines are run from that folder. On the future server the same steps use `deploy/production/cms.sh`
(PUBLIC_DEPLOYMENT_PLAN.md).

**Ground rules:** look before acting (`status-live.bat`, `logs-live.bat`); take a backup before any change to data
(`backup-live.bat`); never delete Docker volumes, never `docker compose down -v`, never run tests or fixtures against
the live copy, never restart Windows or MySQL "to see if it helps" during a conference without a reason from the logs.
**Stop and get help** when: a restore of live data seems necessary; data looks wrong or missing; you suspect access by
someone else; the same failure returns after one restart.

## Everyday commands

| Task | Command |
|---|---|
| Start / stop / restart the live CMS | `start-live.bat` · `stop-live.bat` · `restart-live.bat` |
| Health, containers, memory, last backup | `status-live.bat` |
| Email: Brevo connection, IP authorisation, queue, worker heartbeat (sends nothing) | `email-live.bat` |
| Queue and heartbeat only | `powershell -File scripts\scalable.ps1 -Live queue` |
| Backup now (with restore check) | `backup-live.bat` |
| Logs (all services, last 200 lines each, with times) | `logs-live.bat`; one service: `powershell -File scripts\scalable.ps1 -Live logs -Service worker` (app, worker, scheduler, gateway, mysql, redis, storage) |
| Test copy (synthetic) | `start-scalable.bat` · `stop-scalable.bat` (http://localhost:8090, mail http://localhost:8026) |
| Monitoring (≈ 1 GB memory) | desktop "Open Grafana" (`scripts\open-grafana.ps1`); stop it with `restart-live.bat` |
| Release new code / undo | `powershell -File scripts\scalable.ps1 -Live update` · `powershell -File scripts\scalable.ps1 -Live rollback` |
| Restore a backup (replaces live data; asks first) | `powershell -File scripts\scalable.ps1 -Live restore -Backup <folder>` — **last resort, see §16** |
| Logs of the automatic tasks | `%LOCALAPPDATA%\ConferenceCMS\live\autostart.log`, `backup-task.log`, `backups\LAST-RESULT.txt` |

Docker CLI (when needed): `"C:\Program Files\Docker\Docker\resources\bin\docker.exe" ps --filter name=cms-live`.

## Scenarios

### 1. Website does not open (http://localhost:8080)
- **Check:** `status-live.bat` (are 8 containers up? does `/api/health` answer?). Docker Desktop running (whale icon)?
- **Likely:** Docker Desktop not started (after a reboot the auto-start task starts it, up to 3 tries, 2 min apart);
  gateway restarting; computer just woke up.
- **Fix:** `start-live.bat` (it waits for Docker). If it reports a container unhealthy: `logs-live.bat`, read the last
  lines of that service, then `restart-live.bat` once.
- **Verify:** `status-live.bat` shows health ok; sign in.

### 2. Docker Desktop does not start
- **Check:** Docker Desktop window message; `wsl --status` in PowerShell; free disk space on C:.
- **Likely:** WSL not ready after a Windows update; disk full; Docker Desktop update pending.
- **Fix:** quit and start Docker Desktop; if WSL is the problem, `wsl --shutdown` then start Docker Desktop again.
  Data is in Docker volumes and is not affected. **Stop** if Docker offers to "reset to factory defaults" — that
  deletes the volumes (all data); restore from a backup is then needed (§16).
- **Verify:** `start-live.bat`, `status-live.bat`.

### 3. Gateway (nginx) unavailable, application healthy
- **Check:** `scalable.ps1 -Live logs -Service gateway`. "app could not be resolved" right after a reboot is normal for
  a few seconds (the copies start later).
- **Fix:** `restart-live.bat`. After a release that changed the gateway: `scalable.ps1 -Live rollback`.

### 4. Application errors (HTTP 500) or one copy failing
- **Check:** `-Live logs -Service app`; `status-live.bat` (both app copies healthy?).
- **Likely:** a database or storage problem (see 5, 13) or a new release.
- **Fix:** if it began with a release: `scalable.ps1 -Live rollback` (data unchanged). Otherwise `restart-live.bat` once.
- **Verify:** health ok; the action that failed now works.

### 5. MySQL unavailable / "database" not ok in health
- **Check:** `-Live logs -Service mysql`; `status-live.bat`.
- **Likely:** MySQL still starting (up to ~30 s after start), disk full, memory pressure (Windows low on RAM).
- **Fix:** wait one minute; free memory (close the test copy: `stop-scalable.bat`; close Grafana); `restart-live.bat`.
  **Stop** if the log mentions corruption ("InnoDB: … corrupt", "crash recovery failed"): do not restart repeatedly;
  take a copy of the logs and follow §16.

### 6. Redis unavailable
- **Effect:** sign-in limits cannot be counted; the app reports errors on sign-in.
- **Fix:** `restart-live.bat`. Redis holds only counters that expire; nothing is lost.

### 7. Slow application / high CPU
- **Check:** `status-live.bat` (CPU and memory per container); Task Manager (other programs); test copy or load tests
  running at the same time?
- **Fix:** stop the test copy and any test (`stop-scalable.bat`, `bash scripts/test-lab/lab.sh down`); close
  Grafana. Measured capacity: hundreds of requests per second; slowness on this computer is almost always memory
  pressure from other programs.

### 8. High memory use / out of memory
- **Check:** Task Manager → Memory; `status-live.bat` (each container has a limit; a container at its limit is
  restarted by Docker).
- **Fix:** close other heavy programs; stop the test copy; `restart-live.bat` if a container keeps restarting.

### 9. Disk space running out
- **Check:** File Explorer → C:; backups folder size (`%LOCALAPPDATA%\ConferenceCMS\live\backups`, 14 kept).
- **Fix:** safe to remove: Docker build cache (`docker builder prune` — images and volumes are kept), old images not
  tagged `local`/`previous`/`pre-final-*`, `demo-video\work`. **Never** remove Docker volumes or backup folders with
  `KEEP.txt`.

### 10. Email not delivered
- **Check:** `email-live.bat` (provider reachable, IP authorised, worker heartbeat, queue, failed count); the conference's
  Email log page (status Accepted / Delivered / Bounced / Failed and the error text).
- **Likely:** Brevo refused this computer's IP (§11); daily limit (300) reached (the rest waits until the next UTC day,
  by design); recipient address wrong (bounced); worker stopped (§12).
- **Fix:** follow EMAIL_TROUBLESHOOTING.md for the specific message. Do not resend in bulk; failed messages can be
  retried individually from the Email log. **Never** release held messages (#51) without the owner's decision.

### 11. Brevo "IP not authorised"
- **Cause:** the internet provider changed this computer's public IPv4 address.
- **Fix:** `email-live.bat` shows the current address; add it in Brevo → Security → Authorised IPs (keep the protection
  on). Queued emails are sent automatically afterwards. (On the server this cannot happen: its IP is fixed.)

### 12. Worker stopped / queue stuck
- **Check:** `scalable.ps1 -Live queue`: heartbeat age (normal: < 1 min), "stuck", "failed in 24 h".
- **Note:** after a reboot the worker may log "startup recovery failed" because it starts before MySQL; it recovers by
  itself within a minute (seen 2026-12-11).
- **Fix:** `restart-live.bat` if the heartbeat is older than 5 minutes. A message is never sent twice: the worker
  claims each message before sending and records the provider's id.

### 13. Scheduler not running (reminders, cleanup)
- **Check:** `-Live logs -Service scheduler` (a line per scheduled run). **Fix:** `restart-live.bat`.

### 14. Backup failed
- **Check:** `status-live.bat` "Last backup: … FAILED <reason>"; end of `backup-task.log`.
- **Likely:** Docker not running at 13:00; computer off (a missed run runs at the next sign-in); disk full.
- **Fix:** `backup-live.bat` now and confirm "OK". Incomplete folders (no `SHA256SUMS.txt`) are ignored by retention
  and can be deleted. Until the task is re-registered with the fixed launcher (approval), a catch-up run right after
  sign-in can be killed by Windows: run `backup-live.bat` by hand after a day the computer was off.

### 15. Lost or unreadable uploaded documents
- **Check:** health shows `storage: s3`; `-Live logs -Service storage`; does the file open for its owner?
- **Fix:** files live in the `cms-live_storage-data` volume and in every backup (`files.tar.gz`, checked file by file).
  Recovering single files from a backup is a manual step: **stop and get help** rather than restoring everything.

### 16. Data is wrong or missing (accidental deletion, bad bulk action, corruption)
1. **Stop further damage:** ask organisers to pause; consider `stop-live.bat` if writes continue.
2. `backup-live.bat` (keep the current state too, even if wrong).
3. Decide with the owner: (a) correct by hand in the application; (b) once the binary log is on (approval):
   point-in-time recovery into a **separate** MySQL first (DATABASE_MAINTENANCE_GUIDE.md "Hardening and PITR";
   rehearsed by `scripts/test-lab/pitr-drill.sh`), then copy back only what is needed; (c) last resort: restore the
   last good backup with `scalable.ps1 -Live restore -Backup <folder>` — everything after that backup is lost.
4. Verify with the organisers; record what happened.

### 17. Suspected unauthorised access
- **Check:** Super Admin → Users (unknown admins? recently changed roles?); conference Activity log; gateway log for
  many 401/403 (`-Live logs -Service gateway`).
- **Act:** suspend the affected account (Super Admin → Users); remove unexpected admin rights; ask affected users to
  reset passwords. Keep evidence (copy the logs; `backup-live.bat`). **Stop and get help** before deleting anything.
  The live copy is reachable only from this computer, so remote access would mean this computer is compromised:
  disconnect it from the network and change the Windows password.

### 18. Compromised credentials
| Credential | Rotate how |
|---|---|
| A user's password | user resets it ("Forgot password"); admin can suspend the account first |
| Brevo API key | Brevo → SMTP & API → create a new key, delete the old; put the new key into `live.env` (`configure-email` / `email-live.bat` guidance), `restart-live.bat` |
| Database / Redis / storage passwords, session secret | in `live.env`; changing them needs a coordinated change inside MySQL too — **stop and get help** (a wrong change stops the CMS; the session secret change signs everyone out) |
| GitHub account | change password, revoke tokens, check repository collaborators |

## Recovery objectives (realistic, current system)

| Situation | Data lost (RPO) | Time to recover (RTO) |
|---|---|---|
| Container or app failure | none | minutes (`restart-live.bat` / `-Live rollback`) |
| Accidental change, binlog **off** (today) | since the last backup (≤ 24 h) | ~1 h (restore + checks) |
| Accidental change, binlog on | seconds (to just before the mistake) | ~1–2 h (rehearsed steps) |
| Disk or computer failure | since the last backup **that was copied off this computer** — today none exists off-site, so potentially everything | a day (new computer, Docker, restore) |
