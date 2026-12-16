# Conference features: database report

QR attendance, certificate verification, live Q&A and polls. Scope: `database-schema/changes/2026-12-15_*.sql`
(four forward files, four rollbacks, one archive file). Branch `conference-features`, local only.
**None of this has been applied to the operational database.**

Evidence lives in the isolated lab (MySQL 8.0.46 on 127.0.0.1:3399, `%LOCALAPPDATA%\ConferenceCMS\test-lab`), never
on port 3306 or the live Docker MySQL. All data used is synthetic (`@example.com` accounts).

## 1. Architecture

**Before (operational today):** 71 InnoDB tables, utf8mb4 / utf8mb4_0900_ai_ci, UUID `char(36)` keys, UTC
`datetime(3)` timestamps, conference isolation by composite foreign keys `(x_id, conference_id)`. Attendance lived in
`registrations.qr_token`, `conference_attendance` (one row per registration per conference-local day) and
`session_attendance`; certificates in `certificates`; Q&A in `session_questions` + `session_question_votes`.

**After the four changes:** existing tables are extended, seven tables are added, and nothing is duplicated.

| File (apply in this order) | Tables added | Tables changed |
|---|---|---|
| `2026-12-15_attendance.sql` | `attendance_ticket_events`, `attendance_corrections`, `session_live_settings` | `registrations` (+ticket_revoked_at/_reason, ticket_issued_at), `conference_attendance` and `session_attendance` (+voided_at) |
| `2026-12-15_certificates.sql` | – | `certificates` (+version, replaces_certificate_id, revoked_by, issuance_basis, eligibility_evidence JSON, content_sha256, virtual active_flag; 2 lifecycle triggers) |
| `2026-12-15_live_qa_polls.sql` | `session_polls`, `session_poll_options`, `session_poll_ballots`, `session_poll_votes` | `session_questions` (+'pending', is_highlighted, answered_at; 1 trigger), `session_live_settings` (+qa_state, qa_premoderation) |
| `2026-12-15_feature_indexes.sql` | – | indexes of `conference_attendance`, `session_attendance` |
| `2026-12-15_archive.sql` | (separate schema `conference_feature_archive`, only before a rollback) | – |

### Counts (information_schema)

"Before" is the lab database built from the pre-feature canonical schema; "after" is the same database with the four
changes applied (`conference_cms_php_migr`).

| | tables | columns | primary keys | foreign keys | unique constraints | check constraints | indexes | triggers |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| Before | 71 | 783 | 71 | 148 | 67 | 89 | 292 | 14 |
| After | **78** | **855** | **78** | **164** | **71** | **101** | **317** | **24** |

The column count includes one virtual column (`certificates.active_flag`). All 78 tables are InnoDB with
utf8mb4_0900_ai_ci, and no column uses another collation. `database-schema/current_schema.sql` is the "after" state,
regenerated on 2026-12-16 from the migrated lab database.

### Relationships (ERD of the feature tables)

```mermaid
erDiagram
  conferences ||--o{ registrations : has
  conferences ||--o{ conference_sessions : has
  registrations ||--o{ conference_attendance : "check-ins (voided_at)"
  registrations ||--o{ session_attendance : "session check-ins (voided_at)"
  registrations ||--o{ attendance_ticket_events : "revoke/reissue (old token as SHA-256)"
  registrations ||--o{ attendance_corrections : "audited add/void"
  conference_sessions ||--o| session_live_settings : "window, required, Q&A state"
  conference_sessions ||--o{ session_questions : has
  session_questions ||--o{ session_question_votes : upvotes
  conference_sessions ||--o{ session_polls : has
  session_polls ||--o{ session_poll_options : has
  session_polls ||--o{ session_poll_ballots : "one per person"
  session_poll_ballots ||--o{ session_poll_votes : chooses
  session_poll_options ||--o{ session_poll_votes : "same poll (composite FK)"
  conferences ||--o{ certificates : issues
  certificates |o--o| certificates : "replaces (revoked one)"
```

