# Invitation key (`JLIFE_INVITE_KEY`) runbook

Operator runbook for the key that encrypts group invite codes so a group's
starter and other active members can share the same code again (#330 PR 2,
members since #372; design:
[challenges-engine-design.md](challenges-engine-design.md) §4c "Recoverable
invitations"). Owner decision 2026-12-04 (Option A on #330).

**Never** put a real key in this repository, an issue or PR comment, a chat, a
log, a screenshot or QA evidence. Generating and installing keys on staging and
production is an owner step under the normal release gates; nothing in this
document authorizes it by itself. Provisioning and checking the key in the portable
installer and the deploy scripts is tracked in #341, a gate before production.

## What the key does, and what happens without it

- Each installation has its own key: 32 random bytes, base64, set as a
  constant in `wp-config.php`. It is **not** derived from the WordPress salts,
  and it is never stored in the database.
- With a ready key, every new invite code also gets an encrypted copy in
  `groups.invite_secret`. Codes are still checked by their hash only, so the
  key never decides whether a code works.
- Without a usable key (missing, malformed, wrong length, or a server without
  the cipher) the plugin keeps the earlier behaviour: a code is shown once.
  This is reported, not silent: administrators see a red notice in wp-admin,
  and `wp jlife invite-key status` exits with an error.

## Provision (once per installation)

1. On the server, generate the key without echoing it into shell history or a
   shared log, for example:

   ```sh
   php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;' > ~/.latoc/invite-key.tmp
   chmod 600 ~/.latoc/invite-key.tmp
   ```

2. Add it to `wp-config.php` above "That's all, stop editing!" (or to the
   private settings include the deploy installs), keeping the file's
   permissions as they are:

   ```php
   define( 'JLIFE_INVITE_KEY', '<the 44-character base64 value>' );
   ```

3. Store a copy in the **separate** secret store used for #162 (off-site
   backups and restore drill): not next to the database dumps in
   `~/.latoc/backups/`, and not in the same archive. Then delete the `.tmp`
   file.
4. Check readiness: `wp jlife invite-key status`. It prints `status: ready`, a
   short **key id** (8 hex characters, safe to record; it identifies the key
   without revealing it) and counts of active groups with and without a
   shareable code. Record the key id with the backup record.
5. If the official rollover already ran before the key was set, back-fill those
   groups from the 0600 codes file, then delete the file as the rollover
   runbook says:

   ```sh
   wp jlife group backfill-invites --codes=/path/to/plan.csv.codes.csv --dry-run
   wp jlife group backfill-invites --codes=/path/to/plan.csv.codes.csv
   ```

   A code is stored only when it matches the group's current hash; nothing
   rotates and only counts are printed and audited (`invite_backfill`).

Installation tooling (the portable installer and the deploy workflow) should
provision and validate this key as part of first install; until it does, the
readiness check above is the gate. Tracked as an operational follow-up of
#330.

## Backup and restore

- A database backup holds only ciphertext. Restoring it **with the same key**
  restores every shareable code. Check the key id after a restore drill.
- Restoring a database **without** the key (or with a different one): every
  code still works (the hash is unchanged), but starters see "We can't show
  this group's current code again" until they make a new code or the right key
  is restored. Nothing breaks silently: the readiness check and the admin notice
  report a missing key; a wrong key shows up as starters getting the prompt.
  Other members meanwhile see only that the group starter or an organizer can
  help (#372); this holds wherever this runbook says starters get a prompt.

## Loss

If the key is lost and no copy exists: set a new key (Provision, steps 1–4).
Codes keep working. Starters of affected groups get the replacement prompt; a
replacement stops the old links, so let starters choose when. Do not run
`reencrypt` (it needs the old key).

## Rotation (planned, or after a suspected key exposure)

1. Write the **old** key to a private file (mode 600), e.g.
   `~/.latoc/invite-key.old`.
2. Generate a new key and set it in `wp-config.php` (Provision, steps 1–3).
3. Re-encrypt every stored copy under the new key; codes do not change:

   ```sh
   wp jlife invite-key reencrypt --old-key-file=$HOME/.latoc/invite-key.old
   ```

   It prints counts (`reencrypted`, `current`, `unreadable`, `failed`), audits
   counts only (`invite_reencrypted`), and is safe to run again. Values neither
   key opens are left alone; their starters get the replacement prompt.
4. `wp jlife invite-key status`, record the new key id, then delete the old key
   file and update the separate secret store.

A key exposure alone does not expose codes unless the database was exposed too;
if both were, consider asking starters to replace their codes (the key rotation
itself does not change any code).

## Salt rotation (separate technical debt)

Invite **lookup** still uses `HMAC-SHA256(code, wp_salt('auth'))`. Rotating the
WordPress auth keys/salts invalidates **every** invite code at once, whatever
this key does. After a salt rotation, encrypted copies decrypt to codes that no
longer match (state `mismatch`), so starters are told their code no longer
works and are offered a new one, instead of being shown a dead code.
Decoupling the lookup hash from the salts is tracked as separate technical debt
and is not part of #330.
