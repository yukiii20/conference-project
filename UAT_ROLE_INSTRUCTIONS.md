# UAT instructions by role

Generated from UAT_GUIDE.md by `scripts/uat-tracker.py`. Read UAT_GUIDE.md sections 1–4 first (access, accounts,
password `UatTest!2027`, the mail viewer http://localhost:8026). Record results in **UAT_TRACKER.xlsx** (yellow
cells) or UAT_FEEDBACK_TEMPLATE.md. Some steps need another role first: the *Preconditions* line says which.

**Who waits for whom:** visitor/author sign-up → convenor approves (R-3) → authors submit (S-1, S-2) → convenor
assigns reviewers (V-1) → reviewers review (V-2…V-5) → convenor decides (D-1) → author revises (D-2) → review and
accept (D-3) → registration and payment (P-1…P-5) → programme (G-1…G-6) → check-in (C-1…C-3) → certificates
(T-1…T-4) → communication (N-1…N-5) → administration, archive last (A-1…A-5). Agree a time for each hand-over.

## (visitor)

Account: no account (or a new @example.com address). Start at: http://localhost:8090/c/uat-2027

### R-1 — Join the conference and manage one's account

- **Role:** (visitor)
- **Preconditions:** UAT environment set up (uat-setup.mjs); mail viewer http://localhost:8026 open
- **Starting page:** http://localhost:8090/c/uat-2027
- **Do:** Open http://localhost:8090, find "UAT Conference 2027", open it
- **Expected:** Public page with dates, tracks, sign-up button
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### R-2 — Join the conference and manage one's account

- **Role:** (visitor)
- **Preconditions:** UAT environment set up (uat-setup.mjs); mail viewer http://localhost:8026 open
- **Starting page:** http://localhost:8090/c/uat-2027
- **Do:** Sign up as an Author with a new `@example.com` address
- **Expected:** Account created; the convenor sees a role request
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### R-4 — Join the conference and manage one's account

- **Role:** (visitor)
- **Preconditions:** UAT environment set up (uat-setup.mjs); mail viewer http://localhost:8026 open
- **Starting page:** http://localhost:8090/c/uat-2027
- **Do:** Sign up as an Attendee (choose a category)
- **Expected:** Registration created with payment due
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### T-3 — Issue and verify certificates

- **Role:** (visitor)
- **Preconditions:** C-1 done (Author 1 checked in); Reviewer 1 completed a review
- **Starting page:** http://localhost:8090/c/uat-2027
- **Do:** Open the verification link or code printed on a certificate
- **Expected:** "Valid", with the holder's name
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### K-4 — Issue, verify, revoke and correct certificates

- **Role:** (visitor)
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); Q-2/Q-3 done
- **Starting page:** http://localhost:8090/c/uat-2027
- **Do:** Scan the certificate's QR code, or open /verify and type the ID
- **Expected:** "Valid", holder name, conference and dates; no e-mail address
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### K-7 — Issue, verify, revoke and correct certificates

- **Role:** (visitor)
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); Q-2/Q-3 done
- **Starting page:** http://localhost:8090/c/uat-2027
- **Do:** Type a made-up verification ID several times
- **Expected:** "Not recognised"; after many tries the page asks you to wait
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

## Super Admin

Account: uat-superadmin@example.com. Start at: http://localhost:8090/super-admin/login

### O-7 — Run live polls and the projector view

- **Role:** Super Admin
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); L-1 done
- **Starting page:** http://localhost:8090/super-admin/login
- **Do:** View the conference as convenor and try to approve a question or open a poll
- **Expected:** Refused: the admin view is read-only
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### A-1 — Administer the platform and close the conference

- **Role:** Super Admin
- **Preconditions:** All other scenarios done before A-4 (archive)
- **Starting page:** http://localhost:8090/super-admin/login
- **Do:** Dashboard, Users, Platform settings
- **Expected:** Data shown; change a setting and switch section before saving: "Discard changes?"
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### A-2 — Administer the platform and close the conference

- **Role:** Super Admin
- **Preconditions:** All other scenarios done before A-4 (archive)
- **Starting page:** http://localhost:8090/super-admin/login
- **Do:** Open the UAT conference "view as"
- **Expected:** Read-only: saving anything is refused
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### A-4 — Administer the platform and close the conference

