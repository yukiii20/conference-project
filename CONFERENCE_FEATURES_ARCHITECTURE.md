# Conference features: architecture (QR attendance, certificate verification, live Q&A and polls)

Branch `conference-features` (local, from `php-backend` fa80de4). Applies to the PHP backend (`backend-php/`) and the
React frontend (`src/`). Nothing here is released or applied to the operational database. Progress and evidence:
`CONFERENCE_FEATURES_PROGRESS.md`, `CONFERENCE_FEATURES_TEST_REPORT.md`, `CONFERENCE_FEATURES_SECURITY_REPORT.md`.

## 1. Principles

- **Extend, not duplicate.** Attendance, QR tickets, certificates, public verification and Q&A already existed; they
  were extended. Only polls are new. No new runtime, service, dependency or infrastructure.
- **MySQL is the source of truth.** Uniqueness, foreign keys, CHECK constraints and triggers enforce the rules even if
  application code is wrong; the application takes the locks that make those checks race-free.
- **Nothing is deleted to correct something.** Attendance is voided, certificates and tickets are revoked; every
  correction has a mandatory reason, its own record and an audit entry.
- **Compatibility.** Existing endpoints keep their response and error bodies (the Node/PHP contract suite compares
  them). New information is in new endpoints, or in keys that only appear in situations that could not exist before.
- **Server clock only.** Check-in windows, Q&A windows and poll states use the server's UTC time; conference-local
  dates use the conference time zone (`Support/Timezone`).

## 2. Database changes (`database-schema/changes/2026-12-15_*.sql`, each with a rollback)

Order: `attendance` → `certificates` → `live_qa_polls` → `feature_indexes` (rollback in reverse; `2026-12-15_archive.sql`
first if feature data exists). Details, counts and measurements: CONFERENCE_FEATURES_DATABASE_REPORT.md. All column additions are
`ALGORITHM=INSTANT`; index changes `INPLACE, LOCK=NONE`; each file starts with `SET NAMES utf8mb4`.
`database-schema/current_schema.sql` is the expected result.

| Object | Change | Purpose |
|---|---|---|
| `registrations` | + `ticket_revoked_at`, `ticket_revoked_reason`, `ticket_issued_at` | ticket state; a revoked ticket keeps its token so a scan says "revoked" |
| `conference_attendance`, `session_attendance` | + `voided_at` | corrections void rows; every reader ignores voided rows |
| `attendance_ticket_events` (new) | revoke / reissue history; `old_token_sha256` UNIQUE | a retired token is recognised as "replaced" without storing it |
| `attendance_corrections` (new) | scope (conference day or session), add/remove, reason (3–500, CHECK), who, when | audited manual changes |
| `session_live_settings` (new) | per session: attendance on/off/inherit, check-in window, required for certificate; Q&A `qa_state` (scheduled/open/closed), `qa_premoderation` | no row = previous behaviour |
| `certificates` | + `version`, `replaces_certificate_id` (UNIQUE, FK), `revoked_by` (FK), `issuance_basis`, `eligibility_evidence` (JSON), `content_sha256`, virtual `active_flag`; UNIQUE `certificates_no_duplicates_uq` → `certificates_one_active_uq` (one *issued* certificate per conference + person + type + paper/session) | corrections by reissue; revoked rows are kept |
| `session_questions` | `status` + 'pending'; + `is_highlighted`, `answered_at` | pre-moderation, highlight |
| `session_polls`, `session_poll_options`, `session_poll_ballots`, `session_poll_votes` (new) | ballot PK (poll, user) = one ballot per person; vote FK (option, poll) → option of the same poll | polls |
| `session_poll_ballots.choices` | number of options on the ballot, kept by vote triggers | vote rules read only locked rows (no gap-lock deadlocks) |
| 10 triggers | options frozen once opened; poll not editable after opening and never back to an earlier state; votes only while open; single choice; max choices; `choices` counter (2); a revoked certificate never valid again, numbers/IDs immutable, a replacement corrects a revoked certificate of the same key (2); a deleted question stays deleted and never moves (1) | rules independent of application code |
| `feature_indexes` | attendance indexes extended with `voided_at` (covering); redundant poll / ticket-event indexes merged into FK indexes | measured at 10,000 participants |

