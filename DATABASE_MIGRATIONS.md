# Database schema changes: how they are managed (prepared 2026-12-16)

Schema changes are reviewed, additive SQL files in `database-schema/changes/` (AGENTS.md). Laravel migrations are not
used. Until 2026-12-16 nothing recorded which files a database had. The two December changes reached the operational
database through manual, rehearsed steps (DATABASE_OPTIMIZATION_PROGRESS.md).

## Parts

| Part | What it does |
|---|---|
| `database-schema/changes/<date>_<name>.sql` + `.rollback.sql` | one reviewed change and its reversal; each starts with `SET NAMES utf8mb4` |
| `database-schema/changes/MANIFEST` | the **order**, and the SHA-256 of every forward and rollback file (carriage returns removed, so Windows and Linux checkouts give the same value) |
| `database-schema/changes/STATES` | what each change adds and removes, as structure fingerprints (tables; columns with type, nullability and extra; indexes with columns and uniqueness; constraints; triggers with a hash of their body) |
| `schema_changes` table (`2026-12-16_schema_changes.sql`) | the record: change id, file hash, state (`applying`, `applied`, `failed`, `rolling_back`, `rolled_back`), times, MySQL account, error or note |
| `scripts/db-changes.sh` | the runner (Linux and Git Bash): status, precheck, apply, rollback, adopt, verify |
| `scripts/test-lab/schema-manifest.sh` | regenerates MANIFEST and STATES by applying every change to a scratch lab database, and checks that every rollback restores the previous structure exactly |
| `deploy/production/cms.sh schema …` | the runner on the Linux server (MySQL container, newest verified backup) |

Order (MANIFEST):

| # | Change | On the operational database |
|---|---|---|
| 1 | 2026-12-07_query_indexes | applied 2026-12-08/09 (before tracking) |
| 2 | 2026-12-08_log_indexes | applied 2026-12-09 (before tracking) |
| 3 | 2026-12-16_schema_changes | not applied |
| 4 | 2026-12-15_attendance | not applied |
| 5 | 2026-12-15_certificates | not applied |
| 6 | 2026-12-15_live_qa_polls | not applied |
| 7 | 2026-12-15_feature_indexes | not applied |

The table above was confirmed on 2026-12-16 by a **read-only** `status` against the live copy
(`bash scripts/db-changes.sh --container cms-live-mysql-1 conference_cms_local status`, information_schema SELECTs
only): "2 of 7 changes applied (structure)".

## How a database's state is detected

The runner reads the structure of every object that some change touches (188 objects) and compares it with the
expected state after 0, 1, … 7 changes. This means:

- the state is known even where nothing was recorded (changes 1–2 on live). `adopt` then records them;
- a change that stopped part-way matches **no** expected state. The runner reports `PARTIAL`, names the closest
  state and lists each object that is present but not expected, or expected but missing;
- a record and a structure that disagree (for example a row written by hand) are both shown, and the structure
  decides. The application account can INSERT into `schema_changes` (database-wide INSERT), but it cannot make a
  change look applied, because the structure is checked;
- an edited file is refused: its hash must equal MANIFEST (the reviewed and rehearsed version).

## Applying one change (never more than one per call)

```bash
# Linux server
CMS_CHANGE_APPROVED=2026-12-15_attendance ./deploy/production/cms.sh schema apply next
# Windows live copy (Git Bash), after backup-live.bat
CMS_CHANGE_APPROVED=2026-12-15_attendance bash scripts/db-changes.sh --container cms-live-mysql-1 conference_cms_local apply next --backup "<backup folder>"
```

The runner works in this order:

1. **Pre-checks** (also `precheck` alone, which changes nothing): MySQL 8.x; database utf8mb4 /
   utf8mb4_0900_ai_ci; no transaction open longer than 60 s; no session waiting for a metadata lock; free disk
   > 3 × database size + 1 GB; a backup folder whose `SHA256SUMS.txt` verifies and which is less than 6 hours old
   (container targets).
