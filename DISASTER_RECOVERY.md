# Backup and recovery

**No off-site backup exists yet.** Every backup is on the same disk as the data. Copy them to an external disk.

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
