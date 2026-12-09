# Retention of the audit and email logs, and erasure of one person's data (2026-12-09)

Status: **prepared and tested on the test copy; nothing applied to the operational database, nothing deleted.**
Tool: `scripts\db-hardening.ps1` (reports are read-only; every change needs `-Apply`, and on the live copy a
verified backup from the last two hours).

## 1. Retention policy (proposal for the owner to decide)

| Data | Holds | Proposal | Why |
|---|---|---|---|
| `email_logs` | recipient address, subject, template values, delivery status | **12 months** after queueing, then delete or pseudonymise | needed for support and bounce questions about recent mail; older rows only hold personal data |
| `audit_logs` | who did what, old/new values (may hold names and emails), IP, browser | **24 months**, then redact values/IP/browser and keep action + time + entity | accountability for at least two conference cycles; the action trail stays, the personal content goes |
| `auth_sessions` | IP, browser | expired sessions are already purged daily (`SessionCleanup`) | – |
| backups | everything above | newest 14 complete + the 5 marked `KEEP.txt` | a deleted row lives on in backups until they rotate out; a `KEEP` backup keeps it indefinitely |

Current size (2026-12-09, `retention-report`): live has 18 audit rows (oldest 2026-12-03) and 6 email-log rows, so
there is nothing to remove for at least 12 months. **Recommendation:** decide the periods now and apply them by
hand once a year with the reports below, rather than building an automatic deletion job.

Check: `scripts\db-hardening.ps1 -Live retention-report` (counts by age, read-only).

## 2. Erasure of one person's data on request

### What the application already does, and its gap

Super Admin → Users → **Anonymise** replaces the account's name, email and contact details, deactivates it and revokes
its sessions. It does **not** touch the other places the person appears (authorships, invitations, email log, …), and
it writes an audit entry whose `old_values` is the **complete previous profile**. Because the audit log is append-only
(triggers `audit_logs_no_update` / `audit_logs_no_delete` refuse every change, even by root), that copy cannot be
removed through the application. A code change to record only *which* fields were cleared is recommended (owner
decision: it alters what the Node-parity contract compares for `user.anonymize`).

### Where a person's data is stored (from the schema)

`users`; `auth_sessions` (IP, browser); `audit_logs` (values, IP, browser); `email_logs` (address, subject, template
values); `bulk_email_recipients`; `conference_invitations`; `submission_authors` (name, email, affiliation, ORCID);
`conference_feedback`, `suggestions` (name, email); `committee_members`, `conference_speakers` (public profiles);
`certificates` (name; the issued PDF also contains it); files in storage (profile and speaker photos, submitted papers).

### Procedure (all steps logged; owner approval per request)

1. Verify the request (identity of the requester), and check legal holds (e.g. accepted papers that must stay
   attributed, issued certificates). Record the decision outside the database.
2. `backup-live.bat` (verified backup; required by the script).
3. Report, read-only: `scripts\db-hardening.ps1 -Live erasure-report -Email person@example.org`
4. Dry run: `scripts\db-hardening.ps1 -Live erase-person -Email person@example.org`
5. Apply: same with `-Apply`. In one transaction it anonymises the account (exactly like the Anonymise button) and
   replaces name/email/contact details in the tables listed above with `Anonymised …` and an
   `anon+…@anonymized.invalid` address. Then it suspends the two audit-log triggers, redacts this person's audit
   entries (values → `{"redacted": true}`, IP and browser removed; action, time and entity stay), and **restores the
   triggers with their original owner, always, also on error** (checked: the total trigger count must be unchanged,
   or the script stops with a red message). Finally it adds one audit entry `user.erase` without personal values.
6. By hand: delete the person's profile/speaker photo files from storage, and regenerate or withdraw certificates
   whose PDF carries the name, if the request covers them.
7. Backups: the person remains in backups until those rotate out (14 days), except `KEEP` backups; note this in the
   reply to the requester, or remove the person from the `KEEP` backups as a separate, approved step.

Administrator accounts are refused (remove admin access first). The erasure cannot be undone except by restoring the
backup from step 2.

### Test (test copy, synthetic person `lc-author-mxgbb5mu@example.com`, created by `scripts/lifecycle-check.mjs`)

| Check | Result |
|---|---|
| Before | 1 session, 7 audit entries as actor + 2 about the person, 8 email-log rows, 1 authorship, 2 memberships, 1 registration |
| After | account anonymised; **0 rows anywhere still hold the address** (users, authors, email log, invitations, audit values) |
| Audit entries of the person | 8 of 8 redacted (values and IP removed) |
| Triggers | 14 of 14 restored; `audit_logs_no_update` / `_no_delete` owned by `cms_scale_owner@localhost` as before; UPDATE and DELETE on `audit_logs` refused again ("The audit log cannot be changed.") |
| New audit entry | `user.erase`, entity `users`, no old/new values |
| Sign-in of the erased person | 401 |
