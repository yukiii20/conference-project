# Backup and recovery

**Since the cutover (2026-12-06) the operational data is in the live Docker copy.** Back it up with `backup-live.bat`.
**No off-site backup exists yet, and no backup runs automatically yet** (both need your decision, section 0).

## 0. Operational CMS (live Docker copy, http://localhost:8080)

| | |
|---|---|
| Back up now | `backup-live.bat` (database dump + file archive + checksums; then restored into a separate MySQL and compared with the live database) |
| Where | `%LOCALAPPDATA%\ConferenceCMS\live\backups\<date-time>`; the newest 7 are kept |
| Also copy elsewhere | `scripts\scalable.ps1 -Live backup -CopyTo E:\cms-backups` (copied, then every file checked against its checksum; skipped with a warning if the disk is not connected) |
| Restore (replaces the live data; asks first) | `scripts\scalable.ps1 -Live restore [-Backup <folder>]` |
| Go back to XAMPP | `scripts
estore-xampp-from-live.ps1` (`LIVE_DOCKER.md` section 7) |
| Settings | `%LOCALAPPDATA%\ConferenceCMS\live\live.env` holds the passwords and the Brevo key; it is **not** in any backup or in Git. Keep a copy in a password manager |
| XAMPP backups | `%LOCALAPPDATA%\ConferenceCMS\backups`; since 2026-12-06 never pruned automatically (the rollback copy) |

**Recommended schedule (prepared, not active; needs your approval):**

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
