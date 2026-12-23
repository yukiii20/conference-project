"""Builds the UAT tracker and the per-role instructions from UAT_GUIDE.md (single source of the scenarios).

    python scripts/uat-tracker.py      ->  UAT_TRACKER.xlsx, UAT_ROLE_INSTRUCTIONS.md (project folder)

Result columns are left empty: they are filled in by real testers. Needs openpyxl.
"""
import pathlib
import re

from openpyxl import Workbook
from openpyxl.comments import Comment
from openpyxl.styles import Alignment, Font, PatternFill
from openpyxl.utils import get_column_letter
from openpyxl.worksheet.datavalidation import DataValidation

ROOT = pathlib.Path(__file__).resolve().parent.parent
GUIDE = (ROOT / "UAT_GUIDE.md").read_text(encoding="utf-8")

# Role column in the guide -> (account(s), starting page)
START = {
    "Super Admin": ("uat-superadmin@example.com", "http://localhost:8090/super-admin/login"),
    "Platform administrator": ("uat-admin@example.com", "http://localhost:8090/super-admin/login"),
    "Convenor": ("uat-convenor@example.com (role Convenor)", "http://localhost:8090/c/uat-2027/login"),
    "Manager": ("uat-manager@example.com (role Manager)", "http://localhost:8090/c/uat-2027/login"),
    "Staff": ("uat-staff@example.com (role Staff)", "http://localhost:8090/c/uat-2027/login"),
    "Session chair": ("uat-chair@example.com (role Session chair)", "http://localhost:8090/c/uat-2027/login"),
    "Reviewer": ("uat-reviewer1@ / uat-reviewer2@example.com (role Reviewer)", "http://localhost:8090/c/uat-2027/login"),
    "Author": ("uat-author1@ / uat-author2@example.com (role Author)", "http://localhost:8090/c/uat-2027/login"),
    "Attendee": ("uat-attendee1@ / uat-attendee2@example.com (role Attendee)", "http://localhost:8090/c/uat-2027/login"),
    "(visitor)": ("no account (or a new @example.com address)", "http://localhost:8090/c/uat-2027"),
    "Any": ("any UAT account", "the account's sign-in page"),
}
# Section heading in the guide -> (objective, preconditions)
SECTIONS = {
    "Conference set-up and team": ("Create a conference, appoint its convenor and build the team", "Super Admin account; mail viewer http://localhost:8026 open"),
    "Registration and accounts": ("Join the conference and manage one's account", "UAT environment set up (uat-setup.mjs); mail viewer http://localhost:8026 open"),
    "Paper submission": ("Submit and protect research papers", "Submission window open (it is, for 21 days after set-up)"),
    "Reviews": ("Assign and complete peer reviews", "S-1 and S-2 done (two submitted papers)"),
    "Decisions and revision": ("Record decisions and handle a revision", "V-3 done (a completed review)"),
    "Registration and payments": ("Register to attend and record payments", "Registration window open; fee NPR 2,500"),
    "Scheduling (programme)": ("Build and publish the programme", "D-3 done (an accepted paper)"),
    "Event day: check-in": ("Check people in on the event day", "P-2 and P-4 done (a paid registration with a ticket)"),
    "Certificates": ("Issue and verify certificates", "C-1 done (Author 1 checked in); Reviewer 1 completed a review"),
    "QR attendance (new features)": ("Record attendance with QR tickets and correct it", "UAT copy on the release candidate (schema 7/7); P-2/P-4 done (paid registrations with tickets)"),
    "Certificate verification and corrections (new features)": ("Issue, verify, revoke and correct certificates", "UAT copy on the release candidate (schema 7/7); Q-2/Q-3 done"),
    "Live Q&A (new features)": ("Moderate live questions in a session", "UAT copy on the release candidate (schema 7/7); a session running now, chaired by uat-chair"),
    "Live polls and projector (new features)": ("Run live polls and the projector view", "UAT copy on the release candidate (schema 7/7); L-1 done"),
    "QR camera at the check-in desk (physical; UAT_QR_CAMERA_CHECKLIST.md has every step and the 34 tickets)": ("Scan real QR tickets with a phone or tablet camera", "A phone with the practice copy open (PHYSICAL_DEVICE_TEST_PLAN.md section 2); the ticket sheet printed or on a second screen"),
    "Physical devices (PHYSICAL_DEVICE_TEST_PLAN.md: repeat on every device and browser)": ("Use the system on a real phone, tablet or computer", "The device reaches the practice copy (PHYSICAL_DEVICE_TEST_PLAN.md section 2); write the device and browser in the Browser / device column"),
    "Certificate acceptance (manual; UAT_CERTIFICATE_CHECKLIST.md)": ("Check certificate PDFs by eye, in PDF readers and on paper", "T-1 done (issued certificates); Adobe Acrobat Reader and a second PDF reader; an A4 printer"),
    "Notifications and communication": ("Inform participants and review communication", "Earlier scenarios done (they produce notifications)"),
    "Platform administration and the end of the conference": ("Administer the platform and close the conference", "All other scenarios done before A-4 (archive)"),
}