- **Role:** Super Admin
- **Preconditions:** All other scenarios done before A-4 (archive)
- **Starting page:** http://localhost:8090/super-admin/login
- **Do:** Archive the UAT conference (do this last)
- **Expected:** No longer listed publicly; data still readable for the organisers
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

## Platform administrator

Account: uat-admin@example.com. Start at: http://localhost:8090/super-admin/login

### A-5 — Administer the platform and close the conference

- **Role:** Platform administrator
- **Preconditions:** All other scenarios done before A-4 (archive)
- **Starting page:** http://localhost:8090/super-admin/login
- **Do:** Sign in; open Conferences and Users; then try Admins → add an administrator
- **Expected:** Conferences and users visible; adding or removing administrators is not possible (refused or not offered)
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

## Convenor

Account: uat-convenor@example.com (role Convenor). Start at: http://localhost:8090/c/uat-2027/login

### R-3 — Join the conference and manage one's account

- **Role:** Convenor
- **Preconditions:** UAT environment set up (uat-setup.mjs); mail viewer http://localhost:8026 open
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** People → Role requests: approve R-2's request
- **Expected:** Request approved; the new author gets an email (8026) and can sign in
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### S-5 — Submit and protect research papers

- **Role:** Convenor
- **Preconditions:** Submission window open (it is, for 21 days after set-up)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Papers → Submissions
- **Expected:** Both papers listed, with files downloadable
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### V-1 — Assign and complete peer reviews

- **Role:** Convenor
- **Preconditions:** S-1 and S-2 done (two submitted papers)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Papers → Reviews and decisions: assign Reviewer 1 and Reviewer 2 to Author 1's paper (or use Auto-assign)
- **Expected:** Assignment emails to both reviewers
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### D-1 — Record decisions and handle a revision

- **Role:** Convenor
- **Preconditions:** V-3 done (a completed review)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Record "Revision required" on Author 1's paper
- **Expected:** Author 1 gets an email; sees reviewer comments, not the confidential ones
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### D-3 — Record decisions and handle a revision

- **Role:** Convenor + Reviewer 1
- **Preconditions:** V-3 done (a completed review)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Assign, review "Accept", then record Accepted
- **Expected:** Acceptance email to the author
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### D-4 — Record decisions and handle a revision

- **Role:** Convenor
- **Preconditions:** V-3 done (a completed review)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Record Rejected on Author 2's paper
- **Expected:** Rejection email; Author 2 sees the decision (note whether the paper can still be edited)
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### P-2 — Register to attend and record payments

- **Role:** Convenor
- **Preconditions:** Registration window open; fee NPR 2,500
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Event → Attendance: find Author 1, record a payment of 2,500 (cash or bank)
- **Expected:** Status "Confirmed"; payment email; a receipt is downloadable
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### P-3 — Register to attend and record payments

- **Role:** Convenor
- **Preconditions:** Registration window open; fee NPR 2,500
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Record a partial payment of 1,000 for Attendee 1
- **Expected:** Still "Pending", 1,500 left
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### G-1 — Build and publish the programme

- **Role:** Convenor
- **Preconditions:** D-3 done (an accepted paper)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Event → Programme: create a session in "Main Hall" on the first conference day; put Author 1's accepted paper in it; make the session chair "UAT Session Chair"
- **Expected:** Session visible; "presentation scheduled" email to the author
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### G-2 — Build and publish the programme

- **Role:** Convenor
- **Preconditions:** D-3 done (an accepted paper)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** People → Speakers: add a keynote speaker (invented name) and a keynote session
- **Expected:** Shown on the public programme once published
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### G-3 — Build and publish the programme

- **Role:** Convenor
- **Preconditions:** D-3 done (an accepted paper)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Publish the programme; open the public conference page
- **Expected:** Programme visible to visitors in the conference's time zone (Kathmandu)
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### G-5 — Build and publish the programme

- **Role:** Convenor
- **Preconditions:** D-3 done (an accepted paper)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Move the session to another time
- **Expected:** Affected people are notified of the change
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### T-1 — Issue and verify certificates

- **Role:** Convenor
- **Preconditions:** C-1 done (Author 1 checked in); Reviewer 1 completed a review
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Event → Certificates: issue participation and reviewer certificates
- **Expected:** Participation: only people with a confirmed (fully paid) registration who were checked in, i.e. Author 1. Reviewer: Reviewer 1
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### Q-4 — Record attendance with QR tickets and correct it

