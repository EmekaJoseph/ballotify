# Floor election mode: plan

Status: **built** (8 Dec 2026), not yet tried at a real meeting. E-voting only.

## What it is

A second kind of event for groups that elect their officers at the meeting itself:

- Posts are filled one at a time ("rounds"), in the order the meeting chooses.
- For each post, 2 or 3 people are nominated from the floor. The organiser types their names in on the spot; there is no list prepared in advance.
- Members vote on their phones with their voting code. One code = one vote per round.
- When voting closes, the person with the most votes becomes the post (e.g. Chairman) and, if the post has a vice, the 2nd becomes the vice (e.g. Vice Chairman).
- Anyone not elected (usually the 3rd) can be nominated again for a later post.
- Some posts have no vice: only the 1st is elected.
- Ties and refusals are decided by the organisers. For a tie they can run a **follow-up vote** between the tied people.

## The ground rule: normal elections are not touched

- Events get a `mode`: `standard` (every existing and future normal event) or `floor`. The default is `standard`, so every normal event behaves exactly as it does today.
- Floor elections use **their own tables, API routes and pages**. The existing ballot, categories, candidates, vote counting, results and report code is not changed.
- Guards both ways:
  - The normal ballot, vote and results endpoints refuse a floor event (404).
  - The floor endpoints refuse a normal event (404).
  - The categories and candidates screens don't appear for a floor event.
- The whole existing test suite must still pass unchanged. New tests also check that a normal event is unaffected.

**Shared with normal events (reused, not changed):**
- creating the event, its name, logo and date;
- the voters list: codes, importing, emailing or WhatsApp-sending codes, printing code slips;
- team members and their roles;
- the event audit log;
- the account validity lock;
- the offline bar and the support button.

## How a meeting runs

### Before the meeting (organiser)
1. Create an event and choose **Floor election** (new choice on the create screen; normal election stays the default).
2. Optionally list the posts in order, e.g.
   - Chairman, with vice "Vice Chairman"
   - Secretary, with vice "Assistant Secretary"
   - Treasurer, no vice

   Posts can also be added on the spot during the meeting.
3. Add members and give out codes, exactly as today. A code works for every round of the meeting.

### At the meeting
1. **Members open the voting link once and enter their code.** Their phone then shows "Waiting for the next vote".
   - The code is kept only for that browser tab. A **"Use a different code"** button lets members share a phone: a member without a smartphone can borrow one and vote with their own code.
2. **The organiser opens a round** on the control screen, for example "Chairman / Vice Chairman", and types the 2 or 3 nominees as they are called out.
   - As the organiser types, matching names from the member list and earlier nominees are suggested, so the same person is spelled the same way each time.
   - **People already elected at this meeting are flagged:** "Ada Obi was elected Chairman in round 1". The organiser must tick "Nominate anyway" to go ahead. (Blocked or warned: see open question 1.)
   - Name typos can be corrected until voting starts.
3. **The organiser starts voting,** with an optional countdown (1, 2, 3 or 5 minutes, or none).
   - Every member's phone shows the ballot at the same moment, with no refresh needed.
   - Members pick one nominee and submit, and see "Your vote is counted".
   - Nominees are shown in a random order on each phone, so the first name has no advantage.
4. **While voting is open,** the control screen and projector show "**84 of 120 have voted**" and the time left. **Nobody, the organisers included, sees the counts until voting closes.** That way the timing of the close can't be used to favour anyone.
5. **The organiser closes voting**, or the countdown ends it. Late votes are refused by the server.
6. **The result is shown,** nominees ranked with their votes, and the system **proposes**: 1st → Chairman, 2nd → Vice Chairman.
   - **A tie** that affects the result (tie for 1st, or for 2nd when there is a vice) shows a notice. The organiser either picks the person themselves, or clicks **"Follow-up vote"**, which creates a new round with only the tied people. Its result fills the place in question.
   - **A refusal:** the organiser can pick someone else for the post or the vice, including the 3rd, or leave it empty.
   - The organiser clicks **"Declare result"**. The round is then final and shown as declared on the projector and on members' phones.
7. Next round. People declared earlier are flagged in later rounds; everyone else (including all 3rd places) can be nominated again.

### Mistakes
- A round can be **cancelled** before voting starts.
- Once voting has started, a round can't be deleted or have nominees changed. The organiser can close it and declare nothing, then start a fresh round. Every step is written to the event audit log, as with normal events.
- A declared result can be **re-opened for re-declaring** (e.g. someone declined after the declaration). This is recorded in the audit log.

## Screens

| Screen | Who | What |
|---|---|---|
| Create event | Organiser | New choice: Normal election / Floor election |
| **Meeting control** (dashboard, per event) | Owner and editors (viewers watch only) | Rounds list; current round: nominees, start / close voting, countdown, voted count, results, declare; add a round; follow-up vote |
| **Member voting page** (public link) | Members | Enter code once; waiting screen; ballot when a round opens; "counted"; declared results so far |
| **Projector screen** | Organiser's laptop on the projector | Large: current post and nominees, countdown, "84 of 120 voted", then the declared winner and vice |
| **Meeting report** | Organiser | Every post with winner and vice, every round (including follow-ups and cancelled ones), votes per nominee, ballots per round, times; print and CSV |
| Voters list | Organiser | As today; "voted" shows how many rounds each code voted in |