def role_key(who: str) -> str:
    for key in START:
        if who.startswith(key) or key in who:
            return key
    return "Any"


scenarios = []
section = None
for line in GUIDE.splitlines():
    m = re.match(r"^### (.+)$", line)
    if m:
        section = m.group(1).strip()
        continue
    m = re.match(r"^\| ([A-Z]{1,2}-\d+) \| (.+?) \| (.+?) \| (.+?) \|$", line)
    if m and section in SECTIONS:
        sid, who, do, expected = (x.strip() for x in m.groups())
        objective, pre = SECTIONS[section]
        account, start = START[role_key(who)]
        scenarios.append(dict(id=sid, who=who, section=section, objective=objective, pre=pre,
                              account=account, start=start, do=do.replace("**", ""), expected=expected.replace("**", "")))
assert len(scenarios) >= 50, f"only {len(scenarios)} scenarios parsed"

# ---------- workbook ----------
FONT = "Arial"
HEAD = PatternFill("solid", start_color="1F3A5F")
INPUT = PatternFill("solid", start_color="FFF2CC")
EXAMPLE = PatternFill("solid", start_color="EDEDED")
wb = Workbook()
wb.calculation.fullCalcOnLoad = True


def header(ws, cols, widths):
    for i, (c, w) in enumerate(zip(cols, widths), start=1):
        cell = ws.cell(row=1, column=i, value=c)
        cell.font = Font(name=FONT, bold=True, color="FFFFFF")
        cell.fill = HEAD
        cell.alignment = Alignment(wrap_text=True, vertical="top")
        ws.column_dimensions[get_column_letter(i)].width = w
    ws.freeze_panes = "B2"


def body(cell, fill=None):
    cell.font = Font(name=FONT, size=10)
    cell.alignment = Alignment(wrap_text=True, vertical="top")
    if fill:
        cell.fill = fill


# Read me
ws = wb.active
ws.title = "Read me"
notes = [
    ("Conference CMS: user acceptance testing tracker", True),
    ("Generated from UAT_GUIDE.md by scripts/uat-tracker.py. Environment: the Docker test copy (synthetic data only).", False),
    ("Fill in ONLY the yellow columns. Everything else is reference.", True),
    ("Scenarios: Tester, Date, Browser/device, Actual result, Result (Pass / Fail / Blocked / Not run), Usability (1-5), Comments, Bug ID.", False),
    ("Bugs: one row per problem (functional or security faults). Feature requests go to the 'Feature requests' sheet, not 'Bugs'.", False),
    ("Grey rows marked EXAMPLE show the expected format; delete or overwrite them.", False),
    ("Severity: Critical = data lost/exposed, a role can do what it must not, or the system is unusable. High = a lifecycle step cannot be completed. Medium = wrong result with a workaround or a misleading step. Low = cosmetic or wording.", False),
    ("No result in this workbook means the scenario has not been run. UAT passes only as defined in UAT_GUIDE.md section 8.", True),
]
ws.column_dimensions["A"].width = 120
for r, (text, bold) in enumerate(notes, start=1):
    c = ws.cell(row=r, column=1, value=text)
    c.font = Font(name=FONT, bold=bold, size=12 if r == 1 else 10)
    c.alignment = Alignment(wrap_text=True)

# Scenarios
ws = wb.create_sheet("Scenarios")
cols = ["Scenario ID", "User role", "Account", "Area", "Objective", "Preconditions", "Starting page", "Actions to perform",
        "Expected result", "Tester", "Date", "Browser / device", "Actual result", "Result", "Usability (1-5)", "Comments", "Bug ID"]
header(ws, cols, [10, 18, 28, 22, 26, 30, 30, 48, 44, 14, 12, 18, 40, 11, 11, 32, 10])
for r, s in enumerate(scenarios, start=2):
    vals = [s["id"], s["who"], s["account"], s["section"], s["objective"], s["pre"], s["start"], s["do"], s["expected"]]
    for c, v in enumerate(vals, start=1):
        body(ws.cell(row=r, column=c, value=v))
    for c in range(10, 18):
        body(ws.cell(row=r, column=c), INPUT)