- **Role:** Convenor
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); P-2/P-4 done (paid registrations with tickets)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Attendance → Author 1 → Revoke ticket (give a reason); then Staff scans Author 1's old ticket
- **Expected:** The scan says the ticket is revoked; nobody is checked in
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### Q-5 — Record attendance with QR tickets and correct it

- **Role:** Convenor
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); P-2/P-4 done (paid registrations with tickets)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Reissue Author 1's ticket; Staff scans the old ticket, then the new one
- **Expected:** Old ticket: "replaced by a newer ticket"; new ticket: checked in
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### Q-8 — Record attendance with QR tickets and correct it

- **Role:** Convenor
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); P-2/P-4 done (paid registrations with tickets)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Attendance → Corrections: remove one check-in and add one, each with a reason
- **Expected:** Totals change at once; each correction is listed with who, when and why; nothing is deleted
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### Q-9 — Record attendance with QR tickets and correct it

- **Role:** Convenor
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); P-2/P-4 done (paid registrations with tickets)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Attendance → export CSV and Excel
- **Expected:** Both open; counts match the dashboard; cells that start with = are shown as text
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### K-1 — Issue, verify, revoke and correct certificates

- **Role:** Convenor
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); Q-2/Q-3 done
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Certificates → eligibility of Attendee 2
- **Expected:** An explanation: confirmed registration, days checked in, sessions attended, required sessions
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### K-2 — Issue, verify, revoke and correct certificates

- **Role:** Convenor
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); Q-2/Q-3 done
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Issue participation certificates
- **Expected:** Issued only to eligible people; skipped people are counted
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### K-5 — Issue, verify, revoke and correct certificates

- **Role:** Convenor
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); Q-2/Q-3 done
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Revoke Author 1's certificate with a reason; then the visitor verifies again
- **Expected:** "Revoked" with the date; the reason is not shown publicly
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### K-6 — Issue, verify, revoke and correct certificates

- **Role:** Convenor
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); Q-2/Q-3 done
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Correct (reissue) a certificate with a reason; open its History
- **Expected:** Old ID now revoked and superseded; new ID valid; history shows both versions
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### K-8 — Issue, verify, revoke and correct certificates

- **Role:** Convenor
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); Q-2/Q-3 done
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Manual exception: issue a certificate to a person who is not eligible, with a reason
- **Expected:** Issued; history shows it was manual and why
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### N-2 — Inform participants and review communication

- **Role:** Convenor
- **Preconditions:** Earlier scenarios done (they produce notifications)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Communication → Announcements: publish one
- **Expected:** Visible on the public page
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### N-3 — Inform participants and review communication

- **Role:** Convenor
- **Preconditions:** Earlier scenarios done (they produce notifications)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Bulk email to all authors
- **Expected:** Arrives at 8026 for each author only
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### N-4 — Inform participants and review communication

- **Role:** Convenor
- **Preconditions:** Earlier scenarios done (they produce notifications)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Communication → Email log
- **Expected:** Every message from the test is listed with its status
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### N-5 — Inform participants and review communication

- **Role:** Convenor
- **Preconditions:** Earlier scenarios done (they produce notifications)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Reports: download the submissions and registrations CSV; open in Excel
- **Expected:** Correct rows; names readable (including non-English characters)
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### A-3 — Administer the platform and close the conference

- **Role:** Convenor
- **Preconditions:** All other scenarios done before A-4 (archive)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Event → Feedback: open the feedback survey; Attendee 1 answers it (Give feedback)
- **Expected:** Answers visible to the convenor
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

## Manager

Account: uat-manager@example.com (role Manager). Start at: http://localhost:8090/c/uat-2027/login

### D-5 — Record decisions and handle a revision

- **Role:** Manager
- **Preconditions:** V-3 done (a completed review)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Open Papers and Reviews and decisions
- **Expected:** Visible and usable; no "Members and roles", "Role requests" or "Activity log"
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

## Author

Account: uat-author1@ / uat-author2@example.com (role Author). Start at: http://localhost:8090/c/uat-2027/login

### S-1 — Submit and protect research papers