The voting page, projector and control screen follow the existing E-voting look. Phones are the main target.

## Secrecy and safety (same standard as normal elections)

- **No record of who voted for whom.** The server records only that code X voted in round 5, to stop a second vote in that round, and adds 1 to the chosen nominee's count. These are the same rules as normal voting.
- **One vote per code per round,** enforced by the database. It still holds if two phones submit the same code at the same moment.
- Code guessing is limited by the existing protection (CodeGuard and rate limits).
- Results are hidden until a round closes, from everyone.
- Votes are counted inside a transaction, so 300 votes arriving at once are all counted correctly. The fixes from the "300 voters" work apply.

## Live updates and large meetings

- Phones are told about round changes through Pusher, as the live results are now. If Pusher isn't available or is full, phones check every few seconds instead. The answer to that check is cached for 2 seconds, so 300 phones checking cost very little.
- **Pusher's free plan allows 100 phones connected at once.** In bigger meetings the rest fall back to checking every few seconds, which works but shows a new round 2–5 seconds later. For meetings over 100 people, a paid Pusher plan makes every phone update instantly.

## Technical outline (for building)

**Database** (new tables only, plus one column on `events`):
- `events.mode`: `standard` | `floor`, default `standard`.
- `floor_rounds`:
  - `event_id`, `position`, `title`, `vice_title` (null = no vice);
  - `status`: `draft` | `voting` | `closed` | `declared` | `cancelled`;
  - `voting_opened_at`, `closes_at` (countdown), `voting_closed_at`, `ballots`;
  - `follow_up_of` (round id, for follow-up votes);
  - `winner_nominee_id`, `vice_nominee_id`, `declared_at`.
- `floor_nominees`: `round_id`, `name`, `normalized_name`, `votes`.
- `floor_round_voters`: `round_id`, `voter_id`, `created_at`, unique (`round_id`, `voter_id`). Records only *that* the code voted in the round.

**Backend:**
- New `FloorRoundController` (organiser) with routes under `/api/events/{event}/floor/...`, and the same role rules as today:
  - owner and editors run the meeting;
  - viewers read only.
- New `FloorBallotController` (public) with routes under `/api/public/floor/{token}/...`:
  - state (cached),
  - check code,
  - vote.
- New `FloorBallotBox` for counting. It does not touch `BallotBox`.
- Broadcast: a public `floor.{event}` channel event "round changed" (no vote content), and the voted-count update on the organiser's private channel.
- Pest tests covering:
  - the full meeting flow;
  - one vote per round;
  - votes refused after close;
  - results hidden while voting;
  - ties and follow-ups;
  - declare and re-declare;
  - flagging people already elected;
  - roles;
  - 300 concurrent votes;
  - normal events refused by the floor routes, and floor events refused by the normal routes.

**Frontend:** new pages:
- `dashboard/events/[id]/floor` (control);
- `floor/[token]` (members);
- `floor/[token]/screen` (projector);
- `report/floor/[id]`.

Plus the mode choice on the create screen and a "Floor election" badge on event cards. Normal event pages get no other changes.

## Build order

1. **Backend:** schema, models, organiser and member APIs, counting, broadcasting, tests.
2. **Meeting control screen** and the mode choice on create.
3. **Member voting page.**
4. **Projector screen and meeting report.**
5. Checks:
   - the full test suite;
   - typecheck and build;
   - a rehearsal meeting with several phones.

## Nominations from members (added 8 Dec 2026)

- On a post not yet voted on, the organiser clicks **Open nominations**. Members' phones (same link, same code) show "Nominate someone for Chairman": one name per code per post.
- The organiser sees the names put forward, with how many times each was nominated, and clicks **Add to ballot** for the ones they choose. Names can still be typed in directly. **The organiser decides who goes on the ballot.**
- Starting the vote closes nominations for that post. Nominations can be opened before the meeting too: members use the link with their code.
- Nothing records who nominated whom: only that a code has nominated for that post (to allow one each).

## Decisions (8 Dec 2026)

1. **People already elected:** warn, and the organiser can tick "Nominate anyway".
2. **After each round:** members see every nominee's vote count once the result is declared.
3. **Ending:** only when the organiser clicks "End voting" (it can be reopened).
4. **Results are automatic:** when voting closes (button or countdown), 1st takes the post and 2nd the vice. A tie for either place, or no votes, waits for the organiser (pick, or a follow-up vote). "Change result" stays for refusals. A follow-up vote settles itself but is not listed as a post of its own.
5. **Wording:** the screens say "Voting", not "Meeting".
6. **Live counts (9 Dec 2026):** an on/off switch per event ("Live counts" on the Voting bar), off by default. On: members' phones, the projector and the organiser see the counts while a vote is open. Phones are pinged at most every 3 seconds and also check every 5 seconds during a live vote.