Conference isolation is enforced by composite foreign keys: `(registration_id, conference_id)` → `registrations(id,
conference_id)`, `(session_id, conference_id)` → `conference_sessions(id, conference_id)`, and `(option_id, poll_id)` →
`session_poll_options(id, poll_id)`. A vote therefore cannot point to an option of another poll, and a poll or
correction cannot point to a session of another conference. Ballots reference the poll only. That the voter belongs
to the conference (confirmed registration) is checked by the application in the same transaction.

### Data flow (QR check-in and voting)

```mermaid
flowchart LR
  S[Staff scanner] -->|POST check-in, request_id| A[PHP replica]
  A -->|tx: lock registration, revoked? window?| DB[(MySQL)]
  DB -->|unique once-per-day / once-per-session| A
  A -->|after commit| R[(Redis LiveCache)]
  P[Participant] -->|vote| A
  A -->|tx: poll FOR SHARE, ballot PK insert, triggers| DB
  V[Projector / audience, adaptive polling] -->|GET live, fresh| A
  A -->|2 s shared totals| R
  R -.miss / down.-> DB
```

## 2. Indexes

### Decisions (measured at 10,000 participants, section 4)

| Table | Index | Kind | Why |
|---|---|---|---|
| registrations | `registrations_qr_uq (qr_token)` (existing) | unique | QR verification: single-row lookup (0.13–0.40 ms) |
| attendance_ticket_events | `old_token_uq (old_token_sha256)` | unique | "old ticket" recognition, retired tokens only as hashes |
| attendance_ticket_events | `registration_fk (registration_id, conference_id, created_at)` | FK + history order | replaced separate `registration_idx` and `conf_idx` (merged: one index serves the FK and the history) |
| conference_attendance | `conf_day_live_idx (conference_id, attendance_date, voided_at, registration_id)` | covering | dashboard totals, today, by day; replaced `conf_day_idx` (same leading columns) |
| conference_attendance | `registration_live_fk (registration_id, conference_id, voided_at, checked_in_at)` | FK + covering | ticket page, eligibility, list; replaced `registration_fk` |
| conference_attendance | `once_per_day_uq (registration_id, attendance_date)` (existing) | unique | no duplicate daily check-in |
| session_attendance | `session_live_fk`, `registration_live_fk`, `conf_live_idx` (each + `voided_at`) | FK + covering | per-session counts, per-person counts; replaced 3 indexes with the same leading columns |
| session_attendance | `once_uq (session_id, user_id)` (existing) | unique | no duplicate session check-in |
| session_live_settings | `conf_idx (conference_id, required_for_certificate)` | composite | required sessions for eligibility |
| certificates | `one_active_uq (conference_id, recipient_user_id, certificate_type, dedupe_key, active_flag)` | unique | one **issued** certificate per purpose; revoked rows (active_flag NULL) are kept, so a correction can be issued. Replaced `no_duplicates_uq` |
| certificates | `replaces_uq (replaces_certificate_id)` | unique + FK | a revoked certificate is replaced at most once |
| certificates | `token_uq`, `number_uq` (existing) | unique | public verification (0.16–0.23 ms), numbering |
| session_polls | `session_fk (session_id, conference_id, status, created_at)` | FK + covering | active poll lookup; replaced `session_idx`, `session_fk`, `conf_idx` and `id_conf_uq` (no query or FK used them) |
| session_poll_options | `position_uq (poll_id, position)`, `id_poll_uq (id, poll_id)` | unique | order; target of the composite vote FK |
| session_poll_ballots | `PRIMARY (poll_id, user_id)` | PK | **one ballot per person per poll** |
| session_poll_votes | `PRIMARY (poll_id, user_id, option_id)`; `option_fk (option_id, poll_id)` | PK; FK | no duplicate choice; the FK index also serves the per-option tally. A separate `tally_idx (poll_id, option_id)` was dropped: with it 13.6 ms, without it 13.4 ms, and 15 MB less index at 100,000 responses |
| session_questions | existing `session_idx (session_id, status, vote_count)`, `user_idx (user_id, session_id, created_at)` | composite | approved list by popularity; own questions |

