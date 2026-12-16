# Conference features: test report

All results below were produced on 2026-12-15 on this computer, on branch `conference-features`. Nothing was run
against the operational database or the live CMS. "Lab" = the isolated MySQL 8.0.46 on 127.0.0.1:3399
(`scripts/test-lab/`), synthetic data only (`@example.com`). Nothing here is simulated unless it says so.

## Summary

| Area | Result | How |
|---|---|---|
| Migrations forward / rollback / forward (lab, with historical rows) | PASS: structure identical after rollback, CHECKSUM TABLE identical for 71 tables | `scripts/test-lab/feature-migrations.sh` |
| Migrations on a copy of today's operational backup (20261215-171632), network-less container | PASS (details below) | `scripts/test-lab/feature-rehearsal.sh` |
| Feature API, security, permission, concurrency, integrity tests | **198/198** on a fresh lab database | `scripts/test-lab/feature-api.mjs` (sections attendance 67, certificates 39, qa 36, polls 37, demo 18, enumeration 1) |
| End-to-end demonstration (phase 27, 18 steps, real endpoints) | 18/18 | `feature-api.mjs demo` |
| QR recognition from a generated certificate PDF | PASS (image extracted from the PDF, decoded with the scanner's ZXing reader) | `scripts/test-lab/pdf-qr.mjs` |
| Backup/restore compatibility (lab) | PASS: 78 tables identical, 19 triggers restored and enforcing, every certificate PDF matches its recorded SHA-256 | `scripts/test-lab/feature-backup.sh` |
| Node/PHP contract regression, scenarios touching changed modules (migrated lab database) | 14/15 identical; 115 fails for a date reason unrelated to this work (below) | `LAB_SCHEMA_CHANGES=… lab.sh contract 115 116 119 121 130 132 133 138 140 141 142 143 144 146 149` |
| PHPUnit (existing) | 93/93 OK | `vendor/bin/phpunit` |
| Frontend unit tests | 162/162 (24 files; new: live-poll back-off, verification-ID input) | `npx vitest run --maxWorkers=1` |
| TypeScript | 0 errors | `npx tsc -p tsconfig.app.json --noEmit` |
| ESLint (changed files) | 0 problems | `npx eslint <files>` |
| Dependencies | no package added or changed; `npm audit --omit=dev` 0 vulnerabilities; `composer audit` no advisories | |

## Not run (and why) — do not read as passed

| Test | Reason | Next step |
|---|---|---|
| Browser tests (Playwright; Chromium / Firefox / WebKit), incl. simulated-camera QR | 0.5–0.9 GB free memory all day (≥ 4 GB needed, PRODUCTION_READINESS_REPORT.md part E); and `vite build` fails while `src/index.css` is deleted in the working tree (owner's uncommitted change) | after restoring `src/index.css` and freeing memory: `bash scripts/test-lab/lab.sh build && bash scripts/test-lab/lab.sh e2e` |
| Candidate Docker image build and image health | same memory limit | release plan step 1 (CONFERENCE_FEATURES_ARCHITECTURE.md §8) |
| Physical phone-camera scan | needs a person with a phone; **no physical-device result exists** | scan a printed and an on-screen ticket on Android and iPhone over HTTPS |
| Visual review of the certificate PDF and of the new screens | no rasteriser / browser run; the QR content was verified programmatically only | open `…/test-lab/feature-out/certificate.pdf` and the screens during the browser run |
| Point-in-time recovery replay for the new tables | the lab runs without a binary log | covered in mechanism by the earlier PITR drill; repeat on the test copy at release |
| Load test | not needed for this change; the largest concurrency is exercised in the API tests; 250-user ceiling respected (none run) | — |

## Migration rehearsal on the operational backup copy

`feature-rehearsal.sh %LOCALAPPDATA%\ConferenceCMS\live\backups\20261215-171632\database.sql.gz` (mysql:8.0 container,
`--network none`, removed afterwards; prints counts and hashes only):
restore 71 tables / 14 triggers → apply 0.5 / 0.3 / 0.4 s → existing data unchanged (row counts + per-row hashes over
the original columns, 71 tables) → new tables empty → new columns at defaults on every existing row → schema ==
`database-schema/current_schema.sql` → CHECK TABLE 78/78 → rollback: schema byte-identical, CHECKSUM TABLE identical
(71 tables) → re-apply identical → dump/restore of the changed database identical. **PASS.**
The operational copy had 0 registrations, check-ins, certificates and questions.
Finding fixed during the rehearsal: applied through a client without a character set, the CHECK literals were stored as
`_latin1`; every change file now starts with `SET NAMES utf8mb4` (second run PASS).

## Contract regression detail

PASS identical to the Node reference: 116, 119, 121, 130, 132, 133, 138, 140 (incl. PDF layout), 141, 142, 143, 144,
146, 149. **115 FAIL 19/20**: step 17 posts a question as a platform administrator to the seeded `e2e-conf`, which
ended on 2026-12-14; the Node reference answers 409 `conference_ended`, the scenario still expects 403. The same
guard exists in both servers; the cause is the seed's date, not this work (115 passed 20/20 on 2026-12-11).
A first run also showed 138/141/142/143 differing in certificate numbers: a regression of this work (a revoked-check
placed before the number counter), fixed in 605317d; all four then identical. The earlier contract evidence files were
backed up and restored unchanged; this run's lines are in `…/test-lab/contract-results.features-20261215.txt`.

## Concurrency results (all in `feature-api.mjs`)

| Scenario | Result |
|---|---|
| 12 simultaneous desk scans of one ticket by two staff | 1 success, 11 "already checked in", 1 row |
| 8 simultaneous session scans | 1 success, 1 row |
| Retried scan with the same request id; another staff member reusing it | 200 + 200 (one row); 409 |
| Revocation racing a scan | consistent: scan before revocation, or refused |
| 4 simultaneous bulk certificate generations | no duplicate certificate |
| 5 simultaneous manual issues for one person | 1 created, 4 × 409 |
| 3 simultaneous reissues of one certificate | 1 replacement, 2 refused; exactly one valid certificate |
| 9 simultaneous upvotes (3 people × 3) | count 3, 3 rows, no lost update |
| 6 simultaneous votes by one person | 1 ballot, 1 vote |
| Several participants voting at once | all recorded; totals == ballots |
| Poll closed while 10 votes are in flight | every request 200 or 409; no vote stored after the close; one vote per ballot |

## Individual results of the final run

Run: 2026-12-15T12:37:59.077Z

**attendance** (67/67)

- PASS attendee cannot use the scanner (403)
- PASS anonymous scan refused (401)
- PASS staff cannot scan for a conference they are not signed in to (403)
- PASS valid ticket (scanned URL form) checks in
- PASS second scan of the same ticket: 409 Already checked in today
- PASS forged random token: 404
- PASS SQL-injection-shaped token: 404, no error
- PASS ticket of another conference: 400 different conference
- PASS pending registration: 400 not confirmed
- PASS 12 simultaneous scans of one ticket: exactly 1 success, 11 duplicates
- PASS ...and exactly one attendance row in the database
- PASS retried request (same request_id) succeeds again; a new scan is a duplicate
- PASS another staff member cannot replay someone else's request id
- PASS retry did not create a second row
- PASS staff cannot revoke tickets (403)
- PASS revocation needs a reason of 3+ characters (400)
- PASS convenor revokes a ticket
- PASS revoked ticket: 410 ticket_revoked with the reason
- PASS lookup of a revoked ticket: 410
- PASS participant sees "revoked" and no QR
- PASS no QR image is served for a revoked ticket (410)
- PASS my-registration says the ticket is revoked
- PASS convenor reissues the ticket
- PASS old token after reissue: 410 ticket_replaced
- PASS retired token stored only as SHA-256
- PASS participant sees a new QR after reissue
- PASS new token checks in
- PASS ticket history lists revoke and reissue, never tokens
- PASS scan racing a revocation: consistent (scan before revoke, or refused)
- PASS staff cannot correct attendance (403)
- PASS correction without reason: 400
- PASS convenor voids a wrong check-in
- PASS summary no longer counts the voided check-in
- PASS voided row kept (not deleted)
- PASS genuine re-scan after a void revives the row
- PASS convenor adds missed attendance for yesterday
- PASS cannot add attendance for a pending registration
- PASS other conference's convenor cannot correct this conference's registration (404)
- PASS corrections list shows reason and who
- PASS every correction recorded and audited (same count)
- PASS session check-in in the live session
- PASS duplicate session check-in: 409
- PASS staff cannot change session settings (403)
- PASS convenor disables attendance for one session
- PASS scan in a disabled session: 409
- PASS convenor enables it with a 15-minute window
- PASS outside the window (tomorrow's session): 409 outside_window, client clock ignored
- PASS inside the window: accepted
- PASS the session's chair can record attendance in their session
- PASS the chair cannot record attendance in another session (403)
- PASS a session of another conference via this conference's URL: 404
- PASS another conference's ticket at a session: 400
- PASS 8 simultaneous session scans: 1 success
- PASS session attendance correction (remove)
- PASS session attendance list excludes the voided row
- PASS summary: eligible, checked in, not checked in, percentage, categories, sessions
- PASS filter: not checked in
- PASS search by name
- PASS a "%" search is literal, not a wildcard
- PASS pagination
- PASS filter by session
- PASS page size capped at 100
- PASS staff cannot export personal data (403)
- PASS CSV export: neutralised formula, no-store
- PASS Excel export is a workbook
- PASS Excel export has no formula cells
- PASS another conference's convenor cannot read this dashboard (403)

**certificates** (39/39)

- PASS convenor marks a session as required for the certificate
- PASS eligibility explanation names the missing required session
- PASS participant sees their own explanation (without stored evidence)
- PASS certificate progress tells the participant which session is missing
- PASS staff cannot issue certificates (403)
- PASS 4 simultaneous generate requests: no duplicates, a1 issued once, a2 not
- PASS evidence and file fingerprint stored with the certificate
- PASS verification ID is 32 random URL-safe characters
- PASS convenor downloads the PDF; its SHA-256 equals the recorded fingerprint
- PASS QR code in the generated PDF decodes to <APP_URL>/verify/<verification ID>
- PASS PDF metadata carries the verification ID
- PASS public verification: valid, minimal fields
- PASS no e-mail, ids, evidence or notes in the public answer
- PASS public verification is not cached and not indexed
- PASS a local lab certificate is flagged as a local demonstration
- PASS forged verification ID: unrecognized
- PASS malformed ID: unrecognized without a lookup
- PASS the internal database id does not verify anything
- PASS the existing /api/verify answer keeps its shape
- PASS manual issue without a reason: 400
- PASS staff cannot issue manually (403)
- PASS manual issue to someone outside this conference: 404
- PASS 5 simultaneous manual issues for one person: 1 created, 4 refused (409)
- PASS override stored with its reason and basis
- PASS staff cannot reissue (403)
- PASS 3 simultaneous reissues of one certificate: 1 replacement, the rest refused
- PASS exactly one valid certificate for the key; the old row kept as revoked
- PASS the replaced certificate verifies as revoked and superseded (not as the replacement)
- PASS the replacement has a new ID, version 2 and the corrected name
- PASS history shows both versions and the events
- PASS bulk generate does not re-create revoked certificates
- PASS convenor revokes the replacement
- PASS revoked certificate no longer verifies as valid; reason not disclosed
- PASS revocation records who
- PASS recipient notified in the app
- PASS recipient downloads their released certificate
- PASS another participant cannot download it (403)
- PASS a user of another conference cannot download it
- PASS another conference's user cannot list these certificates

**qa** (36/36)

- PASS registered attendee asks in the live session
- PASS the same question twice is refused (409)
- PASS a pending registration cannot ask (403)
- PASS HTML in a question is stored as plain text
- PASS audience sees an anonymous question without a name
- PASS moderators see who asked an "anonymous" question (as the UI states)
- PASS an attendee cannot moderate (403)
- PASS staff without the moderation right cannot moderate (403)
- PASS a chair cannot moderate another session (403)
- PASS another conference's convenor cannot moderate (404/403)
- PASS ...not even through this conference's URL (403)
- PASS chair turns on approval before display
- PASS new question waits for approval
- PASS others do not see a pending question
- PASS the asker sees their own pending question
- PASS a pending question cannot be voted on (404)
- PASS a pending question cannot be highlighted (400)
- PASS moderator sees the pending count
- PASS chair approves it
- PASS approved question now visible to everyone
- PASS 9 simultaneous upvotes from 3 people: count 3, 3 rows, no lost update
- PASS cannot upvote your own question (400)
- PASS remove your own vote
- PASS chair highlights the question
- PASS highlighted question is listed first
- PASS mark as answered sets the answered time
- PASS chair closes the Q&A
- PASS asking in a closed room: 403
- PASS voting in a closed room: 403
- PASS back to the schedule: open again
- PASS moderation history lists approvals, highlights and answers
- PASS Q&A export: anonymous stays anonymous, formulas neutralised
- PASS attendee cannot export (403)
- PASS projector view: approved questions only, no names at all
- PASS attendees cannot open the projector view (403)
- PASS a session of another conference is not reachable (404)

**polls** (37/37)

- PASS an attendee cannot create a poll (403)
- PASS a poll needs two options (400)
- PASS duplicate options refused (400)
- PASS chair creates a draft poll; HTML stripped
- PASS a draft can be edited
- PASS audience does not see a draft
- PASS chair opens voting
- PASS an opened poll cannot be edited (409)
- PASS database trigger refuses to change options of an opened poll
- PASS only one open poll per session (409)
- PASS audience sees the open poll without totals (results after close)
- PASS vote recorded with confirmation
- PASS second vote refused when changes are not allowed (409 already_voted)
- PASS two answers on a single-choice poll: 400
- PASS an option of another poll: 400
- PASS pending registration cannot vote (403)
- PASS another conference's attendee cannot vote (403)
- PASS 6 simultaneous votes by one person: exactly 1 ballot, 1 vote
- PASS several participants voting at once: all recorded
- PASS moderator sees live totals; totals match the ballots
- PASS no voter identities in any poll answer
- PASS chair closes voting
- PASS after closing, the audience sees the totals and their own choice
- PASS vote after closing: 409 poll_closed
- PASS a closed poll cannot be reopened (409)
- PASS database trigger refuses to reopen a closed poll
- PASS closing during voting: no vote recorded after the close; every request answered 200 or 409
- PASS ...and one vote per ballot on the single-choice poll (vote changes replaced, not added)
- PASS more than the allowed choices: 400
- PASS multiple choice, then a permitted change replaces the earlier choices
- PASS hidden results: the audience sees no totals
- PASS projector respects hidden results too
- PASS after switching to live results, the projector shows totals
- PASS poll export has totals only
- PASS an opened poll cannot be deleted (kept as a record)
- PASS convenor sees the poll history of the session
- PASS poll actions audited

**demo** (18/18)

- PASS 01 participant registers
- PASS 02 registration confirmed by the existing workflow (free conference)
- PASS 03 participant receives a digital QR ticket
- PASS 04 authorised staff scans the ticket
- PASS 05 duplicate scan prevented
- PASS 06 participant attends a session (session check-in)
- PASS 07 participant submits a question (held for moderation)
- PASS 08 moderator approves the question
- PASS 09 other participants upvote it
- PASS 10 moderator creates and opens a poll
- PASS 11 participants submit votes
- PASS 12 live results displayed (projector view)
- PASS 13 attendance eligibility evaluated (eligible)
- PASS 14 authorised certificate issued
- PASS 15 participant downloads the certificate
- PASS 16 certificate QR (decoded from the PDF) verifies as valid
- PASS 17 authorised staff revokes the synthetic certificate
- PASS 18 verification now shows revoked

**enumeration** (1/1)

- PASS bulk guessing of verification IDs is rate limited (429 after 60 attempts)

## Addendum 2026-12-16 (after the database optimisation)

| Suite | Result | Notes |
|---|---|---|
| Feature API / security / concurrency / demo (`node scripts/test-lab/feature-api.mjs`) | **198/198** | fresh lab DB with all 4 change files; application account with **exactly** the post-`feature-grants` live rights (UPDATE 73 tables, DELETE 24); 0 privilege errors |
| Node/PHP contract, changed modules (15 scenarios) | **15/15 identical** | scenario 115 fixed (fixture: e2e-conf's seeded end date 12-14 → 409 `conference_ended`; now runs around today) |
| PHPUnit | **101/101** | includes LiveCacheTest (8 new tests) |
| Migration round trip (4 files) | PASS | 71 tables identical structure + checksums after rollback |
| Data-preserving rollback | 14/14 PASS | `scripts/test-lab/feature-rollback-test.sh` |
| 250 concurrent users (12-15 19:22) | 7/7 checks | 0 deadlocks; latency not representative (4 × `php -S`) |
| Query plans at 1k / 10k participants (12-15) | recorded | CONFERENCE_FEATURES_DATABASE_REPORT.md §3 |
| Frontend tsc / ESLint / Vitest / build, candidate image, image scan, browser suite (Chromium/Firefox/WebKit), PITR drill, Redis integration, live-backup rehearsal of the final files | **not run** | free memory 0.6–1.1 GB on 12-16 (≥ 4 GB needed) |
| Physical phone-camera scan | **not run** (needs the owner and a phone) | instructions: QR_ATTENDANCE_GUIDE.md and the 12-16 final report |

## Addendum 2026-12-16 (evening): implemented vs. verified

| Item | Implemented | Verified | How / where still to verify |
|---|---|---|---|
| Schema-change tracking and runner | yes | lab: runner 18/18, manifest round trip, migration round trip (71 tables identical); live: read-only status 2 of 7 | container apply on the test copy (plan 13b) |
| Least-privilege definition (`app-privileges.txt`, `cms.sh grants`) | yes | consistency check PASS; lab 198/198 under the same rights | `cms.sh grants` on Linux |
| Monitoring labels + `LiveFeatureServerErrors` | yes | nginx map test 14/14, promtool 15 rules | new gateway image (plan 7, 14) |
| Monitoring accounts required on the server | yes | `docker compose config` resolves restricted accounts; missing password refuses | Linux rehearsal |
| `cms.sh` stop/restart/health/email/grants/monitor-accounts/schema/schedule; SITE guard | yes | `bash -n`; SITE guard logic on 7 values | Linux rehearsal (plan, "Linux checks") |
| Frontend fixes (live polling stale answer/resume, camera start race, upvote race, moderator unsaved-changes) | yes | **not compiled, not run** | plan 2–5, 14–17, 20 |
| Browser spec `conferenceFeatures.spec.ts`; Firefox/WebKit selection | yes | **not run** | plan 14–16 |
| UAT scenarios (31 new) | yes | tracker regenerated, result fields empty | testers |
| Documentation, diagrams, role matrix, checklists | yes | reviewed against code (several claims corrected: session check-in also `schedule.manage`; no nginx rate limit; Secure cookie = production mode; e-mail duplicate rule) | owner review |
