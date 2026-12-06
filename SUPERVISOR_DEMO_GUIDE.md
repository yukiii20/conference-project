# Supervisor demonstration guide (about 25 minutes)

Use the **test copy** (synthetic data, emails caught locally) so no real person's data is shown and no real email is sent.
Questions and answers for the viva: `VIVA_QUESTIONS.md`. Architecture: `docs/ARCHITECTURE.md`.

## Before the meeting (10 minutes)

1. Close other programs (the demo needs about 3 GB of free memory).
2. `start-scalable.bat` → wait for "Ready: http://localhost:8090". Optional monitoring: `start-scalable.bat -Monitoring`
   (Grafana http://localhost:3001, user `admin`, password `GRAFANA_PASSWORD` in `%LOCALAPPDATA%\ConferenceCMS\scalable\scalable.env`).
3. Open three browser windows (use one normal and two private windows, so the sign-ins stay apart):
   - http://localhost:8090/super-admin/login — `e2e-admin@example.com`
   - http://localhost:8090/c/e2e-conf/login — `e2e-convenor@example.com` (role Convenor)
   - http://localhost:8026 — the email catcher (Mailpit)
   Password for the synthetic accounts: `Str0ng!Pass1`. Also prepared: `e2e-author@example.com` (author),
   `e2e-reviewer@example.com` (reviewer), `e2e-manager@example.com`, `e2e-staff@example.com`.
4. `status-scalable.bat` (or `scripts\scalable.ps1 status`) shows every container healthy.

## The demonstration

| # | Show | Point out |
|---|---|---|
| 1 | Public conference page `/c/e2e-conf` | public discovery, programme, registration entry; works on a phone (narrow the window) |
| 2 | Super Admin: dashboard, Conferences > New conference, Create convenor | one platform, many conferences; convenor invitation |
| 3 | Mailpit: the invitation email; open the link, set a password | queued email + worker; one-time link (try it twice: refused) |
| 4 | Convenor: Settings (dates, tracks), Members > Invite reviewer | conference roles and permissions; invitation email in Mailpit |
| 5 | Author window: submit a paper (PDF) | private files; validation; confirmation email |
| 6 | Convenor: assign the reviewer; reviewer window: write the review; convenor: decision | review workflow; decision email |
| 7 | Programme: rooms, sessions, schedule a presentation | schedule-change emails, calendar feed |
| 8 | Registration and payment receipt → confirm → QR ticket → check-in | duplicate registrations impossible (database unique key) |
| 9 | Certificates: release, then the public verification page | tamper-proof verification link |
| 10 | Reports / exports, Activity log | every change audited; exports in Excel/CSV/PDF |
| 11 | Super Admin > Email log: status tiles, Details with preview | "Accepted by provider" is not "Delivered"; tokens hidden in previews |
| 12 | Resilience (terminal): `docker stop cms-scalable-app-<n>` for one copy, keep clicking | the other copy answers; Docker restarts it. `docker ps` shows the copies |
| 13 | Grafana dashboard (optional) | requests, response time, email queue, worker heartbeat |
| 14 | Security (optional): sign in as author and open the convenor URL | 403 from the server, not just a hidden button |

## If something goes wrong

| Problem | Fix |
|---|---|
| A page says the server is restarting | wait 10 seconds; `restart-scalable.bat` |
| Sign-in says "too many attempts" | wait 15 minutes, or (test copy only) `docker exec cms-scalable-redis-1 sh -c 'REDISCLI_AUTH=$REDIS_PASSWORD redis-cli FLUSHALL'` |
| No email in Mailpit | the worker runs every 10 seconds; `scripts\scalable.ps1 logs -Service worker` |
| Out of memory | stop monitoring (`stop-scalable.bat`, then start without `-Monitoring`) |

**Do not demonstrate on http://localhost:8080** (the operational copy with real data and real Brevo email) unless you
mean to.