Overlap check: no index in the result is a left prefix of another index on the same table, except where a foreign
key needs exactly that composite (`session_questions_session_fk (session_id, conference_id)` next to
`session_idx (session_id, status, vote_count)`, which have different second columns). Unchanged indexes of the
71 existing tables are kept.

### Write cost of the extra index columns (10,000 participants, lab)

| Run | check-in µs/row | vote µs/ballot | conference_attendance index KB | session_attendance index KB |
|---|---:|---:|---:|---:|
| before-10k (old indexes) | 490 | 742 | 12,912 | 53,824 |
| after-10k (new indexes) | 520 | 708 | 13,968 | 56,944 |
| final-10k (rerun) | 657 | 806 | 13,968 | 56,944 |

Inserts cost about the same (the spread between runs is larger than the difference). The indexes grow by +8 % and
+6 %, about 4 MB in total.

## 3. Query execution plans (EXPLAIN ANALYZE, `scripts/test-lab/feature-scale.mjs`)

Dataset (`scripts/test-lab/feature-scale-data.sql`, synthetic): 10,000 participants (90 % confirmed), 20 sessions,
≈ 100,000 attendance events (1 % voided), 6,000 questions / ≈ 42,000–60,000 votes, 10 polls × 10,000 ballots =
100,000 poll responses, 100,000 certificates in 10 conferences (2 % revoked). Also run at 1,000 participants.

Dashboard "checked in" before the change: `Index lookup on ca using conference_attendance_conf_day_idx … Filter:
(ca.voided_at is null) (actual time=0.645..45.9 rows=19201)`, then the aggregate at 173 ms. After: `Covering index
lookup on ca using conference_attendance_conf_day_live_idx (actual time=0.0648..7.45 rows=19501)`, aggregate at
97 ms. The rows examined are the same; the change removes 19,501 row reads.

Session counts: each of the 23 dependent subqueries went from `Index lookup … (actual time 11.7 ms)` to
`Covering index lookup … (1.43 ms)`.

Poll totals: `Covering index lookup on v using session_poll_votes_option_fk` per option (4 × 2,500 rows); the
temporary table holds 4 rows.

QR, retired token, certificate verification, duplicate-vote and duplicate-upvote checks: `Rows fetched before
execution` / single-row unique lookups (≈ 0.1–0.4 ms in every run).

### Before → after, 10,000 participants (ms; one run each, laptop, so timings are indicative and rows read is the stable figure)

| Query | baseline (12-15 start) | before index change | after | final rerun | rows read |
|---|---:|---:|---:|---:|---:|
| QR token verification | 0.37 | 0.30 | 0.13 | 0.41 | 2 |
| Dashboard: checked in (distinct) | 139.6 | 184.7 | 90.1 | 117.2 | 38,703 |
| Dashboard: checked in today | 23.1 | 20.3 | 4.3 | 5.1 | 7,901 |
| Dashboard: by day | 41.1 | 62.0 | 12.1 | 21.8 | 19,502 |
| Session attendance counts | 217.2 | 203.4 | 28.2 | 38.5 | 81,074 |
| Attendee list page 20 (old query) | 859.1 | 393.3 | 252.2 | – | 166,036 |
| Attendee list page 20 (deferred join, now in code) | – | 39.0 | 35.7 | 65.8 | 19,470 |
| Attendance export (all confirmed) | 607.7 | 386.0 | 256.0 | 435.7 | 166,036 |
| Certificate eligibility (whole conference) | 162.4 | 89.9 | 71.0 | 84.0 | 46,225 |
| Public certificate verification | 0.24 | 0.16 | 0.18 | 0.23 | 3 |
| Active poll retrieval | 0.35 | 0.16 | 0.19 | 0.38 | 3 |
| Poll result aggregation (10,000 ballots) | 23.1 | 13.6 | 13.4 | 27.3 | 20,014 |
| Approved questions, popular first | 9.2 | 4.1 | 3.5 | 4.1 | 901 |
| Duplicate vote / upvote check | 0.29 / 0.20 | 0.08 / 0.10 | 0.08 / 0.08 | 0.14 / 0.08 | 1 |

