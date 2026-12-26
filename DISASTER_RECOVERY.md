# Backup and recovery

**Since the cutover (2026-12-06) the operational data is in the live Docker copy.** Back it up with `backup-live.bat`.
**A daily automatic backup runs at 13:00 since 2026-12-06** (local, protected folder). No off-site copy exists yet:
connect an external disk and add `-CopyTo` (section 0).

## Public server (prepared 2026-12-26; nothing runs there yet)

### Objectives (realistic for one server and the tools below)

| Incident | Recovery point (data lost at most) | Recovery time (until users can work) | How |
|---|---|---|---|
| A new release misbehaves | none | ≈ 1–5 min | `cms.sh rollback` (application services only, ≈ 8–15 s outage) |
| A container or process crashes | none | ≈ 1 min | `restart: unless-stopped`; second PHP copy keeps serving |
| Wrong bulk action / deleted conference (data damage) | seconds (binary log) | ≈ 30–60 min | point-in-time recovery (below) |
| Disk full / database corrupt on the server | seconds–24 h | ≈ 1 h | restore newest local backup, replay binary log |
| **Server lost** (provider failure, account problem, compromise) | **≤ 24 h** (the last off-site daily backup; binary logs on the lost server are lost with it) | **≈ 2–4 h** (new server + DNS TTL 300 s) | full server recovery (below) |
| Off-site storage lost too | ≤ 7 days if a monthly copy is kept on your own encrypted disk | ≈ 4 h | keep one monthly copy outside both providers |

To shorten the 24 h point for the server-lost case: run `cms.sh backup` twice a day (edit `/etc/cron.d/conference-cms`),
or add an hourly restic copy of the binary-log folder (not implemented; would need a change to `cms.sh`).

### Backup strategy

| Layer | What | When | Kept | Verified |
|---|---|---|---|---|
| Local | `cms.sh backup`: dump (with binary-log position), uploaded files, `COMMIT.txt` (deployed version), SHA-256 | daily 02:30 | newest 14; folders with `KEEP.txt` never removed | checksums every run; `cms.sh verify` weekly restores into a throw-away MySQL and compares structure and rows |
| Off-site, encrypted | restic (AES-256, password only in `restic.env` and your password manager) to Cloudflare R2 / Backblaze B2 | in the same run | 14 daily, 8 weekly, 6 monthly | restore from off-site before launch and monthly |
| Point in time | MySQL binary log (ROW) | continuous | 14 days | rehearsed on this computer (`scripts/test-lab/pitr-test.sh`) |
| Configuration and secrets | `/etc/conference-cms/production.env`, `restic.env` | when changed | in your password manager (never in the restic repository, which they unlock) | — |
| Failure alerts | Healthchecks.io ping only after a good run; disk > 80 % → `/fail` | daily / hourly | — | — |

### Point-in-time recovery on the server

The `mysql:8.0` image has no `mysqlbinlog`; Ubuntu's `mysql-server-core-8.0` (8.0.46, the server's version) provides
it without running a database (checked 2026-12-26).
```bash
sudo apt -y install mysql-server-core-8.0                          # mysqlbinlog only; no MySQL service is installed
B=/var/backups/conference-cms/<newest before the damage>
zcat $B/database.sql.gz | head -40 | grep -E "CHANGE (MASTER|REPLICATION SOURCE) TO"   # binary-log file and position
sudo docker compose -p cms exec mysql sh -c 'ls /var/lib/mysql/binlog.*'               # which files exist
sudo docker compose -p cms cp mysql:/var/lib/mysql/binlog.000NNN /root/pitr/           # each file from that one on
TZ=UTC0 mysqlbinlog --database=conference_cms_local --start-position=<pos> --stop-datetime="<UTC time just before>" /root/pitr/binlog.* > /root/pitr/replay.sql
```
Then **rehearse first** on a throw-away MySQL (`cms.sh verify $B` shows the restore works; replay `replay.sql` into the
same kind of throw-away container and check the damaged records), and only then, in a announced window: `cms.sh stop`,
restore the dump and the replay into the real database as root, `cms.sh up`, check. Each real restore needs your
approval; never restore over the running database without a fresh backup of its current state.