- **Role:** Author 1
- **Preconditions:** Submission window open (it is, for 21 days after set-up)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** My submissions → new submission in "Artificial Intelligence"; title, abstract, a PDF file; submit
- **Expected:** Status "Submitted"; confirmation email
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### S-2 — Submit and protect research papers

- **Role:** Author 2
- **Preconditions:** Submission window open (it is, for 21 days after set-up)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Submit a paper in "Sustainable Engineering", with Author 1 as a co-author
- **Expected:** Both authors see it
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### S-3 — Submit and protect research papers

- **Role:** Author 1
- **Preconditions:** Submission window open (it is, for 21 days after set-up)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Try to open Author 2's paper (copy its address from Author 2)
- **Expected:** Refused
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### S-4 — Submit and protect research papers

- **Role:** Author 1
- **Preconditions:** Submission window open (it is, for 21 days after set-up)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Edit the draft of a second paper, leave the page without saving
- **Expected:** "Discard changes?"
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### D-2 — Record decisions and handle a revision

- **Role:** Author 1
- **Preconditions:** V-3 done (a completed review)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Revise (new file) and resubmit
- **Expected:** Round 2 begins; reviewers can be assigned again
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### P-1 — Register to attend and record payments

- **Role:** Author 1, Attendee 1
- **Preconditions:** Registration window open; fee NPR 2,500
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** My ticket → register for the conference
- **Expected:** "Payment due NPR 2,500"
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### P-4 — Register to attend and record payments

- **Role:** Author 1
- **Preconditions:** Registration window open; fee NPR 2,500
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** My ticket
- **Expected:** A QR ticket is shown
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### T-2 — Issue and verify certificates

- **Role:** Author 1, Reviewer 1
- **Preconditions:** C-1 done (Author 1 checked in); Reviewer 1 completed a review
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** My certificates → download the PDF
- **Expected:** Correct name, conference, date; opens in a PDF reader
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### K-3 — Issue, verify, revoke and correct certificates

- **Role:** Author 1
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); Q-2/Q-3 done
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** My certificates → download the PDF
- **Expected:** Verification ID and QR code printed; on the UAT copy a "demonstration" band (not a public address)
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### L-7 — Moderate live questions in a session

- **Role:** Author 1
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); a session running now, chaired by uat-chair
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Open the moderation page of a session you do not chair
- **Expected:** Refused
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

## Reviewer

Account: uat-reviewer1@ / uat-reviewer2@example.com (role Reviewer). Start at: http://localhost:8090/c/uat-2027/login

### V-2 — Assign and complete peer reviews

- **Role:** Reviewer 1
- **Preconditions:** S-1 and S-2 done (two submitted papers)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** My reviews → accept the assignment; open the paper
- **Expected:** Paper and file visible; no author names (double-blind)
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### V-3 — Assign and complete peer reviews

- **Role:** Reviewer 1
- **Preconditions:** S-1 and S-2 done (two submitted papers)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Submit a review: scores, "Minor revision", comments to author and confidential comments
- **Expected:** Saved; the convenor sees it
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### V-4 — Assign and complete peer reviews

- **Role:** Reviewer 2
- **Preconditions:** S-1 and S-2 done (two submitted papers)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Decline the assignment with a reason
- **Expected:** The convenor sees the decline; can assign someone else
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### V-5 — Assign and complete peer reviews

- **Role:** Reviewer 1
- **Preconditions:** S-1 and S-2 done (two submitted papers)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Try to open Author 2's paper (not assigned)
- **Expected:** Refused
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### D-3 — Record decisions and handle a revision

- **Role:** Convenor + Reviewer 1
- **Preconditions:** V-3 done (a completed review)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Assign, review "Accept", then record Accepted
- **Expected:** Acceptance email to the author
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### T-2 — Issue and verify certificates

- **Role:** Author 1, Reviewer 1
- **Preconditions:** C-1 done (Author 1 checked in); Reviewer 1 completed a review
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** My certificates → download the PDF
- **Expected:** Correct name, conference, date; opens in a PDF reader
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

## Session chair

Account: uat-chair@example.com (role Session chair). Start at: http://localhost:8090/c/uat-2027/login

### G-6 — Build and publish the programme

- **Role:** Session chair
- **Preconditions:** D-3 done (an accepted paper)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** My sessions → mark the paper as presented
- **Expected:** Saved; only for sessions they chair
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### Q-7 — Record attendance with QR tickets and correct it

