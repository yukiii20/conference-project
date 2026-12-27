# User acceptance testing — handover for project members

Thank you for testing. You will use a **practice copy** of the Conference CMS with made-up data. Nothing you do can
affect the real system, and no real email is sent: every message the system "sends" appears in a local mailbox page.

## What to read and fill in

| File | What it is |
|---|---|
| **`UAT_FINAL_ACCEPTANCE_PACK.md`** | **Start here (2026-12-26):** version under test, accounts, the 94 lifecycle scenarios + 26 physical checks as a checklist, known limitations, defect rules (feature freeze) and the release acceptance criteria |
| `UAT_GUIDE.md` | How to get in, the test accounts (password `UatTest!2027`), and all 120 scenarios = 94 lifecycle scenarios + 26 physical checks (the final candidate since 2026-12-26) |
| `UAT_ROLE_INSTRUCTIONS.md` | The same scenarios grouped by role, with what to do first and what to expect |
| `UAT_TRACKER.xlsx` | Where you record results: fill in only the **yellow** cells (Scenarios, Bugs, Feature requests, Feedback) |
| `UAT_FEEDBACK_TEMPLATE.md` | The same as a text form, if you prefer it to the spreadsheet |
| `UAT_QR_CAMERA_CHECKLIST.md` | Scanning 34 synthetic QR tickets with a real phone or tablet camera |
| `PHYSICAL_DEVICE_TEST_PLAN.md` | Phones, tablets and computers: how to reach the practice copy and what to check |
| `UAT_CERTIFICATE_CHECKLIST.md` | Certificates in PDF readers, on paper, with Unicode names |
| `UAT_DEFECT_REPORT_TEMPLATE.md` | One report per problem |
| `UAT_SIGNOFF_FORM.md` | Signed at the end by the testers and the owner |

## How to take part

1. Agree with the owner which role(s) you test and when. Some steps wait for others (an author must submit before a
   reviewer can review): the order is at the top of `UAT_ROLE_INSTRUCTIONS.md`.
2. Open the practice copy: on the owner's computer (http://localhost:8090), through the demonstration address the owner
   sends you privately (`https://<name>.ngrok-free.app`, with the testers' password; `UAT_DEMO_ACCESS.md` §4), or your
   own copy (`UAT_GUIDE.md` §2).
3. For each scenario: do the steps, write what actually happened, choose Pass / Fail / Blocked, give a usability
   score 1–5, and add a bug row for every problem (with a screenshot if you can).
4. Check the mailbox page (http://localhost:8026) whenever a step should send a message.
5. Return your copy of `UAT_TRACKER.xlsx` (name it `UAT_TRACKER-<your name>.xlsx`) to the owner.

## Please do not

- type real names, real email addresses or real documents — use the test accounts and invented content;
- use the real CMS (http://localhost:8080) for testing;
- mark a scenario as passed unless you actually did it.

## For the owner

- Start: **`start-uat.bat`** (practice copy on http://localhost:8090; since 2026-12-27 it runs the final images
  `final-4a28b30` (before: `final-8f295f2`), selected by `UAT_IMAGE_TAG` in the practice copy's scalable.env; needs
  about 1.5 GB of free memory). Stop: `stop-scalable.bat`. Do not use `start-scalable.bat` for UAT: it starts the older
  images.
- Check: `node scripts/uat-setup.mjs` → "Ready" (it only checks when the conference exists).
- Demonstration address for testers elsewhere: `start-demo.bat` / `status-demo.bat` / `stop-demo.bat`
  (`UAT_DEMO_ACCESS.md`; open it only when testing, close it afterwards).
- QR ticket sheet: `%LOCALAPPDATA%\ConferenceCMS\scalable\uat-qr\index.html` (print it or show it on a second screen).
- Reset after a round of testing (asks before replacing the practice copy's data), then `start-uat.bat` again:
  `powershell -File scripts\scalable.ps1 restore -Backup %LOCALAPPDATA%\ConferenceCMS\scalable\backups\<folder>` with
  `20261226-210757` (state of 2026-12-26 including your own manual-test records; KEEP) or `20261223-192117` (UAT
  baseline 3, clean start without them).
- Collect the trackers; the Summary sheet of each counts passes, failures and open serious bugs. UAT passes only as
  defined in `UAT_GUIDE.md` §8.