### Full server recovery (server lost)

1. New server: SERVER_SETUP_GUIDE.md §1–§8 (about 30 minutes).
2. Restore `production.env` and `restic.env` from your password manager to `/etc/conference-cms/` (mode 600).
3. `restic restore latest --target /root/r` (restic container, as in PUBLIC_DEPLOYMENT_PLAN.md §10); check
   `/root/r/backups/<ts>/SHA256SUMS.txt`.
4. Check out the commit in `COMMIT.txt` (the deployed version), then `cms.sh init`, `cms.sh up` (empty database),
   `cms.sh migrate /root/r/backups/<ts>` (database, grants, monitoring accounts, files; old queued e-mail held); if
   the release was made from saved images, `cms.sh release <folder with the saved images>` afterwards.
5. DNS: change the A/AAAA record to the new IPv4 (TTL 300 s); Brevo: authorise the new IPv4; Caddy gets a certificate.
6. `cms.sh health`, sign in, check a conference, `cms.sh backup`, `cms.sh schedule`, uptime checks green.
7. Tell users what period of changes (since the backup) may be missing.

**Never delete protected backups:** folders with `KEEP.txt` (local, on this computer and on the server), the UAT
baselines, and the pre-release backups are kept until you decide otherwise.

## 0. Operational CMS (live Docker copy, http://localhost:8080)

| | |
|---|---|
| Back up now | `backup-live.bat` (database dump + file archive + checksums; then restored into a separate MySQL and compared with the live database) |
| Where | `%LOCALAPPDATA%\ConferenceCMS\live\backups\<date-time>`; the newest 14 are kept (folders with KEEP.txt never removed) |
| Also copy elsewhere | `scripts\scalable.ps1 -Live backup -CopyTo E:\cms-backups` (copied, then every file checked against its checksum; skipped with a warning if the disk is not connected) |
| Restore (replaces the live data; asks first) | `scripts\scalable.ps1 -Live restore [-Backup <folder>]` |
| Go back to XAMPP | `scripts
estore-xampp-from-live.ps1` (`LIVE_DOCKER.md` section 7) |
| Settings | `%LOCALAPPDATA%\ConferenceCMS\live\live.env` holds the passwords and the Brevo key; it is **not** in any backup or in Git. Keep a copy in a password manager |
| XAMPP backups | `%LOCALAPPDATA%\ConferenceCMS\backups`; since 2026-12-06 never pruned automatically (the rollback copy) |

**Automatic backup (installed 2026-12-06, task `ConferenceCMS-LiveBackup`, daily 13:00; a missed run runs later):**