2. **Approval:** on anything but the lab, `CMS_CHANGE_APPROVED` must name exactly this change.
3. Record `applying` (committed at once).
4. Run the file with `SET SESSION lock_wait_timeout = 10`, so DDL waits at most 10 s behind other work instead of
   queuing and blocking the site.
5. **Post-verification:** the structure must equal the expected next state. Then the change is recorded as
   `applied` with its duration.
6. `verify` (after the last change) compares the structure with the expected state and runs CHECK TABLE on every
   touched table.

## MySQL DDL is not transactional

Each `ALTER TABLE` / `CREATE TABLE` / `CREATE TRIGGER` commits on its own (implicit commit). A change file is
therefore **not** atomic: if statement 5 fails, statements 1–4 stay applied. The runner does not pretend otherwise:

- on an error it records `failed` with the first error line, prints the structure and stops;
- the next `apply` or `rollback` refuses while the structure is partial or the record says `applying`, `failed`
  or `rolling_back`;
- **"Stopped part-way" procedure:** read `status` (it lists the objects that exist and those missing). Then either
  (a) after review, run the remaining statements of that file by hand, or (b) undo the statements that did run, by
  hand, using the matching lines of the rollback file. Some rollback statements fail on objects that do not exist
  (for example DROP INDEX), which is why the rollback file is not simply run. Confirm with `status` that the
  database matches an expected state, then update the record. If in doubt, restore the backup taken just before
  (step 1 required it).

The four feature changes use `ALGORITHM=INSTANT` (columns) and `INPLACE, LOCK=NONE` (indexes). In the lab they
take seconds (DATABASE report §10). Only the polls rollback copies a table (enum shrink).

## Rollback

`rollback last` undoes the newest applied change only, after the same pre-checks and approval. The 2026-12-15
rollback files contain **data-preserving guards**: if feature data exists, they refuse until
`2026-12-15_archive.sql` has copied it into `conference_feature_archive` with a row-count manifest, and again if data
changed after archiving. A refusal changes nothing, and the runner keeps the change recorded as `applied`.

Two cases (CONFERENCE_FEATURES_ARCHITECTURE.md §9):

1. **Before release / before users created feature data:** plain reverse order; the guards pass.
2. **After release:** prefer rolling back the application image only (the schema is additive). Roll back the
   schema only if needed, after `2026-12-15_archive.sql`.

## Tests (lab, 2026-12-16)

| Test | Result |
|---|---|
| `scripts/test-lab/schema-manifest.sh`: 7 changes applied one by one, then every rollback restores the previous structure exactly | PASS |
| `scripts/test-lab/db-changes-test.sh`: live-shaped database (2 of 7) detected; precheck; tracker first; adopt; 4 feature changes; repeat run does nothing; verify + CHECK TABLE; edited file refused; part-way structure reported as PARTIAL with the extra object named; nothing runs on it; a change failing at CREATE TRIGGER after its ALTERs committed → `failed`, part-way shown, next call refused | **18/18 PASS** |
| `scripts/test-lab/feature-migrations.sh` with the tracker included: 71 tables identical (structure + checksums) after rollback | PASS |
| `status` on the operational database (read-only) | 2 of 7, as expected |
| Container target `precheck`/`apply` with a real backup folder; `cms.sh schema` on Linux | **not run** (final test plan) |

## Changing or adding a schema change

1. Write `<date>_<name>.sql` and `.rollback.sql`, both starting with `SET NAMES utf8mb4`, additive, with `INSTANT` or
   `INPLACE, LOCK=NONE` where MySQL allows it.
2. Add the id to `ORDER` in `scripts/test-lab/schema-manifest.sh` and run it (MANIFEST and STATES are rewritten).
3. Regenerate `database-schema/current_schema.sql` from the migrated lab database (CONFERENCE_FEATURES_PROGRESS.md,
   checkpoint 1), and rerun `db-changes-test.sh`, `feature-migrations.sh` and the rehearsal on a backup copy.
