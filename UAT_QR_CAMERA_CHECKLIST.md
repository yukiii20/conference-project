# QR camera checklist (real cameras, synthetic tickets)

Prepared 2026-12-23 for the final release candidate. **Nothing here has been done yet.** Only a person holding a real
phone or tablet can do these checks; write a result only after doing the check. Record each line in UAT_TRACKER.xlsx
(scenarios QC-1 … QC-9; one row per device, or copy the row) or in the table in §4.

**What was automated before (not a substitute):** the server-made ticket images were decoded by the same decoder the
scanner uses (ZXing-JS, 200/200 after FV-11), the desk API answers were tested for every ticket state, and the camera
start/stop/switch logic ran against a *stubbed* camera in Chromium and Firefox. A stubbed camera sends a perfect
picture; a real camera adds focus, glare, low light, motion and permission prompts. That is what this checklist tests.

## 1. Safe set-up

- **Practice copy only:** the UAT test copy on the final candidate images (`start-uat.bat`, UAT_GUIDE.md §2), synthetic
  data, e-mail caught at http://localhost:8026. Never the live copy (port 8080), never real people, never a public
  tunnel (ngrok, Cloudflare Tunnel and the like are forbidden: they would publish the copy on the internet).
- **The camera needs a secure address** (`https://` or `http://localhost`). Use one of (PHYSICAL_DEVICE_TEST_PLAN.md §2):
  - **Android over USB (available now, nothing exposed):** USB debugging on, `adb reverse tcp:8090 tcp:8090`, then
    Chrome on the phone at `http://localhost:8090`.
  - **iPhone / iPad:** there is no USB forwarding for Safari, so the camera needs HTTPS on the local Wi-Fi (option W in
    the device plan, **owner approval required**) or the future staging address with real HTTPS (option S).
- **Signed in as staff:** `uat-staff@example.com` / `UatTest!2027`, role Staff, at
  `/c/uat-2027/login` → Check-in desk → **Scan**.
- **Tickets:** open `%LOCALAPPDATA%\ConferenceCMS\scalable\uat-qr\index.html` on the owner's computer and show it on a
  second screen, or print it (A4, "Actual size"). Each card shows the QR, the attendee and the expected answer. The
  images belong to UAT baseline 3 (UAT_GUIDE.md §7); after a restore from that baseline they are valid again. After
  any other reset, run `node scripts/uat-qr-tickets.mjs` again (it recreates the images).
- **Resetting check-ins between rounds:** restore UAT baseline 3, or the convenor removes the check-ins under
  Event → Attendance → Corrections (each with a reason; nothing is deleted).

## 2. The tickets (34 images, 34 different codes; 36 entries with the two unpaid ones)

All are synthetic accounts `uat-qrNN@example.com` (password `UatTest!2027`) unless noted.

| Ticket | State | Expected at the UAT 2027 desk |
|---|---|---|
| qr-01 … qr-24 | valid: registration confirmed, paid in full | "Checked in" with name and category; a second scan the same day: "Already checked in today", no second record |
| qr-25, qr-26 (no image) | registration pending payment | No ticket exists; **Enter ticket code** (the code on the sheet): shown as not confirmed; check-in refused "This registration is not confirmed yet." |
| qr-27-cancelled | registration cancelled by the convenor | Refused: "This registration has been cancelled."; nothing recorded |
| qr-28-revoked | ticket revoked ("UAT: lost ticket") | Refused: "This ticket has been revoked: … Ask the registration desk."; nobody checked in |
| qr-29-old-replaced, qr-30-old-replaced | ticket reissued: the OLD code | Refused: "This ticket was replaced by a newer one. Ask the participant to open their current ticket." |
| qr-29-new, qr-30-new | ticket reissued: the NEW code | Checked in (once) |
| qr-31 | valid, 98-character name | Checked in; the long name is shown without breaking the layout |
| qr-32 | valid (the certificate-name test person) | Checked in |
| qr-other-1, qr-other-2 | confirmed in "UAT Other Conference 2027" (`uat-other1/2@example.com`) | Refused at the UAT 2027 desk: "This QR code is not registered for this conference."; nothing recorded |

