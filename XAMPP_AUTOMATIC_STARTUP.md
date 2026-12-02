# XAMPP automatic startup (local Windows machine)

Click **Start** next to **Apache** in the XAMPP Control Panel, wait ~20 seconds, open **http://localhost**.
The Laravel API, the React frontend and (if needed) MySQL 8 start by themselves; clicking **Stop**
for Apache stops the CMS again. No VS Code, terminal or script is needed for normal use.

> Do not click Start for **MySQL** in the XAMPP Control Panel: the CMS uses the separate MySQL 8
> service `MySQL80` on port 3306, and XAMPP's MariaDB would conflict with it.

## 1. Architecture

```
Browser ──► XAMPP Apache :80 (vhost cms.localhost, default for http://localhost; Require local)
              │  ProxyPass / → 127.0.0.1:5276   (retry=0; 503 → /cms-starting.html)
              ▼
           Vite (React)  127.0.0.1:5276   VITE_API_PROXY_TARGET=http://127.0.0.1:4237
              │  /api, /files
              ▼
           PHP 8.3 built-in server running Laravel (backend-php)  127.0.0.1:4237
              │
              ▼
           MySQL 8 Windows service MySQL80  :3306   (database from backend-php\.env)
```

Apache cannot launch programs when it starts, so a small **monitor** follows it instead:

| Piece | What it is |
|---|---|
| `ConferenceCMS-XamppMonitor` (scheduled task) | Starts at your Windows sign-in (+15 s), hidden, **normal user rights**, no stored password. Runs `wscript.exe scripts\launch-hidden.vbs` → `scripts\cms-monitor.ps1`. One instance; no time limit; restarted up to 3× if it fails. |
| `scripts\cms-monitor.ps1` | Every 3 s checks whether XAMPP's `httpd.exe` listens on port 80 (a cheap process check first). Starts, supervises and stops the CMS as described below. Single instance (lock file). |
| `ConferenceCMS-StartMySQL` (scheduled task) | **Elevated, on demand only, no trigger.** Its only action is `C:\Windows\System32\sc.exe start MySQL80`. A normal user may not start that service, so the monitor runs this task if MySQL80 is ever stopped. S4U logon (no window, no stored password). |
| `scripts\cms-common.ps1` | Single source of configuration (ports, origins, service name, paths) and shared functions. |

The servers are created through WMI (`Win32_Process.Create`) as hidden processes that inherit
nothing from the caller, bound to `127.0.0.1` only. Their environment overrides `backend-php\.env`
for these processes (Laravel never overwrites an already-set variable):