last = len(scenarios) + 1
dv = DataValidation(type="list", formula1='"Pass,Fail,Blocked,Not run"', allow_blank=True)
dv.add(f"N2:N{last}")
ws.add_data_validation(dv)
dv2 = DataValidation(type="whole", operator="between", formula1="1", formula2="5", allow_blank=True)
dv2.add(f"O2:O{last}")
ws.add_data_validation(dv2)
ws.auto_filter.ref = f"A1:Q{last}"
ws["N1"].comment = Comment("Pass / Fail / Blocked / Not run. Empty = not run yet.", "UAT")

# Bugs
ws = wb.create_sheet("Bugs")
bcols = ["Bug ID", "Reporter", "User role", "Scenario ID", "Browser", "Device", "Screen size", "Application version",
         "Steps to reproduce", "Expected result", "Actual result", "Screenshot / evidence", "Severity", "Status",
         "Resolution", "Verification result"]
header(ws, bcols, [9, 14, 14, 11, 14, 14, 12, 18, 44, 30, 30, 22, 11, 12, 30, 22])
example = ["B-EX", "EXAMPLE", "Convenor", "P-2", "Chrome 143", "Laptop", "1366x768", "commit shown in Help > About, or date",
           "1. Event > Attendance  2. Payments for UAT Author One  3. Amount 2500, Cash  4. Save",
           "Status Confirmed, receipt downloadable", "Status stays Pending; no error shown", "payment.png",
           "High", "Open", "", ""]
for c, v in enumerate(example, start=1):
    body(ws.cell(row=2, column=c, value=v), EXAMPLE)
for r in range(3, 103):
    for c in range(1, len(bcols) + 1):
        body(ws.cell(row=r, column=c), INPUT)
dvs = DataValidation(type="list", formula1='"Critical,High,Medium,Low"', allow_blank=True)
dvs.add("M3:M102")
dvt = DataValidation(type="list", formula1='"Open,Confirmed,Fixed,Verified,Won\'t fix,Duplicate,Not a bug"', allow_blank=True)
dvt.add("N3:N102")
ws.add_data_validation(dvs)
ws.add_data_validation(dvt)

# Feature requests
ws = wb.create_sheet("Feature requests")
fcols = ["Request ID", "Reporter", "User role", "What and why", "Owner decision", "Notes"]
header(ws, fcols, [11, 14, 14, 60, 18, 40])
for c, v in enumerate(["F-EX", "EXAMPLE", "Author", "Show the word count while typing the abstract (easier to stay under the limit)", "Later / No / Yes", ""], start=1):
    body(ws.cell(row=2, column=c, value=v), EXAMPLE)
for r in range(3, 53):
    for c in range(1, 7):
        body(ws.cell(row=r, column=c), INPUT)

# Feedback
ws = wb.create_sheet("Feedback")
topics = ["Ease of navigation", "Clarity of instructions and labels", "Form usability", "Loading speed", "Error messages",
          "Mobile usability", "Search and filtering", "Conference management", "Paper submission", "Review workflow",
          "Registration", "Overall satisfaction"]
header(ws, ["Topic"] + [f"Tester {i} (1-5)" for i in range(1, 7)] + ["Average", "Comments"], [32] + [12] * 6 + [10, 50])
for r, t in enumerate(topics, start=2):
    body(ws.cell(row=r, column=1, value=t))
    for c in range(2, 8):
        body(ws.cell(row=r, column=c), INPUT)
    avg = ws.cell(row=r, column=8, value=f'=IF(COUNT(B{r}:G{r})=0,"",AVERAGE(B{r}:G{r}))')
    body(avg)
    avg.number_format = "0.0"
    body(ws.cell(row=r, column=9), INPUT)
dvf = DataValidation(type="whole", operator="between", formula1="1", formula2="5", allow_blank=True)
dvf.add(f"B2:G{len(topics) + 1}")
ws.add_data_validation(dvf)