- **Role:** Session chair
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); P-2/P-4 done (paid registrations with tickets)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Your session → session check-in for Attendee 1; if the check-in window is enforced, try outside it
- **Expected:** Recorded once; outside the window the server refuses with the opening times
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### L-1 — Moderate live questions in a session

- **Role:** Session chair
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); a session running now, chaired by uat-chair
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Moderate your session: switch on pre-moderation, open Q&A
- **Expected:** The room shows "open"
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### L-3 — Moderate live questions in a session

- **Role:** Session chair
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); a session running now, chaired by uat-chair
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Approve and highlight the question
- **Expected:** Shown to the audience within about 5 seconds, highlighted on top, without the name (anonymous)
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### L-5 — Moderate live questions in a session

- **Role:** Session chair
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); a session running now, chaired by uat-chair
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Mark it answered; close Q&A
- **Expected:** New questions are refused with a clear message
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### L-6 — Moderate live questions in a session

- **Role:** Session chair
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); a session running now, chaired by uat-chair
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** History and CSV export
- **Expected:** Who approved, hid, answered; anonymous questions stay anonymous in the export
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### O-1 — Run live polls and the projector view

- **Role:** Session chair
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); L-1 done
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Create a single-choice poll (results after closing); edit the draft
- **Expected:** Draft saved and editable; leaving with unsaved text asks first
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### O-2 — Run live polls and the projector view

- **Role:** Session chair, Attendee 1, Attendee 2
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); L-1 done
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Open the poll; both attendees vote; Attendee 1 votes again
- **Expected:** One vote each; the second vote is refused ("already voted")
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### O-3 — Run live polls and the projector view

- **Role:** Session chair, Attendee 1
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); L-1 done
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Multiple-choice poll with at most 2 answers; choose 3
- **Expected:** Refused: at most 2
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### O-4 — Run live polls and the projector view

- **Role:** Session chair
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); L-1 done
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Projector view on a second screen with live results
- **Expected:** Totals update within a few seconds; no names anywhere
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### O-5 — Run live polls and the projector view

- **Role:** Session chair, Attendee 2
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); L-1 done
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Set results to hidden; look at the attendee view
- **Expected:** No totals shown until the setting changes
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### O-6 — Run live polls and the projector view

- **Role:** Session chair, Attendee 1
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); L-1 done
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Close the poll; try to vote afterwards
- **Expected:** Refused ("voting has closed"); final totals equal the votes cast
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

## Staff

Account: uat-staff@example.com (role Staff). Start at: http://localhost:8090/c/uat-2027/login

### C-1 — Check people in on the event day

- **Role:** Staff
- **Preconditions:** P-2 and P-4 done (a paid registration with a ticket)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Check-in desk → search Author 1, check in
- **Expected:** Marked present; a second check-in is recognised as a repeat
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### C-2 — Check people in on the event day

- **Role:** Staff
- **Preconditions:** P-2 and P-4 done (a paid registration with a ticket)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Scan Author 1's QR ticket with a phone or webcam (show P-4's ticket on another screen)
- **Expected:** Same result as C-1
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### C-3 — Check people in on the event day

- **Role:** Staff
- **Preconditions:** P-2 and P-4 done (a paid registration with a ticket)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Try to open Papers or Reports
- **Expected:** Not available to staff
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### Q-2 — Record attendance with QR tickets and correct it

- **Role:** Staff
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); P-2/P-4 done (paid registrations with tickets)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Check-in desk → Scan: scan Attendee 1's ticket (phone camera on an HTTPS address, or Upload QR image)
- **Expected:** "Checked in" with name and category; scanning again says it is a repeat for today, and no second record appears
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### Q-3 — Record attendance with QR tickets and correct it

- **Role:** Staff
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); P-2/P-4 done (paid registrations with tickets)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Check-in desk → Enter ticket code for Author 1
- **Expected:** Same result as Q-2
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### Q-6 — Record attendance with QR tickets and correct it

- **Role:** Staff
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); P-2/P-4 done (paid registrations with tickets)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Scan a QR code that is not a ticket (e.g. any website QR)
- **Expected:** A clear "not a ticket for this conference" message; nothing recorded
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

## Attendee

Account: uat-attendee1@ / uat-attendee2@example.com (role Attendee). Start at: http://localhost:8090/c/uat-2027/login

