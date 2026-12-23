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

## What each scanner answer means (for desk staff)

| Banner | Meaning | What to do |
|---|---|---|
| **Checked in** (green) | recorded for today (or this session) | let the person in |
| **Already checked in** (amber) | this person was already recorded today / in this session; nothing new was stored | let them in; no action |
| **Ticket revoked** (red) | an organiser revoked this ticket (the message gives the reason) | send the person to the registration desk |
| **Old ticket** (amber) | a newer ticket replaced this one (lost phone, shared screenshot) | ask for the current ticket in "My ticket" |
| **Outside check-in time** (amber) | the session's check-in window (server clock) is closed or not open yet | follow the organiser's rule; an organiser can add attendance later as a correction |
| **Wrong conference** (red) | the ticket belongs to another conference or is not confirmed here | send to the registration desk |
| **Not allowed** (red) | your account may not record attendance here | ask a convenor for the staff role or the session chair |
| **Not found** (red) | the code is not a ticket (any other QR code, a typo) | try **Enter ticket code** or search by name |
| **No connection** (red) | the answer did not arrive; **nothing was recorded** | scan again: the retry is recognised, so it never counts twice |
| camera messages | permission refused / no camera / camera busy / not HTTPS | use **Upload QR image** or **Enter ticket code** |

## Physical phone-camera test (owner; not yet done)

Browsers allow the camera only in a **secure context**: an `https://` address with a trusted certificate, or
`http://localhost`. Do **not** expose this computer's CMS through a public tunnel (the only exception is the
owner-approved demonstration tunnel to the UAT practice copy, UAT_DEMO_ACCESS.md). Choose one:

- **Android + USB (simplest, nothing exposed):** enable USB debugging, connect the phone, run
  `adb reverse tcp:8090 tcp:8090` (the UAT test copy) and open `http://localhost:8090` in Chrome on the phone. For the
  phone this is localhost, so the camera is allowed.
- **Any phone on the same Wi-Fi with HTTPS:** the Caddy rehearsal (PUBLIC_DEPLOYMENT_PLAN.md) with its local
  certificate authority. Install Caddy's root certificate on the phone, use the test copy only, and remove the
  certificate afterwards.
- **After the public deployment:** the real `https://` address, which needs no extra step.

Checklist (UAT copy with the feature candidate, synthetic accounts only):
1. Staff signed in on the phone → Check-in desk → **Start camera** → the browser asks for the camera → allow.
2. Show Attendee 1's ticket on another screen: **Checked in** within about 2 s. Scan again: **Already checked in**.
3. Printed ticket on paper (A4 and a small badge), in dim light and at an angle: still decodes.
4. Revoke the ticket on a computer, then scan: **Ticket revoked**. Reissue, scan the old one: **Old ticket**; the new one: checked in.
5. Deny the camera permission (browser site settings), reload: the permission message appears and **Enter ticket code** works.
6. Switch to aeroplane mode, scan: **No connection**, nothing recorded; reconnect and scan: checked in once.
7. Leave the scanner page while the camera is starting: the camera light goes off (fixed 2026-12-16).
8. With the camera on, tap **Switch camera**: the other camera starts (front ↔ rear) and still scans; **Stop camera**
   turns the camera light off (added 2026-12-20, R-4).
9. Record phone model, browser and result in UAT_TRACKER.xlsx (C-2, Q-2). Do not write a result before doing it.