Rewrites rejected because measurement did not support them: "v2" dashboard by category (194 ms vs 132 ms), v2
aggregated export (422 ms vs 256 ms) and the v2 anti-join count (92 ms vs 55 ms). They are not in the code.

Remaining scans (accepted): "Dashboard: by category" (28,326 rows, 130–180 ms) and the attendance export (166,036
rows, 0.26–0.44 s). Both are bounded by one conference's participants and run only on an organiser's request. The
dashboard summary is cached for 15 s (section 6).

## 4. SQL changes in the PHP code (Phase 5)

| Change | File | Effect |
|---|---|---|
| Attendee list: sort and page over ids, then join the per-person figures for that page only | `Registration/AttendanceAdmin.php` | 252 → 36 ms (10k) |
| Participation evidence for all recipients in 4 grouped queries instead of several queries per person | `Certificates/CertificateEligibility.php::participationEvidenceMap`, `CertificateIssuanceService::generate` | removes the N+1 in bulk issuance |
| `SELECT c.*` → named columns | `CertificateIssuanceService::reissue` | smaller row and no accidental column dependence |
| Audience Q&A: the shared approved list (cached) plus the viewer's own questions and votes (two indexed queries); no correlated EXISTS per row | `Audience/AudienceQuestions.php::live` | one shared result per session |
| `LIMIT 300` on the live lists; `LIMIT 100` on poll lists | same | bounded payloads |

All statements remain parameterised (`?` bindings). The only interpolated values are fixed SQL fragments
(`ordering()`), integers cast in PHP (page size, offset) and `?` placeholder lists. Keyset pagination was not
introduced: page 20 of 10,000 people costs 36 ms with the deferred join, and the existing API exposes page numbers.

## 5. Normalisation and integrity (Phase 6)

All new tables are in 3NF: atomic columns (poll options are rows, not a list), single-subject tables, no non-key
column depending on another non-key column. Deliberate denormalisation:

| Copy | Why | How it stays consistent |
|---|---|---|
| `conference_id` on child rows | lets composite FKs enforce conference isolation | FK `(x_id, conference_id)` to the parent |
| `session_questions.vote_count` (existing) | sorting by popularity without counting | updated in the vote transaction under a `FOR UPDATE` row lock; 250 users × 2 upvotes: count = rows (no lost update) |
| `session_poll_ballots.choices` | vote rules without range reads (deadlock fix) | AFTER INSERT/DELETE triggers on votes; CHECK 0..20 |
| `certificates.eligibility_evidence` (JSON) | what the decision was based on at issue time (attendance can be corrected later) | written once at issue; immutable record |

Duplicates prevented in the database:

| Duplicate | Prevented by |
|---|---|
| active QR ticket | one `qr_token` per registration (`registrations_qr_uq`); reissue replaces it, and the old token is kept only as a SHA-256 (`old_token_uq`) |
| conference check-in | `conference_attendance_once_per_day_uq`; a voided row is revived, not duplicated |
| session check-in | `session_attendance_once_uq` |
| certificate issuance | `certificates_one_active_uq` (issued only); `replaces_uq`; trigger: a replacement must correct a revoked certificate of the same key |
| question upvote | `session_question_votes` PK (question, user) |
| poll response | ballot PK (poll, user); vote PK (poll, user, option) |
| invalid choice | composite FK (option, poll); triggers: single choice, max choices, votes only while open, options frozen after opening, no reopening |
| invalid lifecycle | triggers: a revoked certificate never becomes valid; numbers and IDs never change; a deleted question stays deleted and never moves to another session or person |

Allowed on purpose: a reissued ticket (new token), certificate correction (revoked old + new version with
`replaces_certificate_id`), multiple choice up to `max_choices`, vote change when the poll allows it.

## 6. Transactions and concurrency (Phase 7)