- Contents: database dump, uploaded files, checksums of everything, `RECOVERY.txt` (code version, image ids, restore
  steps) and `config\` (live.env with passwords and Brevo key, compose files) so the copy can be rebuilt on another
  computer.
- Protection: `%LOCALAPPDATA%\ConferenceCMS\live\backups` is readable only by your account, SYSTEM and administrators.
- Verification on every run: the database is restored into a separate MySQL and compared with the live database; the
  file archive is unpacked in a container without network and compared file by file with the storage.
- Retention: the newest 14 are kept; folders containing `KEEP.txt` are never removed (the five backups made before the
  task existed are marked).
- Failures: `live\backups\LAST-RESULT.txt` says OK or FAILED with the reason; `status-live.bat` shows it; the task log
  `live\backup-task.log` has a dated entry per run.
- Verified: one manual run and one run started through Task Scheduler (result 0); the archive check was also proven on
  256 test-copy files, and it rejects a tampered file.
- **Later, external disk:** `powershell -ExecutionPolicy Bypass -File scripts\install-live-backup-task.ps1 -At 13:00 -CopyTo
  E:\cms-backups` (re-registers the task). The copy leaves out `config\` (passwords); keep `live.env` in a password
  manager, or encrypt the disk (BitLocker) and copy `config\` by hand.

**Previously recommended schedule (now implemented as above; kept for reference):**

1. Daily at 13:00 (runs later if the computer was off):
   `powershell -ExecutionPolicy Bypass -File scripts\install-live-backup-task.ps1 -At 13:00 [-CopyTo <external or synced folder>]`.
   Remove with `-Remove`.
2. Retention: 7 daily on this disk (automatic); on the external disk keep at least 4 weekly and 3 monthly copies (delete by
   hand; the task never deletes there).
3. Off-site: weekly, copy the newest backup folder to an external disk kept elsewhere, or to a cloud folder (OneDrive or
   Google Drive) **only after encrypting it** (e.g. 7-Zip with AES-256 and a password in your password manager): the
   dump contains names, addresses and password hashes.
4. Once a month: check `%LOCALAPPDATA%\ConferenceCMS\live\backup-task.log` ends with "restored in a separate MySQL:
   identical" (every run proves its backup restores), and that the external copy exists.

**Verified on 2026-12-06:** the cutover's backup restored into a separate MySQL identical to the live database; data
checksums identical across a rolling code update; containers re-created by the update kept all data (volumes). Not yet
seen: a real Windows restart with the autostart task, and a Docker Desktop restart (containers have restart policy
`unless-stopped` and come back with Docker).

## Before the cutover: XAMPP and the test environment

| | Real application (XAMPP) | Scalable environment |
|---|---|---|
| Back up | `backend-php\scripts\local-db\backup.ps1` | `scripts\backup-scalable.ps1` |
| Contents | database, uploads, checksums | database, files, checksums |
| Location under `%LOCALAPPDATA%\ConferenceCMS` | `backups` | `scalable\backups` (last 7) |
| Restore | `DATABASE_SETUP.md` section 7 | `scripts\restore-scalable.ps1` |
| Tested 2026-12-04 | restored on a throwaway server: identical | deliberately damaged, restored: identical, 24 seconds |

- **Data you can lose:** everything since the last backup. Nothing is scheduled; a daily backup means up to one day.
- **Time to recover:** 24 seconds measured for the scalable environment with the large test data. Not measured for the real
  application; its database is small.

## What to do

| Problem | Action |
|---|---|
| One copy of the application stops | Nothing; the others answer, and Docker restarts it |
| Redis stops | Nothing; limits continue on each copy |
| The database stops | Start it again; the site recovers by itself (measured: 1-3 seconds) |
| A bad update | `scripts\scalable.ps1 rollback` |
| Lost or damaged data | Restore the newest backup |
| New computer | Install Docker and Git, copy the project and the newest backup folder, `start-scalable.bat`, restore |

Real application on a new computer: `LOCAL_SETUP.md`, `DATABASE_SETUP.md`, then restore. Its settings (`backend-php\.env`,
`.env.local-db`) contain passwords and are not in Git or in the backup: keep a copy in a password manager.

## Later: an encrypted external backup drive (instructions; nothing is configured yet)

Today every backup is on this computer's own disk (`%LOCALAPPDATA%\ConferenceCMS\live\backups`): **this protects
against mistakes, not against a failed disk, theft or fire — it is not off-site protection.**

1. Use a USB drive of 32 GB or more that is used only for this.
2. Encrypt it: File Explorer → right-click the drive → **Turn on BitLocker** → "Use a password"; save the recovery key
   to your Microsoft account or print it (keep it away from the drive). Windows 11 Pro includes BitLocker.
3. Note its drive letter (e.g. `E:`) and keep that letter (Disk Management → Change Drive Letter if needed).
4. Register the copy step (no administrator rights needed):
   `powershell -ExecutionPolicy Bypass -File scripts\install-live-backup-task.ps1 -At 13:00 -CopyTo E:\cms-backups`
   Each daily backup is then also copied to `E:\cms-backups\<date-time>` and checked file by file. If the drive is not
   connected at 13:00, the copy is skipped and the log says so; the local backup still happens. The copy leaves out
   `config\` (passwords and the Brevo key): keep `live.env` in a password manager.
5. Test once: `backup-live.bat` with the drive connected → "Copied and checked: E:\cms-backups\…".
6. Store the drive somewhere other than the computer between copies (that is what makes it off-site); connect it at
   least weekly. Copies on the drive are never deleted automatically: delete old folders by hand when it fills up.
