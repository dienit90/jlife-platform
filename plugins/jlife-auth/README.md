# jlife-auth

Participant sign-in for J-Life (M3, #58): **a 6-digit code by email, no passwords and no link that signs anyone in**, plus joining a group with an invite code, reading on your own or starting a group (adults), the age band (13+), language choice and the consent step.

## Pages

| Route | What it does |
|---|---|
| `/join/?code=INVITE` | Invite code, first name, email, age (18+ / 13–17; under-13s cannot join), language (English / Tiếng Việt) → emailed code → account created → consent, which **names the group**; accepting joins it → My Group, on that group. Someone who already accepted the consent gets one confirm tap on `/join/` instead; a member goes straight to the group |
| `/join/?mode=solo` | **Read on my own** (#112): the same form without a code → emailed code → account created → consent, which says they are joining to read on their own; accepting enrolls them in the open campaign with **no group** → Today. Someone who already accepted the consent gets one confirm tap on `/join/` instead; someone already enrolled just goes on. The page is a choice: `/join/` (invite code) links to it, and it links back. A person who is already signed in can join a group later from `/group/` ("Have a code? Join a group", up to 3 groups). |
| `/join/?mode=start` | **Start a group** (#112 part 2, adults only): group name instead of a code → emailed code → account created → consent (or the one confirm tap on `/join/`), which **names the new group**; accepting makes it, with the person as its starter → a page shows the **invite code and link once** (copy buttons) → Today. A minor is refused before any email is sent, and again on the stored or confirmed age band. The three paths link to one another |
| `/signin/` | Email → emailed code → signed in on this phone for 180 days, then the page the person was going to (`redirect_to`, this site only), else home |
| `/signin/?resume=TOKEN` | Where the email's **Continue signing in** button leads (#323): only the code field and **Send a new code** |
| `/consent/` | The consent points (D15 draft wording, version `draft-2026-11-05`); asked again whenever the version changes |

The join form also has an **unticked** "Email me each morning's reading" box (#63 Phase B): ticked, the person is opted in to daily reminders in the language chosen on the form (stored by `jlife-challenges`; the consent page says reminders are optional). Unticked means no reminders; people already enrolled are asked once on Today.

## Rules

- Codes: 6 digits, single use, 10 minutes, stored only as a keyed hash; 5 wrong guesses void the code.
- **Continue signing in** (#323): the code email's button reopens the code screen in any browser or device. The code is still required. Opening the link changes nothing and counts no attempt, and the screen shows no name, email, group or other join detail. The link lasts 60 minutes (the code 10), so a late person can send a new code without refilling the form, within the same limits. Only the token's keyed hash is stored. What is kept for the link includes the **email address in plain text**, next to the join details, for up to 60 minutes or until WordPress cleans up expired records; using the code deletes it. The newest email wins, and a token works only with its own email's code. The email says which journey it is for, never anything the requester typed.
- **Return page after sign-in** (#323): the address is kept on the server with the code request, so the email's button returns there from any browser. It is never in the email, the link or the code screen, and it is checked again when used. Consent and a saved join come first.
- **Joining, reading on your own and starting a group need a confirmation** (#323). Entering the code only saves the choice for that account, for 60 minutes; nothing is enrolled or created. The person then sees what will happen (with the group's name, if there is one) and confirms, or chooses **Continue without this group**, **Continue without starting a group** or **Not now**. The form is tied to the exact saved choice it showed; if that was replaced, used or expired, nothing is made. A newer choice, "I'll start Dec 20" included, replaces an unconfirmed one. Invitation, age band, group limits and campaign are checked again at that moment. Leaving the page makes nothing: reopen `/join/` within the hour, or start again later. Signed-in people who use the `/join/` form themselves join or start at once, as before.
- **Name and age can be corrected while confirming** (#323), only when the account has no stored age band. With one, neither is asked and posted values are ignored.
- **The same confirm form sent twice** (a double tap without JavaScript, a reload) makes one join: the second request waits up to 5 seconds on a per-person database lock (`GET_LOCK`) and then opens where the first one led, kept for a day. Without the lock the join is still made only once.
- No account enumeration: `/signin/` answers the same whether or not an address has an account.
- **The same sign-in or join form sent twice within 30 seconds** (a double tap) sends one email and counts once (#323), with or without an account. Changed details always send. **Send a new code** always sends, so it is also the way on if the first email failed. The button shows "Sending…" until the next page, for up to 15 seconds.
- Rate limits: 3 codes per email per 15 minutes; 30 per IP per hour (`REMOTE_ADDR` only). For an event day, `wp jlife auth ip-limit 60 --url=<site>` (capped at 200, lapses after 24 hours or `--hours=<1-72>`), then `wp jlife auth ip-limit clear --url=<site>`. No file is edited. See [Email budget](../../docs/staging-latoc.md#email-budget).
- Participants (no editing rights) never see wp-admin or the admin bar; staff keep WordPress's normal sessions.
- Emailed codes are for participant accounts only. An account with any role beyond the participant roles (`subscriber` by default, filter `jlife_auth_participant_roles`) on any site of the network, or a super admin, gets a short "use the staff sign-in" email instead of a code, and the screen answers as for any other address. The rule is checked when the code is requested and again when it is entered, and gaining a staff role ends the person's sessions. Staff who also take part use a second address for their participant account (e.g. `name+latoc@…`).
- In-app browsers (Messenger, Zalo, …) get a tip to open the page in Safari or Chrome so the session sticks.
- After the emailed code is checked, a join that did not happen (at the group limit, a minor starting a group) shows a short notice page with **Continue**; the person is signed in either way.
- Signed-in participants see J-Life in their chosen language (D13). `languages/jlife-auth-vi.l10n.php` is a **machine-assisted DRAFT** Vietnamese translation of every string, awaiting a native-speaking translator's review. Signed-out visitors see the site language, or pick **English | Tiếng Việt** on `/join`, `/signin` and `/consent` (`?lang=`); the emailed code is in the language chosen on the form.

## Owner follow-ups

- Replace the consent wording with the final text from #65 and bump `JLIFE_AUTH_CONSENT_VERSION`.
- Email uses WordPress `wp_mail`, with an opt-in, site-scoped Brevo SMTP transport (#63). Private credentials come from `~/.latoc/mail.php`, included by `wp-config.php`; see `config/latoc-mail.example.php` and the staging runbook. With Brevo enabled, invalid configuration and send failures do not fall back to host mail. Only a status code and timestamp are stored, never recipients, codes, bodies or raw provider errors. `wp jlife mail status` reports configuration health; `wp jlife mail probe` checks verified TLS without sending. A successful send means acceptance, not inbox delivery. Daily reminders remain separate work.

## Depends on

`jlife-challenges` (invite codes, enrollment, consent records).