`Db::tx` (one transaction, audit rows inside). New `Db::txRetry` re-runs a whole transaction after deadlock (1213) or
lock-wait timeout (1205), at most 3 attempts with a 5–25 ms × attempt random pause. It is used only for callbacks with
no side effects outside the database (2026-12-16 review: no file, mail or external call inside any of them). PDF
generation and reissue stay on `Db::tx`.

Locking: row locks only (`FOR UPDATE` on the registration, question or poll row, and `FOR SHARE` on the poll while
voting). No table locks, and isolation (REPEATABLE READ) and durability settings are unchanged.

**250 simultaneous users** (`scripts/test-lab/feature-load.mjs`, 2026-12-15 19:22, 10k dataset, 4 PHP processes):

| Scenario | Result |
|---|---|
| 1,000 scans of 500 tickets at once | 500 rows, 0 duplicates, the other 500 answered 409 |
| 250 people × 3 simultaneous votes | 250 ballots, 250 votes, 500 × 409 already_voted |
| aggregate totals = stored ballots | yes (78 + 95 + 77 = 250) |
| poll closed while 500 votes arrive | 0 votes stored after the close; 129 ballots = 129 votes; every answer 200 or 409 |
| 250 people × 2 simultaneous upvotes | count 260 = rows 260 = 10 before + 250 (no lost update) |
| verification during 50 revocations | every answer "valid" or "revoked", never an error; all end revoked |
| server errors / lost connections | none |
| MySQL | **0 deadlocks**, 82 row-lock waits (107 ms total, max 18 ms), 0 retries logged, 8 connections max, buffer-pool hit 99.8 %, mysqld 339 → 357 MB |

Before the `choices` counter, the vote trigger's range check deadlocked neighbouring voters at 250 users (12-15
finding, the reason for the change). Response times in that run (p50 ≈ 21 s) are **not** a performance result: the lab
uses 4 single-threaded `php -S` processes for 250 simultaneous clients. Throughput belongs to the candidate image test
(PHP-FPM, 2 replicas), which has not been run yet.

The feature API suite (198 tests) also covers concurrent scanning by two staff members, revocation and replacement
during scanning, correction during check-in, simultaneous certificate issuance, repeated requests (`request_id`
idempotency) and multiple-choice limits.

## 7. Redis LiveCache (Phase 8)

`backend-php/app/Support/LiveCache.php`. MySQL stays the only record, and nothing is written to Redis first.

| Value | TTL | Invalidated (after commit) | Notes |
|---|---|---|---|
| poll totals `live:<conf>:poll:<poll>:results` | 2 s | open, close, edit, visibility, delete draft | not per vote. Totals may be ≤ 2 s old while open and are exact on the first read after closing. The visibility rule is applied per request after reading, so hidden results are never sent |
| approved questions `live:<conf>:session:<s>:questions:{votes,recent}` | 2 s | ask, moderate, highlight, every vote | no user ids or voter identities. The viewer's own questions and votes always come from MySQL. The projector removes names |
| attendance summary `live:<conf>:attendance:summary:<date>` | 15 s | corrections, ticket revoke/reissue, session settings | scans only age out (a busy desk does not force a recount per scan) |

Stampede: on a miss, `SET NX PX 3000` lets one process rebuild. The others wait up to 4 × 40 ms, then compute
themselves. Failure: an unset `REDIS_HOST`, `LIVE_CACHE=off`, a missing extension, a connection error (250 ms
timeout, then off for the rest of the request) or any Redis error means "compute from MySQL". Both replicas share one
Redis, so they see the same values.

The 20-second staleness issue is resolved for the live views: `src/lib/useLivePoll.ts` always requests with
`fresh: true` (bypassing the 20 s GET cache in `src/lib/api.ts`), pauses in hidden tabs, refreshes on becoming
visible, and backs off after failures. The worst-case age of a live view is therefore the polling interval plus 2 s.
The organiser dashboard can be up to 15 s old (stated in the code).

Verified: PHPUnit `LiveCacheTest` with an in-memory store (hit/miss, expiry, forget, lock release, failure
fall-back) as part of 101/101. **Not yet run:** `tests/cache/redis-integration.php` against a real Redis (needs the
candidate image, see section 12).