**Backfill:** none. Every existing certificate already has a unique random 32-character `verification_token`
(192 bits); existing rows get version 1, basis `eligibility`, no evidence, no file hash. No historical row changes.

**Privileges** (app account: SELECT/INSERT on the database, UPDATE per table, DELETE on a narrow keep-list):
`scripts\db-hardening.ps1 [-Live] feature-grants [-Apply]` adds UPDATE on `registrations, conference_attendance,
session_attendance, session_live_settings, certificates, session_questions, session_polls, session_poll_ballots`
(not `session_poll_options`: never updated, removed 2026-12-16) and DELETE only on `session_polls` (drafts), `session_poll_options` (draft edits),
`session_poll_votes` (permitted vote changes). `feature-revoke` reverses it. History tables are insert-only.

## 3. API (all under `/api/conferences/:id` unless shown; JSON; cookies + origin check as before)

### Attendance
| Method and path | Who | Notes |
|---|---|---|
| POST `/checkin`, `/checkin/manual`, `/sessions/:sid/checkin[/manual]` | unchanged | + optional `request_id` (retry = same answer, no second row); 410 `ticket_revoked` / `ticket_replaced`; session: 409 `outside_window`, per-session switch |
| GET `/registrations/lookup` | unchanged | 410 for revoked / replaced tickets |
| GET `/attendance/summary?date=` | attendance.record | eligible, checked in, not checked in, %, by category, by day, sessions, corrections, revoked tickets |
| GET `/attendance/sessions` | attendance.record | sessions with effective settings and counts |
| GET `/attendance/attendees?q&status&category_id&session_id&date&page&page_size` | attendance.record | page size ≤ 100; `%`/`_` searched literally |
| GET `/attendance/export.csv`, `/attendance/export.xlsx` (same filters) | report.view | text cells only (no formulas), `no-store`, ≤ 20 000 rows |
| GET `/sessions/:sid/attendance` | attendance.record, schedule.manage or the session's chair | |
| POST `/attendance/corrections` | registration.manage | `{registration_id, scope, action, date?/session_id?, reason}` |
| GET `/attendance/corrections` | attendance.record | |
| PUT `/sessions/:sid/attendance-settings` | schedule.manage | `{attendance_enabled (null = inherit), checkin_window_enforced, checkin_opens_minutes_before, checkin_closes_minutes_after, required_for_certificate}` |
| GET `/registrations/:rid/ticket`; POST `…/ticket/revoke`, `…/ticket/reissue` | registration.manage | reason required; holder notified in the app |
| GET `/my-ticket`, `/my-registration` | owner | + `ticket` / `ticket_revoked` only after a revocation or reissue; `my-registration/qr.png` and the signed `ticket-qr.png` answer 410 while revoked |

### Certificates
| Method and path | Who | Notes |
|---|---|---|
| POST `/certificates/manual` | certificate.manage | `{user_id, certificate_type, reason, …}`; recipient must belong to the conference; duplicates refused |
| POST `/certificates/:cid/reissue` | certificate.manage | `{reason, recipient_name?}`; old revoked + new one (version + 1, new number and ID) in one transaction |
| GET `/certificates/:cid/history` | certificate.manage | version chain + audit events |
| GET `/certificates/eligibility?user_id=` | certificate.manage | participation checks |
| GET `/my-certificate-eligibility` | signed in, own conference | same checks, no stored evidence |
| GET `/api/certificates/verify/:token` | public | `{status: valid/revoked/unrecognized, local_demo, downloadable, certificate{number, type, recipient name, conference, issued by, dates, issued at, version, revoked at, superseded, file_fingerprint_recorded}}`; 60 / 10 min per address; `Cache-Control: no-store`; `X-Robots-Tag: noindex, nofollow` |
| GET `/api/verify/:token` | public | unchanged body; now rate limited (same limiter) |
| PATCH `/certificates/:cid/revoke` | unchanged | + `revoked_by`, holder notified |

