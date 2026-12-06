# Technical viva: likely questions and answers

Answers match the code on branch `php-backend` (December 2026). Details: `docs/ARCHITECTURE.md`, `SECURITY_AUDIT.md`,
`EMAIL_SYSTEM_GUIDE.md`, `LOAD_TEST_REPORT.md`.

## Architecture

**1. Why a modular monolith and not microservices?**
One team, one database, strongly related data (a review belongs to a submission belongs to a conference). A monolith keeps
transactions simple (a decision, its audit row and its email are written in one database transaction) and is easy to run.
It still scales: identical copies run behind nginx, sharing MySQL, Redis and file storage (398 req/s with two copies on one
PC). Microservices would add network calls, distributed transactions and operations work without a measured need.

**2. Why did you move from Node/Express to PHP?**
The project's target hosting and the team's skills favoured PHP/Laravel. The move was done endpoint by endpoint with a
contract test suite (88 scenarios) that sends the same requests to the old Node API and the new PHP API and compares the
answers and the database effects. Node is kept frozen in `server/` as the reference.

**3. What does a request go through?**
nginx gateway → PHP-FPM copy → kernel: security headers, origin check for writes, session lookup by token hash, view-as
read-only guard → router → rate limit → input validation (Zod-like `Z` schemas) → permission guard (conference scoped) →
service with parameterised SQL inside a transaction → JSON response. (`docs/ARCHITECTURE.md` section 3.)

**4. How do several application copies share state?**
Sessions are rows in MySQL (any copy can validate a cookie), files are in S3-compatible storage, rate-limit counters are in
Redis. Background jobs use row locks and unique keys, so running them on several copies is still safe.

**5. What happens if one copy crashes?**
nginx retries the request on another copy (`fastcgi_next_upstream`) and Docker restarts the crashed one. Measured: one copy
killed during load, 315 requests OK, 0 failed. All copies are on one computer, so this is not high availability.

## Data

**6. How is data integrity guaranteed?**
In the database, not only in code: foreign keys, unique keys (e.g. one registration per person per conference), checks and
14 triggers. Writes that belong together run in one transaction. Concurrent requests are serialised with `SELECT … FOR
UPDATE`. Test: 10 simultaneous registrations by one person create exactly one.

**7. How do you handle time zones?**
Everything is stored in UTC (each connection sets `time_zone='+00:00'`). Each conference has its own time zone; deadlines,
emails and the programme are shown in it using shared helpers on server and client.

**8. Why can the application not drop a table even if it is hacked?**
Its MySQL account has only SELECT/INSERT and UPDATE/DELETE on data tables, no schema rights, and cannot UPDATE or DELETE the
audit log.

## Security

**9. How do sessions work and why not JWT in localStorage?**
A random token in an `HttpOnly`, `SameSite=Lax` (and `Secure` in production) cookie; the server stores only its SHA-256.
JavaScript cannot read it (XSS cannot steal it), and it can be revoked server-side (password reset ends all sessions).

**10. How do you prevent CSRF?**
`SameSite=Lax` cookies plus an exact allow-list check of the `Origin` header on every state-changing request; a request
from another origin or without an origin gets 403 (tested in `scripts/security-probe.mjs`).

**11. SQL injection and XSS?**
All SQL uses `?` parameters; search input is escaped for `LIKE`. React escapes output; the API answers with a strict CSP;
the email renderer HTML-escapes every value; bulk-email HTML is sanitised to safe tags and http/https/mailto links.

**12. How do you stop one organiser seeing another conference's data?**
Every conference route checks the permission in *that* conference (`Guards::assertConferencePermission`) and loads records
with the conference id in the query, so an id from another conference returns 404/403. Tested for members, email log,
registrations, submissions and audit log.

**13. How are uploaded files protected?**
Size limits, content sniffing (a disguised file is refused), private and public areas; private files only through routes
that check permissions; storage refuses unsigned requests. Tested: a 19 MB paper, a disguised file, private access without
sign-in.

**14. How are invitation and reset links secured?**
32 random bytes, only the hash stored, expiry (7 days / 1 hour), consumed atomically so two simultaneous uses cannot both
succeed, never logged, redacted in the email log after sending.

**15. How do you prevent brute force and email abuse?**
Rate limits in Redis shared by all copies (sign-in, forgot password per IP and per address, uploads, email triggers);
equal-time responses for unknown accounts; a platform-wide daily email budget; outside production only allow-listed
recipients; test databases can never send.

## Email

**16. How does email work and how do you avoid duplicates?**
Emails are rows in `email_logs`, written in the same transaction as the action. One worker claims rows with `FOR UPDATE
SKIP LOCKED`, so two workers never take the same row (tested: 60 emails, 3 workers, each delivered once). A timeout after
the request reached Brevo is not retried automatically, because Brevo may have accepted it.

**17. What happens when Brevo refuses?**
Failures are classified: a bad recipient fails for good; a temporary problem is retried after 2, 4, 8, 16 minutes; a
refusal of the whole account (IP not authorised, bad key, outage) leaves messages queued without using attempts and pauses
the worker. The email page shows "Accepted by provider" separately from "Delivered", which only Brevo's webhook can confirm.

**18. Why did a convenor invitation stay "Queued" with no error?**
The operational Docker copy's worker was deliberately off until the cutover, and convenor invitations are sent by the
worker. Found from the row, the worker log and the configuration; database, time zone and Brevo were ruled out.

## Testing and operations

**19. How did you test?**
PHPUnit (91), Vitest (152), Playwright browser tests (22 files, one worker), the PHP-vs-Node contract suite (88 scenarios),
and integration scripts on a separate Docker test copy: resilience (22 checks), email (101), security probe, invitation in a
real browser; k6 load tests. All on synthetic data; scripts refuse to run against the operational copy.

**20. What did load testing show?**
XAMPP-style single server: 21 req/s with p95 3.9 s at 100 users. Docker, two copies: 398 req/s, p95 887 ms at 500 users,
0 % errors; MySQL CPU became the limit. Query fixes found by measurement: "my submissions" 41 ms → 0.7 ms.

**21. How do you back up and recover?**
`backup-live.bat` dumps the database and files with checksums and proves each backup by restoring it into a separate MySQL
and comparing. Restore asks first. XAMPP is kept as a rollback copy with its own script.

**22. How was the switch from XAMPP to Docker made safe?**
A dry-run check (Brevo, data comparison, unsent email, running jobs), then the cutover: stop XAMPP, compare data again,
backup and restore-test, enable exactly one worker with a start time so no old email is resent, block XAMPP's worker.

## Limitations (be honest)

**23. Is it production ready?**
Not yet: it runs only on one PC; links point to localhost; the sender is a gmail.com address; there is no off-site backup or
external monitoring; the Brevo webhook needs a public HTTPS address. The plan is in `DEPLOYMENT_GUIDE.md` section 8.

**24. What would you improve next?**
Public deployment with a verified sender domain and webhook, automatic off-site backups, Devanagari fonts in PDFs,
server-side pagination for the members list, and a committed synthetic schema package so new members can start faster.