## 8. Privileges (Phase 9)

`scripts/db-hardening.ps1 [-Live] feature-grants [-Apply]` (**not executed** on live). After the 2026-12-16 review:

| Table | UPDATE | DELETE | Why |
|---|---|---|---|
| registrations, conference_attendance, session_attendance, certificates, session_questions | already held | no | ticket state, voiding (never delete), revocation, moderation |
| session_live_settings | **grant** | no | upsert of the session settings |
| session_polls | **grant** | **grant** | status changes; delete a *draft* only (trigger and code) |
| session_poll_ballots | **grant** | no (cascade only) | vote-change timestamp |
| session_poll_options | no (removed 12-16: never updated) | **grant** | draft edits replace options |
| session_poll_votes | no | **grant** | a permitted vote change removes deselected options |
| attendance_ticket_events, attendance_corrections | no | no | insert-only history |
| audit_logs | unchanged (no UPDATE/DELETE; triggers) | | |

Verification: the lab application account now has exactly this shape (SELECT + INSERT on the database, UPDATE on 73
tables = 70 pre-existing + 3, DELETE on the 24-table keep-list). Feature suite **198/198**, 0 privilege errors.
Triggers run as their definer (the migrating account), so the `choices` counter needs no extra grant.

Monitoring is unaffected: `<db>_monitor` has only PROCESS and REPLICATION CLIENT, and `<db>_grafana` only the
e-mail-panel columns. Neither can read the new tables. Migrations and `2026-12-15_archive.sql` (CREATE DATABASE) run
as the administrative account, never as the application.

Public verification (`CertificateService::verifyPublic`, checked 12-16) returns only the status (valid / revoked /
unrecognized), certificate number, type, holder name as printed, conference name and dates, issuer line, issue and
revoke dates, version, whether it was superseded, and whether a file fingerprint is recorded. It never returns an
e-mail address, user id, revocation reason or internal id. It is rate limited
(60 per 10 minutes; enumeration test: 429 after 60), `no-store` and `noindex`. Database errors are logged
server-side and the client receives the established generic error shape (CONFERENCE_FEATURES_SECURITY_REPORT.md).

## 9. Storage (Phase 12, 10,000-participant dataset)

| Table | rows | data MB | index MB |
|---|---:|---:|---:|
| certificates | 97,662 | 37.6 | 94.9 |
| session_attendance | 79,709 | 21.6 | 55.6 |
| session_poll_votes | 99,220 | 14.6 | 14.7 |
| session_poll_ballots | 99,715 | 13.6 | 14.6 |
| conference_attendance | 19,296 | 4.5 | 13.6 |
| registrations | 9,911 | 3.5 | 13.5 |
| session_question_votes | 41,953 | 5.5 | 6.5 |
| session_questions | 5,811 | 1.5 | 6.4 |
| all feature-related tables | | | **322.8 MB total** (338.5 MB before dropping the tally index) |

Indexes are about 2.5× the data because the keys are UUID `char(36)` (existing design; changing to BINARY(16) would
touch every table, see DATABASE_OPTIMIZATION_PROGRESS.md). PDFs stay in object storage, and MySQL holds only the key
and the SHA-256. `eligibility_evidence` is a small JSON (< 1 KB). Partitioning, compression and sharding are not
justified at these sizes. No OPTIMIZE TABLE was run, and retention policies are unchanged. The operational database
today is ≈ 4.5 MB.

## 10. Migration (Phase 14)

All column additions use `ALGORITHM=INSTANT`, index work `INPLACE, LOCK=NONE`, and the two new FKs are added in place
with `foreign_key_checks=0` on all-NULL columns. Only the polls rollback (enum shrink) copies a table. Timings:
all four forward files apply in a few seconds on the lab fixture (`feature-migrations.sh`: whole round trip with
checksums 16.8 s). On a copy of the live backup 20261215-171632 (feature-rehearsal.sh, 12-15): PASS. Existing rows
were unchanged (row hashes), new tables were empty, CHECK TABLE was OK and historical certificates were untouched.
**That rehearsal predates the fourth file and the 12-15 evening changes; it must be rerun before release**
(`bash scripts/test-lab/feature-rehearsal.sh <backup.sql.gz>`, a Docker container, which needs memory).