### Q&A and polls
| Method and path | Who | Notes |
|---|---|---|
| GET `/audience/sessions/:sid/live?sort=` | audience.view_content; 90/min per person | room state, own count, questions (approved + own pending/hidden), current poll |
| PUT `/audience/polls/:pid/vote` | audience.ask_question + confirmed registration; 60 / 10 min per person | `{option_ids}`; 409 `already_voted` / `poll_closed` |
| GET `/sessions/:sid/live/moderate` | Q&A moderators* | all questions incl. pending, asker names, counts, all polls with totals |
| GET `/sessions/:sid/live/display` | Q&A moderators* | projector: approved questions, no names at all; current poll by its visibility |
| PATCH `/sessions/:sid/questions/:qid/highlight` | moderators* | |
| PUT `/sessions/:sid/qa-settings` | moderators* | `{qa_state, qa_premoderation}` |
| GET `/sessions/:sid/questions/history`, `/questions/export.csv` | moderators* | |
| GET/POST `/sessions/:sid/polls`; PUT/DELETE `/sessions/:sid/polls/:pid` (drafts) | moderators* | 2–10 options, plain text |
| POST `…/polls/:pid/open`, `…/close`; PATCH `…/visibility`; GET `…/export.csv` | moderators* | one open poll per session; export = totals only |

\* Moderators = the existing Q&A rule: `audience.moderate` (convenor, manager), the session's chair, or a platform
administrator. Sessions must belong to the conference in the path and to the conference the person signed in to.

## 4. Frontend

| Where | What |
|---|---|
| Convenor → Attendance | `AttendanceInsights`: totals, categories, days, sessions + settings, attendee list (search, filters, pagination, CSV/Excel), corrections, ticket revoke/reissue |
| Check-in panel (convenor, staff, chairs) | distinct states: revoked, old ticket, outside window, already checked in, wrong conference, no connection; `request_id` with one retry; camera permission / HTTPS messages |
| Ticket page, My ticket | revoked state without QR; "new ticket issued" note |
| Portal → Q&A (audience) | live endpoint, pending / highlighted, honest anonymity text, poll card (choose, submit, change if allowed, results by visibility) |
| `/moderate/:conferenceId/:sessionId` | approval queue, highlight, answered, hide, delete, room open/close, pre-moderation, history, export, polls, projector link |
| `/display/:conferenceId/:sessionId` | projector view (signed-in moderator), large type, conference colour and logo |
| `/verify`, `/verify/:token` | manual entry or link, valid / revoked (replaced) / not recognised, local-demo warning, `noindex` meta |
| Convenor → Certificates | check eligibility / manual exception, Correct (reissue), History |

