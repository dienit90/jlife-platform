# `jlife-challenges` engine: design for review (M5, #60)

Status: **design draft for owner/consultant review. No code yet.** Building starts after #60 is approved and the #55 decisions D1–D5, D6, D14, D16–D18 are settled ([decision sheet](https://github.com/i12know/jlife-platform/issues/55#issuecomment-6651386035)). Defaults below follow the recommended answers. A changed decision changes the marked rule, not the structure. **D14 changed on 2026-11-18** ([#55](https://github.com/i12know/jlife-platform/issues/55#issuecomment-6983874900), [#112](https://github.com/i12know/jlife-platform/issues/112)): a participant is solo or in up to 3 groups per campaign; see §2 "Group membership" and §4–4b.

Related: [#49](https://github.com/i12know/jlife-platform/issues/49) (spec); #60 (engine) with #61 (screens), #62 (sharing) and #64 (groups/admin); [S5 privacy model](spikes/S5-privacy-model.md); [reading plans](../content/reading-plans/README.md) (#59, done).

## 1. Principles the design enforces

1. **Scripture before score.** The engine serves the Today page's reading first; scoring is a side effect of submitting.
2. **Participation, not quality.** A point needs an entry that passes the campaign's **scoring engine** (§3a), submitted in time. The default engine only checks structure (the S, O, A and P parts are present, in order, and not empty); it never judges wording. No AI or outside service reads entries without its own privacy decision (§3a).
3. **Private by default.** A SOAP entry is readable by its author only. Sharing creates a *separate* snapshot.
4. **A SOAP entry is not a scored day.** Entries exist without a campaign (SOAP after Day 104, P4). Scoring is a separate ledger row.
5. **One point per person per day, enforced by the database**, not by application checks alone.
6. **Individual scoring only.** Groups, sharing and optional reading never change points.
7. **No Disciple.Tools dependency at launch** (D16). Groups feed the existing `jlife_huddles_group_membership` filter.

## 2. Tables (plugin `plugins/jlife-challenges`, prefix `{$wpdb->prefix}jlife_`)

| Table | Key columns | Notes |
|---|---|---|
| `campaigns` | `id`, `campaign_key` (unique slug), `plan_id` (e.g. `rpl-life-and-teachings-of-jesus-2026`), `title`, `start_date`, `end_date`, `timezone` (`America/Los_Angeles`), `grace_days` (D1: `1`), `status` (`draft`/`active`/`closed`; §3c. An older `finished` reads as `closed`), `scoring_engine` | Day content comes from the reading plan (#59) by `day_id`; nothing copied. `scoring_engine` (default `soap-regex`) names the campaign's scoring engine (#98) |
| `groups` | `id`, `campaign_id`, `name` (1–60 chars, plain text), `invite_code_hash`, `invite_expires_at`, `status` (`active`/`disabled`), `started_by` (user ID of the adult who started it; `0` for organizer-made groups; DB version 4) | Invite codes are looked up by an HMAC **hash** (`invite_hash`, unchanged). **#330 PR 2 (DB version 16):** a nullable `invite_secret` holds an encrypted copy of the current code (libsodium XChaCha20-Poly1305, `v1:` + base64(nonce ‖ ciphertext), additional data binds it to the group and campaign; key `JLIFE_INVITE_KEY` in `wp-config.php`, never in the database), so the group's **active members** can see and share the same code again (#372; only its starter before that; §4c "Recoverable invitations"). Without a usable key the column stays NULL and a code is shown once to whoever makes it, as before; organizers never see a code after the one-time reveal. A code lasts until the end of its campaign (§4c, #330). A `disabled` group's code stops working and its members lose its feed and slot (§4c). The name is shown only to the group's members and to organizers |
| `enrollments` | `id`, `campaign_id`, `user_id`, `group_id` (**retired**, see below), `status` (`active`/`removed`), `age_band`, `guardian_consent`, `consent_version`, `consented`, `joined`, `left_at`; **UNIQUE (`campaign_id`, `user_id`)** | **One per person per campaign**: consent, age band, progress, entries and points are personal. It says *that* the person takes part, not *which group* (D14 as changed in #112). "Read on my own" is an enrollment with no membership. `group_id` is no longer written (new rows get `0`) or read; see the note under the table |
| `group_members` | `id`, `campaign_id`, `enrollment_id`, `user_id`, `group_id`, `role` (`member`/`starter`), `status` (`active`/`left`/`removed`), `joined_at`, `left_at`; **UNIQUE (`group_id`, `user_id`)** | **A person is solo (no active row) or in up to 3 groups per campaign** (D14 changed, #112), adults and minors alike. The only source of "who is in this group": the gate, the feed and the `jlife_huddles_group_membership` filter read it. Joining, leaving, moving and removal are audited (D18). `starter` is written by "start a group" (#112 part 2, §4c): its extra rights are seeing again (#330 PR 2) and replacing that group's invite code; they give no extra view of other members |
| `soap_entries` | `id`, `user_id`, `campaign_id` (0 = unscored/personal), `day_id` (`''` if none), `entry_date` (campaign-local date), `body` (**one** text; #98), `status` (`draft`/`submitted`), `submitted_at`, `revision`, timestamps, `carried_from` / `carried_untouched` / `carried_ticks` (practice drafts, §3e; DB version 13); **UNIQUE (`user_id`, `campaign_id`, `day_id`)** for campaign entries | Drafts autosave server-side (M6). New entries on a `soap-regex` campaign are prefilled with the S/O/A/P heading template (never Bible text); on a `reflection-v1` campaign the box starts blank with an optional SOAP template button. `submitted` means the entry has passed the engine; an entry that has not passed stays `draft` with its text saved |
| `soap_revisions` | `id`, `entry_id`, `revision`, `body`, `saved_at` | Edit history after submission (D3) |
| `score_ledger` | `id`, `campaign_id`, `user_id`, `day_id`, `entry_id`, `points` (0/1), `status` (`earned`/`late_no_point`/`removed_by_review`), `reason`, `source` (`platform`/`review`), `engine`, `engine_version` (which scoring engine awarded the row; #98), `created_at`; **UNIQUE (`campaign_id`, `user_id`, `day_id`)** | Written once per person and day, append-only: points are never taken back. Review changes (P1) go through an audited path |
| `group_shares` | `id`, `entry_id`, `user_id`, `group_id`, `campaign_id`, `day_id`, `body` (snapshot of the **whole** entry; #98), `status` (`shared`/`removed`/`hidden`), `hidden_reason`, timestamps; **UNIQUE (`entry_id`, `group_id`)** | A **snapshot**: editing the private SOAP never changes it; sharing again replaces it. One row per entry **per group**: a share to group A is a different row from a share to group B and is read only through group A's feed |
| `share_encouragements` | `id`, `share_id`, `incarnation`, `user_id`, `group_id`, `campaign_id`, `created`; **UNIQUE (`share_id`, `user_id`)** | Encourage (#298, §4m): one per person per post, bound to the post's incarnation (`group_shares.incarnation`, DB version 10). No text. Deleted when the post is removed or the account is deleted |
| `share_replies` | `id`, `share_id`, `incarnation`, `user_id`, `group_id`, `campaign_id`, `body`, `client_key`, `status` (`visible`/`hidden`/`deleted`), `hidden_reason`, `created`; **UNIQUE (`user_id`, `client_key`)** | Reply (#298, §4n): one level under a shared post, bound to its incarnation (DB version 11). Read only by current members of that group. Deleted when the post is removed or the account is deleted. `group_shares` also gained `content_hash` and `edited` (the "Edited" mark) |
| `content_reports` | `id`, `kind`, `item_id`, `share_id`, `incarnation`, `version`, `group_id`, `campaign_id`, `author_id`, `reporter_id`, `reason`, `status` (`open`/`hidden`/`dismissed`), `resolved_by`, `resolved_at`, `created`; **UNIQUE (`reporter_id`, `kind`, `item_id`, `incarnation`, `version`)** | Reports on group posts and replies (#298, §4o; DB version 12). No copy of the reported text. Seen only by organizers on J-Life → Reports, with the author's and reporter's names. Deleted with either person's account |
| `reminder_prefs` | `id`, `campaign_id`, `user_id`, `opted_in`, `opted_out` (both nullable), `consent_version`, `locale` (`en_US`/`vi`), `updated`; **UNIQUE (`campaign_id`, `user_id`)** | Daily reading reminder choices (#63 Phase B, §4d). No email address in the table; absence of a row means no reminders |
| `reminder_sends` | `id`, `campaign_id`, `day_key`, `user_id`, `status` (`queued`/`accepted`/`failed`/`skipped`/`cancelled`), `attempts`, `next_attempt`, `last_error_class` (nullable), `created`, `updated`; **UNIQUE (`campaign_id`, `day_key`, `user_id`)** | Daily reminder queue and log (#63 Phase B, §4e). Only IDs, a status, counters, times and a fixed class: **no email address, subject, body or raw error**. The UNIQUE key is the duplicate guard. Purged with the account |
| `audit_log` | `id`, `actor_user_id`, `action`, `object_type`, `object_id`, `campaign_id`, `detail` (JSON, **never SOAP text**), `created_at` | Enrollment changes, moves, review actions, hides, exports |

**Group membership (D14 changed, #112).** On 2026-11-18 the owner replaced "one primary group per person" with: a participant is **solo or in up to 3 groups per campaign**, minors too. The `enrollments` row stays one per person per campaign because consent, progress, entries and points are personal; groups only decide *who can read what a person chose to share*. Consequences:

- **Scoring never depends on groups.** Solo, one group and three groups earn the same one point per day from the same ledger row. Organizer counts are per group for reporting only (a person in two groups appears in both rows; a solo reader under group `0`); use the ledger for totals. The score export lists a person's active groups in one cell (`A; B`), one row per participant and day.
- **Limit:** at most `jlife_challenges_max_groups()` *active* memberships (an organizer setting on J-Life → Groups, default 4, 1–6; it was a fixed 3 until #284) per person per campaign, enforced when a membership is added (code join, organizer enrollment, a re-join) and re-checked after the write so two simultaneous joins cannot exceed it. A fourth is refused with `jlife_group_limit`. Leaving frees a slot.
- **Migration.** The upgrade `jlife_challenges_upgrade_memberships()` (run by the installer on every deploy, idempotent) copies each `enrollments.group_id > 0` into a `group_members` row (active enrollment → active membership; removed enrollment → removed membership with its `left_at`; `joined_at` = the enrollment's `joined`; role `member`). A row is copied only if no membership exists for that person and group *in any status*, so a re-run never resurrects someone who left. The old column is **retired, not dropped**: it stays `NOT NULL DEFAULT 0` for one release as the migration's source and a rollback aid, nothing writes it and nothing but the upgrade reads it (a test pins that the gate ignores it). A later release drops it once every deployment has migrated.
- **Joining later.** A solo reader or a member can enter another code up to the limit (`/group` has the "Have a code? Join a group" box; the emailed-code join does the same for a new sign-in). Entries saved before joining stay private; they reach the new group only if the author ticks that group on a later save or posts from `/share`. Every join and leave is audited (`group_joined`, `group_left`, `member_moved`, `member_removed`); wrong codes are rate limited per person.
- **Sharing.** One unticked checkbox per active group on the SOAP form, no "share with all", none for a solo reader; `/share` has one section per group; `/group` has a picker when there is more than one group. See §4a.
- **Starting a group** (adults only, §4c): an adult names a group and becomes its `starter` member; it uses one of their 3 slots; at most 2 started per person per campaign; the code and link are shown, and with the invitation key set (#330 PR 2) the same code can be shared again from My Group on later visits, by the starter and, since #372, by every active member of the group; replacing it stays with the starter, in My Marathon > Settings. The age check reads the *stored* enrollment, never the form.
- **Leaving.** `/group` has a confirmed **Leave this group**; the person keeps their past shares in that group (D18) until they remove them from **Groups you left** on `/share`; the slot frees at once.
- **Organizers** can still enroll, move (naming which group is left when there are several) and remove, and (#112 part 2) list, rename, disable and re-enable any group with `wp jlife group ...` (audited; the CLI list shows names, status, the starter's user ID and active member counts, never codes or member names). Since #64 part 1 the same work, plus creating groups, invite expiry and revoking, is on the **J-Life → Groups** admin screen (§4g), which does show each member's *display name* because an organizer cannot add, move or remove someone they cannot name. They never browse feeds (D17).

## 3. Days and scoring

- **Campaign day:** the server converts *now* to the campaign timezone (never the device clock), takes the local date, and counts days from `start_date`. Day 1 = 2026-12-20; Day 104 = 2027-04-02. Outside the range there's no campaign day. The **Mar 14, 2027 DST change** is handled by date arithmetic in the campaign timezone, not by adding 24-hour periods.
- **Submit (#98):** the text is saved first, then passed to the campaign's scoring engine (§3a) synchronously. If the engine **does not pass** it, the text stays saved, no ledger row is written and the page says kindly what to add; submitting again after editing can still earn the point. On the **first** passing submission for a day:
  - on time (local submit date ≤ day date + `grace_days`) → ledger row `points=1, status=earned`
  - otherwise → ledger row `points=0, status=late_no_point`, and the response says why (D2)
  - the row records the engine id and version that passed it
- **Idempotent:** the ledger insert relies on the UNIQUE key. A double tap, a retry or a second device can't create a second row.
- **Edits** (D3) write a revision and never touch the ledger. Points are only added, never revoked: a later edit, or a later engine, can't take a point back.
- **Totals** ("N of 104") are computed from the ledger.

## 3a. Scoring engines (#98)

Whether an entry earns the day's point is decided by a separate, pluggable **scoring engine**, so writing and saving never depend on the entry's structure.

- **Contract:** `jlife_challenges_score_entry( $text, $context )` returns `{ passes: bool, reasons: string[], engine: id, version: string }`. It is deterministic for a given input and engine version. `$context` carries the campaign row, day key and day index. An engine is registered with the `jlife_challenges_scoring_engines` filter (id → label, version, callback).
- **Selection:** `campaigns.scoring_engine`; unknown or empty falls back to the default, `soap-regex`.
- **Engines available:** `soap-regex` (the first engine; existing campaigns) and `reflection-v1` (#210; campaigns created from the Nov 29, 2026 pilot on, including the official Marathon). A campaign names exactly one.
- **`soap-regex` (first engine; kept for existing campaigns):** passes when `S`, `O`, `A` and `P` headings appear in that order and each has non-whitespace content beyond its heading. A heading is a line starting with the letter (any case) and then `:` or a dash (`—`, `–`, `-`), optionally followed by the English or Vietnamese template word. A plain hyphen glued to the next word (`A-rôn`, `A-đam`: Vietnamese writes names with hyphens) is text, not a heading, unless that word is the heading word (`S-Scripture`). The untouched template does not pass. Failure reasons are short, kind and translatable (for example "Add something under P — Prayer").
- **`reflection-v1` (#210, owner decision 2026-11-21, [#205 comment 7069225640](https://github.com/i12know/jlife-platform/issues/205#issuecomment-7069225640)):** one rule for free-form reflections and SOAP entries. An entry passes with **at least 20 words of the person's own, at least 8 of them different**. Headings (both languages) and the day's printed questions do not count as the person's words. SOAP is an **optional scaffold**: a "Use SOAP template" button never erases text, and a suggested SOAP-practice day never disqualifies a free-form entry. The engine only counts words: **no AI or semantic assessment**, no outside calls. It is deterministic and versioned; the ledger records `engine` and `engine_version` on every scored row.
- **Policy for any engine:** the rule is **fixed per campaign before Day 1** (`wp jlife campaign set-engine` is refused once Day 1 has started or any entry exists), is published on the Rules page first, and **never re-scores history**. One point per person per campaign per day.
- **Never revokes:** engines decide at submit time only. A future engine that runs later (for example a classifier) can add a quality signal for organizers; it can't remove a point.
- **Out of scope until decided separately:** any engine that sends entries to an AI or other outside service. Entries include prayers and some participants are 13–17, so that needs an updated consent wording, an update to [integration-boundaries.md](integration-boundaries.md), and a data-processing agreement or self-hosting first.

## 3b. The current campaign (#177)

From Dec 14, 2026 a person can be enrolled in two campaigns at once: the Nov 29–Dec 13 pilot, which is ending, and the official Dec 20 Marathon, which is upcoming. Every route must agree on which campaign is "current". **One rule** decides it, in `includes/current-campaign.php`: `jlife_challenges_pick_campaign( $campaigns, $purpose )`. Nothing else may sort campaigns by `start_date` or by the `test-` prefix.

**Phase of a campaign** at a moment, in the campaign's own timezone (`campaigns.timezone`, `America/Los_Angeles` for every J-Life campaign), comparing calendar dates as §3 does:

| Phase | When |
|---|---|
| `draft` | `status = 'draft'`. Never current, never joinable |
| `closed` | `status = 'closed'` (added by #179), or any other status that is not `draft` or `active`. View-only: never joinable |
| `upcoming` | `active`, and today is before `start_date` |
| `running` | `active`, and `start_date` ≤ today ≤ `end_date` |
| `ended` | `active`, and today is after `end_date` |

A day starts at 00:00 campaign time: the pilot is `upcoming` until Nov 28 23:59:59, `running` from Nov 29 00:00 to Dec 13 23:59:59, and `ended` from Dec 14 00:00. The Marathon is `upcoming` until Dec 19 23:59:59 and `running` from Dec 20 00:00.

**Order (first wins):**

1. **Real, running**: the latest `start_date`, then the higher ID.
2. **Real, upcoming**: the **nearest** `start_date`, then the lower ID.
3. **`test-*`, running**: as 1.
4. **`test-*`, upcoming**: as 2.
5. **Ended or closed**: the most recent `end_date`, then real before `test-*`, then the higher ID.

`test-*` campaigns are disposable staging campaigns (§4b, #86). A running or upcoming real campaign always outranks a test one, even a test campaign that is running while the real one has not started yet. A running test campaign still outranks an ended real one. This keeps the earlier rule's guarantee that a staging test campaign never captures real sign-ups (#176, #178), and it means a tester enrolled in both sees the real campaign, as before. A test campaign is chosen only when no real campaign is running or upcoming for that purpose.

**Purposes.** The same order serves both questions; only the candidates differ:

| Purpose | Candidates | Used by |
|---|---|---|
| `join`: which campaign a new enrollment goes into | Every campaign on this site in phase `running` or `upcoming` (so `status = 'active'` and not past `end_date`). The `jlife_challenges_open_campaign` filter can still override the answer | `jlife_challenges_open_campaign()`: "Read on my own", "Start a group" (join form and signed-in), the `jlife-auth` join paths, the organizer screens' default campaign |
| `view`: which campaign a signed-in participant sees | The campaigns of the person's **active** enrollments, in any phase but `draft` | `jlife_challenges_participant_campaign()`: Today, My Marathon, My Group, `/share`, joining another group from My Group, and the reminder target |

**Invite codes** are tied to one group, so a code join lands in that group's campaign. The code works only while that campaign is joinable (`running` or `upcoming`): a code for a group in an ended, closed or draft campaign is "not valid", like any other unknown code. Joining from My Group also needs the code's campaign to be the person's current campaign (unchanged).

**Reminder target.** The person's `view` campaign. The same campaign also anchors the account's Bible choice, Scripture language (§4f) and screen language (#159), so it is not cleared when a campaign closes; refusing reminder changes and sends for a closed campaign is #179.

**The 2026–27 timeline under this rule** (one person enrolled in both, America/Los_Angeles):

| Moment | Current (`view`) | New joins (`join`) |
|---|---|---|
| Nov 28 evening (pilot created) – 23:59 | Pilot (upcoming: "Almost time") | Pilot (nearest start), even if the Marathon is already `active` |
| Nov 29 – Dec 13 | Pilot (running) | Pilot |
| Dec 14 – Dec 19 | Marathon (upcoming: "Almost time") once enrolled in it; otherwise the pilot (ended) | Marathon |
| From Dec 20 | Marathon (running) | Marathon |

Two real campaigns running on the same dates should not happen; if they do, the one that started later wins, which is what the old rule did.

**The pilot campaign and "I'll start Dec 20" (#178).** The pilot is an ordinary campaign: key `pilot-2026-12` (the prefix is `pilot-`, never `test-`, so the staging cleanup cannot touch it), Nov 29–Dec 13, 2026 (15 days), `America/Los_Angeles`, status `active`, the same reading plan as the Marathon. It is created by `wp jlife pilot create` (deploy choice `pilot_campaign`), which is safe to rerun and creates no groups and enrolls no one. The pilot is recognised only by its key prefix; **which campaign is current is still decided only by the rule above.** While the pilot is a person's current campaign and has not ended, Today, My Marathon, My Group and `/share` show the practice banner (the nav items `today`, `marathon` and `group`; not the public reading pages or the sign-out page).

"I'll start Dec 20" is a join mode (`/join/?mode=wait`), offered only while the `join` pick is the pilot. It creates the account as usual (name, age band, language, consent as today) and sets the user meta `jlife_start_official` (UTC time of the choice). It enrolls no one, records no consent and no reminder choice, and the rollover (#180) reads `jlife_challenges_waiting_for_official_ids()` to enroll those people in the official campaign. The flag is not a consent and is not cleared by enrolling in the pilot.

**Not part of this rule:** moving people between campaigns (#180). Closing is §3c.

## 3c. Closing a campaign (#179)

The Nov 29–Dec 13 pilot is frozen on Dec 14 (owner decision D4-A on #174). The Feb 12, 2027 purge of practice reflections was dropped by owner decision on 2026-11-28 ([#174](https://github.com/i12know/jlife-platform/issues/174#issuecomment-7244791439), [#186](https://github.com/i12know/jlife-platform/issues/186#issuecomment-7244791210)): they are kept privately, with no promise to keep them more than 60 days after LATOC ends on April 2, 2027, and the purge (#186) is no earlier than June 1, 2027, without deleting accounts. Closing is the freeze.

- **How:** `wp jlife campaign close <id> [--dry-run]`, on the site that holds the campaign, run by the owner. The dry run prints counts only (active enrollments, active groups, entries, ledger rows, live shares, queued reminders) and changes nothing. A real run sets `campaigns.status = 'closed'` and cancels the campaign's queued `reminder_sends` rows (`cancelled`, class `campaign_closed`). It writes one `campaign_closed` audit row with the same counts. Only an `active` campaign can be closed. Running it again changes nothing and writes no second audit row.
- **Writes refused** (`jlife_campaign_closed`, "This reading period has closed. You can still read what you wrote, but it can no longer be changed or shared."), each checked by `jlife_challenges_campaign_accepts_writes()` in `gate.php` **after** the caller's own gate, so an outsider still gets the plain denial:
  - SOAP save draft, submit and save changes (also through save-and-share and the REST routes);
  - creating or re-posting (editing) a share. **Removing one's own share stays allowed** (owner decision 2026-11-20): it only reduces what others see;
  - group joins (code, organizer add, a new enrollment), moves, starts, new groups and invite resets. A code for a closed campaign is "not valid" (§3b);
  - new `score_ledger` rows, refused again inside the ledger writer itself;
  - opting in to reminder emails. Opting out still works, and so does the unsubscribe link;
  - new reports of a post or reply (§4o). Reports already filed stay resolvable.
- **Reminders:** the cron only queues for `active` campaigns, so it skips a closed one. A row queued just before the close is cancelled by the close. If a tick still picks one up, the sender cancels it instead of mailing.
- **Reads unchanged, nothing more visible:**
  - each person still reads their own entries and points;
  - a group's members still read its feed, which is now read-only;
  - non-members, organizers and anonymous visitors are refused exactly as before.
  - The day screen of a closed campaign shows the reading and the person's own text read-only, with the notice above: no form, no share boxes.
  - Organizer actions that only reduce visibility (hiding a share, revoking an invite code, removing a member, a person leaving a group) stay available.
- **Still the anchor:** a closed campaign stays the person's reminder target (§3b) for the account's Bible choice and language settings.
- **Earlier reading (#174, D4-A):** once a closed or ended campaign is no longer the person's current one (for LATOC, from their Marathon enrollment), My Marathon lists it under **Earlier reading**, linking `/marathon/?past=<id>`. That page shows only the person's own entries, read-only, and their own shares that still show text (live, or hidden with text not yet cleared) with **Remove my post**, listed from `group_shares` itself so a share stays removable even if its SOAP was cleared after sharing. Removing is idempotent (no second audit row) and a failed write is an error, never reported as removed. It is offered only for campaigns of the person's active enrollments in phase `ended` or `closed` that are not current; any other ID shows "Not found or not allowed." Nothing there writes entries, shares, points or memberships (`includes/past-campaigns.php`).
- **Not here:** purging after the retention period (#186); moving people to the next campaign (§3d, #180).

## 3d. Rollover, part 1: the official campaign and its enrollments (#180)

The owner wants the official Marathon and its enrollments **prepared and verified by Dec 18**, so Dec 20 is an activation, not a migration (#174). Part 1 creates the campaign and carries enrollments; groups are part 2 (#182); reminder consent is asked again (D3-B modified, #181). Everything is site-scoped, with explicit source and destination IDs (ADR 0001); nothing reads or writes another site or another installation.

**Creating the official campaign.** `wp jlife official create [--key=<key>] [--force]` makes `marathon-2026`: Day 1 = 2026-12-20, Day 104 = 2027-04-02, `America/Los_Angeles`, `active`, the same reading plan as the pilot. Running it again changes nothing; `wp jlife official status` prints its key, dates, phase, counts, and which campaign new sign-ups join right now. A key starting with `test-` or `pilot-` is refused.
- **Timing risk.** Under §3b an `active` campaign that is upcoming takes new sign-ups whenever nothing nearer is open. With the pilot on the site (upcoming, running, ended or closed) that is harmless: new sign-ups join the pilot until Dec 13 and the Marathon from Dec 14, which is the plan. With **no** pilot campaign, creating the Marathon early sends every new sign-up straight to Dec 20 and hides "I'll start Dec 20". So `create` refuses (`jlife_official_no_pilot`) unless a non-draft `pilot-` campaign exists, or `--force` is given for a site that deliberately has no pilot.

**The rollover.** `wp jlife campaign rollover --from=<source id> --to=<destination id> --preview|--execute|--verify`, run by the owner (as an organizer) on the site that holds both campaigns, normally after the pilot is closed (§3c) and before Dec 18. Output, the audit row and logs are **counts only**, plus the two campaigns' keys and phases so the operator can see they picked the right ones.

| Who carries over | How |
|---|---|
| Every person with an **active** enrollment in the source | Same WordPress user ID and `age_band` as the source enrollment. `consent_version` and `consented` as recorded on the source enrollment; if that is empty, as recorded on the account (`jlife_consent_version`, `jlife_consent_at`, written by the consent step) |
| Every person on this site who chose **"I'll start Dec 20"** (#178) | The age band they gave when choosing (stored per site with the choice, `jlife_start_official_band` as a user option). Consent as recorded on the account. A choice recorded before this change, or on another site, has no band here: skipped and counted (`skipped_wait_details_missing`); they can still join from `/join` |
| Someone whose source enrollment was removed or left | Not carried (`skipped_left_source`), even if they also chose to wait |
| Someone already enrolled in the destination (e.g. joined directly after Dec 14) | Left exactly as they are (`already_enrolled`) |
| Someone removed from the destination | Not put back (`skipped_removed_in_destination`) |

- **What never carries over:** SOAP entries and revisions, `score_ledger` rows, shares, group memberships and groups (#182), reminder choices and queued sends (#181: consent is asked again), and guardian consent (`guardian_consent` is per campaign and recorded again by an organizer where the D19 option is on). The new enrollment is solo, with `joined` = the run time. Official points start at 0. (Separately from the rollover, each person's own submitted practice entries come back to them as drafts: §3e, #305.)
- **Fails closed** (nothing written) when: the actor is not an organizer on this site; either ID is not a campaign on this site (`jlife_rollover_not_found`); the IDs are equal (`jlife_rollover_same`); the source is a `test-` campaign or a draft (`jlife_rollover_source_invalid`); the destination's key starts with `test-` or `pilot-`, it is not `active`, or it is not still upcoming (`jlife_rollover_destination_invalid`); the destination already has SOAP entries, ledger rows or shares (`jlife_rollover_destination_not_empty`). Preview and execute both check all of these.
- **Safe to rerun:** each enrollment is one `INSERT IGNORE` on the UNIQUE (`campaign_id`, `user_id`) key, so a second run adds nothing, two runs at once cannot duplicate, and a run that stops part-way is finished by running it again. Each execute writes one `campaign_rollover` audit row (counts and a source snapshot, no user IDs). The source campaign is only read.
- **Verify** recomputes the expected people and reports: `expected`, `enrolled_once` (expected people with exactly one active destination enrollment), `missing`, `duplicate_enrollments`, `destination_enrollments`, destination ledger rows, entries and shares (must be 0), `executed`, `source_changed_by_run` (the source's row counts before and after the last execute differ, which would mean the rollover touched it) and `source_changed_since_run` (the source changed after the last execute, e.g. someone removed a pilot post under Earlier reading: reported, not a failure). It passes only when an execute has run, `missing`, duplicates, the three destination counts and `source_changed_by_run` are all 0, and exits non-zero otherwise.
- **After the rollover:** the official campaign is each carried person's current campaign (§3b: upcoming beats ended or closed), so Today shows "Almost time" from Dec 14 and Day 1 on Dec 20, and the closed pilot moves to My Marathon → Earlier reading (§3c).

**Part 2: official groups, with organizer review (#182, D2-A).** Groups, memberships and invite codes belong to one campaign, so pilot groups are never repointed: new official groups are made from a plan the organizer reviews. `wp jlife campaign rollover-groups --from=<source id> --to=<destination id> --plan=<file>` with one of:

- `--preview` writes the **plan file** (refused if the file exists, so an edited plan is never overwritten). It is a CSV, mode 0600, never printed: a first line `# jlife rollover-groups plan; from=<id>; to=<id>`, a header `group_key,group_name,role,user_id,age_band,name_for_review`, then one row per active membership of each **active** source group (a disabled group, someone who left, and solo readers are not listed). `group_key` is a stable plan key (`g<source group id>`; an organizer adds new ones such as `new-1`). `age_band` and `name_for_review` are for reading only; the destination enrollment's age band is what counts. The display name (an email-like name shows as `Participant #ID`) is there because reviewing user IDs alone is not practical; the file never leaves the server. Cells that start with `= + - @` get a leading `'`, as in the score CSV (§4h).
- **Editing**, in a spreadsheet or text editor: rename (change `group_name` on all of a group's rows), merge (give one group's rows the other's `group_key` and name), drop (delete a group's rows), move a person (change their row's `group_key` and name), remove a person (delete their row). Keys must not change after an execute.
- `--validate` reads the plan and writes nothing. It reports counts and error classes only: `bad_row`, `unknown_role` (only `member` or `starter`), `group_name_invalid` (§4c rules), `group_name_mismatch` (one key, two names; names are never assumed unique), `duplicate_membership`, `minor_starter` (by the destination enrollment's age band), `group_limit` (more than 3 groups for one person, counting their other destination groups) and `start_limit` (starter of more than the start limit). People without an active destination enrollment (not carried by part 1, or removed since) are counted as `not_enrolled`, never added and not an error.
- `--execute` refuses a plan with any error class, then, for each plan group: finds the group it made before (by plan key) or makes a new one with `jlife_challenges_create_group()` (audited; a new hashed invite code valid until the campaign's last day), records `started_by` for the first starter, and adds each enrolled person with `jlife_challenges_add_membership()` (audited, source `rollover`, limits re-checked). Each new group's code goes only into `<plan>.codes.csv` next to the plan (mode 0600, never printed); a lost code is replaced in J-Life → Groups. With `JLIFE_INVITE_KEY` set the new groups also get an encrypted copy, so their starters can share the code from My Group; groups made before the key can be backfilled from the codes file without rotation (`wp jlife group backfill-invites`, §4c). One `campaign_rollover_groups` audit row per run, counts only.
- `--verify` compares the plan with the database: groups and memberships found, missing, with a different role, members not in the plan, active destination groups made outside the plan, plus `plan_errors`. It passes when nothing planned is missing or has another role and the plan has no errors.
- **Rerun and recovery:** the plan key → group ID map is kept in the option `jlife_rollover_groups_<destination id>` and written right after each group is made; memberships are skipped when already active. A second execute adds nothing; an interrupted one is finished by running it again. A crash in the instant between making a group and recording it would leave one empty group; `--verify` counts it under `unplanned_groups`, and an organizer disables it.
- **Never:** shares, entries, points or the source's groups, memberships or codes change; a source code never opens a destination group (separate groups; and a closed source's codes open nothing, §3c).

## 3e. Practice entries carry into the Marathon as drafts (#305)

Owner decision 2026-11-30 ([#305](https://github.com/i12know/jlife-platform/issues/305)): practice and Marathon share one reading plan, so when Marathon Day N opens, the person's practice Day N reflection is waiting on Today as a **draft**. It **adds to** #182 (D2-A) without changing it. The rollover itself (§3d) still copies no entry, point, share, reply or encouragement. Code: `includes/carry-forward.php`.

**When the draft is made.** Lazily, when the person opens Today or `/soap?day=` (a page view, never a form post) and has **no** row for that campaign and day. There is no rollover step, so there is nothing to run or rerun. The row is written with `INSERT IGNORE` on UNIQUE (`user_id`, `campaign_id`, `day_key`): any existing row, even an empty one (a draft the person cleared, a photo added and removed), means they have started that day, and no practice text is offered. All of these must hold:

- the person has an active enrollment, the campaign takes writes, and the day **has opened** (a starter reading ahead, #209, gets the draft only on the day);
- the **source** is the campaign recorded by the #180 rollover into this campaign (the `campaign_rollover` audit row; never guessed from a name or date), it uses the same reading plan, and the person has an active enrollment there (the same people the rollover carries). With several recorded sources, the latest one the person is in;
- the person's source entry for the same day is **submitted** (private ones too) and has text, or a photo this campaign accepts.

**What the draft holds.**

| Part | Rule |
|---|---|
| Text | The practice entry's current text |
| Photo | The draft's **own copy** (new files, new `photos` row), made only when the draft is created. Removing or replacing it never touches the practice photo. Not copied if this campaign does not accept photos. If the copy fails, a text draft is kept without the photo; a photo-only draft is not made, and the next view tries again |
| Group boxes | Pre-ticked: for each practice group the entry is shared to (`shared` or `scheduled`; not a post the person removed or an organizer hid), the group made from it by `rollover-groups --execute`, if the person is an active member of it. The link is the #182 plan-key map (option `jlife_rollover_groups_<campaign>`), where `g<practice group id>` names the group made from that practice group. A practice group with no such key (dropped, renamed key, merged into another group's key) stays unticked; the person can still tick any of their groups. **Owner decision 2026-11-30:** merged, dropped and re-keyed groups stay unticked, as built |
| Not carried | Replies, encouragements, posts, points and revisions. They stay with the practice under Earlier reading (§3c) |

**Nothing happens before Submit.** The draft is an ordinary private draft: no share, ledger row, audit row or email. Submit scores and shares it under the normal rules (§3a, §4a, §4j). The page says it was brought over and that nothing is shared or counted until Submit.

**The ticks are the person's.** They are stored with the draft (`soap_entries.carried_ticks`) and replaced by what the person ticks: autosave and Save draft remember the boxes, so an unticked box does not come back. Submit clears them, and sharing then behaves as for any entry.

**The person's own writing wins, also when it is only on their device.** `soap.js` keeps a backup of text that has not reached the server. While the carried draft is still untouched (`carried_untouched`), a backup that was **not** written on top of it is new writing: it replaces the practice text, the boxes are unticked, and the next save drops the carried photo and ticks (`carried_from` back to 0). A backup written on the carried draft (an offline edit of it) is restored and keeps the photo and ticks.

**Consent wording (owner decision 2026-11-30).** The practice-period sentence on `/consent` is deliberately unchanged: it keeps saying reflections "might not be shown in the journey".

**Organizers.** An untouched carried draft is not shown in the Daily view or its CSV: it counts as no entry until the person changes or submits it.

**Data (DB version 13).** `soap_entries.carried_from` (source entry ID, 0 = not carried), `carried_untouched`, `carried_ticks` (group IDs). No new table: account deletion and test-campaign removal already delete entries and photos.

## 4. Privacy matrix: new rows for the engine

Extends the [S5 matrix](spikes/S5-privacy-model.md) with the M5 objects. S = SOAP entry and its revisions; L-self = own ledger detail; L-counts = per-day/group counts; GS = group share; X = score export (CSV, no SOAP text, no email, no tokens). Site-admin reads apply only to a **confirmed** group (#48, fixed in #68).

**Future rows, not built (owner-approved capability, 2026-11-21; #213, #214).** Participant devotional contributions (an object "DC": offer, select, publish, revoke, anonymous read) and public comments on `/reading/` need their own rows and per-cell tests **before any code**, including how an organizer may read offers to pick one (the site-admin cells above say no today). A DC is a separate consented copy, never a view of the private entry (S) or of a group share (GS).

Since D14 changed (#112) a participant is **solo** (no group) or in **up to 3 groups** per campaign. "Group" in the GS columns means *that one group*: every row is read per group, so a person's rights in group A say nothing about group B.

| Actor | S read | S write | L-self | L-counts | GS read | GS create / remove | GS hide | X |
|---|---|---|---|---|---|---|---|---|
| Author (participant) | ✅ own | ✅ own | ✅ | own group's counts only if D5 allows (default ❌) | ✅ each group they are in | ✅ own entries, to each group they are in (≤3, one choice per group) | ❌ | ❌ |
| Member of group A (reading group A's feed) | ❌ | ❌ | ❌ | ❌ | ✅ A's shares only | ❌ (not others') | ❌ | ❌ |
| Member of group A, asking for group B (not a member) | ❌ | ❌ | ❌ | ❌ | ❌ B | ❌ | ❌ | ❌ |
| Solo reader (enrolled, no active membership) | ✅ own | ✅ own | ✅ | ❌ | ❌ no feed | ❌ no group to share to | ❌ | ❌ |
| Group leader (P2) | ❌ | ❌ | ❌ | ✅ own group (D5) | ✅ as a member of that group | ❌ | ❌ | ❌ |
| Group starter (#112 part 2): the adult who made one group | same as any member of that group; **no extra view** of others' entries or progress. Their one extra right is to replace *that group's* invite code (§4c); seeing it again is every member's since #372 | | | | | | | |
| View own group's invite (#330 PR 2; opened to members by #372): the current code and link of the selected group | ✅ any **active member** of that **active** group, starter included (the feed's gate, `jlife_challenges_can_read_feed()`: active membership on an active enrollment), only while its campaign takes new members, and only when the encrypted copy decrypts and still matches the stored hash. ❌ a non-member, a former member (starter included), a member of another group, an inactive enrollment, anyone for a disabled group, organizers and site admins who are not members (they may revoke or replace, never read), anonymous. Reading never creates, replaces or extends a code. Never in an audit row, log or export, and in no URL but the join link itself | | | | | | | |
| Former member after leaving or a move (D18) | own S only | own | own | ❌ | ❌ that group | remove own old shares only | ❌ | ❌ |
| Site admin / organizer | ❌ (P1 review path only, audited) | ❌ | ✅ (D5) | ✅ | ❌ browse (D17) | ❌ | ✅ reported posts, audited, author told (D17) | ✅ |
| Anonymous | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ |
| Magic-link actor | ❌ (bridge off at launch) | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ |

**Help, Rules and Privacy pages (#65).** Ordinary public WordPress pages that the owner writes in wp-admin, seeded once as drafts by `wp jlife help-pages seed`. They read and write **no participant data**: the only stored values are three page IDs in site options (`jlife_challenges_help_page_id`, `jlife_challenges_rules_page_id`, `jlife_challenges_privacy_page_id`). The footer on the participant screens, the consent step's Privacy link and the SOAP help link resolve a page in the reader's language and are left out unless it is published, so they add no new access path and need no matrix row of their own.

Unknown campaign, group or entry → **denied, indistinguishable from "not found."**

### 4a. Share on save (#98, per group since #112): one checkbox per group

The SOAP form has **one unchecked checkbox for each group the participant is in**, labelled with the group's name. There is no "share with all" box and no default tick. A **solo reader** (no active membership) sees no share box at all. It is a second way to create the same group share (GS create), not a new kind of access. The whole saved entry, including Prayer, is the snapshot; there are no field choices. The share engine's rules apply unchanged, per group; this table is the row that the access-control tests in `test-share-on-save.php` and `test-multi-group-sharing.php` pin down.

| Case | Result |
|---|---|
| No box ticked, or a draft save/autosave | No post is created or changed |
| Box(es) ticked on Submit / Save changes, save succeeded | One post **per ticked group** (create, or update the same one; retries never duplicate). Groups not ticked get nothing. Saved without a point still counts as saved |
| Box ticked, save failed (denied, closed day) | No post |
| Member of a ticked group | Reads the post (first name only) in that group's feed only |
| Member of a group that was **not** ticked, other-group member, outsider, organizer, anonymous | Cannot read the post or that feed |
| Group ID in the request that is not one of the author's active groups | Refused for that group (denied, same as "not found"); nothing is posted there |
| Solo reader (no active membership) | No share box; any share request is denied; no group row is ever created |
| Someone else's entry | Cannot be shared: denied, same as "not found" |
| Fourth group | Refused at join (never a fourth box); the share rules never need a limit check |
| Minor, 13–17 (D19, decided 2026-11-05) | Same as any member, per group: posts to the groups they tick, with no guardian step in J-Life (the church's consent process covers it). Minors may belong to up to 3 groups like adults |
| Minor awaiting guardian consent, only where a deployment turns `jlife_challenges_require_guardian_consent` on | Save and point stand, no post to **any** group, the page says so |
| Post hidden by an organizer (D17) | In that group only: not re-posted, not updated, not un-hidden; the page says so; save and point stand. Posts to the author's other groups are unaffected |
| Entry saved **before** joining a group | Stays private; it reaches the new group only if the author ticks that group on a later save (or posts it from `/share`) |
| Member who left or was moved from a group (D18) | Past shares stay with the old group; the person loses that feed; the new group never sees their old shares; they can still remove their own old shares |
| Share failed after a good save | The page says so plainly, naming the groups; the entry and any point are kept |

Unchecking later never removes a post; removal stays with the per-group "Remove from this group" flow on `/share`.

### 4b. Membership rows (#112)

| Case | Result |
|---|---|
| Join with a valid code (signed in) | Adds one active membership for that group; the enrollment (consent, progress, points) is unchanged; audited |
| Join with an invitation, read on your own or start a group, with an emailed code (#323) | **No enrollment, membership or group at code entry.** The join is saved for 60 minutes for that account, and made only when the person confirms what is named on `/consent/` (new people) or `/join/` (people who already consented). The form is tied to the exact saved join it showed: if that was replaced, used or expired, nothing is made, and the same form sent twice makes one. Invitation, age band, group limits and campaign are checked again then. Solo and start use the campaign open at that moment |
| Name and age while confirming (#323) | Asked only when the account has no stored age band (§ "Signed-in shortcut"), so a new person can correct what was typed for them. With a stored band neither is asked and posted values are ignored. 13–17, stored or corrected, cannot start a group: nothing is made |
| Join a group the person is already in | Refused (`jlife_already_enrolled`), no duplicate row |
| Join with a code whose group's campaign has ended, is closed or is a draft (#177, §3b) | Refused as an unknown code (`jlife_invite_invalid`, counts toward the hourly limit); no enrollment or membership is written. The code itself is unchanged |
| Any membership change in a **closed** campaign (#179, §3c): code join, organizer add or move, start, new group, invite reset | Refused (`jlife_campaign_closed`; a code is "not valid"); nothing is written. Leaving, organizer removal and invite revoke still work. Feeds stay readable by their active members only |
| "Read on my own" or "Start a group" while two campaigns are active (#177) | Joins the §3b `join` campaign only: running before upcoming (nearest start), real before `test-*`; never an ended, closed or draft campaign |
| Fourth active membership in one campaign | Refused (`jlife_group_limit`), for adults, minors and organizer enrollment alike; the first three are untouched |
| Leave a group, then join another | The slot frees up; the left group's shares stay there (D18); audited |
| "Read on my own" (`/join/?mode=solo`) | Creates or keeps the enrollment with **no** membership; consent and age band recorded as for any join |
| Enrollment removed by an organizer | All the person's memberships end with it |
| Feed read or membership list of group G | Only active members of G (through an active enrollment); the gate never answers from `enrollments.group_id` |
| Account deletion, test-campaign removal | Memberships are deleted with the enrollment (no orphan rows) |
| Rollover, part 2 (#182, §3d): an organizer turns a reviewed plan into destination groups and memberships | Only enrolled destination participants are added, through the normal membership checks (3 groups, adults-only starters, active group and enrollment); new codes go only to a 0600 file; the plan file (names, user IDs) is 0600 and never printed; output and audit are counts and classes only. Source groups, codes, shares and entries are untouched, and source codes never open a destination group |
| Rollover, part 1 (#180, §3d): an organizer carries source enrollments and "I'll start Dec 20" choices into an upcoming destination on the same site | Writes only new destination enrollments (same user, age band and consent record; no group, no guardian consent, no reminder row); never reads or writes another site; never touches source rows; refused for non-organizers and for a test, draft, started or non-empty campaign. Output and audit are counts only |

### 4c. Start a group (#112 part 2)

An adult can make a group and manage its invite code. Replacing the code is the **only** extra right (#372; seeing and sharing it was starter-only under #330 PR 2 and is now every active member's); the starter reads exactly what any member reads. Audit actions: `group_started`, `group_joined` (role `starter`), `invite_reset` (by `starter` or `organizer`), `group_start_refused` (minor or a limit), `group_left`, `group_renamed`, `group_disabled`, `group_enabled`, `share_removed`.

**Pages.** `/join/?mode=start` (new sign-up, adults only: the age is asked and a minor is refused before any email is sent, and again on the stored or confirmed age band); **Start a group** on `/group` for an adult with a free slot (hidden for minors and at 3 groups); on the page after the confirm step (or after the form on `/group`) the code and link are shown once with copy buttons. A reload of that form never makes a second group (a one-use token). **/join notices:** the group limits (after the join is confirmed, §4b) and "minors cannot start a group" (after the code is checked) are shown on a page with **Continue**; the person is signed in either way. Someone already in the invitation's group goes straight to it.

**Signed-in shortcut (#323 D1): stored age band.** On `/join/` a signed-in participant confirms their account instead of getting a second emailed code, and the form asks the age only when nothing is stored (`jlife_auth_stored_age_band()`). The stored band is, in order: the current campaign's active enrollment, then any other active enrollment, then the history (enrollments that were left or removed, and the band kept with "I'll start Dec 20"), where any 13–17 record wins over an adult one. A stored band always wins over the form, so a minor can never start a group or become an adult through this form.

| Case | Result |
|---|---|
| Adult with an active enrollment and a free slot starts a group | One `groups` row (campaign = the open campaign, `started_by` = them) and a `starter` membership that counts toward their 3 groups; the code is shown once; audited (`group_started`, `group_joined`, `invite_reset`) |
| Minor (13–17) starts a group | **Always refused**, on the stored enrollment's age band (a form field cannot override it): `jlife_minor_cannot_start`; no group, no membership; the form is never shown; `/join/?mode=start` refuses a minor before any email is sent; audited as `group_start_refused` |
| Person with no enrollment | Denied, nothing created |
| Start above the start limit | Refused (`jlife_start_limit`): at most `jlife_challenges_max_started_groups()` per person per campaign (organizer setting, default 4 and never above the group limit; it was 2, then 3, before #284), counted over every status, so leaving or an organizer disabling the group does not free the count. My Group then says so in place of the Start a group form, instead of hiding it silently |
| Start while already at the group limit | Refused (`jlife_group_limit`); no group row is created (no orphan) |
| More than 5 creation attempts in an hour (refused ones count) | Refused (`jlife_start_rate`) |
| Group name | Sanitized (`sanitize_text_field`), 1–60 characters, never a blank; anything else is refused (`jlife_group_name_invalid`) |
| Start a group, or reset the invite code: the group's own active starter, or an organizer | New code that lasts until the end of the campaign (§ below); the old one stops working at once; audited with who did it. **Fail closed (#330):** the hash and expiry are written in one statement; if the database write fails or changes no row, the old code and expiry stay as they were, no `invite_reset` is audited, no code is shown and the person sees "We could not save a new invite code" (`jlife_invite_save_failed`). Starting a group whose code cannot be stored takes the new group and the starter's membership back out (audited as `group_discarded`, reason only), so no group is left with a dead code and the start slot is not used. The take-back is verified by counting the rows again; if a delete failed, what is left is disabled, loses its code and `started_by`, its memberships are marked `removed`, the failure is audited as `group_discard_failed` (row counts only) and the person sees "Something went wrong … please ask an organizer" (`jlife_group_cleanup_failed`) rather than "Nothing was created" |
| Reset: another member, a non-member, a starter of a different group, a former starter, anonymous, or a starter of a disabled group | Denied (`jlife_denied`); the code is unchanged |
| See the current code again (#330 PR 2; #372): an active member of the group, starter included, on My Group for the selected group | ✅ the code and link with share/copy buttons, and a person-plus link to them beside the group name, when the encrypted copy decrypts with the configured key **and** its code still matches `invite_hash`; anything else (no key, a hash-only group made before PR 2, a wrong key, a tampered or moved value, a mismatch, an expired or revoked code) shows no code: the starter gets the replacement prompt, other members are told that the group starter or an organizer can help. Once the campaign takes no new members there is no section and no icon. Viewing writes nothing |
| See the current code: a non-member, former member or former starter, member of another group, inactive enrollment, anyone for a disabled group, organizer who is not a member, anonymous | ❌ no code (`jlife_challenges_member_invite()` answers `denied`); organizers manage codes but never read them through the admin screens or the CLI |
| Replace the code from My Marathon > Settings > **Groups you started** | A collapsed list of the active groups the person actively started; each item links to the existing `/group?g=ID&confirm=reset` page, which re-checks the starter and posts to the existing handler. No new handler or logic |
| Confirm page opened, cancelled or reloaded; My Group or Settings viewed | Nothing rotates. The confirm form carries a one-use token (`jl_reset_token`), claimed atomically per user before anything changes (one `INSERT IGNORE` on the options table; claims older than a day are cleared): posting the same form again, or twice at the same moment, never makes a second code; a failed new code gives the token back so the same form can retry; a form without a token is refused with nothing changed |
| Starter reads a member's entry, progress, score counts, or a group they are not in | ❌ denied; the group feed returns only what members shared, the same as for a member |
| Organizer lists, renames, disables or re-enables any group (starter-made included) | ✅ through `wp jlife group list\|rename\|disable\|enable`, and (since #64) rename and (since #158) disable/enable on **J-Life → Groups** (§4g); no participant-facing path; audited as `group_renamed`, `group_disabled`, `group_enabled`. Listing shows names, status, starter's user ID and active member counts; never codes, hashes, entries or member names |
| Disabled group | Its code stops working; members lose its feed and the slot is freed; past shares stay stored (re-enabling restores them) but are readable by nobody meanwhile. Re-enabling is refused if it would put a member over 3 groups |
| Group name seen by | Its active members and organizers, and an invited person between verifying their email and confirming the join (next row). Another participant asking for the group by ID gets "Not found or not allowed" with no name; the audit log holds IDs |
| Invited person, not yet a member (#323): the name of the one group their saved join is for | ✅ only that person, signed in with the emailed code, on `/consent/` or `/join/`, for at most 60 minutes, and only while the invitation still opens that group. ❌ before the code is entered (email, waiting page, resume link), any other account, staff, or once the join is confirmed, dropped, replaced or expired. The name only: no members, count or posts |
| Saved join's typed details (#323): the new group's name, first name and age band from the request | ✅ only that person, signed in with the emailed code, on `/consent/` or `/join/`, for at most 60 minutes: the new group's name always, the account's first name and the requested age band only when the account has no stored band. ❌ before the code is entered (email, resume link), any other account, or staff |
| Leave a group | Feed access ends and the slot frees; the person's past shares stay with the group (D18) until they remove them from "Groups you left" on `/share`; audited (`group_left`). A starter who leaves stops holding the code (organizers can still reset or disable) |
| Author removes an old share in a group they left (or one an organizer closed) | ✅ only their own; others get denied; audited (`share_removed`) |
| Earlier reading page (`/marathon/?past=<id>`, §3c): a person's own entries and shares in an ended or closed campaign that is not their current one | ✅ the person only: their own entries (read-only) and their own live or hidden shares, which they may remove (audited `share_removed`, also in a closed campaign). Anyone else, another campaign ID, or the current campaign: "Not found or not allowed."; nobody else's entry, share or name is shown |

**Invite expiry: until the campaign ends (#330, owner decision 2026-12-04).** A group's code used to expire after 60 days, which ended a code made on Dec 20 in mid-February, partway through the Marathon (Dec 20 to Apr 2). Now `jlife_challenges_reset_invite()` sets `invite_expires` to **23:59:59 on the campaign's `end_date` in the campaign's own timezone**, stored as UTC like every other time (`jlife_challenges_invite_expiry_for_campaign()`: for Dec 20 to Apr 2, 2027 in Pacific time that is `2027-04-03 06:59:59` UTC). This applies to Start a group, a starter's new code, an organizer's reset from WP-CLI and organizer-made groups. The code works through the last second of the end date and not after the next local midnight. The joinable-campaign rules (§3b) still decide whether a code opens anything: a code for an ended, closed or draft campaign is "not valid" whatever its date. The J-Life → Groups screen still lets an organizer pick a number of days for a code; that explicit choice is kept (counted from the plugin clock), and so is the rollover's own computed expiry (§3d), which is never earlier than the campaign's last day. Help text should say a code works during the campaign, not forever.

**Extend-only migration (DB version 15).** On the first request after the deploy, `jlife_challenges_upgrade_invite_expiry()` moves `invite_expires` of a group to the campaign-end value **only when that is later**, and only for groups that are `active`, have a stored hash (not revoked), have an expiry that has not yet passed, and (implicitly) belong to a campaign with a usable end date. It never shortens an expiry and never rotates a code, so every link already sent keeps working. It does not touch a revoked code (empty hash), an expired code (nothing is revived), a code with no expiry, or a disabled group (re-enabling later does not revive an expired code either). It changes no table or column, is idempotent (a second run finds nothing to extend), and runs for a site at version 13 or 14 (version 14 is #333's `group_shares.starter`, which may already be deployed). It runs before the table step and reports failure instead of swallowing it: a failed read or a failed write returns an error, `jlife_challenges_maybe_upgrade()` then stops before the table step, keeps the stored version, releases its lock and logs one line (no names, no codes), and the next request runs it again (rows already extended stay extended, which is safe because the step is idempotent). An update that matches no row because the group changed after it was read (replaced, revoked or disabled; the update also requires `status = 'active'`) is counted as `skipped`, not as a failure. It writes one `invite_expiry_extended` audit row of counts only (`examined`, `extended`, `skipped`, `failed`) when it extended anything or failed.

**Recoverable invitations (#330 PR 2, owner decision 2026-12-04, Option A).** A starter used to see a code once; a starter who lost it had to make a new one, which stopped every link already sent. (#372, owner decision of 2026-12-07, revises who may read the stored copy: every active member of the group, not only its starter. Replacing a code is unchanged.) Now, next to the unchanged lookup hash, `jlife_challenges_reset_invite()` stores an **encrypted copy** of the new code in `groups.invite_secret` (DB version 16, nullable), in the **same** `UPDATE` as the hash and expiry. This is the first application-layer encryption in the codebase, a deliberate trade-off: a hash cannot be reversed by anyone, while the encrypted copy can be read by whoever holds both the database and the key.

- **Format.** libsodium `sodium_crypto_aead_xchacha20poly1305_ietf_encrypt` (PHP's sodium or WordPress's bundled `sodium_compat`), a fresh random 24-byte nonce per write (no deterministic values), stored as `v1:` + base64(nonce ‖ ciphertext). The additional data is `jlife-invite|group:<id>|campaign:<id>`, so a value copied onto another row does not decrypt. The prefix leaves room for a key id later.
- **Key.** The constant `JLIFE_INVITE_KEY` in `wp-config.php`: 32 random bytes, base64, one per installation, **separate from `wp_salt()`** so a salt rotation does not touch it. Never in the database, source control, logs, issue comments or test evidence. Provisioning, backup (stored separately from database backups, #162), loss, restore and rotation: [invite-key.md](invite-key.md).
- **Readiness gate.** `jlife_challenges_invite_key_status()` is `ready`, `missing`, `invalid` (not 32 bytes of base64) or `unsupported` (no cipher). Anything but `ready` keeps today's behaviour for compatibility (no copy stored, the one-time reveal, the "we cannot show the current one again" prompt), but it is not silent: administrators see an error notice in wp-admin and `wp jlife invite-key status` exits with an error, so an installation expected to support persistent invitations fails its readiness check.
- **Fail closed.** With a ready key, the copy must decrypt back to the new code before anything is written; a failed encryption or a failed or no-op write returns `jlife_invite_save_failed`, keeps the old hash, expiry and copy, audits nothing and shows no code (so a working invitation is never revoked by a failure, and success is never reported falsely). `invite_reset` is audited with `stored` 1 or 0.
- **Reading.** `jlife_challenges_member_invite( $user, $group )` returns the code only to an active member of the active group (`jlife_challenges_can_read_feed()`, #372), while the campaign is open, before the expiry, and after decrypting **and re-verifying** `hash_invite(code) === invite_hash`; any failure is a state with no code. `jlife_challenges_starter_invite()` and `jlife_challenges_get_invite_for_starter()` are the same checks narrowed to the starter, for the new-code form. Non-members, organizers included, never read it; admin screens and the CLI still never show a code. My Group is sent with no-cache headers (`nocache_headers()`), so the authenticated page is not stored by a shared cache.
- **Pages.** My Group shows every active member of the selected group the code and link with the share/copy component (#330 PR 1a supplies the share button) and help text saying it stays the same until a new one is made (members are told that the starter or an organizer can make one). The name line reads name, member count, person-plus icon (#372): the icon links to that section and, where the browser has Web Share, opens the share sheet instead; how long it works comes only from its stored expiry (#330 PR 1a). It offers no routine "new code" button. Replacing a code lives in **My Marathon > Settings > Groups you started** (collapsed, explicit target group), which links to the existing confirm page. After a confirmed replacement with a stored copy, the handler redirects to My Group (`?invite=new`), so the code is never in a POST response and a reload repeats nothing. Without a key the new code is shown once on the POST response, as before.
- **Legacy groups.** Groups whose code was made before PR 2 (or without a key) have only the hash. Their codes keep working until they expire or are revoked or replaced; nothing rotates automatically and there is no second valid hash. Their starter sees, once per visit: "We can't show this group's current code again, but it still works. To get a link you can share any time, make a new one; the old code then stops working." with a link to the same confirm page, which states the consequence before anything changes. Rollover groups whose plaintext codes are legitimately in the 0600 `<plan>.codes.csv` can be backfilled **without rotation**: `wp jlife group backfill-invites --codes=<file> [--dry-run]` encrypts a code only when its HMAC matches an active group's current hash and that group has no readable copy yet, writes only while the hash is still the same, prints and audits counts only (`invite_backfill`), and is safe to rerun; delete the file afterwards as before.
- **Revoke and take-back** clear the copy with the hash. **Key rotation** never changes a code: set the new key, then `wp jlife invite-key reencrypt --old-key-file=<file>` (counts only, audited as `invite_reencrypted`, idempotent). A lost key does not break any code (the hash still works); those starters see the legacy prompt (and other members the ask-for-help line) until they replace their code or the key is restored.
- **Salt dependency.** Rotating WordPress salts still invalidates every code (below). The copy then decrypts to a code that no longer matches the hash (state `mismatch`), so the starter is told the code no longer works and is offered a new one; a copy that does not decrypt at all (wrong or lost key; state `unreadable`) instead gets the legacy text, because its hashed code still works; nothing is shown that would not work.

**Invite link exposure (#330).** The join link carries the code in its address (`/join/?code=XXXXXXXX`), by design, so that one tap opens the form. That has consequences this design does not remove:

- The code is in the web server's and any proxy's access log, and in the browser history, of everyone who opens the link, and in the message and any link preview of the app it was sent through. Hosts keep access logs for their own retention period; the plugin cannot redact them. Treat the code as a shared secret for one group, replaceable by the starter (a new code stops the old one), not as a password.
- What is done: `/join`, `/signin` and `/consent` send `Referrer-Policy: no-referrer` (and the same as a `<meta>` tag), no-cache headers and `X-Robots-Tag: noindex, nofollow`, so the address is not passed on to any link followed from those pages or cached by a shared cache. Those pages and `/group` load only first-party assets (this site's stylesheet, scripts, manifest and icons: no fonts, analytics, CDN or embeds). The code is never written to the audit log, an error log, a URL other than the join link itself, or a screen other than the reveal (and, since #330 PR 2, My Group: the starter's, and since #372 every active member's); audit rows hold group IDs and the word `starter` or `organizer`.
- What remains: access logs and browser history (above); anyone who has the link can join while the campaign is joinable, within the 3-group limit and the hourly wrong-code limit; and the one-time reveal is only as private as the screen it is shown on.

**Invite verification depends on WordPress auth salts.** A code is stored as `HMAC-SHA256(code, wp_salt('auth'))`. Rotating the WordPress auth keys and salts (the usual "log everyone out" step after an incident) therefore **invalidates every invite code at once**, with no error: each group's starter must make a new code. This is existing behaviour, unchanged by #330 and recorded here so the runbook can say so; decoupling the hash key from the salts (which would need a migration plan that keeps every issued code valid) is tracked as separate technical debt.

### 4d. Daily reading reminder preferences (#63 Phase B, part 1)

A reminder is a message the person asked for. The table holds the choice and the language only: no email address (sending looks it up from the account), no reading content. Sending is §4e; its queue starts from `jlife_challenges_reminder_recipients()`. Audit actions: `reminder_opt_in`, `reminder_opt_out` (detail: language, or `via: link`); never any message text.

| Actor / case | Read the choice | Change the choice | Notes |
|---|---|---|---|
| The participant (active enrollment) | ✅ own | ✅ own, from the join form's unticked box or the "Email me each morning's reading." checkbox on Today (under Save draft) and My Marathon (#135) | Always for the signed-in user: a user ID in a form post or REST body is ignored. The checkbox saves through `POST /jlife/v1/reminder` (signed in, `wp_rest` nonce via cookie auth; `on`, leaving it out keeps it; since #159 a `locale` in the body is ignored) or, without JavaScript, the `jlife_reminder` nonce form; both call `jlife_challenges_set_reminder()`. The row's `locale` is a copy of the account's (see "Language setting" below) |
| The participant, in a **closed** campaign (#179, §3c) | ✅ own | Opt out only; opting in is refused (`jlife_campaign_closed`) | Nothing is sent for a closed campaign: its queued rows are cancelled |
| Another participant, group member, starter or leader | ❌ | ❌ `jlife_denied` | Nothing about who gets reminders is shown to groups |
| Organizer | ✅ (recipient list, for PR 2's queue and status) | ✅ (audited, e.g. `wp` tooling later) | Never reads what anyone wrote |
| Person with no active enrollment (never joined, left, removed) | ❌ | ❌ `jlife_denied` | An organizer cannot set one for them either; a left or removed person is not a recipient even if a row remains |
| Anonymous with a valid unsubscribe link | ❌ | ✅ **opt out only**, for the person and campaign in the signed link | `/unsubscribe/?c=&u=&t=`, `t` = keyed hash of `unsub\|campaign\|user`, compared with `hash_equals`. GET shows a confirm button and changes nothing (link scanners); the confirm POST and an RFC 8058 `List-Unsubscribe=One-Click` POST opt out |
| Anonymous with a forged, other-user, other-campaign or missing token | ❌ | ❌ | The same neutral page for every failure; nothing changes, nothing is logged (no token in any log) |
| Unsubscribe's reach | | | Only `reminder_prefs`. Sign-in codes, the account, enrollment, consent and scoring are untouched (Brevo has no unsubscribe-link setting for transactional mail; an address on its blocked-contacts list stops getting sign-in codes too, see `docs/staging-latoc.md` → Brevo settings) |
| Account deletion, test-campaign removal | | | The person's rows are deleted with the account / campaign |

Recipients require **recorded consent** (`enrollments.consented`): the join form's box is saved before the `/consent` step, so a ticked box alone never makes someone a recipient.

**The opt-in is offered only in saved Live mode (#189, part 1).** The source of truth is the site's saved sending mode (`jlife_reminders_mode`, saved on J-Life → Reminders or by `wp jlife reminders mode`; `jlife_challenges_reminder_optin_offered()`). Ticking Live's confirmation without saving changes nothing.

| Saved mode | Today and My Marathon checkbox | Join form box (`/join`, every way in) | New opt-in accepted | Opt-out (checkbox "off", unsubscribe link) |
|---|---|---|---|---|
| Off (default), Dry run, Test | Hidden (My Marathon keeps Language and My Bible; that section is headed "Bible") | Hidden | ❌ REST `on: true` → 403 `jlife_reminders_not_offered`; a form "on" or a crafted join field saves nothing | ✅ |
| Live | Shown | Shown (unticked) | ✅ | ✅ |

- Hiding changes no data: existing rows (on or off) stay exactly as they are, nobody is turned on, and no consent or consent version is recorded. Switching modes (Off → Live → Off → Live) keeps every campaign-specific choice.
- An absent field is no change: a Language or My Bible save never touches the reminder choice, and `POST /jlife/v1/reminder` without `on` only answers the saved state (it no longer rewrites the row, which used to refresh its consent version).
- A join code requested while Live carries the ticked box; completing it after a switch away from Live still records that choice (it was made while offered).
- The consent page has no opt-in control; its "If you choose daily reminders…" line is versioned wording and is unchanged.
- **#181 coordination:** the Dec 14–19 official-Marathon consent offer must follow this rule: it shows only while the saved mode is Live (the plan is that the owner has reminders Live by then). It must not be shown in Off, Dry run or Test to satisfy #181's older wording, and Live must not be turned on early just to collect consent. Implemented as below.

**Official-Marathon reminder choice during Dec 14–19 onboarding (#181, owner decision D3-B modified).** The choice is made for the official campaign ahead of Day 1; nothing is carried from the pilot.

- *Which campaign:* the reminder target is the person's current campaign (§3b, unchanged). After the pilot ends (Dec 14) and the rollover (§3d) has enrolled them, that is the upcoming official campaign.
- *When it shows:* while that campaign is **upcoming or running** and the saved mode is **Live** (`jlife_challenges_reminder_choice_open()`). An ended or closed campaign (the pilot after Dec 13) offers no choice and accepts no "on".
- *Where:* on Today under "Almost time" (`jlife_challenges_today_no_day_body()`) and on My Marathon. Before Day 1 of a non-pilot campaign it reads "Email me each morning's Marathon reading starting <start date>?" (the campaign's own date); from Day 1 it is the everyday "Email me each morning's reading." (late joiners and anyone who has not chosen).
- *What is stored:* only a tick or untick writes the official campaign's own `reminder_prefs` row, with the consent wording version in force and the account language (#159). The pilot's rows are never read, copied or changed; a pilot opt-in or opt-out pre-ticks nothing (no official row means unticked).
- *No early or duplicate sends:* unchanged sender guarantees. A campaign is queued only on a day 1–N inside its 06:00–12:00 window, so nothing goes out before Dec 20. The UNIQUE (`campaign_id`, `day_key`, `user_id`) key makes Day 1 one row per person. The pilot (closed, or past its end) queues nothing, and a row left queued there is cancelled (`campaign_closed`), so nobody gets a pilot and an official email.

| Actor / case | See the choice | Make the choice | Notes |
|---|---|---|---|
| Enrolled in the upcoming official campaign, saved mode Live | ✅ own, unticked unless they chose for this campaign | ✅ own, recorded against the official campaign | `POST /jlife/v1/reminder` or the `jlife_reminder` nonce form; a user ID or campaign ID in the request is ignored |
| Same, mode Off, Dry run or Test | ❌ | ❌ "on" refused (`jlife_reminders_not_offered`); "off" works | §4d, #189 |
| Only in the closed or ended pilot (not carried) | ❌ | ❌ "on" refused for the closed campaign | Their unsubscribe link and an "off" still work |
| Another participant, group member, starter or leader | ❌ | ❌ | Unchanged |
| Logs | | | `reminder_opt_in` / `reminder_opt_out` audit rows as for every choice; no email address or text |

**Consent record on a later join (#181, from PR #197 decision 4).** `jlife_challenges_open_enrollment()`, the one place every join goes through (invite code, Read on my own, Start a group, organizer add), records the account's existing participation-consent record (`jlife_consent_version` / `jlife_consent_at`) on a new or reactivated enrollment, through `jlife_challenges_rollover_consent()`, exactly as the rollover does. A re-joined enrollment keeps its own record. An account without a record (no `jlife_consent_at`) gets none: the person is asked at sign-in as before, and nothing is invented. Without this, someone who agreed once and then joined the Marathon directly after Dec 14 could never be a reminder recipient there.

**My Bible choice (#140).** Which Bible a participant reads in is a low-sensitivity preference, kept as two user-meta values on the participant's own account, not in `reminder_prefs`: `jlife_bible_version` (a registry key, or absent = follow My language) and `jlife_bible_version_2` (an optional second Bible, or absent = none). It holds only registry keys such as `kt1925` or `nirv`: no email address, no reading content, no Bible text. Stored as ordinary user meta like `locale` (network-wide on multisite: the same person reads in the same Bible on every site they belong to). The owner is `plugins/jlife-scripture` (`jlife_scripture_set_user_choice()` writes, `jlife_scripture_versions_for_user()` resolves); `jlife-challenges` only draws the My Marathon picker and the `POST /jlife/v1/bible` route.

| Actor / case | Read the choice | Change the choice | Notes |
|---|---|---|---|
| The participant (active enrollment) | ✅ own, on My Marathon (the picker) and by the reader when it shows their own readings | ✅ own, from the **My Bible** and **Also show…** selects on My Marathon | Always for the signed-in user: a user ID in a form post or REST body is ignored. Saves through `POST /jlife/v1/bible` (signed in, `wp_rest` nonce via cookie auth; `bible_version` and/or `bible_version_2`, leaving one out keeps it, an empty value or `null` clears it) or, without JavaScript, the `jlife_bible` nonce form. No `GET` route exists |
| A key the registry does not list, or lists as not `enabled` | n/a | ❌ refused (`jlife_bible_unknown`, HTTP 400); nothing changes | Validated against the registry (`bible-versions.json`), never against the posted label. A version disabled *after* it was chosen is not an error for the reader: it falls back to the language default, quietly |
| Another participant, group member, starter or leader | ❌ | ❌ `jlife_denied` / not reachable | No screen, share, group feed or REST route shows anyone else's Bible. `jlife_scripture_versions_for_user()` is a server-side helper: callers pass only the viewer's own ID |
| Organizer | ❌ no screen | ❌ no screen or REST path acts for another person | The choice is a preference, not a record: organizers do not need it |
| Site admin | ✅ at host level only (user meta: `wp user meta get`) | ✅ at host level only | No admin screen shows it; the audit log is not used (a preference change is not an event to keep) |
| Person with no active enrollment (never joined, left, removed) | ❌ | ❌ `jlife_denied` (HTTP 403) | The picker is only on My Marathon, which needs an enrollment |
| Signed out, or a cookie request without the `wp_rest` nonce | ❌ | ❌ HTTP 401, nothing changes | Public `/reading/` pages never read a stored choice: they follow the page language (`?lang=`) |
| Logs | | | A save writes no log line and no audit row; an error never names the posted value or a user |
| Account deletion | | | WordPress deletes the user's meta with the account |

*Default until a person picks:* the Bible follows **My language**: since #159 the account's `locale` (the Language setting below); English → the registry's `default_for: en`, Vietnamese → `default_for: vi`. Once a person picks, the choice stays even if they change the language.

**Language setting (#159).** One **Language** select on My Marathon (English / Tiếng Việt) replaces "Language of the email". The one source of truth is the account's `locale` user meta, which the screens already read (`jlife_auth_front_locale()`). Saving it (`jlife_challenges_set_language()`, `includes/language.php`) writes `locale` and copies the same code onto every `reminder_prefs` row of the person (only `locale` and `updated` change; on/off and consent stay), so the sender is unchanged; the default Bible follows `locale` through jlife-scripture's own answer (the `jlife_scripture_user_language` filter is no longer hooked). Audit action: `language_change` (object `account`, detail: `from` and `locale` codes only). Existing accounts whose saved email language differs from their screen language keep that email language until they next save the setting; the setting shows the screen language (owner confirmed on #159, 2026-11-20).

| Actor / case | Read | Change | Notes |
|---|---|---|---|
| The participant (active enrollment) | ✅ own, on My Marathon | ✅ own | Always for the signed-in user: a user ID in a form post or REST body is ignored. Saves through `POST /jlife/v1/language` (signed in, `wp_rest` nonce via cookie auth; `locale` = `en_US` or `vi`, anything else HTTP 400) or, without JavaScript, the `jlife_language` nonce form. With JavaScript the page then reloads in the new language |
| Another participant, organizer, group member | ❌ | ❌ `jlife_denied` | No screen or REST path acts for another person; organizers cannot change it either |
| Person with no active enrollment | ❌ | ❌ `jlife_denied` (HTTP 403) | The setting is only on My Marathon |
| Signed out, or a cookie request without the `wp_rest` nonce | ❌ | ❌ HTTP 401, nothing changes | Signed-out pages keep the site language or `?lang=` on /join, /signin, /consent and /reading |
| Logs | | | One audit row per change; no log line, no email address or name |

Consent wording: the consent page says reminders are **optional** ("If you choose daily reminders..."); only a ticked box (at joining, or the checkbox on Today or My Marathon) records an opt-in, with the consent wording version in force.

### 4f. On-page Scripture reader (#139, plugin `jlife-scripture`)

No participant data is stored by the reader. It reads the participant's language (My language: the `locale` user meta, the same rule as `jlife_challenges_language_order()`; since #159 the Language setting on My Marathon changes it) and, since #140, their own Bible choice (§4d, "My Bible choice": two registry keys in user meta); a visitor who is not signed in gets the page's locale and the language's default Bible.

| Object | Who reads | Who writes | Notes |
|---|---|---|---|
| Bible text (`jlife_scripture_verses`, network-wide) | Anyone the screen is shown to | Only `wp jlife scripture import` (public-domain datasets, checksum-verified) | Not personal data |
| Passage cache (`jlife_scripture_cache`, network-wide) | The reader, server-side | The reader, one shared row per source + version + passage | Holds licensed text only within each version's cache rule; no user ID, no request data |
| Logs | Host | The cache layer on a failed fetch | Source, version, passage key and a known error code only; never Bible text, API keys or a source's own error message |
| API.Bible source (#141 part 2) | Not a read path: it feeds the same screens above | Server-side only (the reader, `wp jlife scripture try`) | Calls from the server through the client in `jlife-challenges`: the key only in the `api-key` header, never in a URL, log, error or output. **No participant data leaves the site**: a request carries a bibleId and a passage ID; a FUMS report carries a random install ID, a daily session ID and the passage's token, no `uId`, and API.Bible never sees a participant's IP address or account. The shared cache (`jlife_scripture_cache`, network-wide, no user ID) holds licensed text for at most 14 days, never `link_only`/`fallback` results. Logs carry the version key, an outcome code, the passage key and an HTTP status only: never text, the key or a person. NLT, NKJV and CSB are enabled (#141, final part) and run for a participant who chose one, and the NLT is also the English default (owner decision), so English readers and the English public pages show it. The copyright link points to the site's own page in the reader's language (option `jlife_scripture_copyright_page_id`, Polylang `pll_get_post`); no participant data is involved. `wp jlife scripture try` prints one passage to the owner's terminal (CLI only) |
| Public `/reading/<plan>-dNNN/` pages (#139 part 4, #106) | Anyone, signed in or not (a public page: a signed-out Today) | Nobody (display only) | `jlife_challenges_public_reading_page_html()` (`includes/reading-page.php`) builds the page from the reading-day post alone, in Today's standalone shell (`screens.css`, noindex, no tabs, sign-out or theme chrome), with the same functions as Today and `/soap` (`jlife_challenges_render_reading_head()`, `_render_reader()`, `_render_optional_readings()`, `_render_harmony_sections()`). **Who is looking changes one thing only:** a signed-out visitor gets links to `/join/` and `/signin/` (no code or personal data in the URL); a signed-in person gets one link to `/soap/?day=dNNN`. Nothing else is read about them, and apart from that invitation the page is byte-for-byte the same for everyone: **no SOAP text, points, status, group names, names or email, no nonce, no form** (a test compares signed-in and signed-out output and searches for each). **No frame:** no iframe, no `data-src`, no sandbox; Bible Gateway is only ever a link that opens in a new tab (`docs/content-rights.md`), and framing waits for Bible Gateway's written permission or the YouVersion display (#78). It needs no JavaScript. **Day arrows (#272, amending #106):** previous / next links around the day line (#225's markup) go to the same plan's adjacent reading-day posts (`dNNN±1`, found with `jlife_studies_find_reading_day()`) when they exist and are published, so Day 1 has no previous link and the plan's last day no next one; they read only those posts, never the date, the visitor, sign-in or campaign access, so they are the same for everyone (every published day is already open by its address), and carry only the `?lang=` from the switch. With `jlife_scripture_native_reader` on, the day's passages come from `jlife_scripture_maybe_render_day( $day, 0, array( 'language' => <page language> ) )`: **user 0 and a forced language**, so the reader reads no stored My Bible choice, under the English \| Tiếng Việt `?lang=` switch (plain links); its copyright lines and the "Full copyright information" link are the reader's own. Off, or for a version the reader cannot show, the page lists one plain Bible Gateway link per language that has one. The page language is `?lang=` (`en`/`vi`), else a signed-in person's account `locale`, else the site language (`get_locale()`); a signed-in view is sent `no-store`. Default Bible per language from the registry: Kinh Thánh 1925 text for Tiếng Việt, the NLT through API.Bible for English (the Bible Gateway ERV link when the API cannot answer). The optional parallel readings keep their outside links. The Scripture tables are network-wide (`base_prefix`) and hold no personal data, so the call is an ordinary same-request function call (guarded by `function_exists`): no `switch_to_blog`, no cross-site query, nothing crosses the STUDY/HUB boundary |
| Today and `/soap` (#139 part 3) | The signed-in participant, for their own day | Nobody (display only) | With `jlife_scripture_native_reader` on, `jlife_challenges_render_reader()` shows the day's passages from `jlife_scripture_maybe_render_day( $day, get_current_user_id() )`: the viewer's own My Bible choice (§4d), never a user ID from a request, and no way to see anyone else's. The framed Bible Gateway reader is the flag-off path. The page reads no new participant data; Bible text is not stored with the participant, the entry or the audit log |

### 4e. Daily reminder sends (#63 Phase B, part 2)

The scheduler turns the recipients from §4d into one `reminder_sends` row per person per campaign day and sends from that queue. It runs **only from a WP-Cron event** (every 5 minutes; the host's real cron fires it), never on a page request, and a failure there never touches reading, SOAP entry or scoring.

| Case | Rule |
|---|---|
| Who gets a row | Exactly `jlife_challenges_reminder_recipients()`: opted in, not opted out, active enrollment, consent recorded. Rechecked before every send and retry; anyone who stopped is marked `skipped` (`not_recipient`) |
| When | From 06:00 until before 12:00 **campaign time** (`campaigns.timezone`, DST-correct), on a campaign day 1..N. After noon, or on a later day, a still-queued row becomes `skipped` (`expired`) |
| Language | The recipient's `reminder_prefs.locale` (`vi` or `en_US`); the day's title and references are localized the same way as on Today |
| Content | Day number, the day's title, the passage references, a link to Today, the signed unsubscribe link (also `List-Unsubscribe` + `List-Unsubscribe-Post` headers). **No Bible text, no SOAP content, no sign-in token, no per-user login link, no name** |
| Duplicates | UNIQUE (`campaign_id`, `day_key`, `user_id`) with INSERT IGNORE; each send first claims its row with a compare-and-swap UPDATE (attempt counted, 15-minute lease); a short lock stops overlapping ticks. A tick that dies mid-send is retried later, so a duplicate is possible only in that crash window |
| Retries | `wp_mail` false: retry at +10, +30, +60 minutes, at most 4 attempts, never at or after 12:00; then `failed` (`send_failed`) |
| Error classes | `send_failed`, `configuration_missing` (Brevo enabled but not configured: no fallback to host mail), `no_email`, `no_reading`; skips: `not_recipient`, `expired`, `campaign_inactive`, `dry_run`, `not_test_recipient`; cancelled: `campaign_closed` (§3c). The WP_Error message, which can hold an address or body, is never read or stored |
| Modes (`jlife_reminders_mode`) | `off` (default, does nothing), `dry_run` (queues, builds each message, marks rows `skipped`/`dry_run`, sends nothing), `test` (sends only to account emails listed in the private `JLIFE_REMINDER_TEST_RECIPIENTS` constant; others `skipped`/`not_test_recipient`), `live`. Changed through `wp jlife reminders mode` or the **J-Life → Reminders** admin page (#131); audited as `reminders_mode` (the admin's user ID, or 0 for WP-CLI; no personal data) |
| Reminders admin page (#131) | `manage_options` only (site admin; the mode is a per-site option). The mode changes only on a POST to `admin-post.php` with a valid nonce, then redirects. **Live** needs a ticked confirmation and is refused while `jlife_challenges_reminder_mail_state()` is not `ok` or Brevo is not enabled for the site; **Off** is always allowed. The status panel shows counts only (test mode shows the *number* of test addresses). Below it, the **Who gets reminders** section (#268) is the recipients listing (next row) |
| Who can read the log | Only the Who gets reminders section (#268, `manage_options` only) reads today's `reminder_sends` status per person; nothing else shows the log. Organizers use `wp jlife reminders status` (counts by status for today, no addresses); the database is host-level access |
| Recipients listing (`wp jlife reminders recipients`, and **J-Life → Reminders → Who gets reminders**, #268) | Shell access (a server admin running WP-CLI), or the wp-admin section for `manage_options` only: an editor, author, group starter, participant or signed-out visitor gets nothing, including through a forged POST or GET. The screen shows 50 rows per section per page with previous/next links, one block per active campaign, times in the campaign time zone, and an email search that is a **POST with a nonce** (the address never reaches a URL or log, is never echoed back, and a bad or missing nonce gives no result) plus a partial-name search (GET). It adds nothing to the data: it calls the same report as the CLI. Read-only (writes and sends nothing). Prints IDs, display names, reminder language, opt-in/opt-out dates (UTC) and today's send status or reason, in three sections: will be emailed, opted in but not emailed (`enrollment not active` / `consent not accepted`), unsubscribed. **No email address** (a display name that looks like one is replaced), no reflection text, no group name, no score. `--email=<address>` finds one person by address and shows only their rows without printing the address |
| Delivery status | `accepted` means `wp_mail` returned true, not delivery. Delivered/bounced need Brevo webhooks (a later phase) |
| Account deletion | The person's rows are deleted with the account |

### 4g. Groups admin screen (M9 part 1, #64)

**J-Life → Groups** (`wp-admin/admin.php?page=jlife-groups`) is the organizer's plain WordPress screen for the roughly 12 pilot groups. There is no separate "organizer" role: an organizer is anyone with `manage_options` on this site (`jlife_challenges_is_organizer()`), so "their scope" is this site's campaigns and a site admin gets the same. The screen never reads or prints SOAP text, shares, email addresses, invite hashes or session tokens; it shows display names only (a name that looks like an email address is replaced by `Participant #ID`). Audit actions: `group_created`, `group_renamed`, `invite_reset`, `invite_revoked`, `group_joined` (source `organizer`), `member_moved`, `group_member_removed`, and (#158) `group_disabled` / `group_enabled`.

| Actor / case | Open the screen (menu and page) | Create / rename a group | Show, regenerate or revoke an invite | Member list (display names) | Add / move / remove a member |
|---|---|---|---|---|---|
| Site admin or organizer (`manage_options`) | ✅ | ✅ audited | ✅ the code is shown **once**, on the page that regenerates it (never stored in clear); afterwards only the state (none, active until a date, expired) | ✅ names and role only | ✅ audited, each through a nonce-checked POST |
| Participant, group member, group starter, leader, editor, subscriber | ❌ no menu entry; the page answers 403 | ❌ | ❌ (a starter's own reset stays on `/group`, §4c) | ❌ | ❌ |
| Anonymous | ❌ (sent to sign in) | ❌ | ❌ | ❌ | ❌ |
| A POST with no nonce, a nonce for another action or another group, or a GET | n/a | ❌ nothing changes | ❌ | n/a | ❌ nothing changes |

Rules the tests pin down:

- **IDs.** The group and campaign come from the organizer's own list; a group ID the site does not know is "Not found or not allowed". The participant in an add, move or remove must hold an **active enrollment** in that group's campaign (the screen never enrolls anyone: consent comes from sign-up), and a move's two groups must be in the same campaign. Each write's nonce is bound to its action and the group ID.
- **Invites.** Expiry is chosen from 7, 14, 30, 60 or 90 days. Regenerating replaces the old code at once; revoking leaves the group with no working code. Neither changes any member. A disabled group's code never works. The hash is never printed. The link is `/join/?code=CODE`: the code is the only parameter, with no sign-in token, session, nonce or user ID.
- **Remove from this group** ends that one membership (status `removed`); the enrollment, entries, points and other groups are untouched. **Remove from the Marathon** stays a separate organizer action (`jlife_challenges_remove_member()`) and is not on this screen. A person removed from a group can rejoin it with a valid code, so regenerate or revoke the code first when that is not wanted.
- **D18, both directions (move and remove).** Past shares stay with the old group; the person loses the old feed at once; the new group never sees anything shared to the old one; the old group never sees what the person shares afterwards; the person can still see and remove their own old shares ("Groups you left" on `/share`); no one else's private entries are reachable from either feed. Organizers still cannot read any feed (D17).
- **Disable / Enable (#158).** A group's detail view shows only the button that applies. Both call the CLI's functions (`jlife_challenges_disable_group()` / `_enable_group()`), so the behavior and the audit row are the same as `wp jlife group disable|enable`. **Disable** has a one-line explanation and a required "I understand" box (works without JavaScript; the server checks the box again and changes nothing without it): the code stops working, nobody new can be added, members lose the feed, nothing is deleted. **Enable** needs no confirmation and restores the group; it is refused, with its own message, when a member would go over the group limit. In a **closed campaign** (#179) **Disable** works, since it only reduces what members see, and **Enable** is refused (#183, owner decision 2026-11-23): the group stays disabled and no audit row is written. The page says the reading period has closed; the CLI prints the `jlife_campaign_closed` message.
- **Scores.** Add, move, remove, rename, regenerate, revoke, disable and enable never write or change a `score_ledger` row, an enrollment's status or consent, or the export; points, eligibility and prize standing are individual (principle 6).

- **Group limits (#284).** A **Group limits** form at the foot of the screen sets two site-wide numbers that apply to every campaign: *most groups one person can be in* (1–6, default 4) and *most groups one adult can start* (1 up to the first number, default 4). Same access as the rest of the screen (`manage_options`, a nonce bound to the `limits` operation, 403 otherwise); each save is audited as `group_limits_changed` with the old and new numbers only. **Changing them mid-campaign** takes effect at once and moves nobody: raising opens slots immediately; lowering removes no one from a group and keeps their sharing to every group they are in, but refuses new joins, new starts and re-enabling a group for anyone above the new number until they are under it. Starts are counted over every status, so lowering the start limit can leave someone unable to start again even after leaving groups. Rollover validation (§3d) checks against the numbers set when it runs. The participant Help copy is seeded with "up to four groups"; Help pages are never updated by the plugin, so an organizer edits the live page if the number changes.

### 4h. Organizer daily view and CSV export (M9 part 2, #64)

Two organizer surfaces: **J-Life → Daily view** (`admin.php?page=jlife-daily`) and a **CSV download** (a nonce-checked POST to `admin-post.php?action=jlife_challenges_csv`, offered on that page). Both need `manage_options`; as in §4g an organizer and a site admin are the same thing, and "their scope" is this site's campaigns. Neither surface reads or prints SOAP text, share text, email addresses, invite codes or hashes, session tokens or nonces inside the data.

| Actor / case | Open the Daily view | Per-participant status and point | Per-group counts | Download the CSV | SOAP or share text on either surface |
|---|---|---|---|---|---|
| Site admin or organizer (`manage_options`) | ✅ | ✅ display name, group names, status, point | ✅ counts only | ✅ POST with a valid nonce for that campaign and day; audited | ❌ never |
| Participant, group member, group starter, leader, editor, subscriber | ❌ no menu entry; the page answers 403 | ❌ | ❌ | ❌ 403 | ❌ |
| Anonymous | ❌ | ❌ | ❌ | ❌ | ❌ |
| A download with no nonce, a nonce for another campaign or day, or a GET | n/a | n/a | n/a | ❌ nothing is sent or audited | ❌ |

Rules the tests pin down:

- **Status of a day** (one per active participant): *done on time* (the ledger row is `earned`, point 1), *done late* (`late_no_point`, point 0), *draft* (an entry row exists and no ledger row, point 0), *none* (point 0), and *point removed on review* (`removed_by_review`, point 0; only the future P1 review path writes it, so it is rare). The point is the ledger's, never a guess.
- **Group counts** for the chosen day: *members* (people with an active enrollment who were in the group on that day's date, campaign time: from `joined_at` up to `left_at`, #287), *SOAPs submitted* (those members with a submitted entry that day, on time or late) and *shares* (posts currently shared to the group for that day). The roster's group names, the CSV `groups` column and the score export's `group` are likewise the groups the person was in on that row's day, so a late joiner's earlier days stay with their earlier group (or solo) and a person who left keeps their group for the days they were in. Membership times are written on the plugin clock (`jlife_challenges_now_mysql()`). A person in two groups is counted in both, so never add the rows up (use the ledger for totals); a *solo readers* row lists people in no group. The queries select ids, statuses and counts only: `soap_entries.body` and `group_shares.body` are never selected.
- **CSV.** Columns `participant_id, display_name, groups, day, point, status` (English, fixed; `status` is `done_on_time`, `done_late`, `draft`, `none` or `point_removed`). Either the whole campaign (one row per participant and day that has a result in the ledger; a person in several groups has them in one cell, `A; B`) or one day (every active participant, so drafts and *none* appear). UTF-8 with a byte-order mark so Excel reads Vietnamese names. **Formula guard:** a cell that begins with `=`, `+`, `-`, `@`, a tab or a carriage return gets a leading `'` (display names and group names are typed by people). Display names follow §4g (a name that looks like an email address becomes `Participant #ID`). Every export writes one `scores_exported` audit row with the row count (and the day), never a name.
- **IDs from the request.** The campaign must exist and the day must be one of its days; anything else is "Not found or not allowed" and sends nothing. The nonce is bound to the campaign and day.
- **D17.** Admins cannot browse group feeds, and neither surface lists or opens a share. An organizer's one route to a shared post stays `jlife_challenges_hide_share()`: it takes a share ID from a report, is audited (`share_hidden`) and tells the author. Hiding changes no count of points and no text appears anywhere afterwards. **Narrowed by owner decision on #298 (2026-11-30):** J-Life → Reports now lets an organizer open the one reported post or reply, only while it is still the reported version, with each opening audited (`report_viewed`), and hide it from there. Still no browsing, lists of posts, or other replies (§4o).
- **Scores.** Both surfaces are read-only: viewing or exporting never writes a ledger row, enrollment or membership.

### 4i. Group starters read ahead and schedule a group share (#209)

Owner-approved rule (#209, 2026-11-22). Two separate, explicit actions. **Starter** means the existing active `starter` membership: no WordPress role, no admin access.

**Who may read ahead.** `jlife_challenges_can_read_ahead()`: the campaign is `running` or `upcoming`, the person has an active enrollment in it, and an active `starter` membership in an **active** group of that same campaign **that has at least 2 active members, the starter included** (`JLIFE_CHALLENGES_READ_AHEAD_MIN_MEMBERS`; owner decision 2026-11-29, so starting a group of one does not unlock future days). A member counts while their membership and enrollment are active. The size is checked at each request: the right stops when the others leave or are removed and returns when someone joins; future days already submitted keep their points, and shares already scheduled still release on their day. Everyone else keeps the rule that a day must have opened in campaign time. A `closed`, `draft` or `ended` campaign never opens extra days. The same check sits in `jlife_challenges_resolve_day()`, so the page, the REST autosave and the submit are one path.

| Actor / case | Open a future day | Draft / submit a future day | Schedule a group share | See a scheduled share (any read) |
|---|---|---|---|---|
| Starter of group A (active, campaign running or upcoming, A has 2+ active members) | ✅ Scripture and Ready devotional only | ✅ the normal entry flow; scored at once | ✅ to **A** only | ✅ own, as "Scheduled for…", with update and withdraw |
| Same person, asking for group B where they are only a member | ✅ (the right is "starter of any group") | ✅ | ❌ denied; nothing is copied to B | own only |
| Ordinary member, solo reader, member of A who is not its starter | ❌ "not available" (page, `?day=`, REST, POST) | ❌ | ❌ | ❌ never: not in My Group, counts, previews, Today, `/share`, REST |
| Former starter (left, removed, role lost), starter of a disabled group, starter of another campaign, starter alone in every group they start | ❌ | ❌ | ❌ | ❌ |
| Starter of a **closed** campaign | ❌ read-only as today | ❌ | ❌ (withdrawing stays allowed) | own only |
| Organizer, site admin, anonymous, magic-link actor | ❌ | ❌ | ❌ | ❌ (organizers hide by ID only, D17) |

**Scoring.** A submit on a future day runs the campaign's engine at once (§3a). One point per person, campaign and day (UNIQUE key), across SOAP and reflection formats and every group. It is **never** re-scored at release; edits, retries, schedule, update and withdraw never add or remove a point. Only metadata is stored: `score_ledger.early` (yes/no) and `early_hours` (whole hours before release). No text enters the ledger, the audit log or any counts-only report.

**Scheduled share.** A `group_shares` row with `status = 'scheduled'` and `advance = 1`, one per entry and group (existing UNIQUE). No release time is stored: the day opens by `jlife_challenges_day_is_open()` in the **campaign's** timezone (DST-safe date arithmetic). Every existing read selects `status = 'shared'`, so a scheduled share is invisible to feeds, counts, previews, `/share` for others and any REST route by construction. `jlife_challenges_release_due_shares()` turns a due share into `shared` only if the author is still an active starter of the active group in a campaign that still takes writes; otherwise it withdraws it. Nothing runs at deploy time that could release or reset one.

| Event | Result |
|---|---|
| Day opens (campaign time) | Next read (any member's feed or Today, or the author's own page) releases it; no browser session needed; no scoring |
| Author leaves, is removed or moved out, loses the role, group is disabled, campaign closes | Unreleased shares are **withdrawn** (status `removed`, text cleared, audited with IDs only). A share already due is released first. Regaining the role, rejoining or re-enabling never brings one back; the author must schedule again |
| Author withdraws | `removed`, text cleared; the earned point stays; withdrawing twice is a no-op |
| Schedule again, update, retry | One row per entry and group (upsert); the snapshot changes only on that explicit action |
| Organizer hid it (D17) | Stays hidden; not re-scheduled |
| Rollover or deploy | Shares never carry between campaigns and keep their campaign, day and group, so pilot shares never appear in the official campaign |

**Presentation after release.** My Group: `advance = 1` posts first within that day's section (#203), labelled; unchanged by #333.

**Starter's thoughts on the daily screens (#333, owner clarification 2026-12-04).** Today and `/soap/?day=…` show, for the selected day, a collapsed "[Group name]'s Starter's thoughts" disclosure ("Suy nghĩ của người lập nhóm …") per group of the viewer that has one, from the same `group_shares` row My Group shows (text, frozen photo, first name): no copy, no points, no notifications. A post qualifies when it is released (`status = 'shared'`), for that campaign and day, in a group the viewer may read, by someone other than the viewer, and its author was **the starter of that group when they shared it**: `advance = 1` (only a starter can schedule) **or** `starter = 1`. The advance flag keeps its meaning; a same-day post is never marked advance.

- `group_shares.starter` (v14) is set at share time from the authoritative membership (`jlife_challenges_is_group_starter()` for **that** group), so a starter's post to a group they only belong to stays ordinary. Like `advance` it stays set while the post lives (re-share, edit) and resets only when a removed post is shared again.
- **Role-time policy:** the role at the time of the share decides. A role change alone never promotes an ordinary post (a member who becomes starter does not turn their earlier posts into guidance) and never retracts a released starter post (a former starter's released posts keep showing, as #209's released advance posts always have). Only the author's own later share, made while they are the starter, sets the flag. Removed, withdrawn, hidden, scheduled and private entries never appear; leaving the group, a disabled group or a closed campaign stop it through the existing feed gate.
- **Migration:** existing rows get `starter = 0` and are **not backfilled**, so historical behavior does not change: the pilot's same-day starter posts (e.g. Day 6) stay ordinary, while released advance posts (Day 5) keep showing. A backfill (e.g. from the role at share time, which is not stored) needs a separate owner decision.
- **Order** (both screens): Scripture → devotional and questions (reading column) → Starter's thoughts, opening the writing column immediately before the form's "My reflection"/"My SOAP" heading → the form and Submit / Save changes → "Have a Bible question? Ask the Pastors" (§4k), outside the form.

**Read-ahead content.** Scripture and **Ready** devotionals of that day only. No drafts, nobody else's writing, no change to a post's status, public date or comment window.

### 4j. Photo of a handwritten reflection (#244)

Owner decisions on #244 (2026-11-23): official Marathon only (the pilot stays text-only), one photo per day, shared with groups at Submit as a frozen copy, owner review by WP-CLI zip export. **P** = a photo (the author's own draft photo, `kind = entry`) and **PS** = a share copy of it (`kind = share`, one per share). The photo is another way to write the same reflection, not a new object with its own reader or point.

**The setting.** `campaigns.accepts_photos` (0 default, so every existing campaign and the pilot stay off). Set at creation (`--photo-reflections` on `wp jlife official create` and `wp jlife pilot create`) or changed with `wp jlife campaign set-photos <id> on|off`, which has the same lock as `set-engine`: refused once Day 1 has started or the campaign has any entry or ledger row, or is closed. With the setting off there is no photo button, no upload route that works, and a submit never looks at a photo.

**Storage and serving.** Files are re-encoded JPEGs (longest side 1600 px, EXIF orientation applied, EXIF/GPS/comments removed, no original kept) with random names and no extension, in `wp-content/jlife-private/site-<id>/` (or `JLIFE_PHOTO_DIR`), never the Media Library or `uploads/`; the folder denies direct requests. A photo is read only through `/photo/<id>/` (and `?size=thumb`), which answers every refusal with the same 404 and sends `Cache-Control: private, no-store`.

| Actor / case | See P (own draft photo) | Upload / replace / remove P | See PS (share copy) |
|---|---|---|---|
| Author, any time (draft, submitted, closed campaign, after leaving the group) | ✅ always | ✅ while the campaign takes writes and accepts photos | ✅ own copies, any status |
| Another participant, group member or starter, other group's member | ❌ 404 | ❌ | ❌ unless a member of that share's group (below) |
| Member of the group, **before** the author ticked it, or the share is `scheduled` (#209), `hidden` (D17) or `removed` | ❌ | ❌ | ❌ |
| Member of the group, the share is `shared` | ❌ P | ❌ | ✅ thumbnail and full size, that group's copy only |
| Same member **after leaving** or being removed, or the group is disabled | ❌ | ❌ | ❌ at once |
| Author removes the share, or the scheduled share is withdrawn | n/a | n/a | ❌ the copy is deleted from disk |
| Member asking for a copy shared to another group, a photo id that is not theirs, a wrong day or campaign id | ❌ 404 | ❌ denied | ❌ 404 |
| Organizer, site admin, anonymous, magic-link actor | ❌ no screen; the owner reviews by `wp jlife photos export` on the host only (audited, counts only) | ❌ | ❌ organizers hide by share ID only (D17) |
| Participant of a campaign with photos **off** | n/a | ❌ refused (`jlife_photos_off`); nothing stored | n/a |
| Not enrolled, or the day not available to them (#209) | ❌ | ❌ same refusal as a text save | ❌ |

| Case | Result |
|---|---|
| Choosing a file | Saved with the draft at once (JS), or with Submit / Save draft (no JS). It never earns a point |
| Not a real JPEG or PNG (renamed executable, PDF, HEIC, truncated file), over 12 MB, or no image library | Refused with a message; nothing stored; any earlier photo is kept; the typed text is kept |
| Same upload repeated, double submit, retry | One row (UNIQUE `kind`, `entry`, `share`); the old file is deleted, never duplicated |
| Submit: typed text passes the campaign engine | **Text** point (`score_ledger.submission_type = 'text'`), photo or not |
| Submit: text does not pass, a stored photo exists, campaign accepts photos | **Photo** point (`submission_type = 'photo'`, engine `photo-upload` v1), on time or late by the usual deadline rule |
| Submit: neither | No point; text and photo are kept |
| Replace or remove after submission | The ledger row is untouched (same source, no new point, no revoked point); audited `photo_replaced` / `photo_removed` with IDs only |
| Ticking a group on Submit with a photo | A **frozen copy** of the photo is made for that group's share; the entry's later replace or remove does not change it; ticking again replaces it. A photo-only entry can be shared. D19 youth rules and #209 release rules apply unchanged |
| Account deletion, test-campaign removal, campaign purge (#186 hook) | Files and rows are deleted (`jlife_challenges_delete_campaign_photos()`); nothing is written to logs or the audit log but counts |
| `wp jlife photos export` | Host only, organizer. Zip of one participant's photo-earned days (`dNNN.jpg` + `days.csv`) in `~/.latoc/` (0600); output and audit are counts and the path |
| My Marathon | A photo-earned day stays green and shows a camera marker; its label reads "Point earned – photo upload" |

### 4k. Ask the Pastors (#249)

Owner decisions (2026-11-24): questions are **private to administrators, not anonymous to them**; one gate, `jlife_questions_can_review()`, true only for `manage_options` (network super admins count), with a filter so a pastor capability can be added later (separate staff accounts; `jlife-auth` eligibility unchanged, no role or capability ships now); admins may permanently delete **archived** questions only; **no retention job**; the switch is an on/off button on the Bible Questions screen, default off; a private pastor note exists and is never exported; minors stay in the queue with an "under 18" badge and a paraphrase warning; no urgent-help contact and no email. **BQ** = a question (`jlife_bible_questions`: user, campaign, day, passage, text, minor flag, status, note). BQ shares no column or join with S, GS, L or scores.

| Actor | BQ create | BQ list / read | Status, note | De-identified export | Delete |
|---|---|---|---|---|---|
| Participant (solo, in a group, minor) | ✅ own, within limits, enrolled and the day open | ❌ (receipt only; no list of their own questions) | ❌ | ❌ | ❌ |
| Member, leader or starter of the asker's group; any other group | ❌ for others | ❌ | ❌ | ❌ | ❌ |
| Editor, author, any other wp-admin user | ❌ | ❌ | ❌ | ❌ | ❌ |
| Site administrator (`manage_options`) | ❌ (not as a reader here) | ✅ identity + text | ✅ | ✅ text and passage only | ✅ archived only |
| Anonymous, magic-link actor | ❌ | ❌ | ❌ | ❌ | ❌ |

| Case | Result |
|---|---|
| Feature off (default) | No link, no screen, `jlife_questions_submit()` refuses; nothing stored |
| Not enrolled, a day that has not opened (including a starter reading ahead), a closed campaign | Refused; nothing stored |
| 10 to 1,000 characters, passage at most 100, tags stripped | Otherwise refused with a message; typed text is kept |
| 3 per rolling 24 hours, 15 per campaign, same text on the same day within 24 hours | The 4th and 16th are refused; the repeat returns the first row |
| A question | Earns no point, makes no share, changes no draft, sends no email; audit row `question_submitted` holds ids only |
| Export | Numbered list of `(passage) question` ordered by passage; no name, id, date, status, minor flag or note; audited as a count |
| Delete | Archived rows only, by an administrator; audited by id; account deletion removes a person's questions; removing a test campaign removes its questions; no automatic purge |

### 4l. Organizer engagement overview (#287 part 1)

**J-Life → Engagement** (`admin.php?page=jlife-engagement`) is a read-only organizer page with campaign-level counts and one row per campaign week so far. It reads only what the plugin already keeps: enrollments, memberships, the score ledger and group shares. Nothing new is collected, and no page views, clicks, invitations or device data are recorded. The data function `jlife_challenges_engagement_overview()` goes through `jlife_challenges_can_read_counts()`, and the page also requires `manage_options`. The queries select ids, day keys, flags and times only. `soap_entries`, `soap_revisions`, `bible_questions`, `photos` and the share `body` are never read.

| Actor / case | Open the page | Campaign counts and week rows | Names, entry or share text, emails, codes, tokens |
|---|---|---|---|
| Site admin or organizer (`manage_options`) | ✅ | ✅ counts and group names, one campaign at a time; small groups show size only | ❌ never |
| Participant, group member, group starter, editor, subscriber | ❌ no menu entry; the page answers 403 | ❌ (the data function returns the denied error) | ❌ |
| Anonymous | ❌ | ❌ | ❌ |

Definitions the tests pin down:

- **People.** Active enrollments of the chosen campaign, one per person. *Reading on their own* means no active membership in an active group. *Group memberships* counts each person–group pair, so with several groups per person (§4g limits) it can exceed the people in groups.
- **Reflections.** Score-ledger rows, one per person and reading day, on time or late. Drafts are not counted. *Past 7 days* uses the time the reflection was sent, and the week rows use the reading day, so a week can still grow while people catch up. Reflections sent ahead by group starters (#209, the ledger's `early` flag) are shown on their own line.
- **Shares.** Rows with status `shared` only: scheduled read-ahead posts, hidden posts (D17) and withdrawn posts are left out. One post shared to two groups is two shares and one person who shared.
- **Practice and official** are separate campaigns and never mixed. The picker shows one campaign at a time.
- **Groups section (#287 part 2).** One row per active group of the campaign, in name order, never ranked. Columns: current members, joined in the past 7 days, and week by week the people who sent reflections, the shares, and the people who shared. Group names are shown to organizers, as on the Groups page and the Daily view. Participant names never are.
  - **Membership on each day.** A reflection counts for a group only if its author was in the group on that reading day's date (campaign time), from `joined_at` up to `left_at`. A late joiner's catch-up days stay out, and a person who left still counts for the days they were in. Someone who left and came back counts from their latest join, since there is one membership row per person and group. Shares belong to their group by reading day.
  - **Small groups.** A group with fewer than `JLIFE_CHALLENGES_ENGAGEMENT_MIN_GROUP` (5) current members shows only its size: in a very small group a count points at a person. This also covers groups with minors. Pick a group size of 5 or more before showing anything that involves them.
  - The Daily view, the CSV, the score export and `jlife_challenges_day_counts()` use the same rule (§4h), through `jlife_challenges_membership_spans()` and `jlife_challenges_groups_on_date()`.

### 4m. Encourage on group shares (#298 Slice 1)

**Amends D6** ([#55](https://github.com/i12know/jlife-platform/issues/55)), which left reactions out of the MVP, with the owner's approval of 2026-11-30 on [#298](https://github.com/i12know/jlife-platform/issues/298). Replies (Slice 2) are not part of this section. A member taps **Encourage** under a released post another member shared to their group. It is one reversible acknowledgment per person per post, with no points, ranking, streak or notification. The group sees a count, and tapping the count shows the first names (`jlife_challenges_feed_name()`, the feed convention). Off by default; an organizer switches it on in **J-Life → Groups** (option `jlife_challenges_encourage_enabled`, audited as `encourage_toggled`). Code: `includes/encouragements.php`.

| Actor / case | See count and first names | Encourage / take back | Notes |
|---|---|---|---|
| Active member of THAT group, post `shared` | ✅ | ✅ on others' posts; never one's own | Desired state, idempotent: UNIQUE (`share_id`, `user_id`) |
| Author of the post | ✅ on their own post | ❌ own post | |
| Member of another group, solo reader, former member, disabled group, anonymous | ❌ | ❌ uniform `jlife_denied` | Same as reading the feed (§4) |
| Post `scheduled`, `hidden` (D17) or `removed` | ❌ nothing shown, counts hide too | ❌ | Hidden keeps its rows for moderation; removed deletes them |
| Closed campaign (§3c) | ✅ read-only | ❌ `jlife_campaign_closed`, for current members too | A former member can still withdraw theirs (row below): that only removes their own acknowledgments |
| Guardian consent required and missing (D19) | ✅ | ❌ | Same rule as sharing |
| Former member, own encouragements in a group they left | The group name only, on `/share` (no number: a count that drops would hint that someone there removed a post) | ✅ withdraw all of theirs in that group | Never the posts, other people or their names (owner decision 4) |
| Organizer | ❌ no browsing | ❌ | Counts are not on the Engagement page in Slice 1 |

**Reused share IDs.** `group_shares` is UNIQUE (`entry_id`, `group_id`), so a removed post that is shared again keeps its ID. `group_shares.incarnation` (DB version 10) goes up by one when a `removed` row is posted again. Each encouragement stores the incarnation it was given for; the button carries it; the insert reads the post in the same statement and lands only while the post is `shared` and still that incarnation. Otherwise the tap is refused as stale (`jlife_encourage_stale`). A row left over from an earlier posting (a removal racing a tap) is taken over by the next tap rather than blocking it, and removal cleanup deletes only rows up to the posting being removed, so it never touches a newer posting.

**Lifecycle.**
- Removing a post (`jlife_challenges_unshare()`) or withdrawing a scheduled one deletes its encouragements, like its photo copy (#244). A re-share starts at zero.
- Editing (sharing the day again without removing) keeps them.
- Account deletion (D15) deletes the person's encouragements and every encouragement on their posts.
- Test-campaign removal clears `share_encouragements` with the other campaign tables. **The pilot purge (#186) is not built yet; when it is, it must clear this table too.**
- Encouragements are never copied by rollover (§3d).

**Known limits of Slice 1.**
- After a campaign ends (e.g. the Dec 20 rollover), `/share` lists only the current campaign, so a person cannot take back encouragements in the previous campaign's groups. Past campaigns are read-only, as for shares; a withdraw path there would follow the past-campaigns page (`past-campaigns.php`) if the owner wants it.
- The Engagement page (§4l) does not count encouragements.
- Today's starter-thoughts panel (#209) links to the same post in My Group ("See it in My Group", `/group/?g=ID#jl-post-ID`) only while Encourage is on, so turning the feature off restores Today exactly as before. Showing the link regardless is a one-line change if the owner prefers it.

**Data.** `share_encouragements`: `id`, `share_id`, `incarnation`, `user_id`, `group_id`, `campaign_id`, `created`. No text, ever. Not in logs, exports or notifications.

### 4n. Reply on group shares (#298 Slice 2, part 1)

**Amends D6** ([#55](https://github.com/i12know/jlife-platform/issues/55)) and [#62](https://github.com/i12know/jlife-platform/issues/62), which left replies out of the MVP, with the owner's approval of 2026-11-30 on [#298](https://github.com/i12know/jlife-platform/issues/298). A member writes a short reply under a released post in their group. There is one level only (no replies to replies), and no mentions, attachments, private messages or notifications. Replies never affect points. The card shows a compact "N replies" that opens to the replies, oldest first, each with the first name (`jlife_challenges_feed_name()`) and the time. Off by default; an organizer switches it on in **J-Life → Groups** (option `jlife_challenges_replies_enabled`, audited as `replies_toggled`). Code: `includes/replies.php`. Reporting and organizer moderation of posts and replies (Slice 2, part 2) are in §4o.

| Actor / case | Read replies | Write a reply | Delete | Notes |
|---|---|---|---|---|
| Active member of THAT group, post `shared` | ✅ | ✅ (also on their own post) | ✅ their own (text gone for good) | Same gate as the feed (§4) |
| Member of another group, solo reader, former member, disabled group, anonymous | ❌ | ❌ uniform `jlife_denied` | Former member: see the row below | |
| Post `scheduled`, `hidden` (D17) or `removed` | ❌ nothing shown, the count hides too | ❌ | | Hidden keeps the rows for moderation; removed deletes them |
| Closed campaign (§3c) | ✅ read-only | ❌ `jlife_campaign_closed` | ✅ their own | Deleting only reduces what others see. No new reports of replies or posts (§4o) |
| Guardian consent required and missing (D19) | ✅ | ❌ | ✅ their own | Same rule as sharing |
| Former member, own replies in a group they left | The group name only, on `/share` (no count, no text) | ❌ | ✅ all of theirs in that group | Never the posts, other replies or names (owner decision 4) |
| Organizer | ❌ no browsing | ❌ | ❌ | Hides a reported reply from its report (§4o); the author still sees it, with the reason, and can delete it |

**Reused share IDs.** As for Encourage (§4m), each reply stores the post's `incarnation`. The form carries it, and the insert reads the post in the same statement, so a reply lands only while the post is `shared` and still that incarnation; otherwise it is refused as stale (`jlife_reply_stale`). Removing a post deletes its replies up to the posting being removed, never a newer one.

**Edits keep replies** (owner decision 2). `group_shares.content_hash` (a hash of the shared text and which photo; DB version 11) is set on every share. `group_shares.edited` is set to the time of a re-share only when the post is `shared` and that hash changes, so an unchanged re-post is not an edit. Before a scheduled post is released nobody has seen it, so changing it is not an edit either. Rows from before v11 have an empty hash and compare by text only. A remove and re-share starts fresh (`edited` cleared). With Reply on, the card shows "Edited <date time>" after the day number. Editing never reorders the feed beyond what sharing again already did, and a reply never bumps the post.

**Duplicates, length and rate.** The nonce is only the CSRF check. Each form carries a random 32-hex `client_key`, and UNIQUE (`user_id`, `client_key`) makes a double tap, a retry or a replayed form return the reply it already made. The server limits a reply to 500 characters (a line break counts as one; the textarea also has `maxlength`) and a person to 20 replies an hour across all groups. Deleting a reply clears its text for good but keeps the row as a tombstone (`status` `deleted`, empty body), so its key stays used (a replayed form cannot post it again) and it still counts toward the hourly limit. Known limits: removal of the parent post and account deletion hard-delete rows, which frees those slots; and the count-then-insert check can let a burst of parallel requests pass 20 by a few.

**When a reply does not land** (stale post, too long, over the limit), the page keeps what was typed: it is held for 15 minutes in a transient for that person and post only, put back in the reply box once, and then forgotten.

**Lifecycle.**
- Removing a post or withdrawing a scheduled one deletes its replies, like its encouragements and photo copy. A reply or tap that raced the removal (landing on the old posting after the cleanup ran) is deleted when the post is shared again.
- Account deletion (D15) deletes the person's replies and every reply under their posts. Typed text kept after a failed reply (up to 15 minutes) is deleted with the account too.
- Test-campaign removal clears `share_replies`. **The pilot purge (#186) must clear this table too when it is built.**
- Replies are never copied by rollover (§3d). As with Encourage, `/share` lists only the current campaign, so after a campaign ends (e.g. the Dec 20 rollover) a person cannot delete their replies in the previous campaign's groups from there. This matters more for replies than for taps, since they are the person's own words. **Owner decision needed:** add a delete path on the past-campaigns page (`past-campaigns.php`), or accept that past campaigns are read-only.
- Today's starter-thoughts panel (#209) links to the post in My Group while Encourage or Reply is on: one conversation, never a copy on Today.

**Data.** `share_replies`: `id`, `share_id`, `incarnation`, `user_id`, `group_id`, `campaign_id`, `body` (plain text), `client_key`, `status` (`visible`/`hidden`/`deleted`), `hidden_reason`, `created`. The text appears only in the group feed for current members. It is not in the audit log (deletions record IDs only), other logs, exports, the Engagement page or notifications.

### 4o. Reporting and organizer moderation (#298 Slice 2, part 2)

Owner decisions on [#298](https://github.com/i12know/jlife-platform/issues/298) (2026-11-30): a small Report action for replies and for original posts, with an optional short reason; a report stores the item's ID, its context and the reason, never a copy of the text; an organizer may inspect the specifically reported item through a narrow, audited workflow that grants no feed browsing; a report is bound to the posting and content version, so a stale report cannot moderate a replacement. This **narrows D17's** "organizers never see a post" to: never browse, but may open the one reported item while it is still the reported version. Code: `includes/reports.php`, `includes/reports-admin-page.php`.

**Switches (owner decision of 2026-11-30).** Reporting has none of its own and is not tied to Reply. Members see **Report this post** on other people's posts whatever the Reply and Encourage switches are. **Report this reply** follows the replies themselves: they are shown only while Reply is on, and a reply nobody can see cannot be reported. The organizer screen (**J-Life → Reports**) works whatever the switch, including for reports filed on replies while Reply was on.

| Actor / case | Report | See the reported item | Hide / dismiss |
|---|---|---|---|
| Active member of THAT group, someone else's `shared` post or visible reply | ✅ once per item version (a repeat returns the same report) | ❌ (they already see it in the feed) | ❌ |
| Author of the item | ❌ `jlife_denied` | | |
| Member of another group, solo reader, former member, anonymous | ❌ uniform `jlife_denied` | | |
| Member, item edited, removed, re-shared, deleted or hidden since the page loaded | ❌ `jlife_report_stale` ("look again") | | |
| Member, closed campaign (§3c) | ❌ `jlife_campaign_closed`; no Report control | | |
| Organizer, report list | | ❌ never the text: kind, group, time, **author and reporter names**, reason, "as reported" or "changed or removed" | |
| Organizer, one open report that is still current | | ✅ that item's text and, for a post, its photo; the author's name and every open reporter's name and reason (audited `report_viewed` on each opening) | ✅ Hide (reason required, the author sees it) or Dismiss |
| Organizer, report on an earlier posting or version, or a resolved report | | ❌ no text | Dismiss only (stale); nothing (resolved) |

**Closed campaign (owner decision of 2026-11-30 on #298).** Once the campaign is closed there are no new reports of posts or replies: the feed stays readable but shows no Report control, and a form sent after the close returns the closed-period message. The refusal comes after the access checks, so anyone who may not report still gets `jlife_denied`. Reports already filed stay: organizers can still review, hide and dismiss them.

**Binding.** A report stores `kind`, `item_id`, `share_id`, the post's `incarnation` and `version` (the post's `edited` time, '' if never edited; a reply cannot be edited, so its version is ''). The form carries the incarnation and version the reporter saw, and a report for anything else is refused. The organizer screen compares the stored binding with the item now; Hide works only while they match, so a re-shared or edited post is never hidden or shown through an older report. If the new version is a problem, a member reports it again.

**Resolution and notices.** Hide calls `jlife_challenges_hide_share()` (D17: status `hidden`, reason shown to the author on `/share`) or `jlife_challenges_hide_reply()` (status `hidden`: the group no longer sees it or counts it; its author still sees it under the post with "An organizer hid your reply from the group: <reason>" and can delete it). The hide is checked in the same UPDATE as the report's posting and version (a post still `shared` with the same `incarnation` and `edited`; a reply still `visible`), so an edit or removal at that moment returns `jlife_report_changed` and changes nothing. Resolving closes every open report on the same item and version (`resolved_by`, `resolved_at`; status `hidden` or `dismissed`). An item already hidden closes as hidden without a new reason. The reporter is told only that the report was sent; the author is never told who reported. Dismissing changes nothing but the reports.

**Limits.** The reason is optional, plain text, at most 200 characters (counted as typed). A person can send at most 10 reports an hour. UNIQUE (`reporter_id`, `kind`, `item_id`, `incarnation`, `version`) makes repeats and double taps one report.

**Privacy of report data.** Reasons are shown only to organizers on J-Life → Reports. The audit log records IDs only (`item_reported`, `report_viewed`, `report_resolved`, `reply_hidden`, `share_hidden`), never the reason, the item text or the hide reason. Reports are in no export, Engagement page, notification or email. **Names (owner, 2026-11-30):** organizers see the author's and reporters' names on J-Life → Reports for pastoral follow-up (`jlife_challenges_admin_person_name()`, so an email-like name shows as "Participant #ID"); the Report form tells the reporter that organizers see their name. The author is never told who reported.

**Photo (owner, 2026-11-30).** For a reported post with a photo, the review shows it (thumbnail, opening full size) through `admin-post.php?action=jlife_report_photo` with a nonce per report. It is served only to an organizer, only for an open report still about that posting and version (`jlife_challenges_report_photo_file()`), otherwise the same bare 404 as `/photo/`; never a file URL, never cached.

**Lifecycle.** Account deletion (D15) deletes reports the person sent, reports about their posts and replies, and reports about other people's replies under their posts (those replies go with the posts). Test-campaign removal clears `content_reports`. **The pilot purge (#186) must clear this table too when it is built.** A removed post or deleted reply leaves its open reports as "changed or removed" for an organizer to dismiss. Reports are not copied by rollover.

**Resolved with the owner.**
- Whether Report should depend on the Reply switch: no, it shows on posts all the time (owner decision of 2026-11-30 on #298).

**Known limit.** An organizer can hide a reported reply while Reply is off. Its author sees the hidden reply and the reason only once Reply is on again, because replies are not shown while it is off.

**Data.** `content_reports`: `id`, `kind` (`share`/`reply`), `item_id`, `share_id`, `incarnation`, `version`, `group_id`, `campaign_id`, `author_id`, `reporter_id`, `reason`, `status` (`open`/`hidden`/`dismissed`), `resolved_by`, `resolved_at`, `created` (DB version 12).

### 4p. Practice drafts carried into the Marathon (#305)

**CD** = a draft made from the person's own practice entry (§3e), with its photo copy. It is a SOAP entry (S) and an entry photo (P), so those rows apply; this table adds the carrying itself. Tests: `test-carry-forward.php`.

| Actor / case | Gets a CD | Reads / changes it |
|---|---|---|
| Author, active in both campaigns, day open, no entry yet | ✅ from their own submitted entry only | ✅ author only |
| Another participant, group member or starter (practice or Marathon) | ❌ nobody else's entry is ever read into their draft | ❌ nothing is visible until the author submits with their group ticked, and then only the share (§4a) |
| Organizer, site admin | ❌ | ❌ text and photo; an untouched CD does not appear in the Daily view or CSV |
| Anonymous, magic-link actor | ❌ | ❌ |
| Not enrolled in the source (or removed from it), practice entry only a draft, day not open, closed or personal campaign, no recorded rollover, another reading plan | ❌ | n/a |
| Account deletion, test-campaign removal | n/a | Deleted with the entry and photo; nothing else is stored |

## 5. Required tests (written first; CI)

**Calendar:**
- Dec 20 = Day 1, Apr 2 = Day 104, no Day 0 or 105
- the day boundary at 23:59/00:00 Pacific
- the DST change
- a participant in another timezone gets the campaign day

**Scoring:**
- complete on time → 1
- double submit, retry, second device → still 1
- an empty field → no submission and no point
- late → `late_no_point` with a reason
- backfill → no point (D2)
- edits keep the point (D3)

**Privacy (one test per matrix cell above)**, including:
- ID guessing for entries and shares
- cross-group reads
- an unshared SOAP stays author-only
- group move/removal both ways (D18)
- the admin can't read SOAP text or browse feeds

**Shares:**
- the snapshot doesn't change when the SOAP is edited (until the author saves with the box checked, or shares again)
- re-sharing replaces
- removing doesn't change points
- duplicate share requests → one share
- nobody can share someone else's entry

**Lifecycle:**
- account deletion purges entries, revisions and shares, and removes ledger rows; the audit entry has no text
- history readable after Apr 2
- export contains no SOAP text, emails or tokens

**Membership:** an integration test through `jlife_huddles_group_membership` with real membership rows, not fixtures only.

**Multi-group (#112; written first, `test-memberships.php`, `test-multi-group-sharing.php`, jlife-auth `test-join-modes.php`):**
- a member of group A can't read group B's shares or feed
- a non-member (not enrolled, solo, organizer, anonymous) can't read a feed
- a 4th membership is refused, for adults, minors and organizer enrollment
- a solo reader has no share route or share effect, and sees no share box
- sharing to two groups reaches exactly those two
- one unticked box per group, none for a solo reader, no "share with all"
- migration of existing single-group enrollments (idempotent, never resurrects a left membership)
- the test-campaign create/remove command and account deletion clean up memberships
- points are identical for solo, one-group and three-group participants

**Groups admin (#64 part 1; written first, `test-groups-admin.php`):**
- a subscriber, participant, starter and editor get no menu entry and a 403 on the page and on every write; an organizer and a site admin get the screen
- every write needs a valid nonce bound to its action and group; a GET or a forged nonce changes nothing
- create, rename, regenerate, revoke, add, move and remove each write one audit row without personal data
- the invite link holds only the code; regenerating replaces the old code; revoking leaves none; the page never prints a hash
- move and remove, both directions (D18), and nobody else's private entry leaks
- a member is added only if already enrolled; a fourth group is refused; a move across campaigns is refused
- membership changes leave the ledger, enrollment, consent and the score export untouched
- acceptance: two groups, several participants joined by invite and by admin, each sees the correct My Group, one moved and one removed with no leak

**Daily view and CSV (#64 part 2; written first, `test-daily-view.php`):**
- a subscriber, participant, starter and editor get no menu entry and a 403 on the page and on the download; an organizer and a site admin get both
- a download needs the capability, a POST and a nonce for that campaign and day; an unknown campaign or day sends nothing
- each status (done on time, done late, draft, none) shows with the ledger's point; per-group members, submitted and shares are right
- no SOAP text, share text, email address, login or token appears in the page or the CSV, including for hidden and removed shares and drafts
- the CSV has individual points and the formula guard on every text cell
- viewing and exporting write no ledger, enrollment or membership change; an export is audited with a count only
- acceptance: the CSV for the two-group scenario has each person's point and no reflection

**Ask the Pastors (#249; written first, `test-bible-questions.php`):**
- every actor above on list, detail, status, note, export, delete and the switch, directly and by forged request; nonce bound to the operation and question; GET changes nothing
- the gate filter widens and narrows access; no new role or capability exists and a subscriber stays eligible for emailed codes
- length, rate and repeat limits; not enrolled, unopened day, closed campaign and feature off store nothing
- no points, shares, entries or membership change and a draft is untouched
- export holds no name, date, note or flag; no question text in `error_log`, the audit log or any email
- account deletion and test-campaign removal purge; no retention cron

**Devotionals bulk status (#262; written first, `test-devotionals.php`):**
- bulk Ready and Back to Draft by an administrator only; an editor and a participant refused by the page and the handler; a missing, forged or other-action nonce refused with no change
- posted IDs trusted no further than the grid: another plan, another post type, a duplicate cell, the Trash and made-up IDs are skipped; each change goes through the single action's function and audit; one summary audit row holds counts only, never a title or text
- Ready still shows to a reader only once the day has opened in their campaign

## 6. Interfaces for the screens (M6/M7)

- **PHP functions:**
  - `jlife_challenges_today( $user_id )` → day, reading (via `jlife_studies_get_reading_day()`), own entry status
  - `…_save_draft()`, `…_submit()`, `…_get_entry()`
  - `…_share( $user_id, $entry_id, $group_id )` and `…_unshare()`; `…_save_and_share( …, $group_ids )`
  - `…_group_feed( $viewer_user_id, $group_id )`
  - `…_active_memberships( $campaign_id, $user_id )`, `…_join_with_code()`, `…_enroll_solo()`, `…_leave_group()`
  - `…_progress( $user_id )`
- **REST (logged-in, nonce-checked)** for autosave and submit, so a dropped connection can retry safely: `POST /jlife/v1/soap/draft`, `POST /jlife/v1/soap/submit`.

## 7. Open points for review

1. **Display names in group feeds:** first name only, or full name? This affects the D15 wording.
2. **Group leaders at launch:** do the 12 groups have designated leaders in J-Life, or are all members equal until P2?
3. **Unscored entries after Day 104:** one per calendar day, or unlimited?