Round trip 2026-12-16 (lab seed + historical fixture): forward → rollback → structure **identical** and CHECKSUM
identical for all 71 tables → forward again identical. PASS.

### Rollback: two cases

1. **Before users create feature data** (right after the forward migration): run the four `.rollback.sql` files in
   reverse order (indexes → live_qa_polls → certificates → attendance). The guard sees no feature data and passes.
   The result is the exact previous structure.
2. **After release, with real attendance, certificates, questions or votes:** prefer rolling back the application
   image only. The previous application works on the new schema, because the changes are additive and existing
   endpoints are unchanged. If the schema must also go back, run `2026-12-15_archive.sql` first (it copies every
   feature row into `conference_feature_archive` with a row-count manifest). The rollback guard refuses if the
   archive is missing or the data changed after archiving. Revoked tickets get fresh random tokens, so an old QR stays
   unusable under the previous version. Voided check-ins and replaced (revoked) certificates leave the live tables
   but stay in the archive. Lab test 2026-12-16: **14/14 PASS**.

## 11. Backup and point-in-time recovery (Phase 13)

| Check | Status |
|---|---|
| Lab backup (mysqldump `--single-transaction --triggers --routines`) and restore including certificate files and fingerprints | PASS (12-15, feature-backup.sh) |
| Backup/restore round trip of the changed schema in the rehearsal | PASS (12-15, before the 4th file) |
| PITR drill: backup, more transactions, accidental DROP/DELETE, restore and binlog replay to just before the accident, table checksums | **script ready (`feature-pitr.sh`), not run**: needs a 600 MB container |

Binary-log retention (14 days) and backup jobs are unchanged. The new tables are InnoDB and included in the daily
dump automatically: `deploy/backup.sh`, `deploy/production/cms.sh` and `scripts/scalable.ps1` dump the whole database with `--single-transaction --triggers` (checked 12-16).

## 12. Known limitations and open items

- PITR drill, Redis integration test against a real Redis, candidate image build, browser tests and the
  live-backup rehearsal of the final files have **not been run**: free memory was 0.6–1.1 GB on 2026-12-16 (≥ 4 GB
  needed).
- Response times under 250 users were measured only with lab `php -S` processes (not representative); the candidate
  (PHP-FPM, 2 replicas, nginx) is needed for latency figures.
- Timings come from single runs on a shared laptop. The stable evidence is rows read, access method and the
  disappearance of row lookups ("covering index").
- Dashboard by category and the attendance export still read every participant of the conference (accepted, bounded,
  organiser-only).


## 13. Update 2026-12-16 (evening): schema-change tracking

A fifth reviewed change, `2026-12-16_schema_changes.sql` (applied after the 12-07/12-08 changes and before the
feature changes), adds the table `schema_changes`, which records the applied changes for `scripts/db-changes.sh`
(DATABASE_MIGRATIONS.md). Final target counts (lab, information_schema):

| | tables | columns | PK | FK | UNIQUE | CHECK | indexes | triggers |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| Operational today | 71 | 783 | 71 | 148 | 67 | 89 | 292 | 14 |
| After all five changes | **79** | **862** | **79** | **164** | **71** | **103** | **318** | **24** |

`current_schema.sql` was regenerated (the only difference is this table). ERD: `schema_changes` has no relationships
(administrative metadata). The application account gets no UPDATE or DELETE on it. Lab: round trip with the
tracker, 71 tables identical after rollback; runner test 18/18. The final verification still to run is listed in
FINAL_CONFERENCE_FEATURES_TEST_PLAN.md: rehearsal on a live-backup copy, Linux `cms.sh schema`, the PITR drill, and
an EXPLAIN of the moderation-history query at scale.