### P-1 — Register to attend and record payments

- **Role:** Author 1, Attendee 1
- **Preconditions:** Registration window open; fee NPR 2,500
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** My ticket → register for the conference
- **Expected:** "Payment due NPR 2,500"
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### P-5 — Register to attend and record payments

- **Role:** Attendee 2
- **Preconditions:** Registration window open; fee NPR 2,500
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Try to register twice
- **Expected:** The second time is refused
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### G-4 — Build and publish the programme

- **Role:** Attendee 1
- **Preconditions:** D-3 done (an accepted paper)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Add sessions to "My agenda"; download the calendar file
- **Expected:** Calendar entries at the right local times
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### T-4 — Issue and verify certificates

- **Role:** Attendee 1 (part-paid, not checked in)
- **Preconditions:** C-1 done (Author 1 checked in); Reviewer 1 completed a review
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** My certificates
- **Expected:** No participation certificate
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### Q-1 — Record attendance with QR tickets and correct it

- **Role:** Attendee 1
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); P-2/P-4 done (paid registrations with tickets)
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Portal → My ticket
- **Expected:** A QR ticket and a ticket code are shown; "Email me my ticket" is offered
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### L-2 — Moderate live questions in a session

- **Role:** Attendee 1
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); a session running now, chaired by uat-chair
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Programme → your live session → ask a question, anonymously
- **Expected:** "Will appear once a moderator approves it"
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### L-4 — Moderate live questions in a session

- **Role:** Attendee 2
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); a session running now, chaired by uat-chair
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Upvote the question; tap again quickly
- **Expected:** Count goes up once; tapping again removes your vote; you cannot upvote your own question
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### O-2 — Run live polls and the projector view

- **Role:** Session chair, Attendee 1, Attendee 2
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); L-1 done
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Open the poll; both attendees vote; Attendee 1 votes again
- **Expected:** One vote each; the second vote is refused ("already voted")
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### O-3 — Run live polls and the projector view

- **Role:** Session chair, Attendee 1
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); L-1 done
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Multiple-choice poll with at most 2 answers; choose 3
- **Expected:** Refused: at most 2
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### O-5 — Run live polls and the projector view

- **Role:** Session chair, Attendee 2
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); L-1 done
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Set results to hidden; look at the attendee view
- **Expected:** No totals shown until the setting changes
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### O-6 — Run live polls and the projector view

- **Role:** Session chair, Attendee 1
- **Preconditions:** Needs the conference-features candidate and its schema changes on the UAT copy (not deployed yet); L-1 done
- **Starting page:** http://localhost:8090/c/uat-2027/login
- **Do:** Close the poll; try to vote afterwards
- **Expected:** Refused ("voting has closed"); final totals equal the votes cast
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

## Any

Account: any UAT account. Start at: the account's sign-in page

### R-5 — Join the conference and manage one's account

- **Role:** Any
- **Preconditions:** UAT environment set up (uat-setup.mjs); mail viewer http://localhost:8026 open
- **Starting page:** the account's sign-in page
- **Do:** "Forgot password" for one UAT account; open the email; set a new password; sign in
- **Expected:** Works; the old password no longer does. Write the new password down
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### R-6 — Join the conference and manage one's account

- **Role:** Any
- **Preconditions:** UAT environment set up (uat-setup.mjs); mail viewer http://localhost:8026 open
- **Starting page:** the account's sign-in page
- **Do:** Sign in with a wrong password 3 times
- **Expected:** A clear message; no hint whether the address exists
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### R-7 — Join the conference and manage one's account

- **Role:** Any
- **Preconditions:** UAT environment set up (uat-setup.mjs); mail viewer http://localhost:8026 open
- **Starting page:** the account's sign-in page
- **Do:** Profile: change your name; click "My portal" before saving
- **Expected:** "Discard changes?" is asked; "Keep editing" keeps the text
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

### N-1 — Inform participants and review communication

- **Role:** Any
- **Preconditions:** Earlier scenarios done (they produce notifications)
- **Starting page:** the account's sign-in page
- **Do:** The bell icon after the steps above
- **Expected:** In-app notifications match the emails
- **Actual result:** ____________________
- **Pass / Fail / Blocked:** ______  **Usability (1–5):** ___  **Comments:** ____________  **Bug ID:** ____