| Variable | Value |
|---|---|
| `NODE_ENV` / `APP_ENV` | `development` / `local` (never `test`; `CMS_TEST_SERVER` is removed) |
| `PORT` | `4237` |
| `CLIENT_ORIGIN`, `APP_URL` | `http://localhost` (canonical; used in links) |
| `CLIENT_ORIGINS` | `http://cms.localhost,http://127.0.0.1:5276` (exact, no wildcards) |
| `EMAIL_WORKER_ENABLED` | `false` (`EMAIL_WORKER_NOT_BEFORE` removed). Queued email is never sent. |
| `VITE_API_PROXY_TARGET` | `http://127.0.0.1:4237` (Vite's default would be the Node backend on 4000) |

`backend-php\.env` contains the same `CLIENT_ORIGIN`, `CLIENT_ORIGINS`, `APP_URL` and `PORT`, so a
manual start behaves identically; `start-cms` warns if they ever drift apart.

## 2. Startup sequence (Apache started)

1. Monitor sees `httpd.exe` on port 80 (within ~3 s) and clears any "keep stopped" hold.
2. It runs `scripts\start-cms.ps1 -Caller monitor`, which takes the start/stop lock and:
   1. checks PHP ≥ 8.3 (WinGet PHP 8.3), Node (for Vite only), `vendor\`, `node_modules\`, `backend-php\.env`
      (refuses the reserved databases `conference_cms` / `conference_cms_test`);
   2. **MySQL**: refuses if XAMPP's own `mysqld.exe` runs or another program holds 3306; starts
      `MySQL80` if stopped (directly when elevated, otherwise via `ConferenceCMS-StartMySQL`);
      waits until it answers the MySQL protocol handshake on 3306 (no login, no credentials);
   3. starts the **Laravel API** (`php -S 127.0.0.1:4237 -t backend-php\public backend-php\public\index.php`)
      and **Vite** (`node node_modules\vite\bin\vite.js --host 127.0.0.1 --port 5276 --strictPort`)
      unless already running; never duplicates a server and never touches a port held by another program;
   4. health: `GET /api/health` must report `ok` and `database.ok` (real DB connectivity with the app's
      own credentials), Vite must serve the app, and Vite's `/api` proxy must reach PHP;
   5. origins: a `POST /api/health` (GET-only route, so it writes nothing and uses no rate limit)
      with each allowed `Origin` must pass the origin guard, and `http://evil.example` must get 403;
      the same is checked through Apache at http://localhost.
3. If the start fails, the monitor retries after 30 s, 60 s, 2, 5, 10 min (6 attempts), then waits
   for the next Apache start.

Until Vite answers (~5–20 s), Apache shows a small self-refreshing "Conference CMS is starting…" page.

## 3. While Apache runs (supervision)

Every 15 s the monitor checks the managed servers. A server that has exited, or does not answer three
checks in a row, is restarted — at most 5 times per 30 minutes per server, with 5 s … 2 min backoff;
after that it logs a failure and waits for the next Apache start or `start-cms.bat`. A stopped MySQL80
is started again (every 2 min at most). Servers started by hand (e.g. `php artisan serve`) and
unrelated programs are reported but never touched.

## 4. Shutdown sequence (Apache stopped)

When `httpd.exe` has been gone for 3 consecutive checks (~9 s; a quick Apache restart therefore does
not bounce the CMS), the monitor runs `stop-cms.ps1 -NoHold`. It stops a process only if its PID,
creation time **and** command line still match what was recorded at start (`.local-run\cms-state.json`),
together with its `cmd.exe` wrapper. MySQL, Apache and every other PHP/Node process are left alone.
Starting Apache again starts the CMS again.

## 5. Files

Repository (committed):

| File | Purpose |
|---|---|
| `start-cms.bat`, `stop-cms.bat`, `restart-cms.bat`, `status-cms.bat` | Double-click recovery tools (wrap `scripts\*.ps1`; set `CMS_NO_PAUSE=1` to skip the pause) |
| `scripts\cms-common.ps1` | Configuration and shared functions |
| `scripts\cms-monitor.ps1`, `scripts\launch-hidden.vbs` | The Apache-following monitor and its hidden launcher |
| `scripts\start-cms.ps1`, `stop-cms.ps1`, `restart-cms.ps1`, `status-cms.ps1` | Start / stop / restart / report |
| `scripts\install-xampp-autostart.ps1`, `uninstall-xampp-autostart.ps1` | Register / remove the two tasks |
| `start-php.ps1`, `stop-php.ps1` | Kept for compatibility; now delegate to `start-cms` / `stop-cms` (one start path only) |
| `deploy\xampp\cms-starting.html` | Source of Apache's "starting…" page |

System changes outside the repository (all made with approval, all reversible — see §9):

| Change | Backup |
|---|---|
| `C:\xampp\apache\conf\extra\httpd-vhosts.conf`: in the `cms.localhost` vhost, `ProxyPass /cms-starting.html !`, `ErrorDocument 503 /cms-starting.html`, and `retry=0` on `ProxyPass /` | `httpd-vhosts.conf.backup-20261201-102429` (same folder) |
| `C:\xampp\htdocs\cms-starting.html` (new file, copy of `deploy\xampp\cms-starting.html`) | — (delete to remove) |
| `backend-php\.env`: appended `CLIENT_ORIGINS=http://cms.localhost,http://127.0.0.1:5276` | `.local-run\backup\backend-php.env.<timestamp>.bak` (git-ignored) |
| Scheduled tasks `ConferenceCMS-XamppMonitor`, `ConferenceCMS-StartMySQL` | XML exports in `logs\cms\backup\` |

No Windows service was created or reconfigured; `MySQL80` keeps its own settings (automatic start).
XAMPP's bundled PHP 8.2 Apache module is unchanged (PHP 8.3 runs only as the separate CLI server).

## 6. Logs

All in `logs\cms\` (git-ignored; 30 newest of each kind kept):

| Log | Content |
|---|---|
| `monitor-*.log` | Apache transitions, starts, restarts, stops, heartbeat every 30 min |
| `start-*.log`, `stop-*.log`, `install-*.log` | Each run of those scripts |
| `php-*.log`, `vite-*.log` | Output of the Laravel and Vite servers |
| `errors.log` | Every WARN/FAIL line from all of the above (rotated at 1 MB) |

Logs and status output never contain passwords, tokens or `.env` values; command lines are redacted.

## 7. Manual recovery

| Need | Do |
|---|---|
| See what is wrong | `status-cms.bat` (Apache, MySQL, Laravel, React, API health, database, port conflicts, auto-start, URL, logs, last error) |
| Start the CMS (e.g. Apache runs but the CMS gave up) | `start-cms.bat` |
| Stop the CMS but keep Apache running | `stop-cms.bat` — stays stopped until `start-cms.bat` or the next Apache start |
| Restart the CMS | `restart-cms.bat` |
| Also stop a CMS server started by hand | `scripts\stop-cms.ps1 -IncludeUntracked` |
| Monitor not running (status says IDLE) | `Start-ScheduledTask ConferenceCMS-XamppMonitor`, or sign out and in |
| Check only, start nothing | `scripts\start-cms.ps1 -CheckOnly` |

## 8. Troubleshooting

| Symptom | Cause / fix |
|---|---|
| "Conference CMS is starting…" for more than a minute | `status-cms.bat`; read the newest `logs\cms\start-*.log` and `errors.log`. |
| Bare "Service Unavailable" instead of the "starting…" page | The vhost lacks the §5 lines or `C:\xampp\htdocs\cms-starting.html` is missing. Fix, run `C:\xampp\apache\bin\httpd.exe -t`, restart Apache. |
| Status: port 4237/5276 CONFLICT | Another program holds the port; it is never killed automatically. Close it. |
| Status: XAMPP MySQL RUNNING | Stop MySQL in the XAMPP Control Panel; the CMS uses `MySQL80`. |
| MySQL80 STOPPED and helper NOT SET | Start it in `services.msc`, or reinstall with the helper task. |
| Sign-in returns 403 "Cross-origin request blocked" | You opened an address that is not on the list. Use http://localhost, http://cms.localhost or http://127.0.0.1:5276. `start-cms` re-checks all three. |
| Sign-in returns 429 | Rate limit (file store) working as intended; wait for the window shown. Rate limits are never disabled. |
| CMS did not start after Windows sign-in | The monitor starts at sign-in + 15 s; Apache must also be started in XAMPP. Check Task Scheduler → `ConferenceCMS-XamppMonitor` → History / Last Run Result. |

## 9. Rollback and disabling automatic startup

**Turn automatic startup off** (stops the monitor and the managed servers, removes both tasks; one UAC
prompt for the elevated task):

```powershell
powershell -ExecutionPolicy Bypass -File scripts\uninstall-xampp-autostart.ps1
# -KeepRunning leaves the servers running
```

**Turn it back on:** `powershell -ExecutionPolicy Bypass -File scripts\install-xampp-autostart.ps1 -StartNow`
(add `-NoMySqlHelper` to skip the elevated task and its UAC prompt; `-Force` replaces existing tasks).

**Full rollback of system changes:**

1. Run the uninstall script above.
2. Restore the vhost: `Copy-Item C:\xampp\apache\conf\extra\httpd-vhosts.conf.backup-20261201-102429 C:\xampp\apache\conf\extra\httpd-vhosts.conf`,
   check with `C:\xampp\apache\bin\httpd.exe -t`, then restart Apache.
3. Delete `C:\xampp\htdocs\cms-starting.html`.
4. Optional: restore `backend-php\.env` from `.local-run\backup\backend-php.env.<timestamp>.bak`
   (only removes the `CLIENT_ORIGINS` line; manual starts would then refuse cms.localhost again).
5. Repository changes: `git revert` the commits that introduced this (on branch `php-backend`:
   "Add Apache-following local runtime…" and "Document XAMPP automatic startup…"; find them with
   `git log --oneline -- scripts/cms-monitor.ps1 XAMPP_AUTOMATIC_STARTUP.md`).

## 10. Security considerations

- Everything listens on `127.0.0.1` only; the Apache vhost keeps `Require local`.
- No test mode, rate limiting unchanged (file store), CSRF/origin guard unchanged: exact origin
  allow-list, no wildcards, unlisted origins verified to get 403 on every start.
- `TRUST_PROXY` stays empty on purpose: all clients are local, so trusting `X-Forwarded-For` would only
  let a local process choose its own rate-limit key.
- Session cookie unchanged (`httpOnly`, `SameSite=Lax`, server-side sessions in MySQL); sign-ins survive
  restarts of the PHP/Vite processes.
- No email worker or scheduler is started and `EMAIL_WORKER_ENABLED=false` is forced, so the existing
  queued emails are never dispatched. The Node reference backend is never started; `status-cms`
  reports either if found running.
- Only one elevated component, with a fixed action (`sc.exe start MySQL80`). Everything else runs with
  normal user rights. No passwords are stored anywhere.
- Process control is by PID + creation time + command line, so unrelated or PID-reusing processes are
  never killed. MySQL and Apache are never stopped by these scripts.
- `backend-php\.env`, logs, state and backups are git-ignored.

## 11. Verification results (2026-12-01)

Real XAMPP Control Panel tests (user clicked Start/Stop):

| Step | Result |
|---|---|
| Start Apache in the Control Panel | Monitor detected it within 1 s; Laravel and Vite up 6 s later; all checks passed 17 s after the click. |
| MySQL | MySQL80 already running → reused (protocol check + API `database.ok`). |
| http://localhost during the first seconds | Apache 503 (Vite not yet listening) — fixed afterwards with the "starting…" page and `retry=0` (verified: 503 shows the page; 60 ms after start the app answers). |
| Super Admin sign-in at http://localhost | Succeeded (user); admin session created in `auth_sessions`, sliding expiry advancing (authenticated requests working). No 403. |
| Stop Apache in the Control Panel | Laravel and Vite stopped 3 s after detection; no php.exe / Vite node left; MySQL80 still running. |
| Start Apache again | CMS up again, all checks passed. |
| Session after 3 restarts of the CMS | Same session still valid; page reload kept the user signed in. |
| Duplicates | Exactly one PHP and one Vite process after every cycle; repeated `start-cms` reports "already running". |
| Email workers / Node backend | None running at any point (`status-cms`). 1,200 queued emails left untouched. |

Simulated tests (Apache started/stopped the way the Control Panel does, monitor as a background process):
Vite and PHP killed → restarted within ~15 s; two further full stop/start rounds; quick Apache
restart (< 9 s) → CMS not bounced; `stop-cms` hold respected while Apache runs; scheduled-task MySQL
helper triggered from a non-elevated session (result 1056 "already running" = ran elevated).

Not tested: a Windows reboot (not performed without approval), and starting MySQL80 from the stopped
state (would have required stopping the shared database service).

## 12. Remaining limitations

- The monitor runs while you are signed in to Windows (as does the XAMPP Control Panel). It is not a
  Windows service and does nothing before sign-in.
- `php -S` (PHP's built-in server) is single-threaded and runs without OPcache: ~0.4 s per API request,
  requests are served one at a time, and the first requests after a start can take several seconds.
  Fine for one local user; not a production server.
- Apache running from an elevated XAMPP Control Panel is still detected (by port 80 owner), but its
  path cannot be confirmed from a normal session.
- Opening `http://localhost` with `/api/...` while the CMS is starting returns the HTML "starting" page
  with status 503 rather than JSON.
- Ports, origins and service name live in `scripts\cms-common.ps1`; the vhost (`5276`) and
  `backend-php\.env` must be changed alongside it.

## 13. Changes on 2026-12-02 (working database, background jobs, dev-server hardening)

**Dev server file exposure fixed.** Vite (and therefore Apache, which proxies to it) used to serve any
file under the project root: private uploads, logs, `current_schema.sql`, backend source. `vite.config.ts`
now allows only `src/`, `public/`, `node_modules/` and `index.html`, and `start-cms` checks on every start
that a backend file is refused ("Vite refuses to serve files outside src/, public/ and node_modules/").

**Database pin.** After `backend-php\scripts\local-db\switch-database.ps1` (see `DATABASE_SETUP.md`), the
file `.local-run\expected-database.txt` names the working database. `start-cms` (and so the XAMPP
auto-start) then refuses to start if `backend-php\.env` names any other database, and always refuses
inconsistent `DB_NAME`/`DB_DATABASE` or `DB_USER`/`DB_USERNAME` pairs. `status-cms` shows `Database name
PINNED / NOT PINNED`.

**Background jobs** (new step "Background jobs" in `start-cms`; supervised by the monitor):

| Job | Runs when | Does |
|---|---|---|
| `scheduler` (`php artisan schedule:work`) | the machine is pinned to `conference_cms_local` and `.env` names it; disable with `CMS_SCHEDULER=off` | publishes due announcements (every minute), review reminders (hourly), schedule-change emails and stuck-email recovery (5 min), expired-session cleanup (daily) |
| `email-worker` (`php artisan emails:work`) | as above **and** `CMS_EMAIL_WORKER=on` **and** `EMAIL_MODE` is `smtp`/`brevo` | sends queued email queued at or after `CMS_EMAIL_WORKER_NOT_BEFORE` (default: the time of the pin). Outside production the recipient allow-list still applies. |

- Never started against `conference_cms_php_test`/`_verify` (they change data and send mail). Before the
  switch, `start-cms` logs "Background jobs: none (not pinned…)".
- Tracked like the servers (PID + creation time + command line in `.local-run\cms-state.json`), stopped
  by `stop-cms`/Apache stop, restarted by the monitor if they exit (at most 5 starts per 30 min), stopped
  automatically when disabled. Logs: `logs\cms\scheduler-*.log`, `email-worker-*.log`.
- A worker or scheduler started by hand is reported ("Unmanaged workers") and never touched.
- Verified 2026-12-02 against the isolated `conference_cms_php_verify` with a harness: start, tracking,
  idempotent re-sync, restart after a killed process, stop when disabled, stop with 0 orphan processes;
  the scheduler ran `announcement-publisher` successfully. On the live (unpinned) stack: no jobs started.

**qpdf for PDF uploads.** Submission PDFs have their metadata (author, creator) stripped with qpdf;
without it every PDF upload is refused. `start-cms` now uses qpdf from PATH, or else a portable copy at
`tools\qpdf\bin` or the checksum-verified migration copy under
`backend-php\storage\framework\testing\qpdf-12.4.2-msvc64\…\bin`, adding it to the API server's PATH
only; it warns if none exists. Verified 2026-12-02: a TCPDF-generated PDF lost its Author/Creator.

**OPcache for the built-in server.** The Laravel API is started with OPcache enabled per process
(`-d zend_extension=opcache -d opcache.enable_cli=1 -d opcache.revalidate_freq=0`; `php.ini` unchanged;
skipped automatically if the extension is missing). Measured 2026-12-02 through Vite on the migration
test DB, 5 requests each after warm-up: `/api/health` 425 → 67 ms, `/api/conferences/public-stats`
451 → 93 ms, `/api/platform-settings` 460 → 94 ms, `/api/conferences/public` (327 KB) 496 → ~160 ms.
Edited PHP files still take effect on the next request. This supersedes the "~0.4 s per request"
note in §12; requests are still served one at a time.
