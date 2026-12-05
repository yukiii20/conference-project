# Scalable environment (test copy): setup and use

This is the **test copy** with synthetic data. Your real data runs in the separate **live copy**: see `LIVE_DOCKER.md`.

Needs Docker Desktop (running), Git for Windows, 1.2 GB of free memory and 10 GB of disk. Your real data and the XAMPP
application are not used or changed.

## Everyday commands

| What | Command |
|---|---|
| Start | `start-scalable.bat` then open http://localhost:8090 |
| Stop (keeps all data) | `stop-scalable.bat` |
| Restart / status | `restart-scalable.bat` / `status-scalable.bat` |
| Number of copies (1-4; 2 is best on this computer) | `powershell -ExecutionPolicy Bypass -File scripts\scale-app.ps1 2` |
| Start with monitoring | `start-scalable.bat -Monitoring` then http://localhost:3001 |
| Use changed code | `powershell -ExecutionPolicy Bypass -File scripts\scalable.ps1 update` |
| Undo the last update | `... scripts\scalable.ps1 rollback` |
| Backup / restore | `... scripts\backup-scalable.ps1` / `... scripts\restore-scalable.ps1` |

- Example accounts: `e2e-convenor@example.com`, `e2e-author@example.com`, `e2e-admin@example.com` (administrator sign-in);
  password `Str0ng!Pass1`. They exist only here.
- Every email appears at http://localhost:8026. None leaves this computer.
- Passwords are generated on first start and kept in `%LOCALAPPDATA%\ConferenceCMS\scalable\scalable.env`.

Optional Redis copy of the public conference pages: add `PUBLIC_CACHE_SECONDS=60` to `scalable.env` and run `start-scalable.bat`
(see `LOAD_TEST_REPORT.md` before using it). `restart-scalable.bat` starts without monitoring; add `-Monitoring` to keep it.

An update replaces the copies one at a time. The load balancer is replaced last, which interrupts new connections for under
a second.

## Tests

```powershell
node scripts\scalable-test.mjs          # 22 checks: sharing, limits, files, email, failures
node scripts\scalable-invite-check.mjs  # 6 checks: convenor invitation email, set password, sign in
powershell -ExecutionPolicy Bypass -File scripts\run-load-tests.ps1 -Label "my test"
```
In Git Bash, `bash scripts/test-lab/lab.sh e2e-docker` runs all 118 browser tests here (`scripts/test-lab/README.md`).
The load test adds a large data set. To return to the small one, restore a backup made before it.

## Problems

| Message | What to do |
|---|---|
| Docker Desktop is not running | Open it and wait for "Engine running" |
| Less than 1.2 GB of free memory | Close browser windows, or stop monitoring |
| Port 8090 is already used | Close the other program |
| The first build is slow | Downloads are kept; start it again if it stops |

To delete everything of this environment, **including its data**:
`docker compose -p cms-scalable down -v`, then delete `%LOCALAPPDATA%\ConferenceCMS\scalable`.
