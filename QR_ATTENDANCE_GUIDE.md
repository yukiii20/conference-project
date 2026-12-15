# QR attendance guide

Who does what: **participants** show their ticket; **staff** scan; **convenors and managers** watch the dashboard,
correct mistakes, revoke or reissue tickets and set session rules. Technical details: `CONFERENCE_FEATURES_ARCHITECTURE.md`.

## Participants: your ticket

- Your ticket appears in **My ticket** (portal) and at `/c/<conference>/ticket` once your registration is confirmed.
  Free conferences confirm at once; paid ones after the organisers accept your payment (unchanged).
- The QR code holds only a random code: no name, e-mail or other personal data. You can print it, save the page
  (it works offline) or e-mail it to yourself (at most 3 times an hour).
- If the organisers **revoke** your ticket, the QR disappears and the reason is shown; ask the registration desk.
  If they **issue a new ticket**, older printouts and screenshots stop working; open My ticket for the new one.

## Staff: scanning

Attendance → Check-in (or your staff section). Three ways in:
1. **Scan with camera** — works on HTTPS sites and on `localhost`. If the browser asks, allow the camera. If you
   refused it, allow it in the browser's site settings; the panel says so.
2. **Upload QR image** — a photo or screenshot of the ticket.
3. **Enter ticket code** — type the code printed under the QR or search by name. Use this when no camera works.

What the result means:

| Message | Meaning | What to do |
|---|---|---|
| Checked in (green) | recorded with the server's time | let them in |
| Already checked in | this person was already checked in today (or in this session) | nothing is recorded twice |
| Ticket revoked | the organisers withdrew this ticket (reason shown) | send them to the registration desk |
| Old ticket | the ticket was replaced by a newer one | ask for the current ticket in My ticket |
| Wrong conference | the ticket is for another conference | — |
| Not confirmed | payment or approval still pending | registration desk |
| Outside check-in time | this session only accepts scans near its time | — |
| No connection | nothing was recorded | try again; a retry of the same scan is recognised and never counted twice |

A QR code alone never checks anyone in: only a signed-in member of staff of that conference can. Two devices
scanning the same ticket at the same moment record one check-in.

## Session attendance

- Turn session scanning on for the whole conference in its settings (unchanged), or per session in Attendance →
  Session attendance → **Settings**: on, off, or "same as the conference".
- **Only accept scans near the session time**: from N minutes before the start to M minutes after the end, by the
  server's clock (a phone's clock is never used).
- **Required for the participation certificate**: participants must attend that session to qualify.
- Session chairs can record attendance in their own sessions; staff in any session.

## Convenors: dashboard, list, export

Attendance tab, top: eligible (confirmed) registrations, checked in, not checked in, attendance %, check-ins today,
by category, by day, per session. Totals refresh every 30 seconds while the page is open.
The list below searches by name, e-mail or ticket code and filters by status, category, session and day, 25 per page.
**Export CSV / Excel** gives the same filtered list. Exports contain e-mail addresses: keep them private and delete
them when no longer needed. Text in exports can never run as a spreadsheet formula.

## Corrections, revocation, reissue

In the list, **Correct / ticket** on a person:
- **Mark as attended** (a conference day or a session) or **Remove a wrong check-in**. Nothing is deleted: a removed
  check-in is kept as "voided" and no longer counts anywhere (dashboard, reports, certificates). A genuine scan later
  counts again.
- **Revoke ticket**: the QR stops working at once and the participant sees the reason.
- **Issue a new ticket**: a new QR replaces the old one (use after a lost phone, a shared screenshot, or to undo a
  revocation). The participant is notified in the app.
- Every action needs a reason; it is recorded with your name in "Recent corrections" and the activity log.
  Only convenors and managers can do this; staff can scan but not correct.