Verified on 2026-12-23 before handing over (automated, not a camera test): all 34 images decode, all 34 codes differ,
and the desk's read-only lookup answers exactly as in the table (26 valid, 1 cancelled, 1 revoked, 2 replaced, 2 other
conference). No check-in was recorded, so the tickets are fresh for the testers.

**Not a ticket at all:** also scan any ordinary QR code (a website link): "not a ticket for this conference"; nothing
recorded (UAT_GUIDE.md Q-6).

## 3. Checks (on every device you have; at least one Android phone and one iPhone)

| # | Check | How | Expected |
|---|---|---|---|
| 1 | Camera permission: first use | Start camera → the browser asks → **Allow** | Preview appears within ~2 s |
| 2 | Permission refused | Site settings → camera **Block**; reload; Start camera | A clear message how to allow it; **Enter ticket code** still works |
| 3 | Permission restored | Allow again in site settings; reload | Scanning works again |
| 4 | Valid tickets, rear camera | qr-01 … qr-24, one after the other | 24 × "Checked in" with the right name; note any ticket needing more than 3 tries (with its number) |
| 5 | Duplicate scans | Scan five of them again | "Already checked in today"; Attendance count unchanged |
| 6 | Revoked, reissued, cancelled, wrong conference | qr-27, qr-28, qr-29/30 old and new, qr-other-1/2 | As in §2; only the new reissued codes check in |
| 7 | Unpaid | qr-25, qr-26 by **Enter ticket code** | As in §2 |
| 8 | Front camera | Switch to the front camera (or a tablet's front camera); scan two valid tickets | Scans; mirrored preview does not matter |
| 9 | Camera switching | While scanning, tap **Switch camera** twice | Front ↔ rear each time; still scans; no frozen preview |
| 10 | Stop camera | **Stop camera** | Preview stops and the camera light goes off |
| 11 | Leave while starting | Start camera and leave the page at once | Camera light goes off; coming back starts normally |
| 12 | Manual entry | Type a valid ticket code (lower case too) | Same result as scanning |
| 13 | Poor lighting | Room lights off / dim corner, printed sheet | Still decodes, perhaps slower; record what fails |
| 14 | Screen brightness | Ticket shown on a phone at 100 %, 50 % and the lowest brightness | Record which levels scan |
| 15 | Glare and angle | Glossy print or screen under a lamp; 30–45° angle; 10 cm and 40 cm away | Record what fails |
| 16 | Printed sizes | A4 sheet; a small badge-sized print (about 3 cm QR) | Both decode |
| 17 | Network interruption | Aeroplane mode (or Wi-Fi off) and scan; then reconnect and scan the same ticket | Offline: a connection message, nothing recorded; online: checked in exactly once |
| 18 | Slow network | Chrome DevTools remote "Slow 3G" (Android) or a weak Wi-Fi spot | A busy indicator; never two check-ins for one scan |
| 19 | Two desks at once | Two phones scan the same new ticket at the same moment | One "Checked in", one "Already checked in today" |
| 20 | After the tests | Convenor: Event → Attendance → dashboard and CSV export | Counts equal the successful scans; every refused ticket is absent |

## 4. Results (fill in only after doing the check)

| Device (model) | OS version | Browser + version | Camera(s) | Checks done (#) | Failed (#, ticket) | Tester | Date |
|---|---|---|---|---|---|---|---|
| | | | | | | | |
| | | | | | | | |
| | | | | | | | |

Report every failure with UAT_DEFECT_REPORT_TEMPLATE.md (attach a photo of the screen if you can; never a photo of
real people or real tickets).

## 5. Acceptance criteria

- Checks 1–20 done on at least one Android phone (Chrome) and one iPhone (Safari).
- Every valid ticket checks in, each within 3 attempts in normal light; no ticket is ever checked in twice; every
  refused ticket gives its message and records nothing.
- Failures in poor light, low brightness or glare are recorded with the conditions; they are accepted only by the
  owner in writing, with the workaround (manual code entry) confirmed working.
