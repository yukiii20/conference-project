# Live Q&A and polls guide

## Participants (portal → Q&A)

- Choose the session. Questions are open from the session's start until the configured time after its end, unless a
  moderator opens or closes them by hand.
- **Ask** up to 5 questions per session, 300 characters, one every 15 seconds; the same question twice is refused.
  Text is shown exactly as typed (no formatting, links or HTML).
- **Hide my name from other participants**: other people and the projector do not see your name. The moderators and
  the system still know who asked; this is not complete anonymity, and the page says so.
- If the session uses **approval**, your question shows "Waiting for approval" to you only until a moderator approves it.
- **Upvote** others' questions (once each; tap again to remove your vote). You cannot vote for your own.
- **Polls**: when a poll is open it appears above the questions. Choose one answer (or up to the stated number),
  then **Submit vote**. You see "Your vote has been recorded". You can change your vote only if the poll allows it.
  Results appear live, after voting closes, or not at all, as the organisers chose. Nobody sees how anyone else voted.
- Asking and voting need a confirmed registration; anyone allowed to view the conference content can read.
- The page refreshes about every 5 seconds while it is open (it pauses in a background tab and retries more slowly
  after connection problems; "Connection problem: showing the last update" tells you when).

## Moderators (session chairs for their sessions; convenors and managers for all)

Open `/moderate/<conference>/<session>` (session chair section, or from the programme). On a phone or laptop:
- **Questions are**: "Open during the session (automatic)", "Open now" or "Closed".
- **Approve before showing**: new questions wait in the **Pending** tab. **Approve** shows a question; **Reject**
  hides it (the asker still sees it as hidden; nobody else does).
- **Answered**, **Hide**/**Show**, **Highlight** (pinned first, framed on the projector), **Delete** (confirmation).
- Questions marked "Anonymous to the audience" show you who asked; be discreet.
- **Moderation history** lists who approved, hid, answered, highlighted or deleted what, and when.
- **Export Q&A report (CSV)**: approved and answered questions with votes; anonymous questions stay anonymous.
- **Projector view** opens `/display/<conference>/<session>` in a new tab: large text, conference colour and logo,
  the current poll and the approved questions — never anyone's name. Sign in on the projector computer as a
  moderator first.

## Polls (on the moderation page)

1. **New poll**: a question and 2–10 answers; one answer or several (optionally "at most N"); whether people may change
   their vote; who sees results (live / when voting closes / moderators only). Saved as a **draft**.
2. Drafts can be edited or deleted. **Open voting** publishes it; then the question and answers are frozen (also by the
   database), so no recorded vote can become invalid. Only one poll can be open per session.
3. **Close voting** ends it; a closed poll cannot be reopened, and votes that arrive after closing are refused.
4. You can change who sees the results at any time; **Export results** gives totals only (no names).
Opened polls are kept as a record of the session.

## Limits and notes

- No e-mail is sent for questions, votes, polls or Q&A opening: everything is visible live on the page.
- Rate limits protect the server: about 90 refreshes a minute per person, 60 votes and 20 questions per 10 minutes.

## How fresh the screens are (2026-12-16)

Screens refresh themselves about every 5 s (projector 4 s) while visible, pause in hidden tabs, refresh immediately
when shown again, and slow down after network failures, up to 1 minute. Switching session never shows the previous
session's data (fixed 2026-12-16). The server keeps the shared question list and poll totals for at most 2 s
(Redis). A screen is therefore at most about 7 s behind. Final poll totals are exact from the first refresh after
closing. MySQL holds every question, vote and ballot; Redis only holds short-lived copies, and without Redis
everything still works.

Unsaved poll drafts on the moderation page are protected: leaving the page asks first.
