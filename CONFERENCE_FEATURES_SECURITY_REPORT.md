# Conference features: security report

Scope: the attendance, certificate and live Q&A/poll changes on branch `conference-features`. Method: code review of
every changed path plus targeted tests against the lab API with an application database account restricted exactly
like the live one (SELECT/INSERT on the database, UPDATE on every table except `audit_logs`, DELETE only on the
keep-list + the three poll tables). No privilege error occurred in any test. This is not an independent penetration
test. Test names refer to `CONFERENCE_FEATURES_TEST_REPORT.md`.

| Threat | Control | Evidence |
|---|---|---|
| Forged QR tickets | token = 48 random URL-safe characters (≈ 288 bits) from a CSPRNG, unique index; a token is only a lookup key | forged random token → 404; SQL-shaped token → 404, no error |
| Predictable identifiers | ticket tokens and certificate verification IDs are random; internal UUIDs do not verify anything; registration numbers are sequential but only usable by signed-in staff of that conference | "internal database id does not verify anything"; "attendee cannot use the scanner" |
| Personal data in the QR | the QR holds `APP_URL/checkin/<token>` (tickets) or `APP_URL/verify/<id>` (certificates) only | ticket and PDF QR contents decoded in tests |
| QR possession ≠ authority | every scan requires a session with `attendance.record` (or the session's chair / schedule manager) at the conference the session is bound to | anonymous 401, attendee 403, other-conference staff 403 |
| Revoked / replaced tickets | `ticket_revoked_at` checked in lookup, desk and session check-in and manual check-in; reissue rotates the token; retired tokens stored only as SHA-256 | 410 `ticket_revoked` / `ticket_replaced`; QR images 410 while revoked; "retired token stored only as SHA-256" |
| Repeated / simultaneous scanning | unique keys (registration + day; session + person) inside a transaction; idempotent retries via `request_id` bound to the same staff member | 12 parallel scans → 1 row; replay by another person refused |
| Cross-conference / cross-session access | session cookie bound to one conference (`SessionScope`); every query scoped by the conference in the path; sessions, questions, polls, options and registrations re-checked to belong to it; composite foreign keys (`session_id, conference_id`), vote option must belong to the poll | other-conference convenor 403/404 on dashboard, corrections, moderation; session of another conference 404; option of another poll 400 |
| Unauthorised corrections | `registration.manage` only (convenor, manager); mandatory reason; no DELETE grant needed (void, not delete) | staff 403; no reason 400; audited count == correction rows |
| Certificate enumeration | 192-bit IDs; 60 checks per 10 minutes per address on both verify endpoints; malformed IDs rejected without a query | 429 after 60; "malformed ID: unrecognized without a lookup" |
| Forged verification IDs | lookup by exact unique token only | "unrecognized" |
| Revoked certificates | status `revoked` never verifies as valid; a replaced certificate says "replaced" and never validates the replacement (new ID) | tests "revoked … no longer verifies", "replaced … not as the replacement" |
| Unauthorised issuance | `certificate.manage`; manual issue requires membership/registration in the conference and a reason | staff 403; outsider 404; no reason 400 |
| Duplicate issuance | unique key on issued certificates + counter row lock; automatic issue skips existing and revoked keys | 4 parallel generations, 5 parallel manual issues, 3 parallel reissues |
| Information exposure in verification | public answer: name, type, number, conference, issuer, dates, status only — no e-mail, ids, evidence, notes, revocation reason; `no-store`, `X-Robots-Tag: noindex`, page `noindex` meta | "no e-mail, ids, evidence or notes" |
| Poll manipulation / duplicate voting | ballot primary key (poll, user); poll row `FOR SHARE` then ballot lock; triggers (open only, single choice, max choices, options frozen, no reopen); confirmed registration required | parallel votes by one person → 1 ballot; trigger tests via direct SQL; vote after close 409 |
| Individual votes | API returns only per-option totals and the person's own choice; exports are totals only | "no voter identities in any poll answer"; poll export |
| Unauthorised moderation | existing rule: `audience.moderate` or the session's chair (also for polls, display, history, export) | attendee 403, staff 403, chair of another session 403, other conference 403 |
| Anonymity overclaim | UI says "Hide my name from other participants … moderators can still see who asked"; projector and display API send no names at all | display test: no name fields |
| Stored / reflected XSS | questions, poll questions and options pass `ArchiveService::plainText` (tags removed) and are rendered by React as text; no `dangerouslySetInnerHTML` added; verification ID input validated client- and server-side | HTML stripped in question and poll tests |
| SQL injection | parameterised queries only; dynamic SQL limited to fixed column lists, integer page sizes and validated enums; LIKE wildcards escaped | SQL-shaped token; "%" search literal |
| CSRF | unchanged: `SameSite=Lax` session cookie + origin check on every state-changing request; all new writes are POST/PUT/PATCH/DELETE | lab client sends the allowed Origin; the existing origin tests still pass (PHPUnit) |
| Spreadsheet formula injection | CSV: `Support\Csv` prefixes `= + - @ tab CR` with `'`; XLSX: every text cell written as explicit string | export of a name starting with `=HYPERLINK(` neutralised; workbook has no formula cells |
| Rate-limit bypass | per-address limits on verification; per-person limits on live views (90/min), votes (60/10 min), questions (existing 20/10 min + 15 s spacing + 5 per session); counters in APCu/Redis/file store as before | enumeration test; sign-in limit observed during testing |
| Exported personal data | attendee export needs `report.view` (not staff); `no-store`; UI warns to store and delete exports securely | staff export 403 |
| Database privileges | prepared, not applied: `db-hardening.ps1 feature-grants` (UPDATE on 9 tables, DELETE on 3 poll tables only); root restrictions and audit-log protections unchanged | lab account with exactly these rights passed all tests |

## Residual risks and limitations

- A participant's offline-saved ticket page can still show an old QR after revocation; scanning it is refused.
- Registration numbers (ticket codes) are sequential; manual entry is limited to authenticated staff, so this does not
  allow check-in by itself, but a code should not be treated as secret.
- The verification page discloses the recipient's name (as before) to anyone holding the ID; the privacy notice
  should say so (PRIVACY_NOTICE_DRAFT.md is still a draft).
- Rate limits are per address; many addresses could still guess slowly; at 2^192 possible IDs this is not practical.
- No independent penetration test; browser-level checks (CSP, camera behaviour on devices) not re-run (see test report).
- Certificates issued while `APP_URL` is not public HTTPS carry a demonstration band and cannot be verified by others.

## Addendum 2026-12-16

- Least privilege tightened: `feature-grants` no longer grants UPDATE on `session_poll_options` (no code path updates
  it). Verified by running the whole feature suite (198/198) with the exact proposed live rights; no privilege error.
- New database-level rules (defence in depth): revoked certificates cannot become valid again, certificate numbers and
  verification IDs are immutable, replacements must correct a revoked certificate of the same person/purpose,
  deleted questions cannot be restored or moved (triggers).
- LiveCache keys contain only conference/session/poll ids; cached values contain no tokens, e-mail addresses or voter
  identities; result visibility is applied after reading from the cache, so hidden poll results are never sent.
- Public verification returns only the fields listed in CONFERENCE_FEATURES_DATABASE_REPORT.md §8 (no e-mail, user id
  or revocation reason). Monitoring accounts cannot read any new table.
- Rollback after release cannot silently delete records: the guard requires a verified archive first.
