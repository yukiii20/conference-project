# User acceptance testing — handover for project members

Thank you for testing. You will use a **practice copy** of the Conference CMS with made-up data. Nothing you do can
affect the real system, and no real email is sent: every message the system "sends" appears in a local mailbox page.

## What to read and fill in

| File | What it is |
|---|---|
| `UAT_GUIDE.md` | How to get in, the 12 test accounts (password `UatTest!2027`), and all 50 scenarios |
| `UAT_ROLE_INSTRUCTIONS.md` | The same scenarios grouped by role, with what to do first and what to expect |
| `UAT_TRACKER.xlsx` | Where you record results: fill in only the **yellow** cells (Scenarios, Bugs, Feature requests, Feedback) |
| `UAT_FEEDBACK_TEMPLATE.md` | The same as a text form, if you prefer it to the spreadsheet |

## How to take part

1. Agree with the owner which role(s) you test and when. Some steps wait for others (an author must submit before a
   reviewer can review): the order is at the top of `UAT_ROLE_INSTRUCTIONS.md`.
2. Open the practice copy: on the owner's computer (http://localhost:8090), or your own copy (`UAT_GUIDE.md` §2).
3. For each scenario: do the steps, write what actually happened, choose Pass / Fail / Blocked, give a usability
   score 1–5, and add a bug row for every problem (with a screenshot if you can).
4. Check the mailbox page (http://localhost:8026) whenever a step should send a message.
5. Return your copy of `UAT_TRACKER.xlsx` (name it `UAT_TRACKER-<your name>.xlsx`) to the owner.

## Please do not

- type real names, real email addresses or real documents — use the test accounts and invented content;
- use the real CMS (http://localhost:8080) for testing;
- mark a scenario as passed unless you actually did it.

## For the owner

- Start: `start-scalable.bat` (practice copy on http://localhost:8090; needs about 1.5 GB of free memory).
- Check: `node scripts/uat-setup.mjs` → "Ready" (it only checks when the conference exists).
- Reset to the start after a round of testing:
  `powershell -File scripts\scalable.ps1 restore -Backup %LOCALAPPDATA%\ConferenceCMS\scalable\backups\20261211-191320`
  (the UAT baseline of 2026-12-11, 12 accounts; asks before replacing the practice copy's data).
- Collect the trackers; the Summary sheet of each counts passes, failures and open serious bugs. UAT passes only as
  defined in `UAT_GUIDE.md` §8.
