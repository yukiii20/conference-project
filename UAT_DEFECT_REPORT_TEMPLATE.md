# UAT defect report

One report per problem. Copy this block (or use a row of the **Bugs** sheet in UAT_TRACKER.xlsx: same fields). Use
synthetic data only: no real names, e-mail addresses, documents or photos of people. If a page address contains
`token=`, `sig=` or a long random code, delete that part before pasting it.

**Severity** (as UAT_GUIDE.md §8 and UAT_FEEDBACK_TEMPLATE.md B):
- **Critical:** data lost or shown to the wrong person; a role can do what it must not; the system cannot be used.
- **High:** a main lifecycle step cannot be completed and there is no workaround.
- **Medium:** a wrong result with a workaround, or a confusing step that leads people to mistakes.
- **Low:** cosmetic, wording or layout.

```
Defect no.:           D-____            (tester initials + number, e.g. RP-3)
Scenario ID:          (e.g. QC-4, DV-5, CA-3, P-2)
Severity:             Critical / High / Medium / Low
Tester:
Date and time:        (with your time zone)
Account / role:       (e.g. uat-staff@example.com, Staff)
Environment:          practice copy at the owner's computer / own copy (commit: ______) / staging
Device:               (model, e.g. Samsung Galaxy A54; or "Windows laptop")
OS and version:       (e.g. Android 15, iOS 18.2, Windows 11)
Browser and version:  (e.g. Samsung Internet 28, Safari 18)
Screen / orientation: (e.g. 390x844 portrait; browser zoom 100 %)
Page address:

Steps to reproduce:
1.
2.
3.

Expected result:
Actual result:        (exact message, if any)

Happens every time?   Yes / Sometimes (__ of __ tries) / Once
Evidence:             screenshot / screen recording / photo of the screen (file name: ______)
Workaround, if any:
```

**For the owner (after triage):**

```
Status:               Open / Confirmed / Fixed / Verified / Won't fix / Duplicate of ___ / Not a bug
Decision and reason:
Fixed in commit:                 Verified by:              Date:
```

Development is frozen until the owner decides what to fix. Only genuine defects are fixed; wishes and new ideas go to
the "Feature requests" sheet, not here.
