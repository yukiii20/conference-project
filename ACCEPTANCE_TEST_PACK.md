# Acceptance test pack (physical devices and team UAT)

Prepared 2026-12-21, **updated 2026-12-23** for the final release candidate (533e289). Automated and emulated tests
can't replace these checks. Only people with the devices, and
testers who did not build the system, can do them. **Nothing here has been done yet.** Write a result only after
doing the check.

## Before you start

- **Where:** the UAT practice copy (`http://localhost:8090`, synthetic data), started with `start-uat.bat` on the final
  verified candidate images (schema 7/7, feature permissions; UAT baseline 3). Never the live copy, never real
  accounts, no tunnel except the owner-approved demonstration address (UAT_DEMO_ACCESS.md).
- **Accounts:** UAT_GUIDE.md §3 (synthetic `@example.com` accounts).
- **Phones and the camera:** PHYSICAL_DEVICE_TEST_PLAN.md §2 (Android over USB now; iPhone/iPad/Mac need the Wi-Fi
  option the owner must approve, or the future staging site).
- **Documents:** UAT_GUIDE.md (120 scenarios), UAT_ROLE_INSTRUCTIONS.md, UAT_QR_CAMERA_CHECKLIST.md,
  PHYSICAL_DEVICE_TEST_PLAN.md, UAT_CERTIFICATE_CHECKLIST.md, UAT_DEFECT_REPORT_TEMPLATE.md, UAT_SIGNOFF_FORM.md.
- **Results:** UAT_TRACKER.xlsx (one row per check, device and browser) and UAT_FEEDBACK_TEMPLATE.md (one per tester).
- **E-mail:** the test copy's mail catcher (`http://localhost:8026`); nothing is sent outside.

## 1. Physical devices (RESPONSIVE_COMPATIBILITY_REPORT.md §8)

Run the 17 points on each device you have.

| Device | Browser | Who | Date | Result |
|---|---|---|---|---|
| iPhone (SE or small) | Safari | | | |
| iPhone (standard or large) | Safari | | | |
| iPad (Mini, Air or Pro) | Safari | | | |
| Android phone (small, ~360 px) | Chrome | | | |
| Android phone (large) or Samsung Galaxy | Chrome and Samsung Internet | | | |
| Android tablet | Chrome | | | |
| Windows laptop | Edge and Chrome | | | |
| MacBook | Safari | | | |
| Desktop with a large or ultrawide monitor | any | | | |
| Projector or TV at 1920×1080 | projector page | | | |

## 2. Phone camera at the check-in desk (QR_ATTENDANCE_GUIDE.md, 9 points)

At least one Android phone and one iPhone. The checks cover:
- permission and refusal
- the first and the repeated scan
- printed tickets in dim light
- revoked and reissued tickets
- aeroplane mode
- leaving the page while the camera starts
- **Switch camera** (front ↔ rear) and **Stop camera**

Use **at least 30 different tickets** for the camera checks: 34 synthetic tickets are prepared
(UAT_QR_CAMERA_CHECKLIST.md §2: valid, unpaid, cancelled, revoked, reissued old/new, another conference): the scanner's decoder missed about 1 in 25
server-made ticket images in the lab (FV-11; fixed for uploaded images, not testable for live camera frames without a
phone). Record any ticket that does not scan, with its registration number.

Record in UAT_TRACKER.xlsx C-2 / Q-2.

## 3. Certificates (CERTIFICATE_VERIFICATION_GUIDE.md, PDF inspection checklist)

The automated part was done on 2026-12-21. Still manual:
- open a certificate in a second PDF reader (Acrobat or another)
- scan its QR with a phone camera
- print at 100 % on A4 and scan the printed QR
- a certificate with signatories and a logo configured

**FV-8 (fixed 2026-12-21, owner-approved):** certificates now print Latin with accents, Vietnamese, Greek, Cyrillic
and Devanagari; other scripts are refused, never printed as "?". Badges and the other PDFs still use Windows-1252.
The full manual list: UAT_CERTIFICATE_CHECKLIST.md (supported and unsupported scripts in §1).

## 4. Team UAT (UAT_GUIDE.md §5, UAT_ROLE_INSTRUCTIONS.md)

Every scenario of the full conference lifecycle, each role used by at least one person who did not build the system:
- visitor, author, reviewer, convenor, manager, staff, session chair, audience and administrator
- creating and configuring the conference; submissions and reviews; decisions and revisions; registration
- the programme, check-in, Q&A, polls and the projector
- certificates; notifications; reports; archiving

UAT passes when UAT_GUIDE.md §8 is met:
- every scenario has been run
- no open Critical or High bug
- every Medium and Low bug is fixed or accepted in writing
- the owner has signed the summary

## 5. Sign-off

| Item | Done by | Date | Signature |
|---|---|---|---|
| Physical devices (§1) | | | |
| Phone camera (§2) | | | |
| Certificates, manual points (§3); FV-8 decision | | | |
| Team UAT (§4) | | | |
| Owner acceptance | | | |