Navigation is unchanged: the new screens open from existing places (Attendance tab, Certificates tab, Q&A tab, the
chair's moderation page); only people the server authorises get data.

## 5. Data flow

**Check-in:** QR (`APP_URL/checkin/<48-char token>`) → camera (ZXing) or upload or code → `lookup` (staff) →
`checkin` with `request_id` → transaction: registration state, revocation, INSERT (unique key) or revive voided row
or replay or 409 → audit → dashboard (30 s refresh while visible).

**Certificate:** eligibility (`CertificateEligibility::PARTICIPATION_SQL`; other types unchanged) → `issue()` in the
caller's transaction: counter row lock → skip if a certificate for this key exists (automatic issue) → INSERT
(active-unique key) → TCPDF render (QR = `APP_URL/verify/<token>`, printed ID, demo band if `APP_URL` is not public
HTTPS) → private storage → SHA-256 stored → notify if released. Verification: page → `/api/certificates/verify/:token`.

**Q&A / polls:** participant posts (plain text, limits) → `pending` or `visible` → moderators approve / highlight /
answer → all screens refresh the one `live` endpoint. Vote: poll row `FOR SHARE` → ballot row lock → options of
this poll only → INSERT ballot + votes (triggers re-check) → totals by `GROUP BY` on demand.

## 6. Real-time updates

`src/lib/useLivePoll.ts`: one request at a time; always bypasses the 20-second GET cache; paused while the tab is
hidden and refreshed when it returns; exponential back-off after failures (capped), stops on 401/403/404.
Intervals: audience and moderator 5 s, projector 4 s, attendance totals 30 s. Each answer is one small JSON
document; no PHP-FPM worker is held open (no long polling, no WebSocket). Server limits: live views 90/min per
person, votes 60/10 min per person. 250 people refreshing every 5 s ≈ 50 small requests per second.
Server side (2026-12-15 evening): `App\Support\LiveCache` keeps the values shared by everyone in Redis for a short
time (poll totals and approved questions 2 s, attendance summary 15 s), cleared after the committing transaction;
fail-open (no Redis = computed from MySQL), SET NX rebuild lock. MySQL stays the only record. Worst-case age of a
live view = interval + 2 s.

## 7. Backup, restore and point-in-time recovery

The live backup (`scripts\scalable.ps1`, daily task) dumps the whole database with `--triggers` and archives the
whole storage volume, so the new tables, triggers and certificate PDFs are included with no change; retention is
unchanged. The binary log (ROW, 14 days) records every table's changes; trigger effects are logged as rows. Tested:
lab backup/restore (`scripts/test-lab/feature-backup.sh`) and the operational-backup rehearsal
(`scripts/test-lab/feature-rehearsal.sh`) — see the test report. A point-in-time drill for these tables is prepared
(`scripts/test-lab/feature-pitr.sh`: throw-away mysql:8.0 container with a ROW binary log) but **not run yet** (memory).

## 8. Release plan (needs the owner's approval; nothing below has been done)

Preconditions: ≥ 4 GB free memory; `src/index.css` present (restored 2026-12-15); the uncommitted `PRODUCTION_READINESS_PROGRESS.md` edit committed or kept by the owner.
1. Build candidate images from `conference-features`: `docker build -t conference-cms:candidate .` and
   `docker build --target gateway -t conference-cms-gateway:candidate .` (never retag `:local` before release).
2. Test copy (`cms-scalable`): `powershell -File scripts\scalable.ps1 backup`; apply the four change files in order as
   root inside its MySQL container; `scripts\db-hardening.ps1 feature-grants -Apply`; run the browser suite with the
   candidate (`LAB_COMPOSE_EXTRA=… LAB_RUN_TAG=candidate bash scripts/test-lab/lab.sh e2e-docker`) and a manual
   phone-camera scan; restore the UAT baseline afterwards.
3. Live, in a quiet window (not near 13:00): `backup-live.bat` (verified, records the binary-log position); re-run
   `feature-rehearsal.sh` on that backup; apply the four files in order as root
   (`docker exec -i cms-live-mysql-1 sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot conference_cms_local' < file`);
   `scripts\db-hardening.ps1 -Live feature-grants -Apply`; `powershell -File scripts\scalable.ps1 -Live update`.
4. Checks: health, 8/8 containers, 401/403 guards, worker and scheduler, a check-in on a test registration, the
   public verify page, a poll on a test session; `APP_URL` must be the public HTTPS address before certificates are
   issued for real (otherwise they carry the demonstration band).

## 9. Rollback

- **Application only** (keeps feature data): `powershell -File scripts\scalable.ps1 -Live rollback`. The previous
  version runs on the new schema (additive), but it does not know voided attendance, revoked tickets or the new
  duplicate guard, so roll back the schema too if those features were used.
- **Schema, before any feature data exists:** `scripts\db-hardening.ps1 -Live feature-revoke -Apply`, then the four
  rollback files in reverse order (indexes → live_qa_polls → certificates → attendance); the guards pass.
- **Schema, after users created attendance, certificates, questions or votes (data-preserving):** run
  `2026-12-15_archive.sql` first (copies every feature row into `conference_feature_archive` with a row-count
  manifest); each rollback's guard refuses without it or if data changed after archiving. Revoked tickets get fresh
  random tokens (old QR stays unusable); voided check-ins and replaced certificates leave the live tables but stay in
  the archive; pending questions become hidden. Lab test 2026-12-16: 14/14 PASS. Nothing is deleted silently.
- **Last resort:** restore the pre-release backup (`DISASTER_RECOVERY.md`).