# Summary (formulas only; reads the other sheets)
ws = wb.create_sheet("Summary")
header(ws, ["Measure", "Value"], [46, 14])
rows = [
    ("Scenarios in the plan", f"=COUNTA(Scenarios!A2:A{last})"),
    ("Passed", f'=COUNTIF(Scenarios!N2:N{last},"Pass")'),
    ("Failed", f'=COUNTIF(Scenarios!N2:N{last},"Fail")'),
    ("Blocked", f'=COUNTIF(Scenarios!N2:N{last},"Blocked")'),
    ("Not run yet", "=B2-B3-B4-B5"),
    ("Average usability (1-5)", f'=IF(COUNT(Scenarios!O2:O{last})=0,"",AVERAGE(Scenarios!O2:O{last}))'),
    ("Bugs reported (excluding the example)", '=COUNTA(Bugs!A3:A102)'),
    ("Open Critical bugs", '=COUNTIFS(Bugs!M3:M102,"Critical",Bugs!N3:N102,"<>Verified",Bugs!N3:N102,"<>Not a bug",Bugs!N3:N102,"<>Duplicate")'),
    ("Open High bugs", '=COUNTIFS(Bugs!M3:M102,"High",Bugs!N3:N102,"<>Verified",Bugs!N3:N102,"<>Not a bug",Bugs!N3:N102,"<>Duplicate")'),
    ("Feature requests (excluding the example)", "=COUNTA('Feature requests'!A3:A52)"),
    ("UAT may pass (all run, none failed or blocked, no open Critical/High)", '=IF(AND(B6=0,B4=0,B5=0,B9=0,B10=0),"Yes","Not yet")'),
]
for r, (label, formula) in enumerate(rows, start=2):
    body(ws.cell(row=r, column=1, value=label))
    c = ws.cell(row=r, column=2, value=formula)
    body(c)
ws["B7"].number_format = "0.0"
ws["A14"] = "Owner sign-off (name, date) after reading every report:"
ws["A14"].font = Font(name=FONT, bold=True, size=10)
body(ws["B14"], INPUT)

wb.move_sheet("Summary", offset=-4)
wb.save(ROOT / "UAT_TRACKER.xlsx")

# ---------- per-role instructions ----------
order = ["(visitor)", "Super Admin", "Platform administrator", "Convenor", "Manager", "Author", "Reviewer",
         "Session chair", "Staff", "Attendee", "Any"]
by_role: dict[str, list] = {k: [] for k in order}
for s in scenarios:
    who = s["who"]
    keys = [k for k in order if k in who] or ["Any"]
    for k in keys:
        by_role[k].append(s)
out = ["# UAT instructions by role", "",
       "Generated from UAT_GUIDE.md by `scripts/uat-tracker.py`. Read UAT_GUIDE.md sections 1–4 first (access, accounts,",
       "password `UatTest!2027`, the mail viewer http://localhost:8026). Record results in **UAT_TRACKER.xlsx** (yellow",
       "cells) or UAT_FEEDBACK_TEMPLATE.md. Some steps need another role first: the *Preconditions* line says which.", "",
       "**Who waits for whom:** conference set-up (E-1…E-6) → visitor/author sign-up → convenor approves (R-3) → authors submit (S-1, S-2) → convenor",
       "assigns reviewers (V-1) → reviewers review (V-2…V-5) → convenor decides (D-1) → author revises (D-2) → review and",
       "accept (D-3) → registration and payment (P-1…P-5) → programme (G-1…G-6) → check-in (C-1…C-3) → certificates",
       "(T-1…T-4) → communication (N-1…N-7) → closing the event (A-6, A-7) → administration, archive last (A-1…A-5).",
       "Event-day scenarios (check-in, Q&A, polls) need E-7 first. Camera (QC), device (DV) and certificate (CA) checks",
       "follow UAT_QR_CAMERA_CHECKLIST.md, PHYSICAL_DEVICE_TEST_PLAN.md and UAT_CERTIFICATE_CHECKLIST.md. Agree a time for each hand-over.", ""]
for k in order:
    items = by_role[k]
    if not items:
        continue
    account, start = START[k]
    out += [f"## {k}", "", f"Account: {account}. Start at: {start}", ""]
    for s in items:
        out += [f"### {s['id']} — {s['objective']}", "",
                f"- **Role:** {s['who']}",
                f"- **Preconditions:** {s['pre']}",
                f"- **Starting page:** {s['start']}",
                f"- **Do:** {s['do']}",
                f"- **Expected:** {s['expected']}",
                "- **Actual result:** ____________________",
                "- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____", ""]
(ROOT / "UAT_ROLE_INSTRUCTIONS.md").write_text("\n".join(out) + "\n", encoding="utf-8")
print(f"{len(scenarios)} scenarios -> UAT_TRACKER.xlsx, UAT_ROLE_INSTRUCTIONS.md")
